<?php

namespace App\DTOs;

use App\Exceptions\PdvPaymentException;

/**
 * Dados de conciliação de uma venda de cartão registrada no PDV (camada 1: a maquininha é
 * operada à parte e o Veddi só registra). Não há valor cobrado aqui: o valor vem da parte do
 * pagamento; isto só descreve como o cliente pagou.
 *
 * Modos da empresa (`companies.pdv_card_details_mode`):
 * - basic: tipo (crédito/débito) e parcelas;
 * - brand: + bandeira;
 * - full: + NSU (obrigatório) e código de autorização.
 */
readonly class CardPaymentDetails
{
    public const TYPE_CREDIT = 'credit';

    public const TYPE_DEBIT = 'debit';

    public const MODE_BASIC = 'basic';

    public const MODE_BRAND = 'brand';

    public const MODE_FULL = 'full';

    public const MODES = [self::MODE_BASIC, self::MODE_BRAND, self::MODE_FULL];

    public const MAX_INSTALLMENTS = 12;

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
        public int $installments = 1,
        public ?string $brand = null,
        public ?string $authCode = null,
        public ?string $nsu = null,
    ) {}

    /** Padrão do formulário: crédito à vista, sem dados extras. */
    public static function defaultInput(): array
    {
        return ['type' => self::TYPE_CREDIT, 'installments' => 1, 'brand' => '', 'auth_code' => '', 'nsu' => ''];
    }

    /**
     * Valida a entrada do formulário conforme o modo da empresa. Retorna null se ok, senão a
     * mensagem para o operador.
     *
     * @param  array{type?: mixed, installments?: mixed, brand?: mixed, auth_code?: mixed, nsu?: mixed}  $input
     */
    public static function validationError(array $input, string $mode): ?string
    {
        $type = $input['type'] ?? null;

        if (! in_array($type, [self::TYPE_CREDIT, self::TYPE_DEBIT], true)) {
            return 'Informe se o cartão é crédito ou débito.';
        }

        if ($type === self::TYPE_CREDIT) {
            $installments = filter_var($input['installments'] ?? 1, FILTER_VALIDATE_INT);

            if ($installments === false || $installments < 1 || $installments > self::MAX_INSTALLMENTS) {
                return 'Parcelas devem estar entre 1 e '.self::MAX_INSTALLMENTS.'.';
            }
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
     * @param  array{type?: mixed, installments?: mixed, brand?: mixed, auth_code?: mixed, nsu?: mixed}  $input
     */
    public static function fromInput(array $input): self
    {
        $type = (string) ($input['type'] ?? self::TYPE_CREDIT);
        $isDebit = $type === self::TYPE_DEBIT;

        return new self(
            type: $type,
            // Débito não tem parcelamento: sempre 1x, independentemente do que veio no formulário.
            installments: $isDebit ? 1 : (int) ($input['installments'] ?? 1),
            brand: filled($input['brand'] ?? null) ? (string) $input['brand'] : null,
            authCode: filled($input['auth_code'] ?? null) ? trim((string) $input['auth_code']) : null,
            nsu: filled($input['nsu'] ?? null) ? trim((string) $input['nsu']) : null,
        );
    }

    /**
     * Reconstrói a partir do array gravado no split (chaves `type`, `installments`, `brand`,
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
            'installments' => $this->installments,
            'card_brand' => $this->brand,
            'card_auth_code' => $this->authCode,
            'acquirer_transaction_id' => $this->nsu,
            'integration_type' => 'manual',
        ];
    }
}
