<?php

namespace App\Services\Fiscal;

use App\Contracts\FiscalNoteProviderInterface;
use App\DTOs\FiscalNoteDTO;
use App\DTOs\FiscalNoteResult;
use App\Exceptions\FocusNfeCompanyRegistrationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FocusNfeService implements FiscalNoteProviderInterface
{
    private string $baseUrl;

    private string $token;

    private string $documentPath = 'nfce';

    public function forModel(string $model): self
    {
        $copy = clone $this;
        $copy->documentPath = $model === '55' ? 'nfe' : 'nfce';

        return $copy;
    }

    public function __construct(string $token, string $baseUrl)
    {
        $this->token = $token;
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withBasicAuth($this->token, '')->timeout(15);
    }

    public function issue(FiscalNoteDTO $dto): FiscalNoteResult
    {
        $payload = $this->buildPayload($dto);
        $this->documentPath = $dto->model === '55' ? 'nfe' : 'nfce';
        $ref = $dto->reference ?? ('order_'.$dto->orderId.'_'.\Illuminate\Support\Str::uuid());

        try {
            $response = $this->client()
                ->post("{$this->baseUrl}/v2/{$this->documentPath}?ref={$ref}", $payload);

            $body = $response->json() ?? [];

            Log::channel('fiscal')->info('Focus NFe: emissão solicitada', [
                'ref' => $ref,
                'status' => $response->status(),
            ]);

            if ($response->status() === 422 && isset($body['codigo']) && ! isset($body['status'])) {
                // 422 com 'codigo' (ex.: erro_validacao_schema) é rejeição imediata do Focus
                // antes de submeter à SEFAZ — não tem 'status' assíncrono, é erro definitivo.
                return new FiscalNoteResult(
                    status: 'error',
                    providerReference: $ref,
                    errorMessage: $body['mensagem'] ?? 'Erro de validação no Focus NFe',
                    rawResponse: $body,
                    requestPayload: $payload,
                );
            }

            if ($response->successful() || $response->status() === 422) {
                $status = $this->mapStatus($body['status'] ?? 'processing');

                return new FiscalNoteResult(
                    status: $status,
                    providerReference: $ref,
                    accessKey: $body['chave_nfe'] ?? null,
                    xmlUrl: self::absoluteUrl($body['caminho_xml_nota_fiscal'] ?? null, $this->baseUrl),
                    danfeUrl: self::absoluteUrl($body['caminho_danfe'] ?? null, $this->baseUrl),
                    errorMessage: $body['mensagem_sefaz'] ?? ($body['erros'][0]['mensagem'] ?? null),
                    rawResponse: $body,
                    requestPayload: $payload,
                );
            }

            return new FiscalNoteResult(
                status: $response->serverError() ? 'pending' : 'error',
                providerReference: $ref,
                errorMessage: $body['mensagem'] ?? 'Erro na comunicação com Focus NFe',
                rawResponse: $body,
                requestPayload: $payload,
            );
        } catch (\Throwable $e) {
            Log::channel('fiscal')->error('Focus NFe: exceção ao emitir', [
                'order_id' => $dto->orderId,
                'error' => $e->getMessage(),
            ]);

            return new FiscalNoteResult(
                status: 'pending',
                // Exceção pode vir de timeout após o POST já ter chegado na Focus (que
                // pode ter repassado a SEFAZ) — sem o ref, uma reconciliação posterior
                // (consulta por GET /v2/nfce/{ref}) não tem como checar o que de fato
                // aconteceu do lado de lá, e um reissue às cegas arrisca reciclar o
                // mesmo número de NFC-e (rejeição "Duplicidade de NF-e" da SEFAZ).
                providerReference: $ref,
                errorMessage: $e->getMessage(),
                requestPayload: $payload,
            );
        }
    }

    public function cancel(string $providerReference, string $justification): FiscalNoteResult
    {
        try {
            $response = $this->client()
                ->delete("{$this->baseUrl}/v2/{$this->documentPath}/{$providerReference}", [
                    'justificativa' => $justification,
                ]);

            $body = $response->json() ?? [];

            $status = $response->successful() && ($body['status'] ?? '') === 'cancelado' ? 'cancelled' : 'error';

            return new FiscalNoteResult(
                status: $status,
                providerReference: $providerReference,
                errorMessage: $body['mensagem'] ?? null,
                rawResponse: $body,
            );
        } catch (\Throwable $e) {
            return new FiscalNoteResult(
                status: 'error',
                providerReference: $providerReference,
                errorMessage: $e->getMessage(),
            );
        }
    }

    public function query(string $providerReference): FiscalNoteResult
    {
        try {
            $response = $this->client()
                ->get("{$this->baseUrl}/v2/{$this->documentPath}/{$providerReference}");

            $body = $response->json() ?? [];
            $status = $response->successful() ? $this->mapStatus($body['status'] ?? 'error') : ($response->status() === 404 ? 'error' : 'pending');

            return new FiscalNoteResult(
                status: $status,
                providerReference: $providerReference,
                accessKey: $body['chave_nfe'] ?? null,
                xmlUrl: self::absoluteUrl($body['caminho_xml_nota_fiscal'] ?? null, $this->baseUrl),
                danfeUrl: self::absoluteUrl($body['caminho_danfe'] ?? null, $this->baseUrl),
                rawResponse: $body,
            );
        } catch (\Throwable $e) {
            return new FiscalNoteResult(
                status: 'pending',
                providerReference: $providerReference,
                errorMessage: $e->getMessage(),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createCompany(array $payload): array
    {
        return $this->requestCompany('post', '/v2/empresas', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateCompany(string $focusCompanyId, array $payload): array
    {
        return $this->requestCompany('put', "/v2/empresas/{$focusCompanyId}", $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function requestCompany(string $method, string $path, array $payload): array
    {
        $response = $this->client()->{$method}("{$this->baseUrl}{$path}", $payload);
        $body = $response->json() ?? [];

        if (! $response->successful()) {
            // 'erros[0].mensagem' é mais específico que 'mensagem' (que costuma ser
            // genérico, ex.: "Erro de validação") — prioriza o detalhe quando existir.
            throw new FocusNfeCompanyRegistrationException(
                message: $body['erros'][0]['mensagem'] ?? ($body['mensagem'] ?? 'Erro ao registrar empresa na Focus NFe'),
                statusCode: $response->status(),
                errors: $body['erros'] ?? [],
                rawResponse: $body,
            );
        }

        return $body;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listWebhooks(): array
    {
        $response = $this->client()->get("{$this->baseUrl}/v2/hooks");

        if (! $response->successful()) {
            throw new FocusNfeCompanyRegistrationException(
                message: $response->json('mensagem') ?? 'Erro ao listar webhooks na Focus NFe',
                statusCode: $response->status(),
                errors: $response->json('erros') ?? [],
                rawResponse: $response->json() ?? [],
            );
        }

        return $response->json() ?? [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createWebhook(array $payload): array
    {
        $response = $this->client()->post("{$this->baseUrl}/v2/hooks", $payload);
        $body = $response->json() ?? [];

        if (! $response->successful()) {
            throw new FocusNfeCompanyRegistrationException(
                message: $body['mensagem'] ?? ($body['erros'][0]['mensagem'] ?? 'Erro ao criar webhook na Focus NFe'),
                statusCode: $response->status(),
                errors: $body['erros'] ?? [],
                rawResponse: $body,
            );
        }

        return $body;
    }

    public function deleteWebhook(string $webhookId): void
    {
        $response = $this->client()->delete("{$this->baseUrl}/v2/hooks/{$webhookId}");

        if (! $response->successful()) {
            $body = $response->json() ?? [];

            throw new FocusNfeCompanyRegistrationException(
                message: $body['mensagem'] ?? 'Erro ao remover webhook na Focus NFe',
                statusCode: $response->status(),
                errors: $body['erros'] ?? [],
                rawResponse: $body,
            );
        }
    }

    /**
     * Consulta NF-es emitidas contra o CNPJ (MD-e) com sincronização incremental por `versao`.
     *
     * @return array{items: array<int, array<string, mixed>>, max_version: int, total_count: int}
     */
    public function listReceivedNfes(string $cnpj, int $sinceVersion = 0): array
    {
        $query = ['cnpj' => preg_replace('/\D/', '', $cnpj)];
        if ($sinceVersion > 0) {
            $query['versao'] = $sinceVersion;
        }

        $response = $this->client()->get("{$this->baseUrl}/v2/nfes_recebidas", $query);

        if (! $response->successful()) {
            $body = $response->json() ?? [];

            throw new FocusNfeCompanyRegistrationException(
                message: $body['mensagem'] ?? 'Erro ao consultar NF-es recebidas na Focus NFe',
                statusCode: $response->status(),
                errors: $body['erros'] ?? [],
                rawResponse: $body,
            );
        }

        $items = $response->json();

        return [
            'items' => is_array($items) ? array_values(array_filter($items, 'is_array')) : [],
            'max_version' => (int) ($response->header('X-Max-Version') ?: $sinceVersion),
            'total_count' => (int) ($response->header('X-Total-Count') ?: 0),
        ];
    }

    /**
     * Baixa o XML completo de uma NF-e recebida pela chave de acesso (44 dígitos).
     * Retorna null quando o XML completo ainda não está disponível (404).
     */
    public function getReceivedNfeXml(string $accessKey): ?string
    {
        $key = preg_replace('/\D/', '', $accessKey);
        $response = $this->client()->get("{$this->baseUrl}/v2/nfes_recebidas/{$key}.xml");

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            $body = $response->json() ?? [];

            throw new FocusNfeCompanyRegistrationException(
                message: $body['mensagem'] ?? 'Erro ao baixar XML da NF-e recebida na Focus NFe',
                statusCode: $response->status(),
                errors: $body['erros'] ?? [],
                rawResponse: $body,
            );
        }

        $xml = $response->body();

        return str_contains($xml, '<') ? $xml : null;
    }

    /**
     * Envia manifestação do destinatário (ex.: 'ciencia' para destravar o XML completo na SEFAZ).
     *
     * @return array<string, mixed>
     */
    public function manifestReceivedNfe(string $accessKey, string $type = 'ciencia', ?string $justification = null): array
    {
        $key = preg_replace('/\D/', '', $accessKey);
        $payload = ['tipo' => $type];
        if ($justification !== null && $justification !== '') {
            $payload['justificativa'] = $justification;
        }

        $response = $this->client()->post("{$this->baseUrl}/v2/nfes_recebidas/{$key}/manifesto", $payload);
        $body = $response->json() ?? [];

        if (! $response->successful()) {
            throw new FocusNfeCompanyRegistrationException(
                message: $body['mensagem'] ?? 'Erro ao manifestar NF-e recebida na Focus NFe',
                statusCode: $response->status(),
                errors: $body['erros'] ?? [],
                rawResponse: $body,
            );
        }

        return $body;
    }

    /**
     * Focus NFe retorna caminho_danfe/caminho_xml_nota_fiscal como paths relativos
     * ao host da API (ex.: "/v2/nfce/xxx.pdf"), não URLs absolutas. Sem prefixar o
     * host, o link no navegador resolve contra o domínio do painel, não da Focus.
     */
    public static function absoluteUrl(?string $path, string $baseUrl): ?string
    {
        if (! $path) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return rtrim($baseUrl, '/').'/'.ltrim($path, '/');
    }

    private function mapStatus(string $focusStatus): string
    {
        return match ($focusStatus) {
            'autorizado' => 'authorized',
            'cancelado' => 'cancelled',
            'erro_autorizacao', 'denegado' => 'rejected',
            'processing', 'processando_autorizacao' => 'pending',
            default => 'error',
        };
    }

    private function buildPayload(FiscalNoteDTO $dto): array
    {
        $items = [];
        foreach ($dto->items as $i => $item) {
            $items[] = [
                'numero_item' => $i + 1,
                'codigo_produto' => (string) ($i + 1),
                'descricao' => $item['name'],
                'cfop' => $item['cfop'] ?? '5102',
                'unidade_comercial' => $item['unit'] ?? 'UN',
                'quantidade_comercial' => $item['quantity'],
                'valor_unitario_comercial' => $item['unit_price'],
                'valor_bruto' => $item['subtotal'],
                'codigo_ncm' => $item['ncm'] ?? '21069090',
                'icms_situacao_tributaria' => $item['icms_situation'] ?? '400',
                'icms_origem' => $item['origin'] ?? 0,
                'pis_situacao_tributaria' => $item['pis_situation'] ?? '07',
                'cofins_situacao_tributaria' => $item['cofins_situation'] ?? '07',
            ];
            if (! empty($item['cest'])) {
                $items[$i]['cest'] = $item['cest'];
            }
            if (config('fiscal.ibscbs.enabled', true) && ! empty($item['ibs_cbs_cst'])) {
                $items[$i][(string) config('fiscal.ibscbs.cst_key', 'ibs_cbs_situacao_tributaria')] = (string) $item['ibs_cbs_cst'];
                if (! empty($item['ibs_cbs_class_trib'])) {
                    $items[$i][(string) config('fiscal.ibscbs.class_trib_key', 'ibs_cbs_classificacao_tributaria')] = (string) $item['ibs_cbs_class_trib'];
                }
            }
            $items[$i] = array_replace($items[$i], $item['taxes'] ?? []);
        }

        // Focus NFe identifica o emitente pelo CNPJ já cadastrado no painel deles
        // (endpoint /v2/empresas) — não se reenvia razão social/endereço/CRT a cada nota.
        $payload = [
            'natureza_operacao' => 'Venda de mercadoria',
            'data_emissao' => now()->toIso8601String(),
            'cnpj_emitente' => FiscalRecipient::normalizeDocument($dto->emitenteCnpj),
            'serie' => (int) $dto->nfceSerie,
            'modalidade_frete' => '9',
            'local_destino' => '1',
            'presenca_comprador' => $this->mapPresencaComprador($dto->orderType),
            'items' => $items,
            'formas_pagamento' => [
                array_merge([
                    'forma_pagamento' => $this->mapPaymentMethod($dto->paymentMethod),
                    'valor_pagamento' => $dto->total,
                ], $this->nfceCardFields($dto, $this->mapPaymentMethod($dto->paymentMethod), null)),
            ],
        ];

        // Pagamento dividido (PDV) sai com uma forma por pagamento, na NF-e e na NFC-e. Só quando a
        // soma bate com o total; senão fica a forma do pedido.
        if ($dto->payments !== [] && round(array_sum(array_column($dto->payments, 'amount')) * 100) === round($dto->total * 100)) {
            $payload['formas_pagamento'] = array_map(fn ($payment) => array_merge([
                'forma_pagamento' => $this->mapPaymentMethod($payment['method']),
                'valor_pagamento' => $payment['amount'],
                'method' => $payment['method'],
            ], $this->nfceCardFields($dto, $this->mapPaymentMethod($payment['method']), $payment['card'] ?? null)), $dto->payments);
        }
        // Forma 99 (Outros) exige a descrição do meio de pagamento (xPag) no XML.
        foreach ($payload['formas_pagamento'] as &$payment) {
            $method = $payment['method'] ?? $dto->paymentMethod;
            unset($payment['method']);
            if ($payment['forma_pagamento'] === '99') {
                $payment['descricao_pagamento'] = $this->paymentDescription($method);
            }
        }
        unset($payment);

        if ($dto->model === '55') {
            return NfePayloadBuilder::build($dto, $payload);
        }

        // Sem desconto e taxas nos itens a Focus fecha a NFC-e pela soma dos produtos (vNF) e a
        // SEFAZ recusa quando o pagamento (o total do pedido) fica menor: "Total dos pagamentos
        // menor que o total da nota". Rateio igual ao da NF-e; a taxa de entrega vai em outras
        // despesas porque frete na NFC-e exige modalidade de frete e transportador (753/786).
        [$discount, $otherExpenses] = $this->nfceAdjustments($dto);
        foreach ($payload['items'] as $i => &$item) {
            foreach (['valor_desconto' => $discount, 'valor_outras_despesas' => $otherExpenses] as $field => $amount) {
                $share = $amount > 0 ? NfePayloadBuilder::allocation($dto->items, $i, $amount) : 0.0;
                if ($share > 0) {
                    $item[$field] = $share;
                }
            }
        }
        unset($item);

        // Campos documentados da NFC-e na Focus (cpf_destinatario / cnpj_destinatario): só um
        // identificador por nota. CNPJ (numérico ou alfanumérico) vai com a razão social e o
        // indicador 9, único aceito na NFC-e. Antes iam "CPF"/"CNPJ" no nível superior, nomes que
        // não constam da documentação da NFC-e.
        $doc = FiscalRecipient::normalizeDocument($dto->customerDocument);
        $type = FiscalRecipient::documentType($doc);
        if ($type === FiscalRecipient::TYPE_CPF) {
            $payload['cpf_destinatario'] = $doc;
        } elseif ($type === FiscalRecipient::TYPE_CNPJ) {
            $payload['cnpj_destinatario'] = $doc;
            $payload['indicador_inscricao_estadual_destinatario'] = 9;
            $name = $dto->environment === 'homologacao'
                ? 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL'
                : ($dto->recipient['name'] ?? null);
            if (filled($name)) {
                $payload['nome_destinatario'] = $name;
            }
        }

        // Entrega a domicílio (presença 4): sem o endereço do destinatário a SEFAZ rejeita (788).
        // O endereço vive no grupo do destinatário, que só existe com CPF ou CNPJ.
        $address = $dto->deliveryAddress;
        if ($payload['presenca_comprador'] === '4' && $type !== null && $address !== null) {
            if ($type === FiscalRecipient::TYPE_CPF && $dto->environment === 'homologacao') {
                $payload['nome_destinatario'] = 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL';
            } elseif ($type === FiscalRecipient::TYPE_CPF && filled($dto->recipient['name'] ?? null)) {
                $payload['nome_destinatario'] = $dto->recipient['name'];
            }
            $payload['indicador_inscricao_estadual_destinatario'] ??= 9;
            $payload['logradouro_destinatario'] = $address['street'];
            $payload['numero_destinatario'] = $address['number'] ?: 'S/N';
            $payload['bairro_destinatario'] = $address['neighborhood'];
            $payload['municipio_destinatario'] = $address['city'];
            $payload['uf_destinatario'] = $address['state'];
            if (filled($address['complement'] ?? null)) {
                $payload['complemento_destinatario'] = $address['complement'];
            }
            if (filled($address['zip'] ?? null)) {
                $payload['cep_destinatario'] = $address['zip'];
            }
        }

        return $payload;
    }

    /**
     * Desconto e outras despesas (entrega, serviço, couvert) da NFC-e, de modo que
     * produtos - desconto + despesas = total do pedido = pagamento. Se os campos do pedido não
     * fecham com o total cobrado, a nota sai pelo total, com a diferença líquida.
     *
     * @return array{0: float, 1: float}
     */
    private function nfceAdjustments(FiscalNoteDTO $dto): array
    {
        $products = (int) round(array_sum(array_column($dto->items, 'subtotal')) * 100);
        $discount = (int) round($dto->discount * 100);
        $otherExpenses = (int) round(($dto->freight + $dto->otherExpenses) * 100);
        $total = (int) round($dto->total * 100);

        if ($products - $discount + $otherExpenses !== $total) {
            Log::channel('fiscal')->warning('FocusNfeService: totais do pedido não fecham, NFC-e pelo total cobrado', [
                'order_id' => $dto->orderId,
                'products' => $products / 100,
                'discount' => $discount / 100,
                'other_expenses' => $otherExpenses / 100,
                'total' => $total / 100,
            ]);
            $discount = max(0, $products - $total);
            $otherExpenses = max(0, $total - $products);
        }

        return [$discount / 100, $otherExpenses / 100];
    }

    /**
     * Campos de cartão da forma de pagamento na NFC-e (doc. Focus NFe, emitir NFC-e): tipo_integracao
     * '1' = integrado (cobrado na maquininha; leva autorização, bandeira e credenciadora quando houver),
     * '2' = não integrado. Só NFC-e: a NF-e segue como estava.
     *
     * @param  array{integrated?: bool, authorization?: ?string, brand?: ?string, acquirer?: ?string, acquirer_cnpj?: ?string}|null  $card
     * @return array<string, string>
     */
    private function nfceCardFields(FiscalNoteDTO $dto, string $focusMethod, ?array $card): array
    {
        // Pix só leva o grupo quando foi cobrado na maquininha; o Pix registrado à mão segue sem ele.
        $integratedPix = $focusMethod === '17' && ! empty($card['integrated']);

        if ($dto->model !== '65' || (! in_array($focusMethod, ['03', '04'], true) && ! $integratedPix)) {
            return [];
        }

        if (! is_array($card) || empty($card['integrated'])) {
            return ['tipo_integracao' => '2'];
        }

        $fields = ['tipo_integracao' => '1'];

        if (filled($card['authorization'] ?? null)) {
            $fields['numero_autorizacao'] = (string) $card['authorization'];
        }

        if (filled($card['brand'] ?? null)) {
            $fields['bandeira_operadora'] = $this->focusBrandCode((string) $card['brand']);
        }

        // Só o CNPJ: `nome_credenciadora` é opcional e a Focus recusa a nota inteira quando o nome não está na lista
        // dela (visto com "Mercado Pago Instituição de Pagamento Ltda.": "Nome de credenciadora não conhecida").
        if (filled($card['acquirer_cnpj'] ?? null)) {
            $fields['cnpj_credenciadora'] = preg_replace('/\D/', '', (string) $card['acquirer_cnpj']);
        }

        return $fields;
    }

    /** Bandeira na Focus: 01 Visa, 02 Mastercard, 03 American Express, 99 Outros (demais). */
    private function focusBrandCode(string $brand): string
    {
        return match (strtolower($brand)) {
            'visa' => '01',
            'mastercard' => '02',
            'amex' => '03',
            default => '99',
        };
    }

    private function mapPaymentMethod(string $method): string
    {
        return match (strtolower($method)) {
            'pix', 'pix_manual' => '17',
            'credit_card', 'card', 'card_machine', 'cartao_credito' => '03',
            'debit_card', 'cartao_debito' => '04',
            'cash', 'dinheiro' => '01',
            default => '99',
        };
    }

    /** Texto do meio de pagamento na forma 99 (descricao_pagamento, 2 a 60 caracteres). */
    private function paymentDescription(?string $method): string
    {
        return match (strtolower((string) $method)) {
            'ifood' => 'Pago pelo iFood',
            '99food' => 'Pago pela 99Food',
            'keeta' => 'Pago pela Keeta',
            'split' => 'Pagamento combinado',
            default => 'Outros',
        };
    }

    private function mapPresencaComprador(?string $orderType): string
    {
        return match ($orderType) {
            'delivery' => '4', // entrega a domicílio
            'pickup', 'pdv' => '1', // presencial (retirada no local ou balcão)
            default => '9', // não se aplica / não informado
        };
    }
}
