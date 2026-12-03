<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\DTOs\CardPaymentDetails;
use App\Models\Kiosk;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Dados de conciliação do cartão no PDV (tipo, bandeira, NSU, autorização) para a
 * forma única e para cada parte em cartão do split. O que é exigido depende de
 * `companies.pdv_card_details_mode` (ver CardPaymentDetails).
 *
 * Forma única: $cardDetails. Split: cada parte traz a chave `card` com a mesma forma.
 */
trait HasCardDetails
{
    /** @var array{type: string, brand: string, auth_code: string, nsu: string} */
    public array $cardDetails = [];

    /** 'integrated' = cobra na maquininha do ConnectTEF; 'manual' = só registra o que a máquina já cobrou. */
    public string $cardChannel = 'integrated';

    /** Mesmo par para o Pix. Sem maquininha ativa a venda segue manual de qualquer forma. */
    public string $pixChannel = 'integrated';

    public ?int $cardTerminalId = null;

    /** Pedido aguardando a maquininha (fase A) e a cobrança atual dele. */
    #[Locked]
    public ?int $terminalOrderId = null;

    #[Locked]
    public ?int $terminalPaymentId = null;

    /** Split: cobrança da maquininha de cada parte (key da parte => id do Payment). */
    #[Locked]
    public array $splitCharged = [];

    /**
     * Última cobrança do pedido pendente, quando falhou (recusa, falha de envio ou cancelamento):
     * o checkout mostra o motivo e como seguir junto da escolha da maquininha.
     */
    #[Computed]
    public function failedTerminalCharge(): ?Payment
    {
        if (! $this->terminalOrderId) {
            return null;
        }

        $payment = Payment::query()
            ->where('order_id', $this->terminalOrderId)
            ->where('payment_gateway', 'connecttef')
            ->latest('id')
            ->first();

        return $payment?->status === 'failed' ? $payment : null;
    }

    /** Maquininhas integradas ativas que a filial pode usar. */
    #[Computed]
    public function integratedTerminals(): \Illuminate\Support\Collection
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company || ! $company->pdv_module_enabled) {
            return collect();
        }

        return PaymentTerminal::query()
            ->licensed()
            ->where('status', PaymentTerminal::STATUS_ACTIVE)
            ->whereNotNull('external_terminal_id')
            // Maquininha dedicada a um totem fica fora do PDV.
            ->whereNotIn('id', Kiosk::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereNotNull('payment_terminal_id')
                ->select('payment_terminal_id'))
            ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $this->selectedBranchId))
            ->orderBy('name')
            ->get();
    }

    /** Maquininha escolhida no PDV (ou a primeira ativa). */
    public function selectedIntegratedTerminal(): ?PaymentTerminal
    {
        $terminals = $this->integratedTerminals;

        return $terminals->firstWhere('id', $this->cardTerminalId) ?? $terminals->first();
    }

    /**
     * Só a venda direta (Terminal) cobra na maquininha integrada. A comanda continua no registro
     * manual até ter o próprio fluxo de cobrança, para não pular a validação do cartão.
     */
    public function supportsIntegratedCharge(): bool
    {
        return false;
    }

    /** Venda à vista no cartão que será cobrada na maquininha integrada (não dividida). */
    public function isIntegratedCardCharge(): bool
    {
        return $this->paymentMethod === 'credit_card'
            && $this->cardChannel === 'integrated'
            && $this->canChargeSingleOnTerminal();
    }

    /** Venda toda (cartão ou Pix) que será cobrada na maquininha integrada. */
    public function isIntegratedSingleCharge(): bool
    {
        return $this->isIntegratedCardCharge()
            || ($this->paymentMethod === 'pix' && $this->pixChannel === 'integrated' && $this->canChargeSingleOnTerminal());
    }

    private function canChargeSingleOnTerminal(): bool
    {
        return $this->supportsIntegratedCharge()
            && ! $this->isSplitPayment
            && ! $this->isScheduled
            && ! ($this->deliveryType === 'entrega' && $this->deliveryPaymentStatus === 'on_delivery')
            && ! ($this->deliveryType === 'retirar' && $this->pickupPaymentStatus === 'on_pickup')
            && $this->selectedIntegratedTerminal() !== null;
    }

    /** Esta venda pode cobrar parte do split na maquininha (venda direta, paga agora). */
    public function splitChargeAvailable(): bool
    {
        return $this->supportsIntegratedCharge()
            && $this->isSplitPayment
            && ! $this->isScheduled
            && ! ($this->deliveryType === 'entrega' && $this->deliveryPaymentStatus === 'on_delivery')
            && ! ($this->deliveryType === 'retirar' && $this->pickupPaymentStatus === 'on_pickup')
            && $this->selectedIntegratedTerminal() !== null;
    }

    /** @param  array<string, mixed>  $part */
    public function splitPartIsIntegrated(array $part): bool
    {
        // Parte já enviada à máquina continua integrada mesmo que a tela mude.
        $charge = $this->splitPartCharge($part);

        if ($charge && $charge->status !== 'failed') {
            return true;
        }

        return $this->splitChargeAvailable() && match ($part['method'] ?? null) {
            'credit_card' => ($part['channel'] ?? 'integrated') === 'integrated',
            'pix' => ($part['pix_channel'] ?? 'manual') === 'integrated',
            default => false,
        };
    }

    /** Há pelo menos uma parte do split a cobrar (ou já cobrada) na maquininha. */
    public function isIntegratedSplit(): bool
    {
        return $this->isSplitPayment
            && collect($this->splitPayments)->contains(fn (array $part) => $this->splitPartIsIntegrated($part));
    }

    /** Cobranças das partes, sempre lidas do banco e presas ao pedido desta venda. */
    #[Computed]
    public function splitCharges(): \Illuminate\Support\Collection
    {
        if (! $this->terminalOrderId || $this->splitCharged === []) {
            return collect();
        }

        return Payment::query()
            ->where('order_id', $this->terminalOrderId)
            ->where('payment_gateway', 'connecttef')
            ->whereIn('id', array_values($this->splitCharged))
            ->get()
            ->keyBy('id');
    }

    /** @param  array<string, mixed>  $part */
    public function splitPartCharge(array $part): ?Payment
    {
        $paymentId = $this->splitCharged[$part['key'] ?? ''] ?? null;

        return $paymentId ? $this->splitCharges->get($paymentId) : null;
    }

    /** @param  array<string, mixed>  $part */
    public function splitPartIsApproved(array $part): bool
    {
        return $this->splitPartCharge($part)?->status === 'paid';
    }

    public function hasApprovedSplitParts(): bool
    {
        return $this->splitCharges->contains(fn (Payment $payment) => $payment->status === 'paid');
    }

    /** Já aprovado nas máquinas desta venda (valor real cobrado). */
    public function approvedSplitAmount(): float
    {
        return round((float) $this->splitCharges->where('status', 'paid')->sum('amount'), 2);
    }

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
        // Na maquininha integrada a máquina cobra e devolve NSU/autorização: o PDV só informa o tipo.
        $mode = $this->isIntegratedCardCharge() ? CardPaymentDetails::MODE_BASIC : $this->cardDetailsMode;

        if ($this->isSplitPayment) {
            foreach ($this->splitPayments as $part) {
                if (($part['method'] ?? null) === 'credit_card'
                    && ! $this->splitPartIsApproved($part)
                    && $error = CardPaymentDetails::validationError($part['card'] ?? [], $this->splitPartIsIntegrated($part) ? CardPaymentDetails::MODE_BASIC : $this->cardDetailsMode)) {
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
        $this->cardChannel = $this->integratedTerminals->isNotEmpty() ? 'integrated' : 'manual';
        $this->pixChannel = $this->cardChannel;
        $this->cardTerminalId = null;
    }
}
