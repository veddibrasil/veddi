<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\DTOs\CardPaymentDetails;
use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Exceptions\PdvPaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payment\PaymentOrchestrator;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;

/**
 * Venda no cartão cobrada pela maquininha integrada (camada 2). Fase A: o pedido nasce aguardando e a
 * maquininha é acionada. Fase B: o webhook aprova (ProcessCardTerminalEvent marca o pedido pago) e a
 * tela, que faz polling, fecha a venda: impressão e carrinho limpo. Recusa ou falha de envio voltam
 * ao checkout com a mensagem; o operador tenta de novo ou registra manualmente.
 */
trait HasTerminalCharge
{
    /** Depois disso sem retorno, a tela avisa para conferir a maquininha (não cancela nada sozinha). */
    private const NO_RESPONSE_HINT_MINUTES = 3;

    /** Fase A: registra a cobrança na maquininha e mostra a tela de espera. */
    private function beginIntegratedCharge(Order $order): void
    {
        $terminal = $this->selectedIntegratedTerminal();
        $details = CardPaymentDetails::fromInput($this->cardDetails);

        try {
            $payment = app(CardTerminalPaymentService::class)->start($order, $terminal, $details, (float) $order->total);
        } catch (PdvPaymentException $e) {
            $this->addError('order', $e->getMessage());

            return;
        }

        $this->terminalOrderId = $order->id;
        $this->terminalPaymentId = $payment->id;
        $this->lastOrderNumber = $order->order_number;

        $this->afterAcceptedCharge($payment);
    }

    /** Tenta a cobrança de novo para o mesmo pedido (nova referência, novo Payment). */
    private function retryIntegratedCharge(): void
    {
        $order = Order::query()->find($this->terminalOrderId);

        if (! $order || $order->status !== 'awaiting_payment') {
            $this->terminalOrderId = null;
            $this->terminalPaymentId = null;
            $this->addError('order', 'Pedido não está mais aguardando pagamento. Monte o pedido de novo.');

            return;
        }

        try {
            $payment = app(CardTerminalPaymentService::class)->start(
                $order,
                $this->selectedIntegratedTerminal(),
                CardPaymentDetails::fromInput($this->cardDetails),
                (float) $order->total,
            );
        } catch (PdvPaymentException $e) {
            $this->addError('order', $e->getMessage());

            return;
        }

        $this->terminalPaymentId = $payment->id;
        $this->afterAcceptedCharge($payment);
    }

    /** Depois do envio: aceito vai para a tela de espera; falha volta ao checkout com a mensagem. */
    private function afterAcceptedCharge(Payment $payment): void
    {
        if ($payment->terminal_status === 'send_failed') {
            $this->addError('order', $payment->terminal_message ?? 'Não foi possível enviar para a maquininha.');
            $this->step = 'payment';

            return;
        }

        $this->step = 'awaiting_terminal';
    }

    /** Polling da tela de espera: fecha a venda quando aprovada, volta ao checkout quando recusada. */
    public function checkTerminalPayment(): void
    {
        $payment = $this->terminalCharge;

        if (! $payment) {
            return;
        }

        if ($payment->status === 'paid') {
            $this->finishTerminalSale($payment->order);

            return;
        }

        if ($payment->status === 'failed') {
            $this->addError('order', $payment->terminal_message ?? 'Pagamento não aprovado na maquininha.');
            $this->step = 'payment';
            $this->terminalPaymentId = null;
        }
    }

    /**
     * Registra manualmente o pedido cuja maquininha não recebeu a cobrança (envio falhou). Só vale
     * quando nenhuma cobrança ficou em aberto na máquina, senão duas vendas poderiam ser pagas.
     */
    public function registerTerminalChargeManually(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $order = $this->terminalOrderId ? Order::query()->find($this->terminalOrderId) : null;
        $payment = $this->terminalCharge;

        if (! $order || $order->status !== 'awaiting_payment') {
            $this->addError('order', 'Pedido não está mais aguardando pagamento.');

            return;
        }

        if ($payment && $payment->terminal_status !== 'send_failed') {
            $this->addError('order', 'Aguarde o retorno da maquininha antes de registrar manualmente.');

            return;
        }

        DB::transaction(function () use ($order) {
            $order->update(['status' => 'paid', 'payment_method' => 'credit_card']);

            app(PaymentOrchestrator::class)->processCardMachine($order, null, CardPaymentDetails::fromInput($this->cardDetails));

            $this->audit('order_paid_manual_fallback', [
                'order_id' => $order->id,
                'amount' => (float) $order->total,
                'metadata' => ['reason' => 'integração indisponível', 'terminal_payment_id' => $this->terminalPaymentId],
            ]);
        });

        $this->terminalOrderId = null;
        $this->terminalPaymentId = null;
        $this->afterCommit('order_status_updated', $order, fn () => OrderStatusUpdated::dispatch($order));
        $this->afterCommit('new_order_broadcast', $order, fn () => NewOrderPlaced::dispatch($order->load('customer')));
        $this->finishSaleUi($order);
    }

    /** Fase B: aprovada pela maquininha. A tela só cuida do que é dela (impressão e carrinho). */
    private function finishTerminalSale(Order $order): void
    {
        $this->terminalOrderId = null;
        $this->terminalPaymentId = null;

        $this->audit('order_paid_terminal', [
            'order_id' => $order->id,
            'amount' => (float) $order->total,
        ]);

        $this->finishSaleUi($order);
    }

    private function finishSaleUi(Order $order): void
    {
        $this->lastOrderTotal = (float) $order->total;
        $this->lastOrderNumber = $order->order_number;
        $this->lastOrderId = $order->id;

        $this->afterCommit('auto_print', $order, fn () => $this->dispatchAutoPrintPayload($order));

        $this->resetCartForNextOrder();
    }

    /** Cobrança da fase A (na tela de espera e no checkout após falha). */
    #[Computed]
    public function terminalCharge(): ?Payment
    {
        if (! $this->terminalPaymentId) {
            return null;
        }

        $company = app()->bound('current.company') ? app('current.company') : null;

        return $company
            ? Payment::query()
                ->whereKey($this->terminalPaymentId)
                ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()->where('company_id', $company->id))
                ->with(['order', 'terminal'])
                ->first()
            : null;
    }

    /** Minutos desde o pedido à maquininha; a tela usa para mostrar o aviso de sem retorno. */
    public function terminalWaitedLongEnough(): bool
    {
        $requestedAt = $this->terminalCharge?->terminal_requested_at;

        return $requestedAt !== null && $requestedAt->lte(now()->subMinutes(self::NO_RESPONSE_HINT_MINUTES));
    }
}
