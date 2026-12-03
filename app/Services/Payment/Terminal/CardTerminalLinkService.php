<?php

namespace App\Services\Payment\Terminal;

use App\Contracts\CardTerminalGatewayInterface;
use App\Exceptions\CardTerminalEventRejected;
use App\Exceptions\ConnectTefException;
use App\Exceptions\PdvPaymentException;
use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\Company;
use App\Models\PaymentTerminal;
use App\Services\Fiscal\FiscalRecipient;
use App\Support\CardTerminal\Acquirers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Cliente ConnectTEF da empresa e vínculo de cada maquininha: a Smart POS lê o QR, o ConnectTEF avisa
 * por webhook (smartpos.identificado) e o terminal fica ativo com o smartposId.
 */
class CardTerminalLinkService
{
    public function __construct(private readonly CardTerminalGatewayInterface $gateway) {}

    /** Documento (CNPJ ou CPF) dono das máquinas: o da própria empresa, ou o de teste fora de produção. */
    public function documentFor(Company $company): string
    {
        $testDocument = app()->environment('production')
            ? ''
            : FiscalRecipient::normalizeDocument((string) config('connecttef.test_document'));

        $document = $testDocument !== '' ? $testDocument : FiscalRecipient::normalizeDocument($company->owner_cpf_cnpj);

        if ($document === '' || ! ctype_digit($document)) {
            throw new PdvPaymentException('Cadastre o CNPJ da empresa em Dados fiscais antes de vincular maquininhas.');
        }

        return $document;
    }

    public function ensureCustomer(Company $company): CardTerminalCustomer
    {
        $document = $this->documentFor($company);

        // O identificador muda com o documento: o ConnectTEF recusa reutilizá-lo com dados diferentes.
        return CardTerminalCustomer::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $company->id, 'provider' => 'connecttef', 'document' => $document],
            ['request_identifier' => "veddi-company-{$company->id}-".substr(hash('sha256', $document), 0, 10), 'active' => true],
        );
    }

    /**
     * Cadastra gratuitamente a empresa no provedor, de forma idempotente. O cadastro prévio não é
     * exigido para pedir o QR: se a API de gestão não puder ser usada (chave de homologação) ou o
     * cliente já tiver sido criado no portal, segue adiante e o /qrcode decide se o libera.
     */
    public function provisionCustomer(Company $company): CardTerminalCustomer
    {
        if (! $company->pdv_module_enabled) {
            throw new PdvPaymentException('Ative o módulo PDV antes de vincular uma maquininha.');
        }

        $customer = $this->ensureCustomer($company);

        if (filled($customer->activation_code) || ($company->card_terminal_provisioned_at && ! $customer->wasRecentlyCreated)) {
            return $customer;
        }

        try {
            $result = $this->gateway->createCustomer($customer->document, $customer->request_identifier, $company->name, $company->email);
        } catch (ConnectTefException $e) {
            // Chave de homologação não gerencia clientes (eles são criados no portal). Não marca como
            // provisionado: com a chave de produção o cadastro volta a ser feito.
            if ($e->codigo === 'AMBIENTE_NAO_PERMITIDO') {
                Log::channel('payments')->info('Cadastro de cliente da maquininha indisponível com chave de homologação', [
                    'company_id' => $company->id,
                ]);

                return $customer;
            }

            // Nome ou e-mail mudou depois de um cadastro sem resposta: o /qrcode decide se o cliente vale.
            if ($e->codigo === 'IDENTIFICADOR_REQUISICAO_REUTILIZADO') {
                return $customer;
            }

            if ($e->codigo === 'CLIENTE_JA_CADASTRADO') {
                $company->update(['card_terminal_provisioned_at' => now()]);

                return $customer;
            }

            Log::channel('payments')->warning('Falha ao provisionar cliente da maquininha', [
                'company_id' => $company->id,
                'code' => $e->codigo,
            ]);

            throw new PdvPaymentException($this->failureMessage('Não foi possível preparar a maquininha', $e), previous: $e);
        }

        if ($result['activation_code'] !== null) {
            $customer->update(['activation_code' => $result['activation_code'], 'active' => $result['active']]);
        }

        $company->update(['card_terminal_provisioned_at' => now()]);

        Log::channel('payments')->info('Cliente da maquininha provisionado no ConnectTEF', [
            'company_id' => $company->id,
            'repeated' => $result['repeated'],
        ]);

        return $customer->refresh();
    }

    /**
     * Abre o vínculo gratuito de uma maquininha, cria o terminal pendente e pede o QR.
     *
     * @return array{terminal: PaymentTerminal, qr_code: string, expires_at: ?int}
     *
     * @throws PdvPaymentException
     */
    public function startLinking(Company $company, string $name, ?int $branchId = null): array
    {
        if ($branchId !== null && ! Branch::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($branchId)->exists()) {
            throw new PdvPaymentException('A filial informada não pertence a esta empresa.');
        }

        $customer = $this->provisionCustomer($company);

        $terminal = DB::transaction(function () use ($company, $name, $branchId, $customer) {
            return PaymentTerminal::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'branch_id' => $branchId,
                'card_terminal_customer_id' => $customer->id,
                'name' => $name,
                'mode' => PaymentTerminal::MODE_CONNECTTEF,
                'status' => PaymentTerminal::STATUS_PENDING,
                'identification_reference' => (string) Str::uuid(),
            ]);
        });

        try {
            $qr = $this->gateway->requestIdentificationQr($customer->document, $terminal->identification_reference);
        } catch (ConnectTefException $e) {
            // Sem QR a maquininha não pode ser vinculada: encerra a tentativa e avisa o operador.
            $terminal->update(['status' => PaymentTerminal::STATUS_INACTIVE]);
            Log::channel('payments')->warning('Falha ao gerar QR de vínculo da maquininha', [
                'company_id' => $company->id,
                'terminal_id' => $terminal->id,
                'code' => $e->codigo,
                'http_status' => $e->httpStatus,
            ]);

            throw new PdvPaymentException($this->failureMessage('Não foi possível gerar o QR de vínculo', $e), previous: $e);
        }

        return ['terminal' => $terminal, 'qr_code' => $qr['qr_code'], 'expires_at' => $qr['expires_at']];
    }

    /**
     * Falha passageira pede nova tentativa; recusa do provedor (ex.: "Cliente inativo") mostra o
     * motivo, porque repetir não resolve.
     */
    private function failureMessage(string $prefix, ConnectTefException $e): string
    {
        if ($e->retryable) {
            return "{$prefix} agora. Tente novamente em instantes.";
        }

        return "{$prefix}: ".rtrim($e->getMessage(), '. ').'. Fale com o suporte.';
    }

    /**
     * Aplica o evento smartpos.identificado: o terminal com essa referência passa a ser a maquininha
     * ativa do PDV. Documento diferente do cliente da empresa dona do terminal é recusado.
     *
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    public function completeIdentification(array $dados): PaymentTerminal
    {
        // Serializa a identificação com o cancelamento para não reativar um vínculo encerrado.
        return DB::transaction(function () use ($dados) {
            $reference = (string) ($dados['referencia'] ?? '');
            $smartposId = trim((string) ($dados['smartposId'] ?? ''));

            if ($reference === '' || $smartposId === '') {
                throw new CardTerminalEventRejected('Evento de identificação sem referência ou smartposId.');
            }

            $terminal = PaymentTerminal::withoutGlobalScopes()->where('identification_reference', $reference)->lockForUpdate()->first();

            if (! $terminal) {
                throw new CardTerminalEventRejected('Maquininha não encontrada para a referência do QR.');
            }

            if ($terminal->status === PaymentTerminal::STATUS_INACTIVE) {
                throw new CardTerminalEventRejected('O vínculo desta maquininha foi cancelado. Gere um novo QR.');
            }

            $customer = CardTerminalCustomer::withoutGlobalScopes()
                ->where('company_id', $terminal->company_id)
                ->find($terminal->card_terminal_customer_id);

            if (! $customer || $customer->document !== FiscalRecipient::normalizeDocument((string) ($dados['documentoCliente'] ?? ''))) {
                throw new CardTerminalEventRejected('Documento do cliente não confere com a empresa da maquininha.');
            }

            $acquirerKey = strtoupper(trim((string) ($dados['adquirente'] ?? '')));
            $acquirer = Acquirers::find($acquirerKey);

            if ($acquirerKey !== '' && $acquirer === null) {
                // Maquininha ativa mesmo assim: a NFC-e sai sem CNPJ da credenciadora até o cadastro.
                Log::channel('payments')->warning('Adquirente sem CNPJ cadastrado na maquininha', [
                    'company_id' => $terminal->company_id,
                    'terminal_id' => $terminal->id,
                    'acquirer' => $acquirerKey,
                ]);
            }

            $terminal->update([
                'status' => PaymentTerminal::STATUS_ACTIVE,
                'external_terminal_id' => $smartposId,
                // Texto do provedor sem tamanho no contrato: corta no limite da coluna para não travar o vínculo.
                'serial_number' => isset($dados['numeroSerieTerminal']) ? mb_substr((string) $dados['numeroSerieTerminal'], 0, 80) : null,
                'acquirer_name' => mb_substr($acquirer['name'] ?? $acquirerKey, 0, 80) ?: null,
                'acquirer_cnpj' => $acquirer['cnpj'] ?? null,
            ]);

            Log::channel('payments')->info('Maquininha vinculada ao PDV', [
                'company_id' => $terminal->company_id,
                'terminal_id' => $terminal->id,
            ]);

            return $terminal;
        });
    }
}
