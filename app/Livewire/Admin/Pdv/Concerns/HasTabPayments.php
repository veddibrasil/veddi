<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\DTOs\CardPaymentDetails;
use App\Exceptions\PdvPaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PdvCashSession;
use App\Services\Order\OrderService;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use App\Services\Pdv\TabItemPaymentService;
use App\Services\Pdv\TabPaymentService;
use App\Support\MoneyInput;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

trait HasTabPayments
{
    public bool $showTabPaymentModal = false;

    #[Locked]
    public ?int $tabPaymentOrderId = null;

    public string $tabPaymentMethod = 'cash';

    public string $tabPaymentAmount = '';

    public string $tabPaymentCashReceived = '';

    public string $tabPaymentVoidReason = '';

    #[Locked]
    public ?int $tabPendingPaymentId = null;

    public bool $tabCloseAfterTerminal = false;

    public string $tabPaymentMode = 'value';

    public array $tabItemSelections = [];

    public string $tabPayerName = '';

    public string $tabPaymentFeedback = '';

    #[Locked]
    public ?string $tabReceiptToken = null;

    public function openTabItemPayment(int $orderId): void
    {
        $this->openTabPayment($orderId);
        if ($this->showTabPaymentModal && $this->tabPaymentOrderId === $orderId) {
            $this->tabPaymentMode = 'items';
            $this->tabPaymentAmount = '0.00';
            $this->resetTabItemSelections();
        }
    }

    public function switchTabPaymentOrder(int $orderId): void
    {
        $current = $this->tabPaymentOrder;
        $target = $this->findOpenTab($orderId);
        if (! $current || ! $target || ! $current->restaurant_table_id
            || (int) $current->restaurant_table_id !== (int) $target->restaurant_table_id) {
            $this->addError('tab_payment', 'Escolha uma comanda aberta desta mesa.');

            return;
        }
        if ($current->tabPendingAmount() > 0 || $target->tabPendingAmount() > 0 && $target->id !== $current->id) {
            $this->addError('tab_payment', 'Aguarde a cobrança em andamento antes de trocar de comanda.');

            return;
        }
        $mode = $this->tabPaymentMode;
        $this->proceedToCloseTab($orderId);
        $this->selectOpenTab($orderId);
        $this->tabPaymentMode = $mode;
        $this->updatedTabPaymentMode();
    }

    public function switchTabCheckoutToTable(): void
    {
        $order = $this->tabPaymentOrder;
        if (! $order?->restaurant_table_id || $order->tabPendingAmount() > 0) {
            $this->addError('tab_payment', 'Aguarde a cobrança antes de trocar o recebimento.');

            return;
        }
        $this->proceedToCloseTableTabs($order->restaurant_table_id);
    }

    public function switchTableCheckoutToTab(int $orderId): void
    {
        $target = $this->findOpenTab($orderId);
        if (! $this->closingTableId || ! $target || (int) $target->restaurant_table_id !== $this->closingTableId
            || $this->pendingTableChargeId || $this->closingTableOrders->contains(fn (Order $order) => $order->tabPendingAmount() > 0)) {
            $this->addError('order', 'Aguarde cobranças pendentes e escolha uma comanda desta mesa.');

            return;
        }
        $this->openTabItemPayment($orderId);
    }

    public function reviewTabPaymentClose(): void
    {
        $order = $this->tabPaymentOrder;
        if (! $order || $order->tabPendingAmount() > 0) {
            $this->addError('tab_payment', 'Aguarde a cobrança antes de concluir a comanda.');

            return;
        }
        if ($order->tabBalance() > 0) {
            $this->addError('tab_payment', 'Quite o saldo antes de concluir a comanda.');

            return;
        }
        $this->tabPaymentMode = 'all';
        $this->isSplitPayment = false;
        $this->tabItemSelections = [];
        $this->confirmCloseTab();
    }

    public function confirmTabCheckout(bool $closeAfter = false): void
    {
        abort_unless(! $this->isWaiter, 403);
        $this->resetErrorBag('tab_payment');
        $order = $this->tabPaymentOrder;
        if (! $order || $this->closingTabOrderId !== $order->id || $order->tabPendingAmount() > 0) {
            $this->addError('tab_payment', 'Aguarde cobranças pendentes antes de receber ou fechar.');

            return;
        }
        if ($closeAfter) {
            // Validate the fiscal decision before collecting money, including terminal charges.
            $this->checkoutFiscalRecipient();
            try {
                $amount = $this->tabPaymentMode === 'items'
                    ? array_sum(array_column(app(TabItemPaymentService::class)->quote($order, $this->tabItemSelections, $this->tabCheckoutBalanceCents()), 'amount_cents')) / 100
                    : MoneyInput::parse($this->tabPaymentAmount);
                if ($this->cartTotalAfterDiscount > 0 && ($amount === null || abs($amount - $this->cartTotalAfterDiscount) > 0.001)) {
                    throw new PdvPaymentException('Para fechar, selecione todo o saldo da comanda. Para receber só esta parte, use Receber e manter aberta.');
                }
            } catch (PdvPaymentException $e) {
                $this->addError('tab_payment', $e->getMessage());

                return;
            }
        }
        if ($this->cartTotalAfterDiscount > 0) {
            $this->receiveTabPayment();
            if ($this->getErrorBag()->has('tab_payment')) {
                return;
            }
        }
        if ($closeAfter) {
            if ($this->tabPendingPaymentId) {
                $this->tabCloseAfterTerminal = true;
            } else {
                $this->reviewTabPaymentClose();
            }
        }
    }

    private function refreshTabItemQuote(): void
    {
        if ($this->step !== 'payment' || $this->tabPaymentMode !== 'items' || ! $this->tabPaymentOrder) {
            return;
        }
        try {
            $quote = app(TabItemPaymentService::class)->quote($this->tabPaymentOrder, $this->tabItemSelections, $this->tabCheckoutBalanceCents());
            $this->tabPaymentAmount = number_format(array_sum(array_column($quote, 'amount_cents')) / 100, 2, '.', '');
        } catch (PdvPaymentException) {
            $this->tabPaymentAmount = '0.00';
        }
    }

    public function updatedTabPaymentMode(): void
    {
        if (! in_array($this->tabPaymentMode, ['all', 'items', 'value'], true)) {
            $this->tabPaymentMode = 'all';
        }
        $this->isSplitPayment = false;
        $this->splitPayments = [];
        $this->resetTabItemSelections();
        $this->tabPaymentAmount = $this->tabPaymentMode === 'items' ? '0.00'
            : number_format($this->tabPaymentOrder?->tabAvailableAmount() ?? 0, 2, '.', '');
        $this->resetErrorBag('tab_payment');
    }

    public function updatedTabItemSelections(): void
    {
        if (! $this->tabPaymentOrder) {
            return;
        }
        $this->resetErrorBag('tab_payment');
        try {
            $allocations = app(TabItemPaymentService::class)->quote($this->tabPaymentOrder, $this->tabItemSelections, $this->tabCheckoutBalanceCents());
            $this->tabPaymentAmount = number_format(array_sum(array_column($allocations, 'amount_cents')) / 100, 2, '.', '');
        } catch (PdvPaymentException $e) {
            $this->tabPaymentAmount = '0.00';
            if (collect($this->tabItemSelections)->contains(fn ($item) => is_array($item) && ($item['selected'] ?? false))) {
                $this->addError('tab_payment', $e->getMessage());
            }
        }
    }

    private function resetTabItemSelections(): void
    {
        unset($this->tabPaymentItems);
        $this->tabItemSelections = $this->tabPaymentItems->mapWithKeys(fn (array $item) => [
            $item['id'] => ['selected' => false, 'quantity' => $item['quantity'], 'people' => 1],
        ])->all();
    }

    #[Computed]
    public function tabPaymentItems(): \Illuminate\Support\Collection
    {
        return $this->tabPaymentOrder ? app(TabItemPaymentService::class)->items($this->tabPaymentOrder, $this->tabCheckoutBalanceCents()) : collect();
    }

    private function tabCheckoutBalanceCents(): ?int
    {
        return $this->step === 'payment' && ! $this->closingTableId && $this->closingTabOrderId === $this->tabPaymentOrderId
            ? max(0, (int) round(($this->cartTotalAfterDiscount - ($this->tabPaymentOrder?->tabPendingAmount() ?? 0)) * 100))
            : null;
    }

    #[Computed]
    public function tabPaymentSiblings(): \Illuminate\Support\Collection
    {
        $order = $this->tabPaymentOrder;

        return $order?->restaurant_table_id
            ? $this->openTabs->where('restaurant_table_id', $order->restaurant_table_id)->values()
            : collect();
    }

    public function openTabPayment(int $orderId): void
    {
        abort_unless(! $this->isWaiter, 403);
        $order = $this->findOpenTab($orderId);

        if (! $order || ! app(TabPaymentService::class)->enabledFor($order)) {
            $this->addError('order', 'Pagamento parcial não está habilitado para esta comanda.');

            return;
        }

        $this->proceedToCloseTab($orderId);
        $this->selectOpenTab($orderId);
        unset($this->activeTabItems, $this->activeTabProductQuantities);
        $this->tabReceiptToken = (string) Str::uuid();
        $this->tabPaymentMode = 'value';
        $this->tabItemSelections = [];
        $this->tabPayerName = '';
        $this->tabPaymentFeedback = '';
        $this->tabPaymentOrderId = $order->id;
        unset($this->tabPaymentOrder, $this->tabPaymentItems, $this->tabPaymentHistory, $this->pendingTabPayment, $this->tabPaymentSiblings);
        $this->tabPaymentMethod = $this->availablePaymentMethods[0] ?? 'cash';
        $this->tabPaymentAmount = number_format($order->tabAvailableAmount(), 2, '.', '');
        $this->tabPaymentCashReceived = '';
        $this->tabPaymentVoidReason = '';
        $this->tabPendingPaymentId = $order->payments()->where('origin', 'pdv_tab')->where('status', 'pending')->latest()->value('id');
        $this->showTabPaymentModal = true;
        $this->resetErrorBag('tab_payment');
    }

    public function closeTabPaymentModal(): void
    {
        if ($this->tabCloseAfterTerminal && $this->pendingTabPayment?->status === 'pending') {
            $this->addError('tab_payment', 'Cancele ou conclua a cobrança antes de fechar esta janela.');

            return;
        }
        $this->showTabPaymentModal = false;
        if ($this->step === 'payment' && $this->closingTabOrderId === $this->tabPaymentOrderId) {
            $this->backToCatalog();
        }
        $this->tabPaymentOrderId = null;
        $this->tabCloseAfterTerminal = false;
        $this->tabPendingPaymentId = null;
    }

    public function receiveTabPayment(): void
    {
        abort_unless(! $this->isWaiter, 403);
        $this->resetErrorBag('tab_payment');
        $order = $this->tabPaymentOrder;
        $session = $this->currentTabCashSession();
        $amount = $this->tabPaymentMode === 'items' ? 0.0 : MoneyInput::parse($this->tabPaymentAmount);

        if (! $order || ! $session || $amount === null) {
            $this->addError('tab_payment', $amount === null ? 'Informe um valor válido.' : 'Comanda ou caixa não disponível.');

            return;
        }

        try {
            if ($this->step === 'payment' && $this->closingTabOrderId === $order->id && ! $order->hasTabPayments()) {
                if ($error = $this->manualDiscountError(app('current.company'))) {
                    throw new PdvPaymentException($error);
                }
                $order = app(OrderService::class)->applyManualDiscountToOrder(
                    $order, $this->manualDiscountAmount, $this->serviceFeeWaived, $this->couvertFeeWaived,
                );
                unset($this->closingTabOrder, $this->cartTotalAfterDiscount, $this->tabPaymentOrder, $this->tabPaymentItems);
            }
            $selections = $this->tabPaymentMode === 'items' ? $this->tabItemSelections : [];
            if ($this->tabPaymentMode === 'items') {
                $allocations = app(TabItemPaymentService::class)->quote($order, $selections);
                $amount = array_sum(array_column($allocations, 'amount_cents')) / 100;
            }
            $integrated = in_array($this->tabPaymentMethod, ['credit_card', 'pix'], true)
                && ($this->tabPaymentMethod === 'credit_card' ? $this->cardChannel : $this->pixChannel) === 'integrated';

            if ($integrated) {
                $terminal = $this->selectedIntegratedTerminal();
                if (! $terminal) {
                    throw new PdvPaymentException('A maquininha está indisponível. Confira o terminal desta filial.');
                }
                $details = $this->tabPaymentMethod === 'pix'
                    ? CardPaymentDetails::pix()
                    : CardPaymentDetails::fromInput($this->cardDetails);
                if ($this->tabPaymentMethod === 'credit_card'
                    && $error = CardPaymentDetails::validationError($this->cardDetails, CardPaymentDetails::MODE_BASIC)) {
                    throw new PdvPaymentException($error);
                }

                $payment = app(TabPaymentService::class)->startTerminalCharge(
                    $order,
                    $terminal,
                    $details,
                    $amount,
                    $session,
                    auth()->user(),
                    $selections,
                    $this->tabPayerName,
                    $this->tabReceiptToken,
                );
                $this->tabPendingPaymentId = $payment->id;
            } else {
                $method = match ($this->tabPaymentMethod) {
                    'cash' => 'cash',
                    'pix' => 'pix_manual',
                    'credit_card' => 'card_machine',
                    default => throw new PdvPaymentException('Forma de pagamento inválida.'),
                };
                $cash = $method === 'cash' && filled($this->tabPaymentCashReceived)
                    ? MoneyInput::parse($this->tabPaymentCashReceived)
                    : null;
                $card = $method === 'card_machine' ? CardPaymentDetails::fromInput($this->cardDetails) : null;
                if ($method === 'card_machine'
                    && $error = CardPaymentDetails::validationError($this->cardDetails, $this->cardDetailsMode)) {
                    throw new PdvPaymentException($error);
                }

                app(TabPaymentService::class)->receiveManual(
                    $order, $method, $amount, $cash, $card, $session, auth()->user(), $selections, $this->tabPayerName, $this->tabReceiptToken
                );
                $this->tabReceiptToken = (string) Str::uuid();
                $this->tabPaymentFeedback = 'Recebido R$ '.number_format($amount, 2, ',', '.').'. A comanda permanece aberta.';
                if ($method === 'cash' && $cash !== null && $cash > $amount) {
                    $this->tabPaymentFeedback .= ' Troco: R$ '.number_format($cash - $amount, 2, ',', '.').'.';
                }
                $this->tabItemSelections = [];
                $this->tabPayerName = '';
                $this->tabPaymentCashReceived = '';
                $this->tabPaymentAmount = $this->tabPaymentMode === 'items' ? '0.00' : number_format($order->fresh()->tabAvailableAmount(), 2, '.', '');
                $this->resetTabItemSelections();
            }

            unset($this->openTabs, $this->tabPaymentOrder, $this->tabPaymentHistory, $this->tabPaymentItems, $this->tabPaymentSiblings,
                $this->closingTabOrder, $this->cartTotalAfterDiscount, $this->pendingTabPayment);
        } catch (\Throwable $e) {
            $this->addError('tab_payment', $e instanceof PdvPaymentException ? $e->getMessage() : 'Não foi possível registrar o pagamento.');
        }
    }

    public function pollTabPayment(): void
    {
        $orderId = $this->tabPaymentOrderId ?: $this->closingTabOrderId;
        if (! $this->tabPendingPaymentId && ! $orderId) {
            return;
        }
        $payment = Payment::query()
            ->where('origin', 'pdv_tab')
            ->when($this->tabPendingPaymentId, fn ($query) => $query->whereKey($this->tabPendingPaymentId))
            ->when(! $this->tabPendingPaymentId && $orderId, fn ($query) => $query->where('order_id', $orderId)->latest())
            ->first();
        if (! $payment || $payment->status === 'pending') {
            return;
        }

        if ($payment->status === 'failed') {
            $this->addError('tab_payment', 'Cobrança não concluída. Confira a maquininha antes de tentar novamente.');
        } elseif ($payment->status === 'paid' && $payment->payment_gateway === 'connecttef' && $payment->terminal_status !== 'approved') {
            $this->addError('tab_payment', 'Cobrança exige conciliação. Confira o valor na maquininha.');
        }

        if ($this->tabCloseAfterTerminal && $payment->status === 'paid' && $payment->terminal_status === 'approved') {
            $this->tabCloseAfterTerminal = false;
            $this->showTabPaymentModal = false;
            $this->tabPendingPaymentId = null;
            unset($this->openTabs, $this->tabPaymentOrder, $this->tabPaymentHistory, $this->pendingTabPayment);
            $this->closeTab();

            return;
        }

        $this->tabCloseAfterTerminal = false;
        $this->tabPendingPaymentId = null;
        $this->tabReceiptToken = (string) Str::uuid();
        if ($payment->status === 'paid' && $payment->terminal_status === 'approved') {
            $this->tabItemSelections = [];
            $this->tabPayerName = '';
            $this->tabPaymentCashReceived = '';
            $this->tabPaymentFeedback = 'Pagamento aprovado. A comanda permanece aberta; escolha a próxima pessoa ou outra comanda.';
        }
        $order = $this->tabPaymentOrder?->fresh();
        $this->tabPaymentAmount = $this->tabPaymentMode === 'items' ? '0.00' : ($order ? number_format($order->tabAvailableAmount(), 2, '.', '') : '');
        unset($this->openTabs, $this->tabPaymentOrder, $this->tabPaymentHistory, $this->pendingTabPayment,
            $this->closingTabOrder, $this->cartTotalAfterDiscount, $this->tabPaymentItems, $this->tabPaymentSiblings);
        if ($payment->status === 'paid' && $payment->terminal_status === 'approved') {
            $this->resetTabItemSelections();
        }
    }

    public function cancelPendingTabPayment(): void
    {
        if ($payment = $this->pendingTabPayment) {
            app(CardTerminalPaymentService::class)->requestCancel($payment);
            unset($this->pendingTabPayment);
        }
    }

    public function confirmTabPaymentNotPaid(): void
    {
        if ($payment = $this->pendingTabPayment) {
            app(CardTerminalPaymentService::class)->confirmNotPaid($payment);
            $this->tabCloseAfterTerminal = false;
            $this->tabPendingPaymentId = null;
            $this->tabReceiptToken = (string) Str::uuid();
            unset($this->pendingTabPayment, $this->openTabs, $this->tabPaymentHistory);
        }
    }

    public function voidTabPayment(int $paymentId): void
    {
        $payment = $this->tabPaymentHistory->firstWhere('id', $paymentId);
        if (! $payment) {
            return;
        }

        try {
            app(TabPaymentService::class)->voidManual($payment, $this->tabPaymentVoidReason, auth()->user());
            $this->tabPaymentVoidReason = '';
            unset($this->openTabs, $this->tabPaymentOrder, $this->tabPaymentHistory, $this->tabPaymentItems, $this->tabPaymentSiblings);
            $this->resetTabItemSelections();
        } catch (PdvPaymentException $e) {
            $this->addError('tab_payment', $e->getMessage());
        }
    }

    #[Computed]
    public function tabPaymentOrder(): ?Order
    {
        return $this->findOpenTab($this->tabPaymentOrderId);
    }

    #[Computed]
    public function tabPaymentHistory(): \Illuminate\Support\Collection
    {
        return $this->tabPaymentOrder?->payments()->with('receiver')->where('origin', 'pdv_tab')->latest()->get() ?? collect();
    }

    #[Computed]
    public function pendingTabPayment(): ?Payment
    {
        if (! $this->tabPendingPaymentId || ! $this->tabPaymentOrderId) {
            return null;
        }

        return Payment::whereKey($this->tabPendingPaymentId)
            ->where('order_id', $this->tabPaymentOrderId)
            ->where('origin', 'pdv_tab')->first();
    }

    private function currentTabCashSession(): ?PdvCashSession
    {
        return PdvCashSession::withoutGlobalScopes()->whereKey($this->cashSessionId)
            ->where('company_id', app('current.company')->id)
            ->where('branch_id', $this->selectedBranchId)
            ->where('user_id', auth()->id())
            ->whereNull('closed_at')->first();
    }

    private function startIntegratedTabClose(): bool
    {
        $order = $this->findOpenTab($this->closingTabOrderId);
        $session = $this->currentTabCashSession();
        $terminal = $this->selectedIntegratedTerminal();

        if (! $order || ! $session || ! $terminal || ! app(TabPaymentService::class)->enabledFor($order)) {
            $this->addError('order', 'Cobrança não enviada. Confira o caixa aberto e a maquininha desta filial.');

            return true;
        }

        try {
            if ($error = $this->manualDiscountError(app('current.company'))) {
                throw new PdvPaymentException($error);
            }

            $details = $this->paymentMethod === 'pix'
                ? CardPaymentDetails::pix()
                : CardPaymentDetails::fromInput($this->cardDetails);
            if ($this->paymentMethod === 'credit_card'
                && $error = CardPaymentDetails::validationError($this->cardDetails, CardPaymentDetails::MODE_BASIC)) {
                throw new PdvPaymentException($error);
            }

            app(OrderService::class)->applyManualDiscountToOrder(
                $order,
                $this->manualDiscountAmount,
                $this->serviceFeeWaived,
                $this->couvertFeeWaived,
            );
            $order->refresh();
            $amount = $order->tabBalance();
            if ($amount <= 0) {
                return false;
            }

            $payment = app(TabPaymentService::class)->startTerminalCharge(
                $order, $terminal, $details, $amount, $session, auth()->user()
            );
            $this->tabPaymentOrderId = $order->id;
            $this->tabPendingPaymentId = $payment->id;
            $this->tabPaymentMethod = $this->paymentMethod;
            $this->tabPaymentAmount = number_format($amount, 2, '.', '');
            $this->tabCloseAfterTerminal = true;
            $this->showTabPaymentModal = true;
            unset($this->tabPaymentOrder, $this->pendingTabPayment, $this->tabPaymentHistory);

            return true;
        } catch (\Throwable $e) {
            $this->addError('order', $e instanceof PdvPaymentException ? $e->getMessage() : 'Não foi possível iniciar a cobrança na maquininha.');

            return true;
        }
    }
}
