<?php

namespace App\Livewire\Admin\Pdv;

use App\Exceptions\PdvPaymentException;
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

    public ?string $flash = null;

    public function mount(): void
    {
        abort_unless($this->canReconcile(), 403);
    }

    #[Computed]
    public function charges(): Collection
    {
        return Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()->where('company_id', app('current.company')->id))
            ->with(['order:id,order_number,total,branch_id', 'terminal:id,name'])
            ->orderBy('terminal_requested_at')
            ->get();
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
        $this->flash = 'Cobrança descartada. O pedido segue aguardando pagamento.';
    }

    public function render()
    {
        return view('livewire.admin.pdv.card-charge-reconciliation')
            ->layout('layouts.app', ['title' => 'Conciliar cobranças da maquininha']);
    }

    /** Cobrança da empresa atual (a lista já vem filtrada; isto garante o mesmo para a ação). */
    private function chargeFor(int $paymentId): Payment
    {
        return Payment::query()
            ->whereKey($paymentId)
            ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()->where('company_id', app('current.company')->id))
            ->firstOrFail();
    }

    private function canReconcile(): bool
    {
        $user = auth()->user();
        $company = app('current.company');

        return (bool) $user && ($user->isCompanyAdmin($company) || $user->hasPermission('pdv.card_terminal_reconcile', $company));
    }
}
