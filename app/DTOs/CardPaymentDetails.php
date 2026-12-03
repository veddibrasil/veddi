<?php

namespace App\DTOs;

use App\Exceptions\PdvPaymentException;

/**
 * Dados de conciliação de uma venda de cartão registrada no PDV (camada 1: a maquininha é
 * operada à parte e o Veddi só registra). Não há valor cobrado aqui: o valor vem da parte do
 * pagamento; isto só descreve como o cliente pagou.
 *
 * Modos da empresa (`companies.pdv_card_details_mode`):
 * - basic: tipo (crédito/débito);
 * - brand: + bandeira;
 * - full: + NSU (obrigatório) e código de autorização.
 *
 * O PDV não parcela: crédito e débito são sempre 1x, venha o que vier do navegador.
 */
readonly class CardPaymentDetails
{
    public const TYPE_CREDIT = 'credit';

    public const TYPE_DEBIT = 'debit';

    /** Pix cobrado na maquininha integrada. Não é escolha do formulário de cartão (validationError recusa). */
    public const TYPE_PIX = 'pix';

    public const MODE_BASIC = 'basic';

    public const MODE_BRAND = 'brand';

    public const MODE_FULL = 'full';

    public const MODES = [self::MODE_BASIC, self::MODE_BRAND, self::MODE_FULL];

    /** Bandeiras oferecidas no PDV: código gravado => rótulo. */
    public const BRANDS = [
        'visa' => 'Visa',
        'mastercard' => 'Mastercard',
        'elo' => 'Elo',
        'hipercard' => 'Hipercard',
        'amex' => 'American Express',
        'diners' => 'Diners',
        'cabal' => 'Cabal',
        'sorocred' => 'Sorocred',
        'outra' => 'Outra',
    ];

    public function __construct(
        public string $type,
        public ?string $brand = null,
        public ?string $authCode = null,
        public ?string $nsu = null,
    ) {}

    public static function pix(): self
    {
        return new self(self::TYPE_PIX);
    }

    /** Padrão do formulário: crédito, sem dados extras. */
    public static function defaultInput(): array
    {
        return ['type' => self::TYPE_CREDIT, 'brand' => '', 'auth_code' => '', 'nsu' => ''];
    }

    /**
     * Valida a entrada do formulário conforme o modo da empresa. Retorna null se ok, senão a
     * mensagem para o operador.
     *
     * @param  array{type?: mixed, brand?: mixed, auth_code?: mixed, nsu?: mixed}  $input
     */
    public static function validationError(array $input, string $mode): ?string
    {
        $type = $input['type'] ?? null;

        if (! in_array($type, [self::TYPE_CREDIT, self::TYPE_DEBIT], true)) {
            return 'Informe se o cartão é crédito ou débito.';
        }

        if (in_array($mode, [self::MODE_BRAND, self::MODE_FULL], true)) {
            $brand = (string) ($input['brand'] ?? '');

            if (! array_key_exists($brand, self::BRANDS)) {
                return 'Informe a bandeira do cartão.';
            }
        }

        if ($mode === self::MODE_FULL) {
            $nsu = trim((string) ($input['nsu'] ?? ''));

            if ($nsu === '') {
                return 'Informe o NSU do comprovante da maquininha.';
            }

            if (mb_strlen($nsu) > 35) {
                return 'NSU deve ter no máximo 35 caracteres.';
            }
        }

        if (mb_strlen(trim((string) ($input['auth_code'] ?? ''))) > 64) {
            return 'Código de autorização deve ter no máximo 64 caracteres.';
        }

        return null;
    }

    /**
     * Monta o DTO a partir da entrada do formulário (já validada por validationError()).
     *
     * @param  array{type?: mixed, brand?: mixed, auth_code?: mixed, nsu?: mixed}  $input
     */
    public static function fromInput(array $input): self
    {
        return new self(
            type: (string) ($input['type'] ?? self::TYPE_CREDIT),
            brand: filled($input['brand'] ?? null) ? (string) $input['brand'] : null,
            authCode: filled($input['auth_code'] ?? null) ? trim((string) $input['auth_code']) : null,
            nsu: filled($input['nsu'] ?? null) ? trim((string) $input['nsu']) : null,
        );
    }

    /**
     * Reconstrói a partir do array gravado no split (chaves `type`, `brand`,
     * `nsu`, `auth_code`). Null = venda sem dados de cartão (ex.: chamadas antigas).
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): ?self
    {
        if ($data === null) {
            return null;
        }

        if (! in_array($data['type'] ?? null, [self::TYPE_CREDIT, self::TYPE_DEBIT], true)) {
            throw new PdvPaymentException('Tipo de cartão inválido.');
        }

        return self::fromInput($data);
    }

    /** Colunas de `payments` para esta venda. */
    public function toPaymentAttributes(): array
    {
        return [
            'card_type' => $this->type,
            'installments' => 1,
            'card_brand' => $this->brand,
            'card_auth_code' => $this->authCode,
            'acquirer_transaction_id' => $this->nsu,
            'integration_type' => 'manual',
        ];
    }
}
