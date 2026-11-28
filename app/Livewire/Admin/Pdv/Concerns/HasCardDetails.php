<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\DTOs\CardPaymentDetails;
use App\Models\Payment;
use Livewire\Attributes\Computed;

/**
 * Dados de conciliação do cartão no PDV (tipo, parcelas, bandeira, NSU, autorização) para a
 * forma única e para cada parte em cartão do split. O que é exigido depende de
 * `companies.pdv_card_details_mode` (ver CardPaymentDetails).
 *
 * Forma única: $cardDetails. Split: cada parte traz a chave `card` com a mesma forma.
 */
trait HasCardDetails
{
    /** @var array{type: string, installments: int|string, brand: string, auth_code: string, nsu: string} */
    public array $cardDetails = [];

    #[Computed]
    public function cardDetailsMode(): string
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $mode = (string) ($company?->pdv_card_details_mode ?? CardPaymentDetails::MODE_BASIC);

        return in_array($mode, CardPaymentDetails::MODES, true) ? $mode : CardPaymentDetails::MODE_BASIC;
    }

    /**
     * Valida os dados de cartão de tudo que é cobrado em cartão nesta venda (forma única ou partes
     * do split). Retorna null se ok, senão a mensagem para o operador.
     */
    private function cardPaymentsError(): ?string
    {
        $mode = $this->cardDetailsMode;

        if ($this->isSplitPayment) {
            foreach ($this->splitPayments as $part) {
                if (($part['method'] ?? null) === 'credit_card'
                    && $error = CardPaymentDetails::validationError($part['card'] ?? [], $mode)) {
                    return $error;
                }
            }

            return null;
        }

        if ($this->paymentMethod === 'credit_card') {
            return CardPaymentDetails::validationError($this->cardDetails, $mode);
        }

        return null;
    }

    /**
     * Dados de cartão de uma parte já validada, no formato que o PaymentOrchestrator aceita. Null
     * para parte que não é cartão.
     *
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>|null
     */
    private function cardPartPayload(string $method, array $card): ?array
    {
        return $method === 'credit_card' ? $card : null;
    }

    /**
     * Aviso (não bloqueia a venda) quando o NSU digitado já foi registrado hoje nesta empresa:
     * costuma ser venda lançada duas vezes ou comprovante reutilizado.
     *
     * @param  array<string, mixed>  $card
     */
    public function cardNsuDuplicateWarning(array $card): ?string
    {
        $nsu = trim((string) ($card['nsu'] ?? ''));
        $company = app()->bound('current.company') ? app('current.company') : null;

        if ($nsu === '' || ! $company) {
            return null;
        }

        $exists = Payment::query()
            ->where('acquirer_transaction_id', $nsu)
            ->where('status', 'paid')
            ->whereDate('paid_at', today())
            ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()->where('company_id', $company->id))
            ->exists();

        return $exists ? 'Este NSU já foi registrado hoje. Confira o comprovante antes de confirmar.' : null;
    }

    private function resetCardDetails(): void
    {
        $this->cardDetails = CardPaymentDetails::defaultInput();
    }
}
