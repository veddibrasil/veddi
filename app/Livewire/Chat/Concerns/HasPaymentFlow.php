<?php

namespace App\Livewire\Chat\Concerns;

use App\Contracts\OrderServiceInterface;
use App\Enums\CardBrand;
use App\Events\OrderStatusUpdated;
use App\Models\Branch;
use App\Models\CompanyNotification;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Services\Order\CartOptionPricing;
use App\Services\Order\DeliveryService;
use App\Services\Order\OrderCancellationPolicy;
use App\Services\Order\OrderService;
use App\Services\Payment\PaymentCalculatorService;
use App\Services\Payment\PaymentOrchestrator;
use App\Services\Payment\PaymentService;
use App\Support\BranchPaymentMethods;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

trait HasPaymentFlow
{
    public function getAvailableChatPaymentMethodsProperty(): array
    {
        return Branch::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->find($this->selectedBranchId)
            ?->paymentMethodsFor('chat', $this->orderType) ?? [];
    }

    private function chatPaymentAllowed(string $method, bool $onReceipt): bool
    {
        return in_array(BranchPaymentMethods::chatChoice($method, $onReceipt), $this->getAvailableChatPaymentMethodsProperty(), true);
    }

    public function selectPaymentMethod(string $method, bool $onDelivery = false): void
    {
        abort_unless(in_array($method, ['PIX', 'CARD', 'CASH'], true), 422);
        if (! $this->chatPaymentAllowed($method, $onDelivery)) {
            $this->addMessage('bot', 'Esta forma de pagamento não está disponível para este pedido. Escolha outra opção.');

            return;
        }
        $restrictedMethod = $this->appliedCoupon['payment_method'] ?? null;
        if ($restrictedMethod !== null && $method !== $restrictedMethod) {
            return;
        }

        $this->paymentMethod = $method;
        $this->paymentOnDelivery = $onDelivery;
        $this->cardFeeBreakdown = [];

        if ($method === 'CARD' && ! $this->paysOnDelivery()) {
            $this->recalculateCardFee();
        }

        $this->addMessage('user', $this->paymentChoiceLabel);

        if ($this->taxId === '' && ! $this->paysOnDelivery()) {
            $this->addMessage('bot', 'Para gerar o pagamento precisamos do seu CPF. Por favor, informe.');
            $this->transitionTo('CHECKOUT_CPF');

            return;
        }

        $this->transitionTo('CHECKOUT_CONFIRM');
    }

    /** Dinheiro é sempre ao receber; PIX e cartão só quando o cliente escolhe pagar ao receber. */
    private function paysOnDelivery(): bool
    {
        return $this->paymentOnDelivery || $this->paymentMethod === 'CASH';
    }

    /** Forma de pagamento escolhida, como o cliente lê no chat. */
    public function getPaymentChoiceLabelProperty(): string
    {
        $moment = $this->orderType === 'pickup' ? 'na retirada' : 'na entrega';

        return match (true) {
            $this->paymentMethod === 'CASH' => "Dinheiro {$moment}",
            $this->paymentMethod === 'CARD' && $this->paysOnDelivery() => "Cartão {$moment} (maquininha)",
            $this->paymentMethod === 'CARD' => 'Cartão de crédito online',
            $this->paysOnDelivery() => "PIX {$moment}",
            default => 'PIX',
        };
    }

    public function confirmOrder(): void
    {
        if (! $this->checkoutKey) {
            $this->checkoutKey = \Illuminate\Support\Str::random(64);
        }
        \Illuminate\Support\Facades\Cache::lock('chat-checkout:'.$this->checkoutKey, 30)->block(5, function () {
            $existing = Order::withoutGlobalScopes()->where('company_id', $this->companyId)->where('checkout_key', $this->checkoutKey)->first();
            if ($existing) {
                $access = app(\App\Services\Chat\ChatAccess::class);
                $sameSession = $existing->created_at->gte(now()->subMinutes(10)) && $existing->checkout_session_hash && hash_equals($existing->checkout_session_hash, hash('sha256', session()->getId()));
                if ($sameSession) {
                    $access->grantOrder($existing);
                }
                if ($sameSession || $access->canAccessOrder($existing, true)) {
                    $this->orderId = $existing->id;
                    $this->paymentMethod = strtoupper($existing->payment_method);
                    $this->paymentOnDelivery = $existing->payment_on_delivery;
                    $this->trackingLink ??= $access->orderLink($existing);
                    $this->transitionTo(match (true) {
                        in_array($existing->status, ['cancelled', 'refunded']) => 'ORDER_CANCELLED',
                        $existing->payment_on_delivery => 'ORDER_CONFIRMED',
                        in_array($existing->status, ['pending', 'awaiting_payment']) => strtoupper($existing->payment_method) === 'CARD' ? 'PAYMENT_CARD_FORM' : 'PAYMENT_PIX',
                        default => 'ORDER_CONFIRMED',
                    });

                    return;
                }

                // Pedido gravado com esta chave sem acesso desta sessão (falha antes do grant ou
                // acesso perdido). Sair calado deixava o botão sem efeito para sempre: o pedido
                // antigo fica abandonado, como em retryOrder(), e a confirmação segue com chave nova.
                Log::channel('chat')->warning('confirmOrder: checkout_key de pedido sem acesso, gerando nova chave', [
                    'company_id' => $this->companyId,
                    'order_id' => $existing->id,
                ]);
                $this->checkoutKey = \Illuminate\Support\Str::random(64);
            }
            $this->placeConfirmedOrder();
        });
    }

    private function placeConfirmedOrder(): void
    {
        // Mesma regra do PDV "receber na entrega": não nasce 'paid', a loja confirma ao receber.
        if ($this->paysOnDelivery()) {
            $status = $this->scheduledAt ? 'scheduled' : 'awaiting_payment';
        } else {
            $status = 'pending';
        }
        $this->placeOrder($status);
    }

    public function backToPaymentMethod(): void
    {
        $this->paymentMethod = '';
        $this->paymentOnDelivery = false;
        $this->cardFeeBreakdown = [];
        $this->needsChange = false;
        $this->cashChange = '';
        $this->transitionTo('CHECKOUT_PAYMENT_METHOD');
    }

    /**
     * Troco vira uma linha nas observações: a loja já lê as observações no painel e na impressão.
     */
    private function notesWithCashChange(): string
    {
        if ($this->paymentMethod !== 'CASH' || ! $this->needsChange) {
            return $this->notes;
        }

        $raw = preg_replace('/[^\d,.]/', '', $this->cashChange);
        $amount = (float) (str_contains($raw, ',') ? str_replace(['.', ','], ['', '.'], $raw) : $raw);
        $total = (float) $this->orderTotal;
        $formattedTotal = number_format($total, 2, ',', '.');

        if ($amount < $total) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'cashChange' => "Informe um valor igual ou maior que o total (R$ {$formattedTotal}).",
            ]);
        }
        if ($amount > max($total * 2, $total + 200)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'cashChange' => 'Confira o valor: parece alto demais para o troco deste pedido.',
            ]);
        }

        $line = 'Troco para R$ '.number_format($amount, 2, ',', '.');

        return $this->notes === '' ? $line : "{$this->notes}\n{$line}";
    }

    private function recalculateCardFee(): void
    {
        $company = $this->currentCompany();

        if ($company?->card_fee_absorbed_by_company) {
            $this->cardFeeBreakdown = [];

            return;
        }

        $total = (float) ($this->findOwnOrder()?->total ?? $this->getOrderTotalProperty());

        if ($total <= 0) {
            $this->cardFeeBreakdown = [];

            return;
        }

        $saved = ! $this->useNewCard && $this->selectedCardId
            ? $this->verifiedCustomer(true)?->cards()->find($this->selectedCardId) : null;
        $brand = $saved ? CardBrand::from($saved->brand) : CardBrand::fromNumber($this->cardNumber);
        $cardRate = $brand->rate();
        $platformFeeRate = $company->feePercentageForOrder();

        $this->cardFeeBreakdown = app(PaymentCalculatorService::class)->calculate(
            $total,
            $cardRate,
            $platformFeeRate,
        );
    }

    public function updatedCardNumber(): void
    {
        $this->recalculateCardFee();
    }

    /**
     * `$deliveryFee` é propriedade pública Livewire — recalculada durante o fluxo
     * (resolveDeliveryFee), mas nada impede o client de sobrescrevê-la depois disso
     * e antes de confirmar. Nunca confiar nela sem recalcular aqui, na hora H.
     */
    private function reauthorizeDeliveryFee(): void
    {
        if ($this->orderType !== 'delivery') {
            $this->deliveryFee = 0.0;

            return;
        }

        $branch = Branch::find($this->selectedBranchId);
        $settings = $branch?->deliverySetting;

        if (! $settings || ! $settings->active) {
            $this->deliveryFee = 0.0;

            return;
        }

        // Pedido mínimo e "frete grátis acima de R$ X" decididos com o subtotal do banco: o
        // cartTotal soma `cart.*.price`, que vem do navegador e serve só para exibir.
        $result = app(DeliveryService::class)->validate(
            $settings,
            $this->neighborhood,
            $this->serverCartSubtotal(),
            $this->customer_latitude !== '' ? (float) $this->customer_latitude : null,
            $this->customer_longitude !== '' ? (float) $this->customer_longitude : null
        );

        $this->deliveryFee = $result['fee'];
    }

    /**
     * Subtotal do carrinho com preço e adicionais vindos do banco — mesmo cálculo de
     * OrderService::createOrder (effective_price + CartOptionPricing). Produto que não é da
     * empresa fica fora da conta (o createOrder recusa o pedido de qualquer forma).
     */
    private function serverCartSubtotal(): float
    {
        $productId = fn ($item, $cartKey): int => (int) ((is_array($item) ? ($item['product_id'] ?? null) : null) ?? explode('_', (string) $cartKey)[0]);

        $products = Product::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->whereIn('id', collect($this->cart)->map($productId)->unique()->values())
            ->with('optionGroups')
            ->get()
            ->keyBy('id');

        $optionPricing = app(CartOptionPricing::class);
        $subtotal = 0.0;

        foreach ($this->cart as $cartKey => $item) {
            $product = $products->get($productId($item, $cartKey));

            if (! $product) {
                continue;
            }

            $extra = (float) $optionPricing->resolve($product, is_array($item) ? $item : [])['extra'];
            $subtotal += ((float) $product->effective_price + $extra) * max(0, (int) ($item['qty'] ?? 0));
        }

        return $subtotal;
    }

    /**
     * Empresa e filial conferidas de novo na hora do pedido: o estado do chat sobrevive na sessão
     * (carrinho montado com a loja aberta e confirmado depois do fechamento, empresa bloqueada no
     * meio da conversa) e horário/pausa só eram checados em selectBranch(). Recusa com mensagem
     * ao cliente, sem o aviso de "falha ao criar pedido" para a loja.
     */
    private function orderPlacementAllowed(?Carbon $scheduledAt): bool
    {
        if (! $this->companyAcceptsOrders(\App\Models\Company::find($this->companyId))) {
            Log::channel('chat')->warning('placeOrder recusado: empresa sem permissão de venda', [
                'company_id' => $this->companyId,
                'customer_id' => $this->customerId,
            ]);

            $this->addMessage('bot', 'No momento esta loja não está aceitando pedidos.');
            $this->transitionTo('UNAVAILABLE');

            return false;
        }

        $branch = Branch::withoutGlobalScopes()
            ->where('id', $this->selectedBranchId)
            ->where('company_id', $this->companyId)
            ->where('active', true)
            ->first();

        $company = $this->currentCompany();
        if ($branch !== null && $company && ! $branch->canReceiveChatOrders($company)) {
            $this->addMessage('bot', "A filial {$branch->name} ainda não está recebendo pedidos.");

            return false;
        }

        $refusal = match (true) {
            $branch === null => 'A filial escolhida não está disponível no momento.',
            $scheduledAt !== null => $this->scheduleRefusal($branch, $scheduledAt),
            $branch->isPaused() => "A filial {$branch->name} está temporariamente fechada. Tente mais tarde.",
            ! $this->branchOpenNow($branch) => "A filial {$branch->name} está fechada no momento. Tente mais tarde.",
            default => null,
        };

        if ($refusal === null) {
            return true;
        }

        Log::channel('chat')->info('placeOrder recusado: filial indisponível', [
            'customer_id' => $this->customerId,
            'branch_id' => $this->selectedBranchId,
        ]);

        $this->addMessage('bot', $refusal);
        if ($this->currentCompany()?->schedulingEnabled()) {
            $this->showScheduleForm = true;
            $this->addError('scheduledAt', $refusal);
            $this->transitionTo('CHECKOUT_SCHEDULE');
        }

        return false;
    }

    /**
     * Branch::isOpen() não cobre a janela que vira a noite (ex.: 18:00–02:00); o initialize()
     * do chat cobre, então a mesma tolerância vale aqui para não travar loja noturna.
     */
    private function scheduleRefusal(Branch $branch, Carbon $scheduled): ?string
    {
        $company = $this->currentCompany();
        $minimum = $company?->schedule_min_advance_minutes ?? 60;
        $day = (int) $scheduled->format('w');

        return match (true) {
            ! $company?->schedulingEnabled() => 'O agendamento não está disponível nesta loja.',
            $scheduled->lt(now(config('app.timezone'))->addMinutes($minimum)) => "Agende com pelo menos {$minimum} minutos de antecedência.",
            $branch->available_days !== null && ! in_array($day, $branch->available_days) => 'A filial não atende no dia selecionado.',
            ! $branch->isWithinSchedulingSlot($day, $scheduled->format('H:i')) => 'Não há agendamento disponível nesse horário.',
            $branch->isPaused($scheduled) => 'A filial estará fechada nesse período.',
            default => null,
        };
    }

    private function branchOpenNow(Branch $branch): bool
    {
        return $branch->isOpenNow();
    }

    private function placeOrder(string $initialStatus): void
    {
        if ($this->submitting || $this->orderId || ! $this->checkoutReady) {
            return;
        }
        if (! $this->chatPaymentAllowed($this->paymentMethod, $this->paysOnDelivery())) {
            $this->backToPaymentMethod();
            $this->addMessage('bot', 'As formas de pagamento da filial foram atualizadas. Escolha uma das opções disponíveis.');

            return;
        }
        $this->validate([
            'phone' => ['required', 'regex:/^\d{10,11}$/'],
            'name' => ['required', 'string', 'min:3', 'max:100'],
            'email' => ['nullable', 'email', 'max:200'],
            'paymentMethod' => ['required', 'in:PIX,CARD,CASH'],
            'orderType' => ['required', 'in:delivery,pickup'],
            'cart' => ['required', 'array', 'min:1'],
            'notes' => ['nullable', 'string', 'max:500'],
            'complement' => ['nullable', 'string', 'max:100'],
            'customer_latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'customer_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'taxId' => [$this->paysOnDelivery() ? 'nullable' : 'required', 'regex:/^\d{3}\.?\d{3}\.?\d{3}-?\d{2}$/'],
            ...($this->orderType === 'delivery' ? [
                'address' => ['required', 'string', 'min:5', 'max:255'],
                'number' => ['required', 'string', 'max:20'],
                'neighborhood' => ['required', 'string', 'max:100'],
                'city' => ['required', 'string', 'max:100'],
                'cep' => ['required', 'regex:/^\d{5}-?\d{3}$/'],
            ] : []),
        ]);
        // Vale a configuração de agora: a filial pode ter desligado a entrega com o chat aberto.
        if ($this->orderType === 'delivery' && ! $this->deliveryOffered) {
            $this->refuseDelivery();

            return;
        }
        $orderNotes = $this->notesWithCashChange();
        $identity = $this->verifiedCustomer();
        $this->customerId = $this->useSavedProfile && $identity?->phone === $this->phone ? $identity?->id : null;

        $scheduledAt = $this->scheduledAt ? Carbon::parse($this->scheduledAt) : null;

        if (! $this->orderPlacementAllowed($scheduledAt)) {
            return;
        }

        // Sem limite aqui, um cliente conseguia gerar pedidos `pending`/`awaiting_payment`
        // em sequência sem nunca pagar (spam) — o único freio antes era o debounce de clique.
        $rateLimitKey = "place-order:{$this->companyId}:session:".hash('sha256', session()->getId());
        $ipLimitKey = "place-order:{$this->companyId}:ip:".hash('sha256', (string) request()->ip());

        if (RateLimiter::tooManyAttempts($rateLimitKey, 8) || RateLimiter::tooManyAttempts($ipLimitKey, 60)) {
            Log::channel('chat')->warning('placeOrder rate limitado', ['customer_id' => $this->customerId]);
            $this->addMessage('bot', 'Muitas tentativas de pedido em pouco tempo. Aguarde alguns minutos e tente novamente.');

            return;
        }

        RateLimiter::hit($rateLimitKey, 300);
        RateLimiter::hit($ipLimitKey, 300);

        $this->submitting = true;
        $this->isLoading = true;

        $orderService = app(OrderServiceInterface::class);

        $coupon = null;
        if ($this->appliedCoupon) {
            $coupon = Coupon::find($this->appliedCoupon['id']);
        }

        $fiscalRecipient = $this->fiscalRecipientForCheckout();

        try {
            $expectedTotal = $this->getOrderTotalProperty();
            $this->reauthorizeDeliveryFee();

            $order = $orderService->createOrder(
                $this->customerId,
                $this->selectedBranchId,
                $this->cart,
                $orderNotes,
                $this->paymentMethod,
                $this->orderType,
                $initialStatus,
                $this->deliveryFee,
                $coupon,
                $scheduledAt,
                buyerData: $this->checkoutBuyerData(),
                checkoutKey: $this->checkoutKey,
                fiscalRecipient: $fiscalRecipient,
                paymentOnDelivery: $this->paysOnDelivery(),
                expectedTotal: $expectedTotal,
                checkoutSessionHash: hash('sha256', session()->getId()),
            );

            Log::channel('orders')->info('Pedido criado no chat', [
                'order_id' => $order->id,
                'customer_id' => $this->customerId,
                'branch_id' => $this->selectedBranchId,
                'payment_method' => $this->paymentMethod,
                'order_type' => $this->orderType,
                'status' => $initialStatus,
            ]);

        } catch (\App\Exceptions\CheckoutPriceChanged $e) {
            $this->cart = $e->cart;
            unset($this->cartTotal, $this->orderTotal);
            $this->deliveryFee = $e->deliveryFee;
            $this->couponDiscount = $e->discount;
            $this->recalculateCardFee();
            $this->submitting = false;
            $this->isLoading = false;
            $this->addMessage('bot', $e->getMessage());
            $this->transitionTo('CHECKOUT_CONFIRM');

            return;
        } catch (\App\Exceptions\OrderPlacementException $e) {
            $this->submitting = false;
            $this->isLoading = false;
            $this->addMessage('bot', $e->getMessage());
            $this->transitionTo('CHECKOUT_CONFIRM');

            return;
        } catch (RuntimeException $e) {
            Log::channel('discord')->error('Falha ao criar pedido no chat', [
                'type' => 'orders',
                'customer_id' => $this->customerId,
                'branch_id' => $this->selectedBranchId,
                'payment_method' => $this->paymentMethod,
                'order_type' => $this->orderType,
                'exception_type' => $e::class,
            ]);

            if ($company = $this->currentCompany()) {
                CompanyNotification::create([
                    'company_id' => $company->id,
                    'type' => 'order_failed',
                    'title' => 'Falha ao criar pedido',
                    'subtitle' => $e->getMessage(),
                ]);
            }

            $this->addMessage('bot', 'Não foi possível criar o pedido: '.$e->getMessage());
            $this->submitting = false;
            $this->isLoading = false;

            return;
        }

        $this->orderId = $order->id;

        if ($order->customer_id === null) {
            try {
                $deviceProfile = app(\App\Services\Chat\DeviceProfile::class);
                if ($this->rememberDeviceData) {
                    $buyer = $this->checkoutBuyerData();
                    $deviceProfile->save($this->companyId, $this->phone, [
                        ...$buyer,
                        'address' => $this->address,
                        'taxId' => $buyer['tax_id'],
                        'customer_latitude' => $buyer['latitude'],
                        'customer_longitude' => $buyer['longitude'],
                    ]);
                } else {
                    $deviceProfile->forget($this->companyId);
                }
            } catch (\Throwable $exception) {
                // Remembering data is optional: the order is already committed.
                // Clear the local token even if revoking its database record failed.
                \Illuminate\Support\Facades\Cookie::queue(\Illuminate\Support\Facades\Cookie::forget("chat_device_profile_{$this->companyId}"));
                Log::channel('chat')->warning('Falha ao persistir dados do aparelho após criar pedido', [
                    'company_id' => $this->companyId,
                    'order_id' => $order->id,
                    'exception_type' => $exception::class,
                ]);
            }
        }

        app(\App\Services\Chat\ChatAccess::class)->grantOrder($order);
        $this->trackingLink = app(\App\Services\Chat\ChatAccess::class)->orderLink($order);
        $customer = $order->customer;
        $company = $this->currentCompany();

        \App\Events\NewOrderPlaced::dispatch($order->load('customer'));

        Log::channel('orders')->info('Evento NewOrderPlaced disparado', [
            'order_id' => $order->id,
            'customer_id' => $this->customerId,
            'branch_id' => $this->selectedBranchId,
            'payment_method' => $this->paymentMethod,
            'order_type' => $this->orderType,
            'status' => $initialStatus,
        ]);

        $summary = $orderService->buildOrderSummaryFromOrder($order);

        if ($initialStatus === 'scheduled') {
            $scheduledLabel = Carbon::parse($this->scheduledAt)->setTimezone(config('app.timezone'))->format('d/m/Y \à\s H:i');
            $this->addMessage('bot', $summary."\n\n🕐 Pedido agendado para {$scheduledLabel}. Pagamento: {$this->paymentChoiceLabel}. Obrigado!");
            $this->transitionTo('ORDER_CONFIRMED');
        } elseif ($initialStatus === 'awaiting_payment') {
            $this->lastNotifiedStatus = 'awaiting_payment';
            $this->addMessage('bot', $summary."\n\nPagamento: {$this->paymentChoiceLabel}. Obrigado!");
            $this->transitionTo('ORDER_CONFIRMED');
        } elseif ($this->paymentMethod === 'CARD') {
            $this->loadCustomerCards($customer);
            $this->addMessage('bot', $summary."\n\nPreencha os dados do cartão para finalizar.");
            $this->transitionTo('PAYMENT_CARD_FORM');
        } else {
            app(PaymentService::class)->dispatchPayment($order, $customer, $company, $this->paymentMethod);
            $this->addMessage('bot', $summary."\n\nGerando PIX...");
            $this->transitionTo('PAYMENT_PIX');
        }

        $this->submitting = false;
        $this->isLoading = false;
    }

    /** Access comes from the server identity or an explicit order grant, never component ids. */
    private function findOwnOrder(bool $manage = false): ?Order
    {
        if (! $this->orderId || ! $this->companyId) {
            return null;
        }
        $order = Order::withoutGlobalScopes()->where('company_id', $this->companyId)->find($this->orderId);

        return $order && app(\App\Services\Chat\ChatAccess::class)->canAccessOrder($order, $manage) ? $order : null;
    }

    /**
     * Entrega própria em rota (N3): código de confirmação para o cliente dar ao entregador e o ponto
     * do entregador quando ele compartilhou a localização no último minuto. Null fora do módulo.
     */
    public function getDeliveryProgressProperty(): ?array
    {
        if (! \App\Support\CompanyFeature::enabled('delivery', $this->companyId)) {
            return null;
        }

        $order = $this->findOwnOrder();
        if ($order?->status !== 'out_for_delivery') {
            return null;
        }

        $branch = \App\Models\Branch::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->find($order->branch_id);

        if (! $branch?->hasModule('delivery')) {
            return null;
        }

        // Rota pública: sem tenant no request, empresa sempre explícita.
        $stop = \App\Models\DeliveryRunStop::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('order_id', $order->id)
            ->whereIn('status', \App\Models\DeliveryRunStop::OPEN_STATUSES)
            ->latest('id')
            ->first();
        if (! $stop) {
            return null;
        }

        $run = \App\Models\DeliveryRun::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('branch_id', $order->branch_id)
            ->whereIn('status', \App\Models\DeliveryRun::OPEN_STATUSES)
            ->find($stop->delivery_run_id);
        if (! $run) {
            return null;
        }

        $firstOpenStopId = \App\Models\DeliveryRunStop::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('delivery_run_id', $run->id)
            ->whereIn('status', \App\Models\DeliveryRunStop::OPEN_STATUSES)
            ->orderBy('sequence')
            ->value('id');
        $isNextStop = $firstOpenStopId === $stop->id;

        $driver = \App\Models\DeliveryDriver::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('branch_id', $order->branch_id)
            ->find($run->driver_id);

        $hasLivePoint = $isNextStop
            && $run->status === 'in_progress'
            && $driver
            && $driver->last_location_at?->gte(now()->subMinute())
            && $driver->last_lat !== null
            && $driver->last_lng !== null;

        $code = ($order->isMarketplaceOrder() || ! $driver?->user_id) ? null : $stop->confirmation_code;
        $arrived = $isNextStop ? $stop->arrived_at : null;
        $point = $hasLivePoint ? $driver->last_lat.','.$driver->last_lng : null;

        if ($code === null && $arrived === null && $point === null) {
            return null;
        }

        return [
            'code' => $code,
            'arrived' => $arrived,
            'point' => $point,
        ];
    }

    /** Link assinado da avaliação (N5) quando o pedido foi entregue e a filial pede avaliação. */
    public function getReviewLinkProperty(): ?string
    {
        if (! \App\Support\CompanyFeature::enabled('reviews', $this->companyId)) {
            return null;
        }

        $order = $this->findOwnOrder();
        if ($order?->status !== 'delivered') {
            return null;
        }

        $branch = \App\Models\Branch::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->find($order->branch_id);
        $deliveredAt = $order->delivered_at ?? $order->updated_at;

        return $branch?->reviews_enabled
            && (! $deliveredAt || $deliveredAt->copy()->addDays(7)->isFuture())
            ? \App\Livewire\Chat\Review::link($order)
            : null;
    }

    /** Dados da tela de acompanhamento; null quando o acesso ao pedido não existe ou foi revogado. */
    public function getTrackingDetailsProperty(): ?array
    {
        $order = $this->findOwnOrder();

        return $order ? \App\Support\Chat\OrderTracking::for($order) : null;
    }

    private function checkoutBuyerData(): array
    {
        return [
            'name' => $this->name, 'phone' => $this->phone, 'email' => $this->email ?: null,
            'tax_id' => preg_replace('/\D/', '', $this->taxId),
            'phone_verified' => app(\App\Services\Chat\ChatAccess::class)->phoneVerified($this->companyId, $this->phone),
            'whatsapp_opt_in' => $this->whatsappOptIn && app(\App\Services\Chat\ChatAccess::class)->phoneVerified($this->companyId, $this->phone) && $this->whatsappAvailable(),
            'address' => $this->orderType === 'delivery' ? $this->address : null,
            'number' => $this->number, 'complement' => $this->complement,
            'neighborhood' => $this->neighborhood, 'city' => $this->city,
            'cep' => preg_replace('/\D/', '', $this->cep),
            'latitude' => $this->customer_latitude !== '' ? (float) $this->customer_latitude : null,
            'longitude' => $this->customer_longitude !== '' ? (float) $this->customer_longitude : null,
        ];
    }

    public function checkPaymentStatus(): void
    {
        if (! $this->orderId) {
            return;
        }

        $phase = in_array($this->step, ['PAYMENT_PIX', 'PAYMENT_CARD_AWAITING'], true) ? 'pay' : 'delivery';
        $rateLimitKey = "status-check:{$phase}:{$this->orderId}";
        $maxAttempts = $phase === 'pay' ? 30 : 10;

        if (RateLimiter::tooManyAttempts($rateLimitKey, $maxAttempts)) {
            Log::channel('chat')->warning('checkPaymentStatus rate limitado', [
                'order_id' => $this->orderId,
                'customer_id' => $this->customerId,
                'phase' => $phase,
            ]);

            return;
        }
        RateLimiter::hit($rateLimitKey, 60);

        $order = $this->findOwnOrder();
        if (! $order) {
            Log::channel('chat')->warning('checkPaymentStatus: pedido não encontrado', [
                'order_id' => $this->orderId,
                'customer_id' => $this->customerId,
            ]);

            return;
        }

        $status = $order->status;
        if (in_array($status, ['cancelled', 'refunded'], true)) {
            if ($this->lastNotifiedStatus !== $status) {
                $outcome = $this->orderOutcome;
                $this->addMessage('bot', trim("❌ Pedido {$order->order_number} cancelado. {$outcome['reason']} {$outcome['refund']}"));
            }
            $this->lastNotifiedStatus = $status;
            $this->transitionTo('ORDER_CANCELLED');

            return;
        }
        if ($this->step === 'PAYMENT_CARD_FORM' && in_array($status, ['pending', 'awaiting_payment'], true)) {
            return;
        }

        if ($this->trackingOnly || ! $this->findOwnOrder(true)) {
            $this->trackingSummary = [
                'order_number' => $order->order_number, 'status' => $status,
                'status_label' => $order->status_label, 'order_type' => $order->order_type,
            ];

            return;
        }

        if ($status === 'awaiting_payment' && ! $order->payment_on_delivery && ! $this->pixCopyPaste && $this->findOwnOrder(true)) {
            $payment = $order->payment;
            if ($payment) {
                $sessionKey = 'payment_token_'.$this->orderId;
                $storedToken = session($sessionKey);

                if ($storedToken === null || ! hash_equals((string) $storedToken, (string) $payment->payment_token)) {
                    session([$sessionKey => $payment->payment_token]);
                }

                $this->pixQrCode = $payment->pix_qr_code;
                $this->pixCopyPaste = $payment->pix_copy_paste;
                $this->paymentId = $payment->asaas_payment_id;
                $this->expiresAt = $payment->expires_at?->toIso8601String();
            } else {
                Log::channel('chat')->warning('Pedido aguardando pagamento sem registro de Payment', [
                    'order_id' => $this->orderId,
                    'customer_id' => $this->customerId,
                ]);
            }
        }

        if (in_array($status, ['paid', 'scheduled', 'preparing', 'ready', 'out_for_delivery', 'delivered'], true)) {
            $this->transitionTo('ORDER_CONFIRMED');
        }

        if ($status === $this->lastNotifiedStatus) {
            return;
        }

        Log::channel('chat')->info('Status do pedido atualizado', [
            'order_id' => $this->orderId,
            'customer_id' => $this->customerId,
            'status' => $status,
        ]);

        $scheduledLabel = $order->scheduled_at?->setTimezone(config('app.timezone'))->format('d/m/Y \à\s H:i');
        $messages = [
            'awaiting_payment' => "⏳ Pedido {$order->order_number} recebido! Aguardando confirmação do pagamento.",
            'scheduled' => ($order->payment_on_delivery ? '✅ Tudo certo!' : '✅ Pagamento confirmado!')." Seu pedido {$order->order_number} está agendado para {$scheduledLabel}. Você receberá atualizações quando começarmos a preparar.",
            'paid' => $order->payment_on_delivery ? "✅ Pagamento do pedido {$order->order_number} recebido. Obrigado!" : "✅ Pagamento confirmado! Seu pedido {$order->order_number} será preparado.",
            'preparing' => "👨‍🍳 Seu pedido {$order->order_number} está sendo preparado! Em breve ficará pronto.",
            'ready' => "✅ Pedido {$order->order_number} pronto!".($order->order_type === 'delivery' ? ' Logo sai para entrega.' : ''),
            'out_for_delivery' => "🛵 Pedido {$order->order_number} saiu para entrega! Aguarde em breve.",
            'delivered' => "🎉 Pedido {$order->order_number} ".($order->order_type === 'pickup' ? 'retirado' : 'entregue').'! Bom apetite e obrigado pela preferência!',
            'cancelled' => "❌ Seu pedido {$order->order_number} foi cancelado. Entre em contato se precisar de ajuda.",
        ];

        if (isset($messages[$status])) {
            $this->addMessage('bot', $messages[$status]);
            $this->lastNotifiedStatus = $status;
        }

        if ($status === 'cancelled' && $this->step !== 'ORDER_CONFIRMED') {
            $this->transitionTo('ORDER_CANCELLED');
        }
    }

    public function handlePaymentExpired(): void
    {
        if ($this->paymentMethod === 'CARD') {
            return;
        }

        $order = $this->findOwnOrder(true);
        if (! $order) {
            Log::channel('chat')->warning('handlePaymentExpired: pedido não encontrado', [
                'order_id' => $this->orderId,
                'customer_id' => $this->customerId,
            ]);

            return;
        }

        if ($order->payment_on_delivery) {
            return;
        }
        if (! in_array($order->status, ['pending', 'awaiting_payment'], true) || $order->payments()->where('status', 'paid')->exists()) {
            $this->checkPaymentStatus();
            $this->transitionTo(in_array($order->status, ['cancelled', 'refunded'], true) ? 'ORDER_CANCELLED' : 'ORDER_CONFIRMED');

            return;
        }
        $payment = $order->payments()->reorder('id', 'desc')->first();
        if (! $payment || $payment->status !== 'pending' || ! $payment->expires_at?->isPast()) {
            return;
        }

        $renewed = app(PaymentService::class)->expireAndRenew($order, $order->customer, $this->currentCompany(), $this->paymentMethod);
        if (! $renewed) {
            $this->checkPaymentStatus();

            return;
        }
        $this->pixQrCode = null;
        $this->pixCopyPaste = null;
        $this->expiresAt = null;
        $this->paymentId = null;

        $this->addMessage('bot', 'O tempo para pagamento expirou. Gerando nova cobrança...');
    }

    /**
     * Carrega os cartões salvos do cliente (tokens Vindi de cobranças aprovadas
     * anteriores) para oferecer reuso sem re-digitar PAN/validade/nome.
     */
    private function loadCustomerCards(Customer $customer): void
    {
        $customer = $this->verifiedCustomer(true);
        if (! $customer || ! $this->useSavedProfile || $this->findOwnOrder(true)?->customer_id !== $customer->id) {
            $this->customerCards = [];
            $this->selectedCardId = null;
            $this->useNewCard = true;

            return;
        }
        $this->customerCards = $customer->cards()
            ->get(['id', 'brand', 'last_four'])
            ->map(fn ($card) => ['id' => $card->id, 'label' => $card->label()])
            ->toArray();

        $this->selectedCardId = $this->customerCards[0]['id'] ?? null;
        $this->useNewCard = $this->customerCards === [];
        $this->recalculateCardFee();
    }

    public function selectSavedCard(int $cardId): void
    {
        $customer = $this->verifiedCustomer(true);
        if (! $customer || ! $customer->cards()->whereKey($cardId)->exists()) {
            return;
        }
        $this->selectedCardId = $cardId;
        $this->useNewCard = false;
        $this->recalculateCardFee();
        $this->cardCvv = '';
        $this->cardError = null;
    }

    public function useNewCardForm(): void
    {
        $this->useNewCard = true;
        $this->selectedCardId = null;
        $this->recalculateCardFee();
        $this->cardError = null;
    }

    public function submitCardPayment(): void
    {
        if ($this->submitting) {
            return;
        }
        $this->cardError = null;

        $usingSavedCard = ! $this->useNewCard && $this->selectedCardId;

        if ($usingSavedCard && ! $this->verifiedCustomer(true)) {
            $this->cardError = 'Confirme seu telefone novamente para usar cartão salvo.';

            return;
        }

        if ($usingSavedCard) {
            $this->validate([
                'cardCvv' => ['required', 'min:3', 'max:4'],
            ], [
                'cardCvv.required' => 'Informe o CVV.',
                'cardCvv.min' => 'CVV inválido.',
            ]);
        } else {
            $this->validate([
                'cardNumber' => ['required', 'min:14'],
                'cardExpiry' => ['required', 'regex:/^\d{2}\/\d{2}$/'],
                'cardCvv' => ['required', 'min:3', 'max:4'],
                'cardHolderName' => ['required', 'min:3'],
            ], [
                'cardNumber.required' => 'Informe o número do cartão.',
                'cardNumber.min' => 'Número do cartão inválido.',
                'cardExpiry.required' => 'Informe a validade.',
                'cardExpiry.regex' => 'Validade inválida. Use MM/AA.',
                'cardCvv.required' => 'Informe o CVV.',
                'cardCvv.min' => 'CVV inválido.',
                'cardHolderName.required' => 'Informe o nome impresso no cartão.',
                'cardHolderName.min' => 'Nome inválido.',
            ]);
        }

        $this->submitting = true;

        $order = $this->findOwnOrder(true);
        $customer = $order?->customer;
        $company = $this->currentCompany();

        if (! $order) {
            $this->cardError = 'Pedido não encontrado. Tente novamente.';
            $this->submitting = false;

            Log::channel('chat')->warning('submitCardPayment: pedido não encontrado', [
                'order_id' => $this->orderId,
                'customer_id' => $this->customerId,
            ]);

            return;
        }

        // Pedido cancelado (pelo admin, por expiração) ou já pago enquanto o cliente preenchia o
        // cartão: não cobra (o PaymentOrchestrator também recusa) e leva o chat ao estado real.
        if (! in_array($order->status, ['pending', 'awaiting_payment'], true)) {
            $this->leaveCardFormForClosedOrder($order);

            return;
        }

        if ($usingSavedCard) {
            $cardData = [
                'saved_card_id' => $this->selectedCardId,
                'ccv' => $this->cardCvv,
                'cpfCnpj' => $customer->tax_id ?? '',
                'postalCode' => $this->cardPostalCode ?: ($customer->cep ?? ''),
                'addressNumber' => $this->cardAddressNumber ?: 'S/N',
            ];
        } else {
            [$expMonth, $expYear] = explode('/', $this->cardExpiry);
            $expiryYear = strlen($expYear) === 2 ? '20'.$expYear : $expYear;

            $cardData = [
                'holderName' => $this->cardHolderName,
                'number' => $this->cardNumber,
                'expiryMonth' => $expMonth,
                'expiryYear' => $expiryYear,
                'ccv' => $this->cardCvv,
                'cpfCnpj' => $customer->tax_id ?? '',
                'postalCode' => $this->cardPostalCode ?: ($customer->cep ?? ''),
                'addressNumber' => $this->cardAddressNumber ?: 'S/N',
            ];
        }

        try {
            $result = app(PaymentOrchestrator::class)->processCreditCard(
                $order, $usingSavedCard ? $this->verifiedCustomer(true) : $customer, $company, $cardData, 1
            );

            Log::channel('orders')->info('Resultado do cartão recebido no chat', [
                'order_id' => $order->id,
                'customer_id' => $this->customerId,
                'approved' => $result['approved'],
                'declined' => $result['declined'] ?? false,
            ]);

            if ($result['approved']) {
                $this->cardNumber = '';
                $this->cardExpiry = '';
                $this->cardCvv = '';
                $this->cardHolderName = '';
                $this->cardPostalCode = '';
                $this->cardAddressNumber = '';
                $this->customerCards = [];
                $this->selectedCardId = null;
                $this->useNewCard = false;
                $this->cardFeeBreakdown = [];

                OrderStatusUpdated::dispatch($order->fresh());
                $this->addMessage('bot', 'Pagamento aprovado! Seu pedido está confirmado.');
                $this->transitionTo('ORDER_CONFIRMED');
            } elseif (($result['declined'] ?? false) && ! in_array($order->fresh()->status, ['pending', 'awaiting_payment'], true)) {
                // Pedido cancelado durante a cobrança (o valor, se capturado, é estornado).
                $this->leaveCardFormForClosedOrder($order->fresh());
            } elseif ($result['declined'] ?? false) {
                // Recusa definitiva da Vindi (não análise assíncrona) — mostra o motivo
                // real e deixa o cliente corrigir/tentar outro cartão. O cartão nunca é
                // salvo nesse caminho (PaymentOrchestrator só persiste em cobrança aprovada).
                $this->cardCvv = '';
                $this->cardError = $result['decline_reason'] ?? 'Pagamento recusado. Verifique os dados ou tente outro cartão.';
                $this->submitting = false;
            } else {
                $this->cardNumber = '';
                $this->cardExpiry = '';
                $this->cardCvv = '';
                $this->cardHolderName = '';
                $this->cardPostalCode = '';
                $this->cardAddressNumber = '';
                $this->customerCards = [];
                $this->selectedCardId = null;
                $this->useNewCard = false;
                $this->cardFeeBreakdown = [];

                $this->addMessage('bot', 'Pagamento em análise. Você será notificado assim que confirmado.');
                $this->transitionTo('PAYMENT_CARD_AWAITING');
            }
        } catch (\Throwable $e) {
            Log::channel('discord')->error('Erro ao processar cartão no chat', [
                'type' => 'payments',
                'order_id' => $this->orderId,
                'exception_type' => $e::class,
            ]);
            $this->cardCvv = '';
            $this->cardError = 'Não foi possível processar o pagamento. Tente novamente.';
            $this->submitting = false;
        }
    }

    private function leaveCardFormForClosedOrder(Order $order): void
    {
        Log::channel('chat')->info('submitCardPayment: pedido fora do fluxo de pagamento', [
            'order_id' => $order->id,
            'customer_id' => $this->customerId,
            'status' => $order->status,
        ]);

        $this->cardCvv = '';
        $this->submitting = false;
        $this->lastNotifiedStatus = $order->status;

        if (in_array($order->status, ['cancelled', 'refunded'], true)) {
            $this->addMessage('bot', "❌ Seu pedido {$order->order_number} foi cancelado e não pode mais ser pago. Entre em contato se precisar de ajuda.");
            $this->transitionTo('ORDER_CANCELLED');

            return;
        }

        $this->addMessage('bot', "✅ O pagamento do pedido {$order->order_number} já foi confirmado.");
        $this->transitionTo('ORDER_CONFIRMED');
    }

    public function simulatePayment(): void
    {
        $order = $this->findOwnOrder(true);
        if (! $order) {
            return;
        }

        app(PaymentService::class)->simulatePayment($order->id);
        $this->addMessage('bot', 'Pagamento simulado! Pedido confirmado.');
        $this->transitionTo('ORDER_CONFIRMED');
    }

    public function requestCancelOrder(): void
    {
        $order = $this->findOwnOrder(true);
        if (! $order) {
            $this->addMessage('bot', 'Não é possível cancelar o pedido no momento. Entre em contato com a loja.');

            return;
        }

        try {
            app(OrderCancellationPolicy::class)->authorizeCustomerCancel($order);
        } catch (\RuntimeException $e) {
            $this->addMessage('bot', 'Não é possível cancelar o pedido no momento. Entre em contato com a loja.');

            Log::channel('orders')->info('Cancelamento pelo cliente rejeitado pela política', [
                'order_id' => $order->id,
                'customer_id' => $this->customerId,
                'exception_type' => $e::class,
            ]);

            return;
        }

        $this->showCancelConfirm = true;
    }

    public function confirmCancelOrder(): void
    {
        $order = $this->findOwnOrder(true);
        if (! $order) {
            $this->showCancelConfirm = false;
            $this->addMessage('bot', 'Não foi possível cancelar o pedido. Entre em contato com a loja.');

            return;
        }

        try {
            app(OrderServiceInterface::class)->cancelOrder($order, $this->customerId);
        } catch (RuntimeException $e) {
            $this->showCancelConfirm = false;
            $this->addMessage('bot', 'Não foi possível cancelar o pedido. Entre em contato com a loja.');

            Log::channel('orders')->info('Cancelamento confirmado pelo cliente falhou', [
                'order_id' => $order->id,
                'customer_id' => $this->customerId,
                'exception_type' => $e::class,
            ]);

            return;
        }

        // Painel (tempo real), WhatsApp e demais listeners acompanham o cancelamento feito pelo cliente.
        OrderStatusUpdated::dispatch($order->fresh());

        $this->showCancelConfirm = false;
        $this->lastNotifiedStatus = 'cancelled';
        $this->addMessage('bot', "❌ Pedido {$order->order_number} cancelado. Se precisar de ajuda, entre em contato com a loja.");
        $this->transitionTo('ORDER_CANCELLED');
    }

    public function dismissCancelOrder(): void
    {
        $this->showCancelConfirm = false;
    }

    public function changePaymentMethod(): void
    {
        if ($this->orderId) {
            $order = $this->findOwnOrder(true);
            if (! $order) {
                return;
            }

            // Na tela do PIX o pedido já está 'awaiting_payment' (QR válido): cancelar só 'pending'
            // deixava o pedido antigo vivo ao lado do novo (estoque e cupom em dobro, PIX pagável).
            // cancelBySystem cancela os dois status, devolve estoque/cupom e avisa painel/WhatsApp;
            // se o PIX for pago mesmo assim, o webhook estorna.
            if ($order && app(OrderService::class)->cancelBySystem($order, 'Cliente trocou a forma de pagamento', 'chat_change_payment_method')) {
                Log::channel('orders')->info('Pedido cancelado para trocar forma de pagamento', [
                    'order_id' => $order->id,
                    'customer_id' => $this->customerId,
                ]);
            } elseif ($order && ! in_array($status = $order->fresh()->status, ['cancelled', 'refunded'], true)) {
                // Pago (ou já em andamento na loja) enquanto o cliente estava na tela: não abre um
                // segundo pedido ao lado deste.
                $this->lastNotifiedStatus = $status;
                $this->addMessage('bot', "Seu pedido {$order->order_number} já foi confirmado e não pode mais trocar a forma de pagamento.");
                $this->transitionTo('ORDER_CONFIRMED');

                return;
            }
        }

        $this->checkoutKey = \Illuminate\Support\Str::random(64);
        $this->funnelHash = bin2hex(random_bytes(32));
        $this->repeatWarnings = [];
        $this->orderId = null;
        $this->paymentOnDelivery = false;
        $this->paymentId = null;
        $this->pixQrCode = null;
        $this->pixCopyPaste = null;
        $this->expiresAt = null;
        $this->submitting = false;
        $this->cardError = null;
        $this->cardNumber = '';
        $this->cardExpiry = '';
        $this->cardCvv = '';
        $this->cardHolderName = '';
        $this->cardPostalCode = '';
        $this->cardAddressNumber = '';
        $this->customerCards = [];
        $this->selectedCardId = null;
        $this->useNewCard = false;
        $this->cardFeeBreakdown = [];

        $this->addMessage('bot', 'Escolha uma nova forma de pagamento:');
        $this->transitionTo('CHECKOUT_PAYMENT_METHOD');
    }

    public function retryOrder(): void
    {
        if ($this->orderId) {
            Log::channel('orders')->info('Pedido abandonado via retryOrder', [
                'order_id' => $this->orderId,
                'customer_id' => $this->customerId,
            ]);
        }

        if ($this->orderId && ($order = $this->findOwnOrder(true))) {
            if (! in_array($order->status, ['cancelled', 'refunded'], true) && ! app(OrderService::class)->cancelBySystem($order, 'Cliente reiniciou o pagamento', 'chat_retry')) {
                $this->checkPaymentStatus();

                return;
            }
        }
        $this->checkoutKey = \Illuminate\Support\Str::random(64);
        $this->reset('orderId', 'trackingLink', 'trackingSummary', 'pixQrCode', 'pixCopyPaste', 'paymentId', 'expiresAt', 'cardError', 'cardNumber', 'cardExpiry', 'cardCvv', 'cardHolderName', 'customerCards', 'selectedCardId', 'lastNotifiedStatus');
        $this->submitting = false;
        $this->isLoading = false;
        unset($this->orderTotal, $this->cartTotal);
        $this->recalculateCardFee();
        $this->transitionTo($this->checkoutReady ? 'CHECKOUT_CONFIRM' : 'CART_REVIEW');
    }

    public function getOrderOutcomeProperty(): array
    {
        $order = $this->findOwnOrder();
        $refund = '';
        if ($order) {
            if ($order->status === 'refunded') {
                $refund = 'O estorno foi confirmado. O prazo para aparecer depende da sua instituição financeira.';
            } elseif ($order->payments()->whereHas('refunds')->exists()) {
                $refund = 'O estorno foi solicitado. Acompanhe a devolução com a loja e sua instituição financeira.';
            }
        }

        return ['reason' => $order?->cancellation_reason ?? '', 'refund' => $refund];
    }

    public function getOrderFailureMessageProperty(): string
    {
        $reason = $this->findOwnOrder()?->cancellation_reason;
        if ($reason && str_contains(mb_strtolower($reason), 'prazo')) {
            return 'O prazo para pagamento expirou. Confira seu pedido para tentar novamente.';
        }
        if ($reason && ! str_contains(mb_strtolower($reason), 'cobrança')) {
            return 'Pedido cancelado: '.$reason;
        }

        return $this->paymentMethod === 'CARD'
            ? 'Não foi possível processar o cartão. Confira os dados ou escolha outra forma de pagamento.'
            : 'Não foi possível gerar o PIX. Confira seu pedido e tente novamente.';
    }

    private function friendlyDeclineMessage(?string $reason): string
    {
        return match ($reason) {
            'INSUFFICIENT_FUNDS' => 'Saldo insuficiente no cartão.',
            'EXPIRED_CARD' => 'Cartão expirado. Verifique a validade.',
            'INVALID_CARD', 'INVALID_NUMBER' => 'Dados do cartão inválidos.',
            'SECURITY_VIOLATION', 'INVALID_CVV' => 'CVV inválido.',
            'BLOCKED_CARD' => 'Cartão bloqueado. Contate seu banco.',
            default => 'Pagamento recusado. Verifique os dados ou tente outro cartão.',
        };
    }
}
