<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Models\Branch;
use App\Models\User;
use App\Services\Order\OrderService;
use App\Support\BranchPaymentMethods;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;

trait HasPaymentFlow
{
    use HasAutoPrint;
    use HasCheckoutFiscalNote;
    use HasPaymentSettlement;
    use HasTerminalCharge;

    // Guarda contra double-submit: se duas chamadas a processOrder() caírem na mesma
    // requisição (ex.: F10 e clique no botão disparados no mesmo tick, que o Livewire
    // agrupa numa única requisição), a segunda precisa ser barrada aqui — senão os dois
    // criam pedido e nota fiscal duplicados de verdade. Não cobre duas requisições HTTP
    // genuinamente concorrentes (cada uma hidrata sua própria instância a partir do mesmo
    // snapshot); isso já é mitigado no client travando o F10 junto com o botão desabilitado.
    public bool $processingOrder = false;

    public function proceedToPayment(): void
    {
        abort_unless(! $this->isWaiter, 403);

        // Voltou ao catálogo com parte já aprovada: reabre o checkout sem zerar as partes.
        if ($this->blockedByPartialSplit()) {
            $this->step = 'payment';

            return;
        }

        if (empty($this->cart) || ! $this->selectedBranchId) {
            return;
        }

        $this->assertSelectedBranchBelongsToCurrentCompany();

        $this->step = 'payment';
        $this->resetPaymentState();
        $this->resetDeliveryState();
        $this->resetScheduleState();
    }

    public function backToCatalog(): void
    {
        if ($this->blockedByPartialSplit()) {
            return;
        }

        $this->step = 'catalog';
        $this->resetPaymentState();
        $this->resetDeliveryState();
        $this->resetScheduleState();
    }

    /**
     * `$cashReceived` é o valor que está no campo "Valor recebido" no instante do clique/F10. O campo
     * sincroniza com debounce (`wire:model.live`); sem isso, confirmar antes do debounce vencer
     * gravava o valor antigo (ou vazio = "exato") como dinheiro recebido.
     */
    public function processOrder(?string $cashReceived = null): void
    {
        abort_unless(! $this->isWaiter, 403);

        $this->syncCashReceivedFromClient($cashReceived);

        if ($this->processingOrder) {
            return;
        }

        if (empty($this->cart) || ! $this->selectedBranchId) {
            return;
        }

        $this->assertSelectedBranchBelongsToCurrentCompany();

        $this->processingOrder = true;

        try {
            $this->doProcessOrder();
        } finally {
            $this->processingOrder = false;
        }
    }

    private function doProcessOrder(): void
    {
        // Pedido aguardando a maquininha: mesma forma e carrinho tentam de novo no mesmo pedido; outra
        // forma (dinheiro, PIX, manual, split) ou carrinho mudado cancelam o pedido e refazem a venda.
        if ($this->terminalOrderId && ! $this->resumeOrAbandonTerminalOrder()) {
            return;
        }

        if ($error = $this->paymentAvailabilityError()) {
            $this->addError('order', $error);

            return;
        }

        if ($error = $this->cardPaymentsError()) {
            $this->addError('order', $error);

            return;
        }

        if (in_array($this->deliveryType, ['entrega', 'retirar']) && ! $this->customerId) {
            $this->addError('order', $this->deliveryType === 'entrega'
                ? 'Selecione ou cadastre um cliente para entrega.'
                : 'Selecione ou cadastre um cliente para retirada.');

            return;
        }

        if ($this->deliveryType === 'entrega') {
            $errors = $this->deliveryAddressErrors();

            if ($errors !== []) {
                $this->addError('order', implode(' ', $errors));

                return;
            }
        }

        if ($this->isScheduled && ! $this->customerId) {
            $this->addError('order', 'Selecione ou cadastre um cliente para agendar o pedido.');

            return;
        }

        $branch = Branch::find($this->selectedBranchId);
        $scheduledAt = $branch ? $this->resolveScheduledAt($branch) : null;

        if ($this->isScheduled && ! $scheduledAt) {
            return;
        }

        $company = app('current.company');
        $customerId = $this->resolveCustomerId($company);

        if ($this->isSplitPayment) {
            if ($this->deliveryType === 'entrega' && $this->deliveryPaymentStatus === 'on_delivery') {
                $this->addError('order', 'Split não está disponível para pagamento coletado na entrega.');

                return;
            }

            if ($this->deliveryType === 'retirar' && $this->pickupPaymentStatus === 'on_pickup') {
                $this->addError('order', 'Split não está disponível para pagamento coletado na retirada.');

                return;
            }

            if ($error = $this->validateSplitPayments()) {
                $this->addError('order', $error);

                return;
            }
        }

        $staff = null;
        if ($this->isStaffConsumption()) {
            if ($this->isScheduled) {
                $this->addError('order', 'Consumo de funcionário não pode ser agendado.');

                return;
            }

            $staff = $this->resolveStaffMember();

            if (! $staff) {
                $this->addError('order', 'Selecione o funcionário que está consumindo.');

                return;
            }
        }

        if ($error = $this->manualDiscountError($company)) {
            $this->addError('order', $error);

            return;
        }

        $orderCart = $this->buildOrderCart();

        $isPaidOnCreate = $this->checkoutSettlesNow();

        // Pedido agendado: pagamento pode ser coletado agora, mas o status fica 'scheduled'
        // (não 'paid') pra não disparar preparo antes da hora combinada — mesma convenção
        // usada no agendamento do chat público.
        $status = $isPaidOnCreate
            ? ($scheduledAt ? 'scheduled' : 'paid')
            : 'awaiting_payment';

        // Antes de criar o pedido: máquina ocupada não pode deixar pedido nem estoque presos.
        if ($this->usesCardTerminal() && $this->blockedByBusyTerminal()) {
            return;
        }

        $fiscalRecipient = $staff ? null : $this->checkoutFiscalRecipient();
        try {
            $order = DB::transaction(function () use ($customerId, $orderCart, $status, $scheduledAt, $isPaidOnCreate, $fiscalRecipient, $staff) {
                $order = app(OrderService::class)->createOrder(
                    customerId: $customerId,
                    branchId: $this->selectedBranchId,
                    cart: $orderCart,
                    notes: $this->notes,
                    paymentMethod: $this->effectivePaymentMethod(),
                    orderType: 'pdv',
                    status: $status,
                    deliveryFee: $this->effectiveDeliveryFee(),
                    scheduledAt: $scheduledAt,
                    extraDiscount: $this->manualDiscountAmount,
                    serviceFee: $this->serviceFeeAmount,
                    couvertFee: $this->couvertFeeAmount,
                    fiscalRecipient: $fiscalRecipient,
                );

                $order->delivery_type = $this->deliveryType;
                $order->fiscal_document_preference = $staff ? null : $this->checkoutFiscalPreference();
                $order->fill($this->checkoutFiscalAutoAttributes($status));

                if ($this->usesCardTerminal()) {
                    $order->fill($this->integratedChargeFiscalAttributes());
                }

                if ($staff) {
                    // Débito do funcionário, não venda: sem taxa da plataforma e sem nota fiscal.
                    $order->staff_user_id = $staff->id;
                    $order->fee = 0;
                    $order->net_value = $order->total;
                    $order->fiscal_auto_skip = true;
                }

                // Link order to current cash session
                if ($this->cashSessionId) {
                    $order->pdv_cash_session_id = $this->cashSessionId;
                }

                if ($this->deliveryType === 'entrega') {
                    $order->delivery_address = $this->deliveryAddress;
                    $order->delivery_number = $this->deliveryNumber;
                    $order->delivery_complement = $this->deliveryComplement;
                    $order->delivery_neighborhood = $this->deliveryNeighborhood;
                    $order->delivery_city = $this->deliveryCity;
                    $order->delivery_cep = $this->deliveryCep;
                }

                $order->save();

                if ($isPaidOnCreate) {
                    $this->settleOrderPayment($order);
                }

                $this->audit('order_created', [
                    'order_id' => $order->id,
                    'amount' => (float) $order->total,
                    'metadata' => [
                        'payment_method' => $this->effectivePaymentMethod(),
                        'cart_count' => $this->cartCount,
                        'manual_discount' => $this->manualDiscountAmount,
                        'staff_user_id' => $staff?->id,
                    ],
                ]);

                return $order;
            });
        } catch (\Throwable $e) {
            $this->reportPaymentFailure($e);

            return;
        }

        // Maquininha integrada: o pedido fica aguardando o resultado da máquina (webhook). Cozinha e
        // cupom saem só depois da aprovação, e o carrinho segue na tela até lá.
        if ($this->usesCardTerminal()) {
            $this->beginIntegratedCharge($order);

            return;
        }

        // Fora da transação: pedido nasce 'paid' aqui (à vista/cartão/pix no PDV, quando não
        // agendado) e nunca passa por outra transição depois — sem isso os listeners de status
        // (WhatsApp, e-mail) nunca disparam. Se agendado, status é 'scheduled'.
        // Cada efeito é isolado: o pedido já foi gravado e pago, então uma falha aqui (Reverb fora
        // do ar, fila) não pode virar "erro ao processar" e induzir o operador a refazer a venda.
        if ($isPaidOnCreate) {
            $this->afterCommit('order_status_updated', $order, fn () => OrderStatusUpdated::dispatch($order));
        }

        // Notifica cozinha/bar (mesmo canal usado pro chat) — sem isso quem só opera pelo PDV
        // não sabe que um pedido novo chegou pra preparar.
        $this->afterCommit('new_order_broadcast', $order, fn () => NewOrderPlaced::dispatch($order->load('customer')));

        if ($isPaidOnCreate) {
            $printFiscalNote = $this->issueFiscalNoteIfRequested($order);
            $this->afterCommit('auto_print', $order, fn () => $this->dispatchAutoPrintPayload($order, printFiscalNote: $printFiscalNote));
        }

        $this->lastOrderTotal = (float) $order->total;

        $this->lastOrderNumber = $order->order_number;
        $this->lastOrderId = $order->id;

        // Não trava em tela de "sucesso": limpa o carrinho e já libera o catálogo pro
        // próximo pedido. O card flutuante (fora do fluxo de step) mostra o resultado
        // por cima, sem bloquear o caixa.
        $this->resetCartForNextOrder();
    }

    /** Alguma cobrança desta venda vai para a maquininha (forma única ou parte do split). */
    private function usesCardTerminal(): bool
    {
        return $this->isIntegratedSingleCharge() || $this->isIntegratedSplit();
    }

    /** Pagamento recebido agora no balcão (não "receber na entrega/retirada"). */
    private function checkoutSettlesNow(): bool
    {
        return ($this->isSplitPayment || in_array($this->paymentMethod, ['cash', 'credit_card', 'pix', BranchPaymentMethods::STAFF]))
            && ! $this->usesCardTerminal()
            && ! ($this->deliveryType === 'entrega' && $this->deliveryPaymentStatus === 'on_delivery')
            && ! ($this->deliveryType === 'retirar' && $this->pickupPaymentStatus === 'on_pickup');
    }

    /**
     * "Emitir e imprimir nota fiscal" só vale pra venda que já nasce 'paid' — agendada ou a
     * receber na entrega/retirada vai pro Controle de notas e é emitida depois do pagamento.
     */
    #[Computed]
    public function fiscalNoteAvailableOnCheckout(): bool
    {
        return $this->checkoutSettlesNow() && ! $this->isScheduled && ! $this->isStaffConsumption();
    }

    private function isStaffConsumption(): bool
    {
        return ! $this->isSplitPayment && $this->paymentMethod === BranchPaymentMethods::STAFF;
    }

    /**
     * Funcionários da empresa que podem consumir nesta filial: quem não é preso a filial ou é da
     * filial selecionada. `staffUserId` vem do client, então sempre se confere aqui contra a empresa.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    #[Computed]
    public function staffMembers(): \Illuminate\Support\Collection
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company || ! $this->selectedBranchId) {
            return collect();
        }

        return User::query()
            ->whereHas('companies', fn ($q) => $q->where('companies.id', $company->id)
                ->where(fn ($b) => $b->whereNull('company_user.branch_id')->orWhere('company_user.branch_id', $this->selectedBranchId)))
            ->where('is_super_admin', false)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function resolveStaffMember(): ?User
    {
        return $this->staffUserId ? $this->staffMembers->firstWhere('id', $this->staffUserId) : null;
    }
}
