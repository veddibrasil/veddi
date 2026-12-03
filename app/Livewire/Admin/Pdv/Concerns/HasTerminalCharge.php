<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\DTOs\CardPaymentDetails;
use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Exceptions\PdvPaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Fiscal\FiscalConfigResolver;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Payment\PaymentOrchestrator;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Venda no cartão cobrada pela maquininha integrada (camada 2). Fase A: o pedido nasce aguardando e a
 * maquininha é acionada. Fase B: o webhook aprova (ProcessCardTerminalEvent marca o pedido pago) e a
 * tela, que faz polling, fecha a venda: nota, impressão e carrinho limpo. Recusa ou falha de envio
 * voltam ao checkout com a mensagem; o operador tenta de novo, troca a forma de pagamento (o pedido
 * aguardando é cancelado e a venda refeita) ou registra manualmente.
 *
 * Na tela de espera o operador pode cancelar a cobrança (pede a remoção da fila e só dá por cancelada
 * depois de conferir a máquina) e, sem retorno há alguns minutos, deixar a cobrança para a
 * conciliação do gerente e seguir vendendo.
 */
trait HasTerminalCharge
{
    /** Depois disso sem retorno, a tela avisa para conferir a maquininha (não cancela nada sozinha). */
    private const NO_RESPONSE_HINT_MINUTES = 3;

    /** O operador pediu o cancelamento: a tela pede a conferência na máquina antes de dar por cancelada. */
    public bool $terminalCancelRequested = false;

    /** Carrinho e totais de quando o pedido foi aberto na maquininha; mudou, a venda é refeita. */
    #[Locked]
    public ?string $terminalCartSignature = null;

    /** Fase A: registra a cobrança na maquininha e mostra a tela de espera. */
    private function beginIntegratedCharge(Order $order): void
    {
        $this->terminalOrderId = $order->id;
        $this->terminalCartSignature = $this->currentCartSignature();
        // A tela pode ser fechada ou recarregada depois de uma falha: a sessão lembra o pedido.
        session()->put($this->terminalOrderSessionKey(), $order->id);

        $this->sendIntegratedCharge($order);
    }

    private function sendIntegratedCharge(Order $order): void
    {
        $terminal = $this->selectedIntegratedTerminal();

        if (! $terminal) {
            $this->addError('order', 'Nenhuma maquininha integrada ativa. Registre o cartão manualmente.');

            return;
        }

        try {
            $payment = app(CardTerminalPaymentService::class)->start(
                $order,
                $terminal,
                CardPaymentDetails::fromInput($this->cardDetails),
                (float) $order->total,
            );
        } catch (PdvPaymentException $e) {
            $this->addError('order', $e->getMessage());

            return;
        }

        $this->terminalPaymentId = $payment->id;
        $this->terminalCancelRequested = false;
        unset($this->terminalCharge);

        if ($payment->terminal_status === 'send_failed') {
            $this->addError('order', $payment->terminal_message ?? 'Não foi possível enviar para a maquininha.');
            $this->step = 'payment';

            return;
        }

        $this->step = 'awaiting_terminal';
    }

    /**
     * Confirmar com um pedido ainda aguardando a maquininha (recusa, falha de envio ou cobrança
     * cancelada). Mesma forma e mesmo carrinho: nova cobrança no mesmo pedido. Outra forma ou
     * carrinho mudado: cancela o pedido aguardando e deixa a venda seguir como nova.
     *
     * @return bool true quando a venda deve seguir pelo fluxo normal (pedido novo)
     */
    private function resumeOrAbandonTerminalOrder(): bool
    {
        $order = Order::query()->find($this->terminalOrderId);

        // Aprovado com valor diferente enquanto a tela estava no checkout: nunca recobrar nem cancelar.
        if ($order?->heldByTerminalAmount()) {
            $this->leaveHeldTerminalSale($order);

            return false;
        }

        // Pago enquanto a tela estava no checkout (conciliação do gerente ou aprovação atrasada).
        if ($order?->status === 'paid') {
            $this->finishTerminalSale($order);

            return false;
        }

        if (! $order || $order->status !== 'awaiting_payment') {
            $this->clearTerminalCharge();

            return true;
        }

        if ($this->hasOpenTerminalCharge($order)) {
            $this->addError('order', 'A maquininha ainda não respondeu a cobrança deste pedido. Aguarde o retorno ou cancele a cobrança.');
            $this->step = 'awaiting_terminal';

            return false;
        }

        if ($this->isIntegratedCardCharge() && $this->terminalCartSignature === $this->currentCartSignature()) {
            $this->sendIntegratedCharge($order);

            return false;
        }

        try {
            $this->abandonTerminalOrder($order);
        } catch (PdvPaymentException $e) {
            $this->addError('order', $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Carrinho descartado (limpar, trocar de filial): o pedido que aguardava a maquininha não pode
     * ficar sem dono segurando estoque.
     *
     * @return bool false quando o carrinho não deve ser descartado (cobrança aberta ou já paga)
     */
    private function discardTerminalOrder(): bool
    {
        if (! $this->terminalOrderId) {
            return true;
        }

        $order = Order::query()->find($this->terminalOrderId);

        if ($order?->status === 'paid') {
            $this->finishTerminalSale($order);

            return false;
        }

        if ($order?->heldByTerminalAmount()) {
            $this->leaveHeldTerminalSale($order);

            return false;
        }

        if ($order?->status === 'awaiting_payment') {
            try {
                $this->abandonTerminalOrder($order, 'Cobrança na maquininha não concluída; venda descartada no PDV');
            } catch (PdvPaymentException $e) {
                $this->addError('order', $e->getMessage());
                $this->step = 'awaiting_terminal';

                return false;
            }
        }

        $this->clearTerminalCharge();

        return true;
    }

    /**
     * PDV reaberto depois de uma falha de cobrança: o carrinho se perdeu, então o pedido que ficou
     * aguardando é cancelado. Com cobrança ainda aberta na máquina ele fica para a conciliação.
     */
    private function discardOrphanTerminalOrder(): void
    {
        $orderId = session()->pull($this->terminalOrderSessionKey());
        $order = $orderId ? Order::query()->find($orderId) : null;

        if (! $order || $order->status !== 'awaiting_payment' || $this->hasOpenTerminalCharge($order) || $order->heldByTerminalAmount()) {
            return;
        }

        try {
            $this->abandonTerminalOrder($order, 'Cobrança na maquininha não concluída; PDV reaberto sem o carrinho');
        } catch (PdvPaymentException) {
            // Uma cobrança abriu nesse meio tempo: o pedido segue para a conciliação.
        }
    }

    private function terminalOrderSessionKey(): string
    {
        return 'pdv.terminal_order.'.app('current.company')->id;
    }

    /**
     * Cancela o pedido que aguardava a maquininha (nenhuma cobrança aberta) e devolve o estoque.
     *
     * @throws PdvPaymentException
     */
    private function abandonTerminalOrder(Order $order, string $reason = 'Cobrança na maquininha não concluída; venda refeita no PDV'): void
    {
        DB::transaction(function () use ($order, $reason) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'awaiting_payment') {
                return;
            }

            if ($this->hasOpenTerminalCharge($locked)) {
                throw new PdvPaymentException('A maquininha ainda não respondeu a cobrança deste pedido. Aguarde o retorno ou cancele a cobrança.');
            }

            // Já há dinheiro neste pedido (aprovação segurada ou tardia): quem decide é o gerente.
            if ($locked->payments()->where('status', 'paid')->exists()) {
                throw new PdvPaymentException('Este pedido já tem pagamento aprovado. Confira em Conciliar maquininha.');
            }

            $locked->update([
                'status' => 'cancelled',
                'cancellation_reason' => $reason,
                'cancelled_by' => auth()->id(),
                'cancelled_at' => now(),
            ]);
            app(StockService::class)->restoreForOrder($locked);
            app(OrderService::class)->recordStatusHistory($locked, auth()->id(), 'awaiting_payment', 'cancelled', $reason, [
                'source' => 'pdv_terminal_abandon',
            ]);

            $this->audit('order_cancelled', [
                'order_id' => $locked->id,
                'amount' => (float) $locked->total,
                'reason' => $reason,
                'metadata' => ['order_number' => $locked->order_number],
            ]);
        });

        $this->clearTerminalCharge();
    }

    /** Polling da tela de espera: fecha a venda quando aprovada, volta ao checkout quando recusada. */
    public function checkTerminalPayment(): void
    {
        $payment = $this->terminalCharge;

        if (! $payment) {
            return;
        }

        if ($payment->status === 'paid') {
            $payment->order->heldByTerminalAmount()
                ? $this->leaveHeldTerminalSale($payment->order)
                : $this->finishTerminalSale($payment->order);

            return;
        }

        if ($payment->status === 'failed') {
            $this->addError('order', $payment->terminal_message ?? 'Pagamento não aprovado na maquininha.');
            $this->step = 'payment';
            $this->terminalPaymentId = null;
            $this->terminalCancelRequested = false;
        }
    }

    /** Primeiro passo do cancelamento: pede a remoção da fila e mostra a conferência na máquina. */
    public function cancelTerminalCharge(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $payment = $this->terminalCharge;

        if (! $payment || $payment->status !== 'pending') {
            $this->checkTerminalPayment();

            return;
        }

        app(CardTerminalPaymentService::class)->requestCancel($payment);
        unset($this->terminalCharge);
        $this->terminalCancelRequested = true;

        $this->audit('terminal_charge_cancel_requested', [
            'order_id' => $payment->order_id,
            'amount' => (float) $payment->amount,
            'metadata' => ['payment_id' => $payment->id],
        ]);
    }

    public function keepWaitingTerminal(): void
    {
        $this->terminalCancelRequested = false;
    }

    /**
     * O operador conferiu a máquina: a cobrança sumiu e o cliente não pagou. Volta ao checkout com o
     * carrinho intacto; se a aprovação chegar depois, o pedido fica pago e marcado para revisão.
     */
    public function confirmTerminalChargeNotPaid(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $payment = $this->terminalCharge;

        if (! $payment) {
            return;
        }

        try {
            app(CardTerminalPaymentService::class)->confirmNotPaid($payment);
        } catch (PdvPaymentException $e) {
            $this->terminalCancelRequested = false;
            unset($this->terminalCharge);
            $this->checkTerminalPayment();
            $this->addError('order', $e->getMessage());

            return;
        }

        $this->audit('terminal_charge_cancelled', [
            'order_id' => $payment->order_id,
            'amount' => (float) $payment->amount,
            'metadata' => ['payment_id' => $payment->id],
        ]);

        $this->terminalCancelRequested = false;
        $this->terminalPaymentId = null;
        unset($this->terminalCharge);
        $this->step = 'payment';
        $this->dispatch('pdv-toast', message: 'Cobrança cancelada. Tente a maquininha de novo ou escolha outra forma de pagamento.');
    }

    /**
     * Sem retorno há alguns minutos: a cobrança segue aberta, vai para Conciliar maquininha (o gerente
     * confere o comprovante) e o caixa libera a tela para a próxima venda. Nada é recobrado.
     */
    public function leaveTerminalChargeForReview(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $payment = $this->terminalCharge;

        if (! $payment || $payment->status !== 'pending' || ! $this->terminalWaitedLongEnough()) {
            return;
        }

        app(CardTerminalPaymentService::class)->markForReview($payment);

        $this->audit('terminal_charge_left_for_review', [
            'order_id' => $payment->order_id,
            'amount' => (float) $payment->amount,
            'metadata' => ['payment_id' => $payment->id],
        ]);

        $this->dispatch('pdv-toast',
            message: "Pedido {$payment->order->order_number} ficou em Conciliar maquininha para o gerente conferir.",
            duration: 6000,
        );

        $this->clearTerminalCharge();
        $this->resetCartForNextOrder();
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

        if (($payment && $payment->terminal_status !== 'send_failed') || $this->hasOpenTerminalCharge($order)) {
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

        $this->clearTerminalCharge();
        $this->afterCommit('order_status_updated', $order, fn () => OrderStatusUpdated::dispatch($order));
        $this->afterCommit('new_order_broadcast', $order, fn () => NewOrderPlaced::dispatch($order->load('customer')));
        $this->finishSaleUi($order);
    }

    /** Valor aprovado diferente do cobrado: a venda não fecha, o caixa é liberado e o gerente resolve. */
    private function leaveHeldTerminalSale(Order $order): void
    {
        $this->audit('terminal_charge_amount_mismatch', [
            'order_id' => $order->id,
            'amount' => (float) $order->total,
        ]);

        $this->dispatch('pdv-toast',
            message: "A maquininha aprovou um valor diferente. Não entregue o pedido {$order->order_number}: chame o gerente (Conciliar maquininha).",
            duration: 15000,
        );

        $this->clearTerminalCharge();
        $this->resetCartForNextOrder();
    }

    /** Fase B: aprovada pela maquininha. A tela só cuida do que é dela (nota pedida, impressão e carrinho). */
    private function finishTerminalSale(Order $order): void
    {
        $this->clearTerminalCharge();

        $this->audit('order_paid_terminal', [
            'order_id' => $order->id,
            'amount' => (float) $order->total,
        ]);

        $this->finishSaleUi($order);
    }

    private function finishSaleUi(Order $order): void
    {
        $order->refresh();
        $printFiscalNote = $this->terminalSaleFiscalNote($order);

        $this->lastOrderTotal = (float) $order->total;
        $this->lastOrderNumber = $order->order_number;
        $this->lastOrderId = $order->id;

        $this->afterCommit('auto_print', $order, fn () => $this->dispatchAutoPrintPayload($order, printFiscalNote: $printFiscalNote));

        $this->resetCartForNextOrder();
    }

    /**
     * Nota da venda integrada, pela escolha do caixa no checkout. Com a NFC-e automática da filial, a
     * nota sai pelo observer quando o pedido fica pago (inclusive com a tela fechada); sem ela, o PDV
     * emite aqui, como na venda paga na hora.
     */
    private function terminalSaleFiscalNote(Order $order): bool
    {
        if (! $this->issueFiscalNote || ! $this->canUseFiscalNotes || $order->status !== 'paid') {
            return false;
        }

        return $this->branchFiscalAutoIssueOn($order->branch_id) || $this->issueFiscalNoteIfRequested($order);
    }

    /**
     * Atributos fiscais do pedido que nasce aguardando a maquininha: com a automática ligada e a nota
     * desmarcada pelo caixa, a automática não emite quando a máquina aprovar.
     *
     * @return array<string, mixed>
     */
    private function integratedChargeFiscalAttributes(): array
    {
        if (! $this->canUseFiscalNotes || $this->issueFiscalNote) {
            return [];
        }

        return $this->branchFiscalAutoIssueOn($this->selectedBranchId) ? ['fiscal_auto_skip' => true] : [];
    }

    private function branchFiscalAutoIssueOn(?int $branchId): bool
    {
        return (bool) app(FiscalConfigResolver::class)->forBranch(app('current.company'), $branchId)?->autoIssueActive();
    }

    private function hasOpenTerminalCharge(Order $order): bool
    {
        return Payment::query()
            ->where('order_id', $order->id)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->exists();
    }

    /** O que define o pedido gravado: mudou depois da fase A, a cobrança antiga não vale mais. */
    private function currentCartSignature(): string
    {
        return hash('sha256', json_encode([
            $this->cart,
            $this->deliveryType,
            $this->customerId,
            round((float) $this->cartTotalAfterDiscount(), 2),
        ]));
    }

    private function clearTerminalCharge(): void
    {
        session()->forget($this->terminalOrderSessionKey());
        $this->terminalOrderId = null;
        $this->terminalPaymentId = null;
        $this->terminalCartSignature = null;
        $this->terminalCancelRequested = false;
        unset($this->terminalCharge);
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
