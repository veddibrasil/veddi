<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\Enums\OrderCancellationReason;
use App\Models\Order;
use App\Services\Order\OrderCancellationPolicy;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Supply\SupplyStockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

trait HasOrderCancellation
{
    /** Situação da maquininha no pedido aberto no modal de cancelamento (none | paid | open_charge | amount_mismatch | pending_refund | failed_refund). */
    public string $cancelModalTerminalMode = 'none';

    /**
     * Abre o modal de cancelamento pra um pedido específico. O modal guarda seu
     * próprio id/número (não depende de `$lastOrderId`) e só fecha por ação
     * explícita do operador — `closeCancelOrderModal()` ou `cancelPdvOrder()`
     * bem-sucedido — nunca sozinho (erro de validação ou de regra de negócio
     * mantém o modal aberto com a mensagem visível). Busca o número no servidor
     * (em vez de receber via parâmetro) pra não depender de interpolar o valor
     * num atributo `wire:click`.
     */
    public function openCancelOrderModal(int $orderId): void
    {
        $this->cancelModalOrderId = $orderId;
        // Mesmo filtro do cancelPdvOrder(): o id vem do cliente, só por id expunha o número de
        // pedido de qualquer empresa.
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $order = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->when($this->selectedBranchId, fn ($q) => $q->where('branch_id', $this->selectedBranchId))
            ->where('order_type', 'pdv')
            ->find($orderId);
        $this->cancelModalOrderNumber = $order?->order_number ?? '';
        $this->cancelAsksProduction = $order
            ? \App\Support\Stock\OrderSupplyCancelPolicy::requiresProductionPrompt($order)
            : false;
        $this->cancelProductionKept = true;
        $this->cancelModalTerminalMode = $order ? $this->detectCancelModalTerminalMode($order) : 'none';
        $this->resetCancelReasonFields();
    }

    public function closeCancelOrderModal(): void
    {
        $this->cancelModalOrderId = null;
        $this->cancelModalOrderNumber = '';
        $this->cancelAsksProduction = false;
        $this->cancelProductionKept = true;
        $this->cancelModalTerminalMode = 'none';
        $this->resetCancelReasonFields();
    }

    private function detectCancelModalTerminalMode(Order $order): string
    {
        $payments = $order->payments()->where('payment_gateway', 'connecttef')->get();

        if ($payments->isEmpty()) {
            return 'none';
        }

        if ($payments->contains(fn ($p) => $p->status === 'pending' && in_array($p->terminal_status, \App\Services\Kiosk\KioskOrderService::OPEN_CHARGE_STATES, true))) {
            return 'open_charge';
        }

        if ($order->heldByTerminalAmount()) {
            return 'amount_mismatch';
        }

        $paidIds = $payments->where('status', 'paid')->pluck('id');

        if ($paidIds->isEmpty()) {
            return 'none';
        }

        $refunds = \App\Models\PaymentRefund::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->whereIn('payment_id', $paidIds)
            ->get();

        if ($refunds->contains(fn ($r) => in_array($r->status, ['requested', 'in_progress'], true))) {
            return 'pending_refund';
        }

        if ($refunds->isNotEmpty()) {
            return 'failed_refund';
        }

        return 'paid';
    }

    public function cancelLastOrder(): void
    {
        if ($this->lastOrderId) {
            $this->cancelPdvOrder($this->lastOrderId);
        }
    }

    /**
     * Cancela um pedido do PDV. Motivo é obrigatório (select com justificativas
     * pré-definidas + descrição livre, exigida quando o motivo é "Outro") e o
     * usuário logado fica registrado como operador do cancelamento — grava em
     * `orders.cancelled_by`, no histórico de auditoria (`OrderStatusHistory`,
     * visível ao admin nos detalhes do pedido) e no `PdvAuditLog` da sessão.
     */
    public function cancelPdvOrder(int $orderId): void
    {
        abort_unless(! $this->isWaiter, 403);

        $this->validate([
            'cancelReasonCode' => ['required', Rule::enum(OrderCancellationReason::class)],
            'cancelReasonDescription' => [
                Rule::requiredIf($this->cancelReasonCode === OrderCancellationReason::Other->value),
                'nullable', 'string', 'max:500',
            ],
        ], [
            'cancelReasonCode.required' => 'Selecione o motivo do cancelamento.',
            'cancelReasonDescription.required' => 'Descreva o motivo do cancelamento.',
        ]);

        $company = app('current.company');

        $order = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('order_type', 'pdv')
            ->find($orderId);

        if (! $order || in_array($order->status, ['cancelled', 'refunded'])) {
            $this->failCancel('Pedido não encontrado ou já cancelado.');

            return;
        }

        // Allow cancel for any order linked to current session, or fallback to branch + session time
        $isSessionOrder = $this->cashSessionId && (
            $order->pdv_cash_session_id === $this->cashSessionId
            || ($order->branch_id === $this->selectedBranchId && $this->cashSession && $order->created_at >= $this->cashSession->created_at)
        );

        if (! $isSessionOrder) {
            $this->failCancel('Pedido não pertence à sessão atual.');

            return;
        }

        $reasonOption = OrderCancellationReason::from($this->cancelReasonCode);
        $reasonText = trim($this->cancelReasonDescription) !== ''
            ? "{$reasonOption->label()}: {$this->cancelReasonDescription}"
            : $reasonOption->label();

        $supplyDecision = $this->cancelAsksProduction
            ? $this->cancelProductionKept
            : ($order->supply_kept_on_cancel ?? SupplyStockService::shouldKeepOnCancel($order->status, $order));

        try {
            app(OrderCancellationPolicy::class)->authorizeAdminCancel($order);
            $awaitsTerminal = app(OrderService::class)->settleTerminalBeforeCancel($order, auth()->id(), $reasonText, $supplyDecision);
        } catch (\RuntimeException $e) {
            $this->failCancel($e->getMessage());

            return;
        }

        // Venda paga na maquininha: o estorno foi enviado e o pedido só muda quando ela confirmar.
        if ($awaitsTerminal) {
            $this->audit('order_cancel_refund_requested', [
                'order_id' => $order->id,
                'amount' => (float) $order->total,
                'reason' => $reasonText,
                'metadata' => ['order_number' => $order->order_number],
            ]);
            $this->closeCancelOrderModal();
            $this->dispatch('pdv-toast',
                message: "Estorno de {$order->order_number} enviado à maquininha. Conclua nela; a venda só é cancelada quando ela confirmar.",
                duration: 8000,
            );

            return;
        }

        $previousStatus = $order->status;

        DB::transaction(function () use ($order, $previousStatus, $reasonText) {
            $update = [
                'status' => 'cancelled',
                'cancellation_reason' => $reasonText,
                'cancelled_by' => auth()->id(),
                'cancelled_at' => now(),
            ];

            if ($this->cancelAsksProduction) {
                $update['supply_kept_on_cancel'] = $this->cancelProductionKept;
            } elseif ($order->supply_kept_on_cancel === null) {
                $update['supply_kept_on_cancel'] = SupplyStockService::shouldKeepOnCancel($previousStatus, $order);
            }

            $order->update($update);
            app(StockService::class)->restoreForOrder($order);

            app(OrderService::class)->recordStatusHistory($order, auth()->id(), $previousStatus, 'cancelled', $reasonText, [
                'source' => 'pdv_cancel',
            ]);
        });

        $this->dispatch('pdv-toast', message: "Pedido {$order->order_number} cancelado.");

        Log::channel('orders')->info('Pedido PDV cancelado pelo operador', [
            'order_id' => $order->id,
            'user_id' => auth()->id(),
            'reason' => $reasonText,
        ]);

        $this->audit('order_cancelled', [
            'order_id' => $order->id,
            'amount' => (float) $order->total,
            'reason' => $reasonText,
            'metadata' => [
                'order_number' => $order->order_number,
            ],
        ]);

        $this->closeCancelOrderModal();

        if ($this->lastOrderId === $orderId) {
            // Só limpa o card de sucesso, não o carrinho — o operador pode já ter
            // começado a montar o próximo pedido enquanto cancelava este.
            $this->dismissOrderSuccess();
        }
    }

    private function resetCancelReasonFields(): void
    {
        $this->cancelReasonCode = '';
        $this->cancelReasonDescription = '';
        $this->resetErrorBag(['cancelReasonCode', 'cancelReasonDescription']);
    }

    /**
     * Erro de cancelamento vai pro error bag (exibido inline nos dois pontos que já
     * têm @error('cancel')) e também via toast — o card de sucesso pode já ter sido
     * fechado/expirado quando o erro chega, então o inline sozinho não é confiável.
     */
    private function failCancel(string $message): void
    {
        $this->addError('cancel', $message);
        $this->dispatch('pdv-toast', message: $message);
    }
}
