<?php

namespace App\Services\Order;

use App\Contracts\OrderServiceInterface;
use App\Contracts\RefundServiceInterface;
use App\Enums\OrderChannel;
use App\Events\OrderItemsUpdated;
use App\Jobs\NotifyScheduledOrderJob;
use App\Models\Company;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Product;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use App\Services\Supply\SupplyStockService;
use App\Support\BranchPaymentMethods;
use App\Support\Catalog\PriceContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class OrderService implements OrderServiceInterface
{
    /**
     * Cria um pedido com validação de preços no servidor.
     * Os preços são buscados do banco de dados, ignorando os valores do client-side.
     *
     * @param  array<int, array{qty: int, name: string, price: float}>  $cart
     */
    public function createOrder(
        ?int $customerId,
        int $branchId,
        array $cart,
        string $notes,
        string $paymentMethod,
        string $orderType,
        string $status = 'pending',
        float $deliveryFee = 0.0,
        ?Coupon $coupon = null,
        ?Carbon $scheduledAt = null,
        float $extraDiscount = 0.0,
        float $serviceFee = 0.0,
        float $couvertFee = 0.0,
        string $channel = 'chat',
        ?string $externalOrderId = null,
        ?array $externalMetadata = null,
        ?array $buyerData = null,
        ?string $checkoutKey = null,
        ?array $fiscalRecipient = null,
        bool $paymentOnDelivery = false,
        ?float $expectedTotal = null,
        ?string $checkoutSessionHash = null,
    ): Order {
        // Preço por canal/horário (M-Card-2): o pedido grava o preço do canal em que nasce.
        // Marketplace não é reprecificado (o valor vem da plataforma).
        return PriceContext::using(
            PriceContext::channelForOrder($channel, $orderType),
            $branchId,
            fn () => $this->createOrderInPriceContext(customerId: $customerId, branchId: $branchId, cart: $cart, notes: $notes, paymentMethod: $paymentMethod, orderType: $orderType, status: $status, deliveryFee: $deliveryFee, coupon: $coupon, scheduledAt: $scheduledAt, extraDiscount: $extraDiscount, serviceFee: $serviceFee, couvertFee: $couvertFee, channel: $channel, externalOrderId: $externalOrderId, externalMetadata: $externalMetadata, buyerData: $buyerData, checkoutKey: $checkoutKey, fiscalRecipient: $fiscalRecipient, paymentOnDelivery: $paymentOnDelivery, expectedTotal: $expectedTotal, checkoutSessionHash: $checkoutSessionHash),
        );
    }

    private function createOrderInPriceContext(
        ?int $customerId,
        int $branchId,
        array $cart,
        string $notes,
        string $paymentMethod,
        string $orderType,
        string $status = 'pending',
        float $deliveryFee = 0.0,
        ?Coupon $coupon = null,
        ?Carbon $scheduledAt = null,
        float $extraDiscount = 0.0,
        float $serviceFee = 0.0,
        float $couvertFee = 0.0,
        string $channel = 'chat',
        ?string $externalOrderId = null,
        ?array $externalMetadata = null,
        ?array $buyerData = null,
        ?string $checkoutKey = null,
        ?array $fiscalRecipient = null,
        bool $paymentOnDelivery = false,
        ?float $expectedTotal = null,
        ?string $checkoutSessionHash = null,
    ): Order {
        $currentCompany = app()->bound('current.company') ? app('current.company') : null;

        $isMarketplace = OrderChannel::isMarketplaceValue($channel);
        $channelColumn = OrderChannel::tryFrom($channel)?->availabilityColumn()
            ?? ($orderType === 'pdv' ? 'available_in_pdv' : 'available_in_delivery');
        $products = $this->resolveProducts(
            array_filter($cart, fn ($item) => ! self::isUnlinkedMarketplaceItem($item, $channel)),
            $branchId,
            $channelColumn,
            $isMarketplace,
        );

        $customer = \App\Models\Customer::withoutGlobalScopes()->find($customerId);

        // O id do cliente pode vir de payload (PDV) e a busca acima ignora o escopo da empresa:
        // sem isto o pedido de uma empresa ficava vinculado ao cliente (nome, telefone,
        // endereço) de outra.
        $branchCompanyId = \App\Models\Branch::withoutGlobalScopes()->whereKey($branchId)->value('company_id');

        if ($branchCompanyId === null || ($customerId !== null && (! $customer || (int) $customer->company_id !== (int) $branchCompanyId)) || ($customerId === null && ! $buyerData)) {
            Log::channel('orders')->warning('Cliente fora da empresa da filial ao criar pedido', [
                'customer_id' => $customerId,
                'branch_id' => $branchId,
            ]);

            throw new RuntimeException('Cliente não encontrado nesta empresa.');
        }

        $order = $this->transactionRetryingOnOrderNumberCollision(function () use ($customerId, $branchId, $cart, $notes, $paymentMethod, $orderType, $status, $deliveryFee, $products, $coupon, $currentCompany, $scheduledAt, $customer, $extraDiscount, $serviceFee, $couvertFee, $channel, $externalOrderId, $externalMetadata, $buyerData, $checkoutKey, $fiscalRecipient, $paymentOnDelivery, $expectedTotal, $checkoutSessionHash) {
            if (OrderChannel::isDirectValue($channel) && $orderType !== 'pdv') {
                $branch = \App\Models\Branch::withoutGlobalScopes()->findOrFail($branchId);
                $choice = BranchPaymentMethods::chatChoice($paymentMethod, $paymentOnDelivery);
                if (! in_array($choice, $branch->paymentMethodsFor('chat', $orderType), true)) {
                    throw new RuntimeException('Esta forma de pagamento não está disponível para esta modalidade na filial.');
                }
            }

            $subtotal = 0.0;
            $quotedCart = $cart;
            $optionPricing = app(CartOptionPricing::class);
            // Pedido do cliente no chat público: o servidor não confia que a UI travou item sem escolha
            // obrigatória ou sem preço. PDV (atendente) e iFood têm o próprio fluxo e ficam fora.
            $enforceSelfServiceRules = $orderType !== 'pdv' && in_array($channel, [...OrderChannel::directValues(), OrderChannel::Totem->value], true);
            foreach ($cart as $cartKey => $item) {
                if (self::isUnlinkedMarketplaceItem($item, $channel)) {
                    $subtotal += self::unlinkedItemLine($item, $channel)['subtotal'];

                    continue;
                }

                $pid = (int) ($item['product_id'] ?? explode('_', (string) $cartKey)[0]);
                $product = $products[$pid];
                $resolved = $optionPricing->resolve($product, is_array($item) ? $item : []);
                $optionsExtra = (float) $resolved['extra'];
                $unitPrice = (float) $product->effective_price + $optionsExtra;
                $qty = (int) ($item['qty'] ?? 0);
                $quotedCart[$cartKey] = [...$item, 'price' => (float) $product->effective_price, 'name' => $product->name, 'options' => $resolved['options']];

                if ($enforceSelfServiceRules) {
                    if ($qty < 1) {
                        throw new \App\Exceptions\OrderPlacementException("Quantidade inválida para \"{$product->name}\".");
                    }

                    $optionPricing->assertRequiredGroupsSelected($product, $resolved['options']);

                    if ($unitPrice <= 0) {
                        throw new \App\Exceptions\OrderPlacementException("\"{$product->name}\" está sem preço: escolha as opções do produto antes de pedir.");
                    }
                }

                $subtotal += $unitPrice * $qty;
            }

            $discount = 0.0;
            if ($coupon) {
                // Revalida e trava o cupom aqui dentro, nunca confiar no model resolvido
                // antes da transação (pode vir de um id forjado client-side).
                $coupon = app(CouponService::class)->revalidateForOrder($coupon->id, $customerId, $subtotal, $paymentMethod, $buyerData['phone'] ?? null);
                $discount = app(CouponService::class)->calculateDiscount($coupon, $cart, $subtotal, $deliveryFee);
                // Frete grátis: zera o delivery_fee no cálculo do total
                if ($coupon->type === 'free_delivery') {
                    $deliveryFee = 0.0;
                    $discount = 0.0; // desconto já está embutido no frete zerado
                }
                // Produto grátis: o benefício é o brinde a R$ 0,00 lançado abaixo; abater o preço
                // dele do resto do pedido dava o benefício em dobro.
                if ($coupon->type === 'free_product') {
                    $discount = 0.0;
                }
            }

            $safeExtraDiscount = max(0.0, (float) $extraDiscount);
            $safeServiceFee = max(0.0, (float) $serviceFee);
            $safeCouvertFee = max(0.0, (float) $couvertFee);
            $total = max(0, $subtotal + $deliveryFee + $safeServiceFee + $safeCouvertFee - $discount - $safeExtraDiscount);

            if ($expectedTotal !== null && abs(round($total, 2) - round($expectedTotal, 2)) >= 0.01) {
                throw new \App\Exceptions\CheckoutPriceChanged($quotedCart, $deliveryFee, $discount);
            }

            // Calculate platform fee based on company plan (fee applies only to products, not shipping)
            $fee = 0.0;
            $netValue = $total;
            if ($currentCompany) {
                $feeBase = max(0.0, $subtotal - $discount - $safeExtraDiscount);
                $fees = app(FeeCalculator::class)->calculate($currentCompany, $feeBase, $total);
                $fee = $fees['fee'];
                $netValue = $fees['net_value'];
            } else {
                Log::channel('orders')->warning('Pedido criado sem current.company vinculada — taxa da plataforma zerada', [
                    'customer_id' => $customerId,
                    'branch_id' => $branchId,
                    'total' => $total,
                ]);
            }

            $order = Order::create([
                'fiscal_recipient' => $fiscalRecipient,
                'customer_id' => $customerId,
                'buyer_data' => $buyerData,
                'checkout_key' => $checkoutKey,
                'checkout_session_hash' => $checkoutSessionHash,
                'branch_id' => $branchId,
                'subtotal' => $subtotal,
                'delivery_fee' => $deliveryFee,
                'discount' => $discount,
                'manual_discount' => $safeExtraDiscount,
                'service_fee' => $safeServiceFee,
                'couvert_fee' => $safeCouvertFee,
                'total' => $total,
                'fee' => $fee,
                'net_value' => $netValue,
                'status' => $status,
                'notes' => $notes,
                'scheduled_at' => $scheduledAt,
                'payment_method' => strtolower($paymentMethod),
                'payment_on_delivery' => $paymentOnDelivery,
                'order_type' => $orderType,
                'coupon_id' => $coupon?->id,
                'channel' => $channel,
                'external_order_id' => $externalOrderId,
                'external_metadata' => $externalMetadata,
                'attendant_id' => $orderType === 'pdv' ? auth()->id() : null,
            ]);

            if ($buyerData) {
                $customer = $order->customer;
            }

            if ($orderType === 'delivery' && $customer) {
                $order->delivery_address = $customer->address;
                $order->delivery_number = $customer->number;
                $order->delivery_neighborhood = $customer->neighborhood;
                $order->delivery_city = $customer->city;
                $order->delivery_cep = $customer->cep;
                $order->delivery_complement = $customer->complement;
                $order->save();
            }

            foreach ($cart as $cartKey => $item) {
                if (self::isUnlinkedMarketplaceItem($item, $channel)) {
                    OrderItem::create(['order_id' => $order->id, 'product_id' => null, ...self::unlinkedItemLine($item, $channel)]);

                    continue;
                }

                $pid = (int) ($item['product_id'] ?? explode('_', (string) $cartKey)[0]);
                $product = $products[$pid];
                $resolved = $optionPricing->resolve($product, is_array($item) ? $item : []);
                $optionsExtra = (float) $resolved['extra'];
                $unitPrice = (float) $product->effective_price + $optionsExtra;

                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $pid,
                    'product_name' => $product->name,
                    'unit_price' => $unitPrice,
                    'quantity' => (int) ($item['qty'] ?? 0),
                    'subtotal' => $unitPrice * (int) ($item['qty'] ?? 0),
                    'options' => $resolved['options'] !== [] ? $resolved['options'] : null,
                    'notes' => is_array($item) && filled($item['notes'] ?? null) ? mb_substr(trim((string) $item['notes']), 0, 500) : null,
                    // M-Chat-1: só marca o que entrou pela sugestão do carrinho (métrica de aceite).
                    'added_via_upsell' => is_array($item) && ! empty($item['via_upsell']),
                ]);
            }

            // Produto grátis: adicionar item extra com preço zero
            if ($coupon && $coupon->type === 'free_product' && $coupon->freeProduct) {
                $freeProduct = $coupon->freeProduct;
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $freeProduct->id,
                    'product_name' => $freeProduct->name.' (Brinde)',
                    'unit_price' => 0.0,
                    'quantity' => 1,
                    'subtotal' => 0.0,
                ]);
            }

            app(StockService::class)->deductForOrder($order);

            if ($coupon) {
                app(CouponService::class)->recordUsage($coupon, $order, $customerId, $discount);
            }

            Log::channel('orders')->info('Pedido criado', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'customer_id' => $customerId,
                'branch_id' => $branchId,
                'subtotal' => $order->subtotal,
                'delivery_fee' => $order->delivery_fee,
                'discount' => $order->discount,
                'total' => $order->total,
                'fee' => $order->fee,
                'net_value' => $order->net_value,
                'payment_method' => $paymentMethod,
                'order_type' => $orderType,
                'coupon_code' => $coupon?->code,
                'scheduled_at' => $scheduledAt?->toIso8601String(),
            ]);

            return $order;
        });

        if ($scheduledAt && $scheduledAt->isFuture()) {
            $notifyAt = $scheduledAt->copy()->subMinutes(15);
            NotifyScheduledOrderJob::dispatch($order->id)
                ->delay($notifyAt->isFuture() ? $notifyAt : $scheduledAt);
        }

        return $order;
    }

    /**
     * generateOrderNumber() já usa lockForUpdate() pra serializar o incremento do
     * order_sequence, mas dois pedidos batendo em terminais/abas diferentes ao mesmo
     * tempo ainda podem colidir na constraint única (ex.: o segundo lê o sequence
     * antes do primeiro commitar). Em vez de estourar erro de SQL pro caixa, tenta de
     * novo — o retry relê o sequence já atualizado e gera um número novo.
     */
    private function transactionRetryingOnOrderNumberCollision(\Closure $callback, int $maxAttempts = 3): Order
    {
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (\Illuminate\Database\QueryException $e) {
                $isOrderNumberCollision = str_contains($e->getMessage(), 'orders_company_id_order_number_unique');

                if (! $isOrderNumberCollision || $attempt === $maxAttempts) {
                    throw $e;
                }
            }
        }

        throw new RuntimeException('Não foi possível gerar um número de pedido único.');
    }

    /**
     * Lança um produto direto na comanda (clique no catálogo ou atalho qtd*item = já entra na comanda).
     * Se já existir item do mesmo produto com as mesmas opções e mesma observação, soma a quantidade
     * nele em vez de criar outra linha.
     */
    public function addOrIncrementItem(
        Order $order,
        Product $product,
        array $optionSelections = [],
        int $quantity = 1,
        ?string $notes = null,
    ): Order {
        $quantity = max(1, min(99, $quantity));
        $normalizedNotes = filled($notes) ? mb_substr(trim((string) $notes), 0, 500) : null;

        return PriceContext::using('pdv', (int) $order->branch_id, fn () => DB::transaction(function () use ($order, $product, $optionSelections, $quantity, $normalizedNotes) {
            $order = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $optionPricing = app(CartOptionPricing::class);
            $resolved = $optionPricing->resolve($product, ['options' => $optionSelections]);
            $optionsExtra = (float) $resolved['extra'];
            $unitPrice = (float) $product->effective_price + $optionsExtra;
            $normalizedOptions = $resolved['options'] !== [] ? $resolved['options'] : null;

            $existing = $order->items()
                ->where('product_id', $product->id)
                ->get()
                ->first(fn (OrderItem $i) => json_encode($i->options) === json_encode($normalizedOptions)
                    && ($i->notes ?? null) === $normalizedNotes);

            if ($existing) {
                app(\App\Services\Pdv\TabItemPaymentService::class)->assertItemCanChange(
                    $order, $existing, (int) round($unitPrice * ($existing->quantity + $quantity) * 100),
                );
            }

            app(StockService::class)->deductQuantity($order, $product->id, $quantity);

            if ($existing) {
                $existing->quantity += $quantity;
                $existing->subtotal = $unitPrice * $existing->quantity;
                $existing->save();
                $summary = "{$product->name}: quantidade alterada para {$existing->quantity}x";
            } else {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'subtotal' => $unitPrice * $quantity,
                    'options' => $normalizedOptions,
                    'notes' => $normalizedNotes,
                ]);
                $summary = $quantity > 1 ? "{$quantity}x {$product->name} adicionados" : "{$product->name} adicionado";
            }

            $this->recalculateOrderTotals($order, summary: $summary);

            return $order->fresh();
        }));
    }

    /**
     * Remove um item já lançado de uma comanda aberta, restaura o estoque deduzido e recalcula os totais.
     */
    public function removeItemFromOrder(Order $order, OrderItem $item): Order
    {
        return DB::transaction(function () use ($order, $item) {
            $order = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $item = $order->items()->findOrFail($item->id);
            app(\App\Services\Pdv\TabItemPaymentService::class)->assertItemCanChange($order, $item, null);
            app(StockService::class)->restoreQuantity($order, $item->product_id, $item->quantity);

            $item->delete();

            $this->recalculateOrderTotals($order, summary: "{$item->product_name} removido");

            Log::channel('orders')->info('Item removido da comanda', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'product_name' => $item->product_name,
            ]);

            return $order->fresh();
        });
    }

    /**
     * Altera a quantidade de um item já lançado numa comanda aberta, ajustando o estoque pela
     * diferença (deduz se aumentou, restaura se diminuiu) e recalcula os totais. Quantidade <= 0
     * remove o item.
     */
    public function updateOrderItemQuantity(Order $order, OrderItem $item, int $quantity): Order
    {
        if ($quantity <= 0) {
            return $this->removeItemFromOrder($order, $item);
        }

        return DB::transaction(function () use ($order, $item, $quantity) {
            $order = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $item = $order->items()->findOrFail($item->id);
            app(\App\Services\Pdv\TabItemPaymentService::class)->assertItemCanChange(
                $order, $item, (int) round((float) $item->unit_price * $quantity * 100),
            );
            $delta = $quantity - $item->quantity;

            if ($delta > 0) {
                app(StockService::class)->deductQuantity($order, $item->product_id, $delta);
            } elseif ($delta < 0) {
                app(StockService::class)->restoreQuantity($order, $item->product_id, -$delta);
            }

            $item->update([
                'quantity' => $quantity,
                'subtotal' => $item->unit_price * $quantity,
                'kitchen_sent_quantity' => min((int) $item->kitchen_sent_quantity, $quantity),
                'bar_sent_quantity' => min((int) $item->bar_sent_quantity, $quantity),
            ]);

            $this->recalculateOrderTotals($order, summary: "{$item->product_name}: quantidade alterada para {$quantity}x");

            Log::channel('orders')->info('Quantidade de item ajustada na comanda', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'product_name' => $item->product_name,
                'quantity' => $quantity,
            ]);

            return $order->fresh();
        });
    }

    /**
     * Une duas comandas abertas da mesma empresa/filial: transfere todos os itens da comanda
     * origem para a destino (preservando quantidades já enviadas à produção, sem mexer no estoque
     * de produtos já deduzido) e encerra a origem como cancelada por fusão.
     */
    public function mergeOpenTabs(Order $source, Order $target): Order
    {
        if ($source->id === $target->id) {
            throw new \InvalidArgumentException('Selecione uma comanda diferente para unir.');
        }

        if ((int) $source->company_id !== (int) $target->company_id || (int) $source->branch_id !== (int) $target->branch_id) {
            throw new \InvalidArgumentException('Só é possível unir comandas da mesma filial.');
        }

        if (! $source->is_open_tab || ! $target->is_open_tab) {
            throw new \InvalidArgumentException('As duas comandas precisam estar abertas para serem unidas.');
        }

        return DB::transaction(function () use ($source, $target) {
            $locked = Order::withoutGlobalScopes()->whereIn('id', [$source->id, $target->id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $locked->get($source->id);
            $target = $locked->get($target->id);

            if ($source->hasTabPayments()) {
                throw new \InvalidArgumentException('A comanda de origem tem pagamento ou cobrança em andamento. Desfaça ou estorne antes de unir.');
            }
            if ($target->tabPendingAmount() > 0) {
                throw new \InvalidArgumentException('Aguarde a cobrança em andamento antes de unir comandas.');
            }

            $sourceItems = $source->items()->get();
            $targetItems = $target->items()->get();

            foreach ($sourceItems as $sourceItem) {
                $match = $targetItems->first(fn (OrderItem $t) => $t->product_id === $sourceItem->product_id
                    && json_encode($t->options) === json_encode($sourceItem->options)
                    && ($t->notes ?? null) === ($sourceItem->notes ?? null));

                if ($match) {
                    $newQty = $match->quantity + $sourceItem->quantity;
                    $match->update([
                        'quantity' => $newQty,
                        'subtotal' => (float) $match->unit_price * $newQty,
                        'kitchen_sent_quantity' => (int) $match->kitchen_sent_quantity + (int) $sourceItem->kitchen_sent_quantity,
                        'bar_sent_quantity' => (int) $match->bar_sent_quantity + (int) $sourceItem->bar_sent_quantity,
                    ]);
                    $sourceItem->delete();
                } else {
                    $sourceItem->update(['order_id' => $target->id]);
                    $targetItems->push($sourceItem);
                }
            }

            \App\Models\StockMovement::withoutGlobalScopes()
                ->where('company_id', $source->company_id)
                ->where('order_id', $source->id)
                ->update(['order_id' => $target->id]);

            $mergedNotes = collect([$target->notes, $source->notes])
                ->map(fn ($n) => trim((string) $n))
                ->filter()
                ->implode(' | ');

            $targetUpdates = [];
            if ($mergedNotes !== '' && $mergedNotes !== trim((string) $target->notes)) {
                $targetUpdates['notes'] = mb_substr($mergedNotes, 0, 1000);
            }
            if ($target->production_sent_at === null && $source->production_sent_at !== null) {
                $targetUpdates['production_sent_at'] = $source->production_sent_at;
            }
            if ($targetUpdates !== []) {
                $target->update($targetUpdates);
            }

            $source->update([
                'is_open_tab' => false,
                'status' => 'cancelled',
                'subtotal' => 0,
                'service_fee' => 0,
                'couvert_fee' => 0,
                'manual_discount' => 0,
                'total' => 0,
                'fee' => 0,
                'net_value' => 0,
                'cancellation_reason' => "Unida à comanda {$target->table_label}",
                'cancelled_by' => auth()->id(),
                'cancelled_at' => now(),
            ]);

            $this->recalculateOrderTotals($target, summary: "Itens unidos de {$source->table_label}");

            \App\Jobs\SyncOrderSuppliesJob::dispatch($source->id)->afterCommit();
            \App\Jobs\SyncOrderSuppliesJob::dispatch($target->id)->afterCommit();

            return $target->fresh();
        });
    }

    /**
     * Aplica desconto manual a um pedido já existente e recalcula os totais (fechamento de comanda no PDV).
     */
    public function applyManualDiscountToOrder(
        Order $order,
        float $manualDiscount,
        bool $waiveServiceFee = false,
        bool $waiveCouvertFee = false,
    ): Order {
        $order->manual_discount = max(0.0, $manualDiscount);
        $this->recalculateOrderTotals($order, $waiveServiceFee, $waiveCouvertFee);

        return $order->fresh();
    }

    /**
     * Aplica taxa de serviço/couvert já calculadas por fora (fechamento em grupo de todas as
     * comandas de uma mesa no PDV — a taxa é única por mesa, não por comanda, então quem chama
     * decide o valor uma vez e manda aqui só pra uma comanda "carregar" a fatia; as demais do
     * grupo recebem 0/0). Sem desconto manual — isso continua sendo feito comanda por comanda.
     * No recebimento por produtos, preserveManualDiscount mantém o desconto individual já concedido.
     */
    public function applyGroupFeesToOrder(Order $order, float $serviceFee, float $couvertFee, bool $preserveManualDiscount = false): Order
    {
        if (! $preserveManualDiscount) {
            $order->manual_discount = 0.0;
        }
        $this->recalculateOrderTotals($order, serviceFeeOverride: $serviceFee, couvertFeeOverride: $couvertFee);

        return $order->fresh();
    }

    /**
     * Recalcula subtotal/total/fee/net_value a partir dos OrderItem atuais, preservando
     * delivery_fee/discount/manual_discount/service_fee/couvert_fee já gravados no pedido
     * (usado quando só os itens mudaram, ex.: edição manual pelo admin em Orders\Show —
     * nunca reimplementar esta fórmula inline, ela já existe aqui e cobre os dois conjuntos
     * de campos que um Order pode ter, delivery ou comanda de PDV).
     */
    public function recalculateTotalsFromItems(Order $order): Order
    {
        $subtotal = (float) $order->items()->sum('subtotal');
        $discount = (float) $order->discount;
        $manualDiscount = (float) $order->manual_discount;
        $deliveryFee = (float) $order->delivery_fee;
        $serviceFee = (float) $order->service_fee;
        $couvertFee = (float) $order->couvert_fee;

        $total = max(0, $subtotal + $deliveryFee + $serviceFee + $couvertFee - $discount - $manualDiscount);

        $currentCompany = app()->bound('current.company') ? app('current.company') : null;
        $fee = 0.0;
        $netValue = $total;
        if ($currentCompany) {
            $feeBase = max(0.0, $subtotal - $discount - $manualDiscount);
            $fees = app(FeeCalculator::class)->calculate($currentCompany, $feeBase, $total);
            $fee = $fees['fee'];
            $netValue = $fees['net_value'];
        }

        $order->update([
            'subtotal' => $subtotal,
            'total' => $total,
            'fee' => $fee,
            'net_value' => $netValue,
        ]);

        return $order->fresh();
    }

    /**
     * Recalcula subtotal/total/fee/net_value a partir dos OrderItem e do manual_discount atuais. Sem
     * cupom/frete — usado pelo fluxo de comanda do PDV, que não tem esses conceitos. Os overrides de
     * taxa existem só pro fechamento em grupo (ver {@see applyGroupFeesToOrder}); no fechamento normal
     * a taxa é sempre recalculada a partir do subtotal da própria comanda.
     */
    private function recalculateOrderTotals(
        Order $order,
        bool $waiveServiceFee = false,
        bool $waiveCouvertFee = false,
        ?string $summary = null,
        ?float $serviceFeeOverride = null,
        ?float $couvertFeeOverride = null,
    ): void {
        $subtotal = (float) $order->items()->sum('subtotal');
        $manualDiscount = (float) $order->manual_discount;

        $charge = $order->branch?->serviceCharge;
        $serviceFee = $serviceFeeOverride ?? (($charge && ! $waiveServiceFee) ? $charge->calculateServiceFee($subtotal) : 0.0);
        $couvertFee = $couvertFeeOverride ?? (($charge && ! $waiveCouvertFee) ? $charge->calculateCouvert($subtotal) : 0.0);

        $total = max(0, $subtotal - $manualDiscount + $serviceFee + $couvertFee);

        if ($order->is_open_tab && $total + 0.009 < (float) $order->total) {
            app(\App\Services\Pdv\TabPaymentService::class)->assertTotalCoversPaid($order, $total);
        }

        $currentCompany = app()->bound('current.company') ? app('current.company') : null;
        $fee = 0.0;
        $netValue = $total;
        if ($currentCompany) {
            $feeBase = max(0.0, $subtotal - $manualDiscount);
            $fees = app(FeeCalculator::class)->calculate($currentCompany, $feeBase, $total);
            $fee = $fees['fee'];
            $netValue = $fees['net_value'];
        }

        $order->update([
            'subtotal' => $subtotal,
            'service_fee' => $serviceFee,
            'couvert_fee' => $couvertFee,
            'total' => $total,
            'fee' => $fee,
            'net_value' => $netValue,
        ]);

        OrderItemsUpdated::dispatch($order, $summary);
    }

    /**
     * Item avulso de marketplace (sem produto ligado no VEDDI, ver IfoodOrderMapper e
     * Food99OrderMapper): nome, preço e complementos vêm do pedido que a API da plataforma
     * devolveu, já pago lá. Só canal de marketplace aceita — no chat e no PDV o carrinho vem do
     * navegador e o preço tem de sair do cadastro.
     */
    private static function isUnlinkedMarketplaceItem(mixed $item, string $channel): bool
    {
        return OrderChannel::isMarketplaceValue($channel) && is_array($item) && ($item['unlinked'] ?? false) === true;
    }

    /** @return array{product_name: string, unit_price: float, quantity: int, subtotal: float, options: ?array, notes: ?string} */
    private static function unlinkedItemLine(array $item, string $channel): array
    {
        $name = trim((string) ($item['name'] ?? ''));
        $notes = trim((string) ($item['notes'] ?? ''));

        return [
            'product_name' => mb_substr($name !== '' ? $name : 'Item '.OrderChannel::from($channel)->label(), 0, 255),
            'unit_price' => max(0.0, round((float) ($item['unit_price'] ?? 0), 2)),
            'quantity' => max(1, (int) ($item['qty'] ?? 1)),
            'subtotal' => max(0.0, round((float) ($item['subtotal'] ?? 0), 2)),
            'options' => ! empty($item['options']) ? $item['options'] : null,
            'notes' => $notes !== '' ? mb_substr($notes, 0, 500) : null,
        ];
    }

    private function resolveProducts(array $cart, int $branchId, string $channelColumn, bool $fromMarketplace = false): Collection
    {
        $productIds = array_unique(array_values(array_map(
            fn ($item, $key) => (int) ($item['product_id'] ?? explode('_', (string) $key)[0]),
            array_values($cart),
            array_keys($cart)
        )));

        // Pedido de marketplace já foi feito (e pago) lá: o item só precisa existir nesta filial.
        // Pausa, estoque ou canal desligado aqui chegam à plataforma com atraso, e recusar
        // perderia o pedido.

        $products = Product::withoutGlobalScopes()
            ->whereIn('id', $productIds)
            ->whereHas('branches', fn ($q) => $q
                ->where('branches.id', $branchId)
                ->when(! $fromMarketplace, fn ($q) => $q->where('branch_product.available', true)->whereNull('branch_product.system_paused_at'))
            )
            ->when(! $fromMarketplace, fn ($q) => $q->where('active', true)->where($channelColumn, true))
            ->with('optionGroups')
            ->get()
            ->keyBy('id');

        foreach ($productIds as $productId) {
            if (! $products->has($productId)) {
                Log::channel('orders')->info('Produto indisponível ao criar pedido', [
                    'product_id' => $productId,
                    'branch_id' => $branchId,
                    'channel_column' => $channelColumn,
                ]);

                $companyId = \App\Models\Branch::withoutGlobalScopes()->whereKey($branchId)->value('company_id');
                $name = Product::query()->where('company_id', $companyId)->find($productId)?->name ?? 'Este produto';
                throw new \App\Exceptions\OrderPlacementException("{$name} não está disponível nesta filial.");
            }
        }

        return $products;
    }

    /**
     * Cancela um pedido pelo cliente.
     */
    public function cancelOrder(Order $order, ?int $customerId, ?string $reason = null): void
    {
        // Cliente só cancela o próprio pedido (o chat público é a origem; admin usa cancelOrderAsAdmin).
        if ($customerId === null ? ! app(\App\Services\Chat\ChatAccess::class)->canAccessOrder($order, true) : (int) $order->customer_id !== $customerId) {
            Log::channel('orders')->warning('Cancelamento pelo cliente recusado: pedido de outro cliente', [
                'order_id' => $order->id,
                'customer_id' => $customerId,
            ]);

            throw new RuntimeException('Pedido não pertence ao cliente.');
        }

        $this->applyCustomerCancel($order, $customerId, $reason, 'customer_cancel');
    }

    /**
     * Cancelamento pedido pelo cliente no sistema externo (API de pedidos por WhatsApp). O dono já
     * foi conferido pelo token (empresa) e pelo canal; só cancela antes de a loja aceitar, conferido
     * de novo com o pedido travado (aceite concorrente vence). Pago online volta por estorno.
     */
    public function cancelOrderByIntegration(Order $order, ?string $reason = null): void
    {
        if ($order->channel !== OrderChannel::WhatsApp->value) {
            throw new RuntimeException('Pedido não pertence à integração.');
        }

        $this->applyCustomerCancel($order, null, $reason, 'api_customer_cancel', function (Order $locked) {
            if ($locked->chat_accepted_at !== null || ! in_array($locked->status, ['pending', 'awaiting_payment', 'paid', 'scheduled'], true)) {
                throw new RuntimeException('Pedido já aceito pela loja não pode ser cancelado por aqui.');
            }
        });
    }

    /**
     * @param  (callable(Order): void)|null  $guard  conferência extra com o pedido travado
     */
    private function applyCustomerCancel(Order $order, ?int $customerId, ?string $reason, string $source, ?callable $guard = null): void
    {
        $policy = app(OrderCancellationPolicy::class);
        $policy->authorizeCustomerCancel($order);

        $previousStatus = $order->status;

        DB::transaction(function () use ($order, $customerId, $reason, &$previousStatus, $policy, $guard, $source) {
            $locked = Order::withoutGlobalScopes()->where('company_id', $order->company_id)->whereKey($order->id)->lockForUpdate()->first();
            if (! $locked) {
                throw new RuntimeException('Pedido não encontrado.');
            }
            $policy->authorizeCustomerCancel($locked);
            if ($guard) {
                $guard($locked);
            }
            $previousStatus = $locked->status;
            $order->setRawAttributes($locked->getAttributes(), true);

            $update = OrderChannel::isDirectValue($order->channel) ? [
                'status' => 'cancelled',
                'cancellation_reason' => $reason ?: 'Cancelado pelo cliente.',
                'cancelled_at' => now(),
            ] : ['status' => 'cancelled'];

            if ($order->supply_kept_on_cancel === null) {
                $update['supply_kept_on_cancel'] = SupplyStockService::shouldKeepOnCancel($previousStatus, $order);
            }

            $order->update($update);

            app(StockService::class)->restoreForOrder($order);

            $this->recordStatusHistory($order, null, $previousStatus, 'cancelled', $reason, [
                'source' => $source,
                'customer_id' => $customerId,
            ]);
        });

        Log::channel('orders')->info('Pedido cancelado pelo cliente', [
            'order_id' => $order->id,
            'customer_id' => $customerId,
            'source' => $source,
        ]);

        if ($policy->requiresRefund($order)) {
            foreach ($order->payments()->where('status', 'paid')->whereNotIn('payment_gateway', Payment::OFFLINE_GATEWAYS)->get() as $payment) {
                Log::channel('orders')->info('Cancelamento do cliente disparando reembolso', [
                    'order_id' => $order->id,
                    'customer_id' => $customerId,
                    'payment_id' => $payment->id,
                    'payment_amount' => $payment->amount,
                ]);

                app(RefundServiceInterface::class)->initiateRefund(
                    $order,
                    $payment,
                    (float) $payment->amount,
                    'customer',
                    $customerId,
                    'customer_request',
                );
            }
        }
    }

    /**
     * Cancela um pedido pelo admin/staff, restaurando estoque e disparando
     * reembolso quando o pedido já estava pago (mesma regra do cancelamento
     * pelo cliente — cancelar não pode deixar um pagamento capturado sem estorno).
     * O motivo é obrigatório e fica registrado no pedido e no histórico de auditoria.
     */
    public function cancelOrderAsAdmin(Order $order, ?int $adminUserId, string $reason, ?bool $supplyKeptOnCancel = null): bool
    {
        $policy = app(OrderCancellationPolicy::class);
        $policy->authorizeAdminCancel($order);

        if ($this->settleTerminalBeforeCancel($order, $adminUserId, $reason, $supplyKeptOnCancel)) {
            return false;
        }

        $previousStatus = $order->status;

        DB::transaction(function () use ($order, $adminUserId, $reason, $previousStatus, $supplyKeptOnCancel) {
            $update = [
                'status' => 'cancelled',
                'cancellation_reason' => $reason,
                'cancelled_by' => $adminUserId,
                'cancelled_at' => now(),
            ];

            if ($supplyKeptOnCancel !== null) {
                $update['supply_kept_on_cancel'] = $supplyKeptOnCancel;
            } elseif ($order->supply_kept_on_cancel === null) {
                $update['supply_kept_on_cancel'] = SupplyStockService::shouldKeepOnCancel($previousStatus, $order);
            }

            $order->update($update);

            app(StockService::class)->restoreForOrder($order);

            $this->recordStatusHistory($order, $adminUserId, $previousStatus, 'cancelled', $reason, [
                'source' => 'admin_cancel',
            ]);
        });

        Log::channel('orders')->info('Pedido cancelado pelo admin', [
            'order_id' => $order->id,
            'admin_id' => $adminUserId,
        ]);

        if ($policy->requiresRefund($order)) {
            foreach ($order->payments()->where('status', 'paid')->whereNotIn('payment_gateway', Payment::OFFLINE_GATEWAYS)->get() as $payment) {
                Log::channel('orders')->info('Cancelamento do admin disparando reembolso', [
                    'order_id' => $order->id,
                    'admin_id' => $adminUserId,
                    'payment_id' => $payment->id,
                    'payment_amount' => $payment->amount,
                ]);

                app(RefundServiceInterface::class)->initiateRefund(
                    $order,
                    $payment,
                    (float) $payment->amount,
                    'admin',
                    $adminUserId,
                    'admin_cancel',
                );
            }
        }

        return true;
    }

    /**
     * Maquininha integrada antes de cancelar um pedido: o cancelamento nunca passa na frente dela.
     *
     * - cobrança em aberto: bloqueia, porque o cliente ainda pode pagar (a remoção da fila só vai quando alcança a máquina);
     * - cobrança aprovada: pede o estorno e mantém o pedido como está; quem o encerra é
     *   RefundService::markSucceeded, quando a máquina (ou o operador) confirmar a devolução.
     *
     * @return bool true quando o estorno foi pedido e o pedido ainda NÃO está cancelado
     *
     * @throws RuntimeException quando o cancelamento precisa ser resolvido antes
     */
    public function settleTerminalBeforeCancel(Order $order, ?int $userId, string $reason, ?bool $supplyKeptOnCancel = null): bool
    {
        $open = $order->payments()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->whereIn('terminal_status', KioskOrderService::OPEN_CHARGE_STATES)
            ->get();

        if ($open->isNotEmpty()) {
            $terminalService = app(CardTerminalPaymentService::class);

            $open->whereIn('terminal_status', ['sending', 'sent', 'queued', Payment::TERMINAL_RECEIVED])
                ->filter(fn (Payment $payment) => $terminalService->removalReachesTerminal($payment))
                ->each(fn (Payment $payment) => $terminalService->requestCancel($payment));

            throw new RuntimeException('Há uma cobrança em aberto na maquininha. Cancele primeiro na própria máquina e tente de novo em alguns segundos. Se ela não avisar, o gerente confirma em Financeiro › Conciliar maquininha.');
        }

        $charged = $order->payments()->where('payment_gateway', 'connecttef')->where('status', 'paid')->get();

        if ($charged->isEmpty()) {
            return false;
        }

        if ($order->heldByTerminalAmount()) {
            throw new RuntimeException('A maquininha aprovou um valor diferente neste pedido. Resolva em Financeiro › Conciliar maquininha.');
        }

        $refunds = PaymentRefund::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->whereIn('payment_id', $charged->pluck('id'))
            ->get();

        if ($refunds->contains(fn (PaymentRefund $refund) => in_array($refund->status, ['requested', 'in_progress'], true))) {
            throw new RuntimeException('Já há um estorno aguardando a maquininha neste pedido. Ele é cancelado quando a máquina confirmar.');
        }

        // A máquina pode responder "falhou" mesmo tendo devolvido: reenviar sozinho arrisca devolver em dobro.
        if ($refunds->isNotEmpty()) {
            throw new RuntimeException('O último estorno não foi confirmado. Confira na maquininha (comprovante de estorno ou histórico de vendas) e use Iniciar Reembolso na página do pedido: offline se o valor já saiu, na maquininha para tentar de novo.');
        }

        // Guarda a escolha de insumos ("Já foi produzido?") agora para que RefundService::markSucceeded
        // respeite exatamente o que o operador escolheu quando a maquininha confirmar o estorno.
        if ($supplyKeptOnCancel !== null) {
            $order->update(['supply_kept_on_cancel' => $supplyKeptOnCancel]);
        }

        $this->recordStatusHistory($order, $userId, $order->status, $order->status, $reason, [
            'source' => 'admin_cancel_awaiting_terminal',
        ]);

        foreach ($order->payments()->where('status', 'paid')->whereNotIn('payment_gateway', Payment::OFFLINE_GATEWAYS)->get() as $payment) {
            app(RefundServiceInterface::class)->initiateRefund($order, $payment, (float) $payment->amount, 'admin', $userId, 'admin_cancel');
        }

        Log::channel('orders')->info('Cancelamento aguardando estorno da maquininha', [
            'order_id' => $order->id,
            'admin_id' => $userId,
        ]);

        return true;
    }

    /**
     * Cancelamento automático (PIX expirado, cobrança que não saiu, cartão recusado no webhook,
     * cliente trocando a forma de pagamento no chat). Só cancela pedido que ainda espera
     * pagamento (pending/awaiting_payment) e sem pagamento confirmado: pedido pago só sai pelo
     * cancelamento do admin, com estorno. Com lock no pedido, numa transação: muda o status,
     * devolve o estoque e grava o histórico. O uso do cupom volta junto (Coupon::countedUsages
     * ignora pedido cancelado). Dispara OrderStatusUpdated (painel, chat e WhatsApp).
     *
     * @return bool true quando esta chamada cancelou o pedido; false se ele já tinha saído do fluxo
     */
    public function cancelBySystem(Order $order, string $reason, string $source): bool
    {
        $cancelled = DB::transaction(function () use ($order, $reason, $source) {
            // Jobs e webhooks rodam sem empresa no contexto: o pedido vem pelo id já resolvido.
            $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->first();

            if (! $locked || ! in_array($locked->status, ['pending', 'awaiting_payment'], true)) {
                return false;
            }

            if ($locked->payments()->where('status', 'paid')->exists()) {
                return false;
            }

            $previousStatus = $locked->status;

            $locked->update([
                'status' => 'cancelled',
                'cancellation_reason' => $reason,
                'cancelled_at' => now(),
            ]);

            app(StockService::class)->restoreForOrder($locked);

            $this->recordStatusHistory($locked, null, $previousStatus, 'cancelled', $reason, [
                'source' => $source,
            ]);

            return true;
        });

        if (! $cancelled) {
            Log::channel('orders')->info('Cancelamento automático ignorado: pedido fora do fluxo de cobrança', [
                'order_id' => $order->id,
                'source' => $source,
            ]);

            return false;
        }

        $order->refresh();

        Log::channel('orders')->info('Pedido cancelado pelo sistema', [
            'order_id' => $order->id,
            'source' => $source,
        ]);

        \App\Events\OrderStatusUpdated::dispatch($order);

        return true;
    }

    public function cancelUnacceptedChat(Order $order): bool
    {
        $cancelled = DB::transaction(function () use ($order) {
            $locked = Order::withoutGlobalScopes()->where('company_id', $order->company_id)->whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || ! OrderChannel::isDirectValue($locked->channel) || $locked->order_type === 'pdv' || $locked->chat_accepted_at
                || ! $locked->chat_acceptance_expires_at || $locked->chat_acceptance_expires_at->isFuture()
                || ! in_array($locked->status, ['pending', 'awaiting_payment', 'paid', 'scheduled'], true)
                || ! Company::whereKey($locked->company_id)->where('chat_acceptance_timeout_minutes', '>', 0)->exists()) {
                return false;
            }
            $previous = $locked->status;
            $reason = 'A loja não aceitou o pedido dentro do prazo. O pedido foi cancelado automaticamente.';
            $locked->update(['status' => 'cancelled', 'cancellation_reason' => $reason, 'cancelled_at' => now()]);
            app(StockService::class)->restoreForOrder($locked);
            $this->recordStatusHistory($locked, null, $previous, 'cancelled', $reason, ['source' => 'chat_acceptance_timeout']);
            foreach ($locked->payments()->where('status', 'paid')->whereNotIn('payment_gateway', Payment::OFFLINE_GATEWAYS)->get() as $payment) {
                app(RefundServiceInterface::class)->initiateRefund($locked, $payment, (float) $payment->amount, 'system', null, 'chat_acceptance_timeout');
            }

            return true;
        });
        if ($cancelled) {
            \App\Events\OrderStatusUpdated::dispatch($order->fresh());
        }

        return $cancelled;
    }

    /**
     * Pagamento confirmado pelo gateway (webhook, polling ou cartão) para pedido já cancelado ou
     * estornado — ex.: PIX copiado antes do cancelamento e pago depois. O pedido não reabre
     * (estoque já devolvido, cliente já viu "cancelado"): quem chama registra o pagamento como
     * recebido (carteira/transação, como qualquer pagamento) e aqui sai o estorno pelo mesmo
     * caminho do cancelamento do admin, com alerta crítico só com ids.
     */
    public function refundPaymentForClosedOrder(Order $order, \App\Models\Payment $payment, string $source): void
    {
        Log::channel('discord')->critical('Pagamento confirmado para pedido já cancelado — estorno automático iniciado', [
            'type' => 'payments',
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'company_id' => $order->company_id,
            'order_status' => $order->status,
            'amount' => (float) $payment->amount,
            'source' => $source,
        ]);

        app(RefundServiceInterface::class)->initiateRefund(
            $order,
            $payment,
            (float) $payment->amount,
            'system',
            null,
            'payment_after_cancel',
        );
    }

    /**
     * Registra uma entrada no histórico de auditoria do pedido (quem fez o quê e quando).
     * Visível apenas ao admin da empresa — ver `Order::statusHistories()`.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordStatusHistory(
        Order $order,
        ?int $userId,
        ?string $fromStatus,
        string $toStatus,
        ?string $reason = null,
        array $metadata = [],
    ): void {
        OrderStatusHistory::create([
            'company_id' => $order->company_id,
            'order_id' => $order->id,
            'user_id' => $userId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'reason' => $reason,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Monta o resumo textual do pedido usando os valores reais do banco de dados.
     */
    public function buildOrderSummaryFromOrder(Order $order): string
    {
        $order->loadMissing('items');

        $lines = ["Pedido {$order->order_number} recebido! Aqui está o resumo:"];

        foreach ($order->items as $item) {
            $lines[] = "• {$item->quantity}x {$item->product_name} — R$ ".number_format($item->subtotal, 2, ',', '.');
        }

        if ($order->order_type === 'delivery') {
            $lines[] = "\nSubtotal: R$ ".number_format($order->subtotal, 2, ',', '.');
            if ($order->delivery_fee > 0) {
                $lines[] = 'Frete: R$ '.number_format($order->delivery_fee, 2, ',', '.');
            } else {
                $lines[] = 'Frete: Grátis';
            }
        }

        if ($order->discount > 0) {
            $lines[] = 'Desconto: -R$ '.number_format($order->discount, 2, ',', '.');
        }

        $lines[] = 'Total: R$ '.number_format($order->total, 2, ',', '.');

        return implode("\n", $lines);
    }
}
