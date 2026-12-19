<?php

namespace App\Services\ExternalApi;

use App\Contracts\OrderServiceInterface;
use App\Enums\OrderChannel;
use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Exceptions\CheckoutPriceChanged;
use App\Exceptions\CouponException;
use App\Exceptions\ExternalApiException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\OrderPlacementException;
use App\Models\Branch;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Services\Order\CartOptionPricing;
use App\Services\Order\CouponService;
use App\Services\Order\OrderService;
use App\Services\Payment\PaymentOrchestrator;
use App\Services\Payment\PaymentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use App\Support\Catalog\PriceContext;

/**
 * Cotação e pedido do sistema externo de WhatsApp. A cotação e a criação passam pela mesma
 * avaliação (loja, itens, entrega, cupom, pagamento), e o pedido é criado por
 * OrderService::createOrder no canal `whatsapp`: preço, estoque e cupom sempre do servidor, com o
 * mesmo aceite, alarme, expiração e estorno do chat.
 */
class ApiCheckoutService
{
    /** Forma da API → [forma do pedido, paga na entrega]. */
    public const METHODS = [
        'cash' => ['CASH', true],
        'card_on_receipt' => ['CARD', true],
        'pix_on_receipt' => ['PIX', true],
        'pix_online' => ['PIX', false],
    ];

    public function __construct(
        private ApiContext $context,
        private ApiStore $store,
        private ApiCartMapper $mapper,
        private ApiCatalog $catalog,
        private CartOptionPricing $pricing,
        private CouponService $coupons,
    ) {}

    /**
     * Cotação: mesmas checagens da criação, sem gravar nada.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function quote(Branch $branch, array $input): array
    {
        return $this->evaluate($branch, $input)['quote'];
    }

    /**
     * Valida um cupom contra o carrinho (POST /coupons/validate e ferramenta MCP): mesma conta da
     * cotação e do pedido. Aceita `code` ou `coupon_code`, para reusar o corpo do pedido.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function couponCheck(array $raw): array
    {
        $code = $raw['code'] ?? $raw['coupon_code'] ?? null;
        validator(
            ['code' => $code, 'branch_id' => $raw['branch_id'] ?? null],
            ['code' => ['required', 'string', 'max:50'], 'branch_id' => ['required', 'integer']],
        )->validate();

        unset($raw['code']);
        $input = ApiOrderInput::validate([...$raw, 'coupon_code' => $code, 'order_type' => $raw['order_type'] ?? 'pickup'], forOrder: false);
        $quote = $this->quote($this->context->branch($input['branch_id']), $input);

        return [
            'code' => strtoupper(trim((string) $code)),
            'valid' => (bool) ($quote['coupon']['valid'] ?? false),
            'message' => $quote['coupon']['message'] ?? null,
            'type' => $quote['coupon']['type'] ?? null,
            'discount' => $quote['coupon']['discount'] ?? 0.0,
            'free_product' => $quote['coupon']['free_product'] ?? null,
            'subtotal' => $quote['subtotal'],
            'total' => $quote['total'],
            'quote' => $quote,
        ];
    }

    /**
     * Cria o pedido. Repetir a mesma Idempotency-Key devolve o pedido já criado (created=false).
     *
     * @param  array<string, mixed>  $input
     * @return array{order: Order, created: bool}
     */
    public function place(Branch $branch, array $input, string $idempotencyKey): array
    {
        $company = $this->context->company();
        $checkoutKey = self::checkoutKey($company->id, $idempotencyKey);

        return Cache::lock('api-checkout:'.$checkoutKey, 30)->block(10, function () use ($branch, $input, $checkoutKey, $company) {
            $existing = Order::withoutGlobalScopes()->where('company_id', $company->id)->where('checkout_key', $checkoutKey)->first();
            if ($existing) {
                return ['order' => $existing, 'created' => false];
            }

            $evaluation = $this->evaluate($branch, $input);
            $quote = $evaluation['quote'];

            if ($quote['errors'] !== []) {
                $first = $quote['errors'][0];

                throw new ExternalApiException($first['code'], $first['message'], 422, ['errors' => $quote['errors'], 'quote' => $quote]);
            }

            if (isset($input['expected_total']) && abs(round((float) $input['expected_total'], 2) - $quote['total']) >= 0.01) {
                throw new ExternalApiException('price_changed', 'O valor do pedido mudou. Confira a cotação atualizada e confirme com o cliente.', 409, ['quote' => $quote]);
            }

            $order = $this->create($branch, $input, $evaluation, $checkoutKey);

            if ($quote['payment_method'] === 'pix_online') {
                $this->startPix($order);
            }

            return ['order' => $order->fresh(), 'created' => true];
        });
    }

    /** Pix novo para pedido Pix online com a cobrança vencida; com a cobrança ainda válida, devolve a mesma. */
    public function regeneratePix(Order $order): Order
    {
        if ($order->payment_on_delivery || strtolower((string) $order->payment_method) !== 'pix') {
            throw new ExternalApiException('pix_not_applicable', 'Este pedido não é pago por Pix online.', 409);
        }
        if (! in_array($order->status, ['pending', 'awaiting_payment'], true) || $order->payments()->where('status', 'paid')->exists()) {
            throw new ExternalApiException('order_not_awaiting_payment', 'Este pedido não está mais aguardando pagamento.', 409);
        }

        $current = $order->payments()->reorder('id', 'desc')->first();
        $expired = ! $current || $current->status === 'expired' || ($current->status === 'pending' && $current->expires_at?->isPast());

        if ($current && $current->status === 'pending' && $current->expires_at?->isPast()) {
            $expired = app(PaymentService::class)->expireCurrentCharge($order);
        }

        if ($expired) {
            $this->startPix($order);
        }

        return $order->fresh();
    }

    /** Cancelamento pedido pelo cliente, só antes do aceite da loja. */
    public function cancel(Order $order, ?string $reason): Order
    {
        try {
            app(OrderService::class)->cancelOrderByIntegration($order, $reason ? mb_substr($reason, 0, 255) : null);
        } catch (RuntimeException $e) {
            throw new ExternalApiException('order_not_cancellable', $e->getMessage(), 409, previous: $e);
        }

        $order = $order->fresh();
        OrderStatusUpdated::dispatch($order);

        Log::channel('external_api')->info('Pedido cancelado pela API', ['order_id' => $order->id, 'company_id' => $order->company_id]);

        return $order;
    }

    public static function checkoutKey(int $companyId, string $idempotencyKey): string
    {
        // checkout_key tem 64 caracteres e é único na tabela: hash por empresa, nunca a chave crua.
        return 'api_'.substr(hash('sha256', $companyId.':'.$idempotencyKey), 0, 60);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{quote: array<string, mixed>, cart: array<string, mixed>, coupon: ?Coupon, scheduled_at: ?Carbon, delivery_fee: float, address: ?array<string, mixed>}
     */
    private function evaluate(Branch $branch, array $input): array
    {
        // Cotação e criação com o preço do canal WhatsApp (M-Card-2), igual ao que OrderService grava.
        return PriceContext::using('whatsapp', (int) $branch->id, fn () => $this->evaluateInPriceContext($branch, $input));
    }

    private function evaluateInPriceContext(Branch $branch, array $input): array
    {
        $company = $this->context->company();
        $errors = [];
        $orderType = (string) ($input['order_type'] ?? 'delivery');
        $method = $input['payment']['method'] ?? null;
        $phone = preg_replace('/\D/', '', (string) ($input['customer']['phone'] ?? ''));
        $scheduledAt = filled($input['scheduled_at'] ?? null) ? Carbon::parse($input['scheduled_at'])->setTimezone(config('app.timezone')) : null;

        if (! $company->acceptsDirectOrders() || ! $branch->canReceiveChatOrders($company)) {
            $errors[] = ['code' => 'store_unavailable', 'message' => 'No momento esta loja não está aceitando pedidos.'];
        } elseif ($scheduledAt !== null) {
            if ($refusal = $this->scheduleRefusal($branch, $scheduledAt)) {
                $errors[] = ['code' => 'schedule_invalid', 'message' => $refusal];
            }
        } elseif ($branch->isPaused()) {
            $errors[] = ['code' => 'branch_paused', 'message' => "A filial {$branch->name} está temporariamente fechada."];
        } elseif (! $branch->isOpenNow()) {
            $errors[] = ['code' => 'branch_closed', 'message' => "A filial {$branch->name} está fechada no momento."];
        }

        if ($orderType === 'delivery' && ! $branch->canDeliver()) {
            $errors[] = ['code' => 'delivery_unavailable', 'message' => "A filial {$branch->name} não está fazendo entregas."];
        }
        if ($method !== null && ! in_array($method, $this->store->methodsFor($branch, $orderType), true)) {
            $errors[] = ['code' => 'payment_method_unavailable', 'message' => 'Esta forma de pagamento não está disponível para esta modalidade na filial.'];
        }
        if ($method === 'pix_online' && array_key_exists('customer', $input) && blank($input['customer']['tax_id'] ?? null)) {
            $errors[] = ['code' => 'tax_id_required', 'message' => 'Informe o CPF do cliente para gerar o Pix online.'];
        }

        // Itens: preço do banco, disponibilidade e estoque da filial, opções pela regra do chat.
        $mapped = $this->mapper->map((array) ($input['items'] ?? []));
        array_push($errors, ...$mapped['errors']);
        $cart = $mapped['cart'];
        $pivots = $this->catalog->pivots($branch, $mapped['products']->keys()->all());
        $requested = [];
        foreach ($cart as $item) {
            $requested[$item['product_id']] = ($requested[$item['product_id']] ?? 0) + $item['qty'];
        }

        $lines = [];
        $subtotal = 0.0;
        foreach ($cart as $key => $item) {
            $index = (int) substr((string) $key, strrpos((string) $key, '_') + 1);
            /** @var Product $product */
            $product = $mapped['products'][$item['product_id']];
            $availability = $this->catalog->availabilityPayload($pivots[$product->id] ?? null);

            if (! $availability['available']) {
                $errors[] = ['code' => 'product_unavailable', 'message' => "\"{$product->name}\" não está disponível nesta filial agora.", 'item_index' => $index, 'product_id' => $product->id];
            } elseif ($availability['track_stock'] && $availability['quantity'] < $requested[$product->id]) {
                $errors[] = ['code' => 'insufficient_stock', 'message' => "Estoque insuficiente de \"{$product->name}\": disponível {$availability['quantity']}.", 'item_index' => $index, 'product_id' => $product->id, 'available' => $availability['quantity']];
            }

            try {
                $resolved = $this->pricing->resolve($product, $item);
                $this->pricing->assertRequiredGroupsSelected($product, $resolved['options']);
            } catch (OrderPlacementException $e) {
                $errors[] = ['code' => 'invalid_options', 'message' => $e->getMessage(), 'item_index' => $index, 'product_id' => $product->id];

                continue;
            }

            $unit = round((float) $product->effective_price + (float) $resolved['extra'], 2);
            if ($unit <= 0) {
                $errors[] = ['code' => 'invalid_options', 'message' => "\"{$product->name}\" está sem preço: escolha as opções do produto.", 'item_index' => $index, 'product_id' => $product->id];
            }

            $lineTotal = round($unit * $item['qty'], 2);
            $subtotal += $lineTotal;
            $lines[] = [
                'item_index' => $index,
                'product_id' => $product->id,
                'name' => $product->name,
                'quantity' => $item['qty'],
                'base_price' => round((float) $product->effective_price, 2),
                'options_price' => round((float) $resolved['extra'], 2),
                'unit_price' => $unit,
                'subtotal' => $lineTotal,
                'notes' => $item['notes'] ?? null,
                'options' => collect($resolved['options'])->flatMap(fn ($group, $groupId) => collect($group['selections'] ?? [])->map(fn ($sel, $optionId) => [
                    'group_id' => (int) $groupId,
                    'group_name' => $group['group_name'] ?? null,
                    'option_id' => (int) $optionId,
                    'name' => $sel['name'] ?? null,
                    'quantity' => (int) $sel['qty'],
                    'unit_price' => round((float) ($sel['additional_price'] ?? 0), 2),
                ])->values())->values()->all(),
            ];
        }
        $subtotal = round($subtotal, 2);

        // Entrega
        $deliveryFee = 0.0;
        $delivery = null;
        $address = $orderType === 'delivery' ? (array) ($input['address'] ?? []) : null;
        if ($orderType === 'delivery' && $branch->canDeliver()) {
            if (blank($address['street'] ?? null) || blank($address['neighborhood'] ?? null)) {
                $errors[] = ['code' => 'address_required', 'message' => 'Informe o endereço de entrega (rua, número, bairro, cidade e CEP).'];
            } else {
                $delivery = $this->store->deliveryFee($branch, $address, $subtotal);
                if ($delivery['error']) {
                    $errors[] = $delivery['error'];
                } else {
                    $deliveryFee = $delivery['fee'];
                    $address['latitude'] = $delivery['latitude'];
                    $address['longitude'] = $delivery['longitude'];
                }
            }
        }

        // Cupom: mesma validação do chat; o pedido revalida e trava dentro da transação.
        $coupon = null;
        $couponPayload = null;
        $discount = 0.0;
        $shownFee = $deliveryFee;
        if (filled($input['coupon_code'] ?? null)) {
            $code = strtoupper(trim((string) $input['coupon_code']));
            try {
                $coupon = $this->coupons->validate($code, null, $cart, $subtotal, $phone !== '' ? $phone : null, deferBuyerCheck: $phone === '', fresh: true);
                if ($method !== null && ! $coupon->allowsPaymentMethod(self::METHODS[$method][0] ?? '')) {
                    throw new CouponException('Este cupom é válido apenas para pagamento via '.$coupon->paymentMethodLabel().'.');
                }

                $discount = $coupon->type === 'free_product' ? 0.0 : $this->coupons->calculateDiscount($coupon, $cart, $subtotal, $deliveryFee);
                if ($coupon->type === 'free_delivery') {
                    $shownFee = 0.0;
                    $discount = 0.0;
                }

                $couponPayload = [
                    'code' => $coupon->code,
                    'valid' => true,
                    'type' => $coupon->type,
                    'discount' => round($coupon->type === 'free_delivery' ? $deliveryFee : $discount, 2),
                    'free_product' => $coupon->type === 'free_product' && $coupon->freeProduct
                        ? ['id' => $coupon->freeProduct->id, 'name' => $coupon->freeProduct->name] : null,
                    'message' => null,
                ];
            } catch (CouponException $e) {
                $coupon = null;
                $couponPayload = ['code' => $code, 'valid' => false, 'type' => null, 'discount' => 0.0, 'free_product' => null, 'message' => $e->getMessage()];
                $errors[] = ['code' => 'coupon_invalid', 'message' => $e->getMessage()];
            }
        }

        $total = round(max(0, $subtotal + $shownFee - $discount), 2);

        // Troco: mesma régua do chat (valor >= total e não absurdo).
        $changeFor = isset($input['payment']['change_for']) && $input['payment']['change_for'] !== null ? round((float) $input['payment']['change_for'], 2) : null;
        if ($method === 'cash' && $changeFor !== null && $errors === []) {
            if ($changeFor < $total) {
                $errors[] = ['code' => 'invalid_change', 'message' => 'O troco precisa ser para um valor igual ou maior que o total (R$ '.number_format($total, 2, ',', '.').').'];
            } elseif ($changeFor > max($total * 2, $total + 200)) {
                $errors[] = ['code' => 'invalid_change', 'message' => 'Confira o valor do troco: parece alto demais para este pedido.'];
            }
        }

        if ($lines === [] && $mapped['errors'] === [] && $errors === []) {
            $errors[] = ['code' => 'empty_cart', 'message' => 'Adicione pelo menos um item.'];
        }

        return [
            'quote' => [
                'branch_id' => $branch->id,
                'order_type' => $orderType,
                'scheduled_at' => $scheduledAt?->toIso8601String(),
                'payment_method' => $method,
                'items' => $lines,
                'subtotal' => $subtotal,
                'delivery' => $orderType === 'delivery' ? [
                    'available' => $delivery !== null && $delivery['error'] === null,
                    'fee' => round($shownFee, 2),
                    'free' => (bool) ($delivery['free'] ?? false) || ($coupon?->type === 'free_delivery'),
                ] : null,
                'delivery_fee' => round($shownFee, 2),
                'coupon' => $couponPayload,
                'discount' => round($discount, 2),
                'total' => $total,
                'change_for' => $method === 'cash' ? $changeFor : null,
                'valid' => $errors === [],
                'errors' => array_values($errors),
            ],
            'cart' => $cart,
            'coupon' => $coupon,
            'scheduled_at' => $scheduledAt,
            'delivery_fee' => $deliveryFee,
            'address' => $address,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $evaluation
     */
    private function create(Branch $branch, array $input, array $evaluation, string $checkoutKey): Order
    {
        $quote = $evaluation['quote'];
        [$method, $onDelivery] = self::METHODS[$quote['payment_method']];
        $status = $onDelivery ? ($evaluation['scheduled_at'] ? 'scheduled' : 'awaiting_payment') : 'pending';
        $address = (array) ($evaluation['address'] ?? []);
        $customer = (array) $input['customer'];
        $notes = trim((string) ($input['notes'] ?? ''));
        if ($quote['change_for'] !== null) {
            $line = 'Troco para R$ '.number_format($quote['change_for'], 2, ',', '.');
            $notes = $notes === '' ? $line : "{$notes}\n{$line}";
        }

        try {
            $order = app(OrderServiceInterface::class)->createOrder(
                customerId: null,
                branchId: $branch->id,
                cart: $evaluation['cart'],
                notes: mb_substr($notes, 0, 600),
                paymentMethod: $method,
                orderType: $quote['order_type'],
                status: $status,
                deliveryFee: $evaluation['delivery_fee'],
                coupon: $evaluation['coupon'],
                scheduledAt: $evaluation['scheduled_at'],
                channel: OrderChannel::WhatsApp->value,
                externalOrderId: filled($input['external_id'] ?? null) ? mb_substr((string) $input['external_id'], 0, 100) : null,
                externalMetadata: array_filter([
                    'source' => 'external_api',
                    'credential_id' => $this->context->credential()->id,
                    'change_for' => $quote['change_for'],
                ], fn ($value) => $value !== null),
                buyerData: [
                    'name' => trim((string) $customer['name']),
                    'phone' => preg_replace('/\D/', '', (string) $customer['phone']),
                    'email' => $customer['email'] ?? null,
                    'tax_id' => preg_replace('/\D/', '', (string) ($customer['tax_id'] ?? '')),
                    // O telefone é o da conversa de WhatsApp: o sistema externo já fala com esse número.
                    'phone_verified' => true,
                    // Quem avisa o cliente é o sistema externo (webhook), não o número da loja.
                    'whatsapp_opt_in' => false,
                    'address' => $quote['order_type'] === 'delivery' ? ($address['street'] ?? null) : null,
                    'number' => $address['number'] ?? null,
                    'complement' => $address['complement'] ?? null,
                    'neighborhood' => $address['neighborhood'] ?? null,
                    'city' => $address['city'] ?? null,
                    'state' => $address['state'] ?? null,
                    'cep' => isset($address['cep']) ? preg_replace('/\D/', '', (string) $address['cep']) : null,
                    'latitude' => $address['latitude'] ?? null,
                    'longitude' => $address['longitude'] ?? null,
                ],
                checkoutKey: $checkoutKey,
                paymentOnDelivery: $onDelivery,
                expectedTotal: $quote['total'],
            );
        } catch (CheckoutPriceChanged $e) {
            throw new ExternalApiException('price_changed', 'O valor do pedido mudou. Confira a cotação atualizada e confirme com o cliente.', 409, ['quote' => $this->quote($branch, $input)], $e);
        } catch (InsufficientStockException $e) {
            throw new ExternalApiException('insufficient_stock', $e->getMessage(), 422, ['product_id' => $e->product->id, 'available' => $e->available], $e);
        } catch (CouponException $e) {
            throw new ExternalApiException('coupon_invalid', $e->getMessage(), 422, previous: $e);
        } catch (OrderPlacementException|RuntimeException $e) {
            throw new ExternalApiException('order_rejected', $e->getMessage(), 422, previous: $e);
        }

        Log::channel('external_api')->info('Pedido criado pela API', [
            'order_id' => $order->id,
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'credential_id' => $this->context->credential()->id,
            'payment_method' => $quote['payment_method'],
            'status' => $status,
        ]);

        NewOrderPlaced::dispatch($order->load('customer'));

        return $order;
    }

    /** Pix síncrono, como no totem: sem QR não há venda, o pedido é cancelado e o estoque volta. */
    private function startPix(Order $order): void
    {
        try {
            app(PaymentOrchestrator::class)->processPix($order, $order->customer, $order->company);
        } catch (\Throwable $e) {
            app(OrderService::class)->cancelBySystem($order, 'API: falha ao gerar o Pix', 'api_pix_failed');

            Log::channel('external_api')->warning('Falha ao gerar Pix pela API', ['order_id' => $order->id, 'exception' => $e::class]);

            throw new ExternalApiException('pix_unavailable', 'Não foi possível gerar o Pix agora. O pedido foi cancelado; tente de novo ou use outra forma de pagamento.', 502, ['order_id' => $order->id], $e);
        }
    }

    private function scheduleRefusal(Branch $branch, Carbon $scheduled): ?string
    {
        $company = $this->context->company();
        $minimum = (int) ($company->schedule_min_advance_minutes ?? 60);
        $day = (int) $scheduled->format('w');

        return match (true) {
            ! $company->schedulingEnabled() => 'O agendamento não está disponível nesta loja.',
            $scheduled->lt(now(config('app.timezone'))->addMinutes($minimum)) => "Agende com pelo menos {$minimum} minutos de antecedência.",
            $branch->available_days !== null && ! in_array($day, $branch->available_days) => 'A filial não atende no dia selecionado.',
            ! $branch->isWithinSchedulingSlot($day, $scheduled->format('H:i')) => 'Não há agendamento disponível nesse horário.',
            $branch->isPaused($scheduled) => 'A filial estará fechada nesse período.',
            default => null,
        };
    }
}
