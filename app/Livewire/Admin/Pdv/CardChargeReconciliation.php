<?php

namespace App\Livewire\Admin\Pdv;

use App\Exceptions\PdvPaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payment\Terminal\CardChargeReconciler;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Cobranças da maquininha integrada sem retorno (ou em revisão) para o gerente conferir no comprovante
 * da máquina: conciliar com NSU ou descartar. Permissão pdv.card_terminal_reconcile (ou admin da empresa).
 */
class CardChargeReconciliation extends Component
{
    /** @var array<int, array{nsu: string, authorization: string, card_type: string}> */
    public array $forms = [];

    private const IDLE_SPLIT_MINUTES = 10;

    public ?string $flash = null;

    /** @var array<int, string> forma do restante por pedido */
    public array $remainderMethods = [];

    public function mount(): void
    {
        abort_unless($this->canReconcile(), 403);

        $this->prefillForms();
    }

    #[Computed]
    public function charges(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId)))
            ->with(['order:id,order_number,total,branch_id', 'terminal:id,name'])
            ->orderBy('terminal_requested_at')
            ->get();
    }

    #[Computed]
    public function tableChargesToReview(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Payment::query()->where('origin', 'pdv_table')->where('status', 'review')
            ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()->where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($query) => $query->where('branch_id', $lockedBranchId)))
            ->with(['order:id,order_number,company_id,branch_id', 'terminal:id,name'])->latest('id')->get();
    }

    #[Computed]
    public function allocatedTableCharges(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Payment::query()->where('origin', 'pdv_table')->where('status', 'allocated')
            ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()->where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($query) => $query->where('branch_id', $lockedBranchId)))
            ->whereDoesntHave('refunds', fn ($refund) => $refund->whereIn('status', ['requested', 'in_progress', 'succeeded']))
            ->with(['order:id,order_number,company_id,branch_id', 'terminal:id,name'])->latest('id')->limit(50)->get();
    }

    public function refundTableCharge(int $paymentId): void
    {
        abort_unless($this->canReconcile(), 403);
        $charge = $this->allocatedTableCharges->firstWhere('id', $paymentId);
        if (! $charge) {
            return;
        }

        app(\App\Contracts\RefundServiceInterface::class)->initiateRefund(
            $charge->order, $charge, (float) $charge->amount, 'admin', auth()->id(), 'customer_request'
        );
        unset($this->allocatedTableCharges);
        $this->flash = 'Estorno integral da mesa solicitado à maquininha. Aguarde a confirmação.';
    }

    public function markTableChargeRefundedOutside(int $paymentId): void
    {
        abort_unless($this->canReconcile(), 403);
        $charge = $this->tableChargesToReview->firstWhere('id', $paymentId);
        if (! $charge) {
            return;
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($charge) {
            $locked = Payment::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'review') {
                return;
            }
            $locked->update([
                'status' => 'failed',
                'terminal_status' => 'reviewed',
                'terminal_message' => 'Valor divergente devolvido ao cliente fora do sistema; registrado pelo gerente.',
                'terminal_resolved_at' => now(),
            ]);
            \App\Models\PdvAuditLog::withoutGlobalScopes()->create([
                'company_id' => $charge->order->company_id,
                'branch_id' => $charge->order->branch_id,
                'order_id' => $charge->order_id,
                'user_id' => auth()->id(),
                'action' => 'card_table_charge_refunded_outside',
                'amount' => (float) $charge->amount,
                'metadata' => ['payment_id' => $charge->id],
            ]);
        });
        unset($this->tableChargesToReview);
        $this->flash = 'Devolução externa registrada. A mesa pode ser cobrada novamente.';
    }

    /**
     * Aprovadas na máquina depois de o PDV dar a cobrança por cancelada (pedido cancelado ou venda
     * refeita): o dinheiro entrou e precisa de estorno ou acerto com o cliente.
     */
    #[Computed]
    public function approvedAfterCancel(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'paid')
            ->where('terminal_status', 'needs_review')
            ->where(fn ($q) => $q->whereNull('terminal_message')->orWhere('terminal_message', '!=', Payment::TERMINAL_RECONCILED_MANUALLY))
            ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
                ->whereIn('status', ['cancelled', 'refunded']))
            ->with(['order:id,order_number,status,branch_id,cancellation_reason', 'terminal:id,name'])
            ->orderByDesc('paid_at')
            ->get();
    }

    /** Valor aprovado diferente do cobrado: o pedido espera o gerente liberar ou cancelar. */
    #[Computed]
    public function amountMismatches(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'paid')
            ->where('terminal_status', Payment::TERMINAL_AMOUNT_MISMATCH)
            ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId)))
            ->with(['order:id,order_number,status,total,branch_id', 'terminal:id,name'])
            ->orderBy('paid_at')
            ->get();
    }

    /** Venda dividida pela metade: parte aprovada na maquininha, resto sem registro e nenhuma cobrança aberta. */
    #[Computed]
    public function incompleteSplits(): Collection
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('order_type', 'pdv')
            ->where('status', 'awaiting_payment')
            ->where('payment_method', 'split')
            ->whereHas('payments', fn ($payment) => $payment->where('payment_gateway', 'connecttef')->where('status', 'paid'))
            ->whereDoesntHave('payments', fn ($payment) => $payment->where('status', 'pending'))
            // Entre uma parte e outra o caixa ainda está recebendo: só aparece depois de parada.
            ->whereDoesntHave('payments', fn ($payment) => $payment->where('updated_at', '>', now()->subMinutes(self::IDLE_SPLIT_MINUTES)))
            ->withSum(['payments as paid_sum' => fn ($payment) => $payment->where('status', 'paid')], 'amount')
            ->orderBy('id')
            ->get();
    }

    public function receiveRemainder(int $orderId, CardChargeReconciler $reconciler): void
    {
        abort_unless($this->canReconcile(), 403);

        $order = $this->incompleteSplits->firstWhere('id', $orderId);

        if (! $order) {
            return;
        }

        try {
            $reconciler->receiveRemainder($order, (int) auth()->id(), $this->remainderMethods[$orderId] ?? '');
        } catch (PdvPaymentException $e) {
            $this->addError("split-{$orderId}", $e->getMessage());

            return;
        }

        unset($this->incompleteSplits, $this->remainderMethods[$orderId]);
        $this->flash = 'Restante registrado e pedido liberado.';
    }

    public function releaseHeld(int $paymentId, CardChargeReconciler $reconciler): void
    {
        $this->resolveHeld($paymentId, fn (Payment $payment) => $reconciler->releaseHeld($payment, (int) auth()->id()), 'Pedido liberado para a produção.');
    }

    public function cancelHeld(int $paymentId, CardChargeReconciler $reconciler): void
    {
        $this->resolveHeld($paymentId, fn (Payment $payment) => $reconciler->cancelHeld($payment, (int) auth()->id()), 'Pedido cancelado e devolução registrada.');
    }

    private function resolveHeld(int $paymentId, \Closure $action, string $done): void
    {
        abort_unless($this->canReconcile(), 403);

        try {
            $action($this->chargeFor($paymentId));
        } catch (PdvPaymentException $e) {
            $this->addError("held-{$paymentId}", $e->getMessage());

            return;
        }

        unset($this->amountMismatches);
        $this->flash = $done;
    }

    /** O gerente estornou na máquina ou acertou com o cliente: sai da lista, com auditoria. */
    public function markReviewed(int $paymentId): void
    {
        abort_unless($this->canReconcile(), 403);

        // Segurado cujo pedido já saiu de "aguardando" por outro caminho (cancelado em Pedidos, outra cobrança).
        $payment = $this->approvedAfterCancel->firstWhere('id', $paymentId)
            ?? $this->amountMismatches->first(fn (Payment $held) => $held->id === $paymentId && $held->order->status !== 'awaiting_payment');

        if (! $payment) {
            return;
        }

        $payment->update(['terminal_status' => 'reviewed']);

        \App\Models\PdvAuditLog::withoutGlobalScopes()->create([
            'company_id' => app('current.company')->id,
            'branch_id' => $payment->order->branch_id,
            'order_id' => $payment->order_id,
            'user_id' => auth()->id(),
            'action' => 'card_charge_reviewed',
            'amount' => (float) $payment->amount,
            'metadata' => ['payment_id' => $payment->id],
        ]);

        unset($this->approvedAfterCancel, $this->amountMismatches);
        $this->flash = 'Cobrança marcada como resolvida.';
    }

    /** O tipo pedido à máquina já vem marcado; o gerente só corrige se o comprovante disser outro. */
    private function prefillForms(): void
    {
        foreach ($this->charges as $charge) {
            $this->forms[$charge->id] ??= [
                'nsu' => '',
                'authorization' => '',
                'card_type' => in_array($charge->card_type, ['debit', 'pix'], true) ? $charge->card_type : 'credit',
            ];
        }
    }

    public function reconcile(int $paymentId, CardChargeReconciler $reconciler): void
    {
        abort_unless($this->canReconcile(), 403);

        $form = $this->forms[$paymentId] ?? ['nsu' => '', 'authorization' => '', 'card_type' => 'credit'];

        try {
            $reconciler->reconcile(
                $this->chargeFor($paymentId),
                (int) auth()->id(),
                (string) ($form['nsu'] ?? ''),
                $form['authorization'] ?? null,
                (string) ($form['card_type'] ?? 'credit'),
            );
        } catch (PdvPaymentException $e) {
            $this->addError("charge-{$paymentId}", $e->getMessage());

            return;
        }

        unset($this->forms[$paymentId], $this->charges);
        $this->flash = 'Cobrança conciliada.';
    }

    public function discard(int $paymentId, CardChargeReconciler $reconciler): void
    {
        abort_unless($this->canReconcile(), 403);

        try {
            $reconciler->discard($this->chargeFor($paymentId), (int) auth()->id());
        } catch (PdvPaymentException $e) {
            $this->addError("charge-{$paymentId}", $e->getMessage());

            return;
        }

        unset($this->forms[$paymentId], $this->charges);
        $this->flash = 'Cobrança descartada e pedido cancelado. Se o cliente ainda vai pagar, refaça a venda no PDV.';
    }

    public function render()
    {
        return view('livewire.admin.pdv.card-charge-reconciliation')
            ->layout('layouts.app', ['title' => 'Conciliar maquininha']);
    }

    /** Cobrança da empresa atual (a lista já vem filtrada; isto garante o mesmo para a ação). */
    private function chargeFor(int $paymentId): Payment
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Payment::query()
            ->whereKey($paymentId)
            ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId)))
            ->firstOrFail();
    }

    private function canReconcile(): bool
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $user || ! $company || ! $company->pdv_module_enabled) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->isCompanyAdmin($company)
            || $user->hasPermission('pdv.card_terminal_reconcile', $company);
    }
}
