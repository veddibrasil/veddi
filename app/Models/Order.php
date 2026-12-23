<?php

namespace App\Models;

use App\Enums\OrderChannel;
use App\Models\Concerns\BelongsToCompany;
use App\Services\Kiosk\PickupCodeGenerator;
use App\Support\Food99\Food99OrderDetails;
use App\Support\Ifood\IfoodOrderDetails;
use App\Support\Keeta\KeetaOrderDetails;
use App\Support\Marketplace\MarketplaceOrderDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Cache;

class Order extends Model
{
    use \App\Models\Concerns\HasChatAcceptance;
    use \App\Models\Concerns\HasOrderAcceptance;
    use BelongsToCompany;

    /** Pedido já pago e não cancelado/reembolsado — só esses podem ter nota fiscal emitida. */
    public const FISCAL_ISSUABLE_STATUSES = ['paid', 'preparing', 'ready', 'out_for_delivery', 'delivered'];

    protected $fillable = [
        'checkout_session_hash',
        'fiscal_recipient',
        'fiscal_document_preference',
        'fiscal_error',
        'fiscal_auto_attempted_at',
        'fiscal_auto_skip',
        'checkout_key', 'buyer_data', 'company_id', 'order_number', 'customer_id', 'branch_id', 'subtotal', 'delivery_fee', 'total',
        'status', 'notes', 'scheduled_at', 'payment_method', 'payment_on_delivery', 'order_type', 'delivery_type', 'coupon_id', 'discount', 'fee', 'net_value',
        'channel', 'external_order_id', 'external_metadata',
        'delivery_address_id',
        'cash_received', 'cash_change',
        'manual_discount', 'service_fee', 'couvert_fee',
        'pdv_cash_session_id',
        'kiosk_id',
        'consumption',
        'pickup_code',
        'pickup_date',
        'kiosk_released_at',
        'kiosk_ticket_status',
        'kiosk_ticket_ref',
        'attendant_id',
        'staff_user_id',
        'staff_settled_at',
        'table_label',
        'is_open_tab',
        'restaurant_table_id',
        'pdv_table_settlement_id',
        'cancellation_reason',
        'cancelled_by',
        'cancelled_at',
        'supply_rules_applied_at',
        'supply_kept_on_cancel',
        'production_sent_at',
        'preparing_started_at',
        'ready_at',
        'dispatched_at',
        'delivered_at',
        'estimated_ready_at',
        'estimated_delivery_at',
        'bill_requested_at',
    ];

    protected $hidden = ['checkout_session_hash'];

    protected $casts = [
        'chat_acceptance_expires_at' => 'datetime',
        'chat_accepted_at' => 'datetime',
        'fiscal_recipient' => 'array',
        'fiscal_auto_attempted_at' => 'datetime',
        'fiscal_auto_skip' => 'boolean',
        'delivered_email_sent_at' => 'datetime',
        'confirmation_email_sent_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'is_open_tab' => 'boolean',
        'payment_on_delivery' => 'boolean',
        'external_metadata' => 'array',
        'cancelled_at' => 'datetime',
        'staff_settled_at' => 'datetime',
        'buyer_data' => 'array',
        'pickup_date' => 'date',
        'kiosk_released_at' => 'datetime',
        'supply_rules_applied_at' => 'datetime',
        'production_sent_at' => 'datetime',
        'preparing_started_at' => 'datetime',
        'ready_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'delivered_at' => 'datetime',
        'estimated_ready_at' => 'datetime',
        'estimated_delivery_at' => 'datetime',
        'bill_requested_at' => 'datetime',
        'supply_kept_on_cancel' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            $order->order_number = static::generateOrderNumber($order->branch_id);
            if ($order->fiscal_recipient === null) {
                $customer = Customer::withoutGlobalScopes()->where('company_id', $order->company_id)->find($order->customer_id);
                $order->fiscal_recipient = \App\Services\Fiscal\FiscalRecipient::fromCustomer($customer);
            }
        });

        static::saved(function (Order $order) {
            if (! $order->wasRecentlyCreated && ! $order->wasChanged('status')) {
                return;
            }

            $reference = $order->created_at ?? now();
            $key = "{$order->company_id}:{$reference->year}-{$reference->month}";

            Cache::forget("order_count:active:company:{$key}");
            Cache::forget("order_count:confirmed:company:{$key}");
        });

        static::saving(function (Order $order) {
            \App\Services\Order\PrepTimeEstimator::applyStatusTimestamps($order);

            if ($order->pendingDeliveryAddressData === []) {
                return;
            }

            $hasAny = collect($order->pendingDeliveryAddressData)
                ->filter(fn ($v) => $v !== null && trim((string) $v) !== '')
                ->isNotEmpty();

            if (! $hasAny) {
                $order->pendingDeliveryAddressData = [];

                return;
            }

            $address = $order->delivery_address_id ? Address::find($order->delivery_address_id) : null;
            if (! $address) {
                $address = new Address;
            }

            $address->fill($order->pendingDeliveryAddressData);
            $address->save();

            $order->delivery_address_id = $address->id;
            $order->pendingDeliveryAddressData = [];
        });

        static::deleting(function (Order $order) {
            if (! $order->delivery_address_id) {
                return;
            }

            $address = Address::find($order->delivery_address_id);
            $address?->delete();
        });
    }

    /**
     * Pending delivery address snapshot values set via mutators.
     *
     * @var array<string, mixed>
     */
    protected array $pendingDeliveryAddressData = [];

    /**
     * Número do pedido: PREFIXO-ANO-sequência. O prefixo é o da filial (order_prefix) quando ela
     * tem um; senão, o da empresa. A sequência é única por empresa, então o número nunca repete.
     */
    private static function generateOrderNumber(?int $branchId = null): string
    {
        $year = now()->year;

        if (! app()->bound('current.company')) {
            return sprintf('ORD-%d-%s', $year, str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT));
        }

        $company = Company::lockForUpdate()->find(app('current.company')->id);
        $company->increment('order_sequence');

        // withoutGlobalScopes com company_id explícito: a filial pode vir de fora do tenant atual (ex.: webhook).
        $branchPrefix = $branchId
            ? Branch::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($branchId)->value('order_prefix')
            : null;

        return sprintf('%s-%d-%s', $branchPrefix ?: $company->order_prefix, $year, str_pad((string) $company->order_sequence, 4, '0', STR_PAD_LEFT));
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Immutable checkout contact; legacy orders still use their customer relation. */
    public function getCustomerAttribute(): ?Customer
    {
        if ($this->buyer_data === null) {
            return $this->getRelationValue('customer');
        }

        $data = $this->buyer_data;
        $customer = new Customer;
        $customer->setRawAttributes(collect($data)->only(['name', 'phone', 'email', 'tax_id'])->all());
        $customer->company_id = $this->company_id;
        if (($data['whatsapp_opt_in'] ?? false) && ($data['phone_verified'] ?? false)) {
            $customer->whatsapp_opt_in_at = $this->created_at;
        }
        $customer->setRelation('addressRecord', new Address([
            'line1' => $data['address'] ?? null,
            ...collect($data)->only(['number', 'complement', 'neighborhood', 'city', 'state', 'cep', 'latitude', 'longitude'])->all(),
        ]));

        return $customer;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    /** Todas as pernas de pagamento do pedido — normal (1 registro) ou split (2+). */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    public function pdvCashSession(): BelongsTo
    {
        return $this->belongsTo(PdvCashSession::class, 'pdv_cash_session_id');
    }

    /** Usuário que lançou o pedido/comanda no PDV (atendente). Null para pedidos vindos do chat público. */
    public function attendant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'attendant_id');
    }

    /** Usuário que cancelou o pedido (operador do cancelamento), quando cancelado pelo admin/staff. */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** Histórico completo de mudanças de status do pedido — auditoria visível apenas ao admin. */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function deliveryAddressRecord(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'delivery_address_id');
    }

    public function restaurantTable(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class);
    }

    // --- Virtual accessors/mutators for delivery snapshot fields ---

    public function getDeliveryAddressAttribute(): ?string
    {
        return $this->deliveryAddressRecord?->line1;
    }

    public function setDeliveryAddressAttribute($value): void
    {
        $this->pendingDeliveryAddressData['line1'] = $value;
    }

    public function getDeliveryNumberAttribute(): ?string
    {
        return $this->deliveryAddressRecord?->number;
    }

    public function setDeliveryNumberAttribute($value): void
    {
        $this->pendingDeliveryAddressData['number'] = $value;
    }

    public function getDeliveryComplementAttribute(): ?string
    {
        return $this->deliveryAddressRecord?->complement;
    }

    public function setDeliveryComplementAttribute($value): void
    {
        $this->pendingDeliveryAddressData['complement'] = $value;
    }

    public function getDeliveryNeighborhoodAttribute(): ?string
    {
        return $this->deliveryAddressRecord?->neighborhood;
    }

    public function setDeliveryNeighborhoodAttribute($value): void
    {
        $this->pendingDeliveryAddressData['neighborhood'] = $value;
    }

    public function getDeliveryCityAttribute(): ?string
    {
        return $this->deliveryAddressRecord?->city;
    }

    public function setDeliveryCityAttribute($value): void
    {
        $this->pendingDeliveryAddressData['city'] = $value;
    }

    public function getDeliveryCepAttribute(): ?string
    {
        return $this->deliveryAddressRecord?->cep;
    }

    public function setDeliveryCepAttribute($value): void
    {
        $this->pendingDeliveryAddressData['cep'] = $value;
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    public function fiscalNotes(): HasMany
    {
        return $this->hasMany(FiscalNote::class);
    }

    public function activeFiscalNote(): HasOne
    {
        return $this->hasOne(FiscalNote::class)->whereIn('status', ['pending', 'authorized'])->latestOfMany();
    }

    /** Última tentativa de emissão (qualquer status) — define a situação fiscal no Controle de notas. */
    public function latestFiscalNote(): HasOne
    {
        return $this->hasOne(FiscalNote::class)->latestOfMany();
    }

    public function whatsappMessages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class);
    }

    public function isScheduled(): bool
    {
        return $this->scheduled_at !== null;
    }

    /**
     * Pedido do PDV ou do chat "a receber" (na entrega/retirada) que ainda não tem Payment registrado.
     * Não dá pra olhar só pro status 'awaiting_payment': o operador costuma avançar o pedido
     * (preparando, pronto, entregue...) antes de receber — principalmente agendado, que fica
     * horas esperando — e o pagamento continua pendente. Pagamento online do chat fica de fora:
     * quem confirma é o gateway, nunca a loja. Usa `payments_exists` quando a query trouxe
     * `withExists('payments')`, pra listagem não fazer uma query por pedido.
     */
    public function needsPdvPaymentConfirmation(): bool
    {
        if (($this->order_type !== 'pdv' && ! $this->payment_on_delivery) || in_array($this->status, ['cancelled', 'refunded'], true)) {
            return false;
        }

        // Totem: cobrança de cartão recusada/falha não conta como pagamento registrado (o cliente
        // pode seguir para o caixa). Consulta direta: `payments_exists` não distingue o status.
        if ($this->channel === OrderChannel::Totem->value) {
            return ! $this->payments()->where('status', '!=', 'failed')->exists();
        }

        $hasPayment = match (true) {
            array_key_exists('payments_exists', $this->getAttributes()) => (bool) $this->payments_exists,
            $this->relationLoaded('payments') => $this->payments->isNotEmpty(),
            default => $this->payments()->exists(),
        };

        return ! $hasPayment;
    }

    /** Soma dos pagamentos confirmados. */
    public function paidAmount(): float
    {
        return round((float) $this->payments()->where('status', 'paid')->sum('amount'), 2);
    }

    /** O agendamento mantém o status operacional mesmo após a quitação. */
    public function hasIssuableFiscalStatus(): bool
    {
        return in_array($this->status, self::FISCAL_ISSUABLE_STATUSES, true)
            || $this->isFullyPaidScheduledOrder();
    }

    public function isFullyPaidScheduledOrder(): bool
    {
        return $this->status === 'scheduled' && $this->total > 0 && $this->tabBalance() === 0.0;
    }

    public function scopeFiscalIssuable(Builder $query): Builder
    {
        return $query->where(fn (Builder $orders) => $orders
            ->whereIn('orders.status', self::FISCAL_ISSUABLE_STATUSES)
            ->orWhere(fn (Builder $scheduled) => $scheduled
                ->where('orders.status', 'scheduled')
                ->where('orders.total', '>', 0)
                ->where('orders.total', '<=', Payment::query()
                    ->selectRaw('ROUND(SUM(amount), 2)')
                    ->whereColumn('payments.order_id', 'orders.id')
                    ->where('payments.status', 'paid'))));
    }

    /** Total já recebido desta comanda. */
    public function tabPaidAmount(): float
    {
        return round((float) $this->payments()->where('status', 'paid')->sum('amount'), 2);
    }

    /** Cobranças integradas ainda em andamento. */
    public function tabPendingAmount(): float
    {
        $individual = (float) $this->payments()
            ->where('origin', 'pdv_tab')
            ->where('status', 'pending')
            ->sum('amount');
        $combinedCents = (int) \Illuminate\Support\Facades\DB::table('pdv_table_charge_allocations as allocation')
            ->join('payments as charge', 'charge.id', '=', 'allocation.charge_payment_id')
            ->where('allocation.order_id', $this->id)
            ->whereIn('charge.status', ['pending', 'review'])
            ->sum('allocation.amount_cents');

        return round($individual + $combinedCents / 100, 2);
    }

    public function tabBalance(): float
    {
        return max(0.0, round((float) $this->total - $this->tabPaidAmount(), 2));
    }

    public function tabAvailableAmount(): float
    {
        return max(0.0, round($this->tabBalance() - $this->tabPendingAmount(), 2));
    }

    public function hasTabPayments(): bool
    {
        return $this->payments()->where('origin', 'pdv_tab')
            ->whereIn('status', ['pending', 'paid'])->exists()
            || $this->tabPendingAmount() > 0;
    }

    /** Falta zero: só então uma aprovação na maquininha pode fechar o pedido (venda dividida paga aos poucos). */
    public function isCoveredByPayments(): bool
    {
        return $this->paidAmount() >= round((float) $this->total, 2) - 0.009;
    }

    /**
     * Venda dividida com parte já recebida e o resto não: só o PDV ou a conciliação a concluem. Mudar o status
     * ou cancelar por fora liberaria sem receber o saldo, ou deixaria o cartão cobrado sem estorno.
     */
    public function hasPartialSplitPayment(): bool
    {
        return ($this->status === 'awaiting_payment'
            && $this->payment_method === 'split'
            && $this->payments()->where('status', 'paid')->exists())
            || ($this->is_open_tab && $this->hasTabPayments());
    }

    /**
     * A maquininha aprovou valor diferente do cobrado: o pedido não anda (cozinha, impressão, status) até o
     * gerente liberar ou cancelar em Conciliar maquininha.
     */
    public function heldByTerminalAmount(): bool
    {
        return $this->status === 'awaiting_payment' && $this->payments()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'paid')
            ->where('terminal_status', Payment::TERMINAL_AMOUNT_MISMATCH)
            ->exists();
    }

    /** Pedido do totem que escolheu pagar no caixa e ainda não foi recebido: só o recebimento (PDV/Show) o libera. */
    public function awaitingKioskCounterPayment(): bool
    {
        return $this->channel === OrderChannel::Totem->value
            && $this->payment_on_delivery
            && $this->status === 'awaiting_payment'
            && $this->needsPdvPaymentConfirmation();
    }

    /** Como o cliente do chat disse que vai pagar ao receber ("Cartão na entrega"); null nos demais pedidos. */
    public function paymentOnDeliveryLabel(): ?string
    {
        if (! $this->payment_on_delivery) {
            return null;
        }

        // 'credit_card' vem do recebimento no caixa (totem pago no balcão).
        $method = match ($this->payment_method) {
            'card', 'credit_card' => 'Cartão',
            'pix' => 'PIX',
            default => 'Dinheiro',
        };

        return $method.($this->order_type === 'pickup' ? ' na retirada' : ' na entrega');
    }

    /** Returns the delivery address snapshot, falling back to customer address for legacy orders. */
    public function deliveryFullAddress(): string
    {
        $record = $this->deliveryAddressRecord ?? $this->customer?->addressRecord;

        return implode(', ', array_filter([
            $record?->line1,
            $record?->neighborhood,
            $record?->city,
        ]));
    }

    /**
     * Returns the status codes that allow admin editing of address and items. Pedido de
     * marketplace (iFood, 99Food) nunca é editável aqui: itens, valores e endereço são da plataforma.
     */
    public function isEditable(): bool
    {
        return ! $this->isMarketplaceOrder()
            && in_array($this->status, ['pending', 'awaiting_payment', 'paid', 'preparing', 'ready', 'scheduled']);
    }

    /** Pedidos com pagamento confirmado (ou a receber já aceito): os únicos que contam como faturamento. */
    public const CONFIRMED_STATUSES = ['paid', 'scheduled', 'preparing', 'ready', 'out_for_delivery', 'delivered'];

    /**
     * Etapas que cada papel de estação pode marcar; null = papel sem restrição. A cozinha também
     * solta a entrega ("Saiu para entrega"); "Entregue" fica com o entregador e o balcão.
     *
     * @return array<int, string>|null
     */
    public static function stationStatuses(?string $station): ?array
    {
        return match ($station) {
            'cozinha' => ['preparing', 'ready', 'out_for_delivery'],
            'bar' => ['preparing', 'ready'],
            'entrega' => ['out_for_delivery', 'delivered'],
            default => null,
        };
    }

    /** Etapas de preparo e entrega em ordem; o que vem antes do preparo conta como zero. */
    private const FLOW_STEPS = ['preparing' => 1, 'ready' => 2, 'out_for_delivery' => 3, 'delivered' => 4];

    /** Mudar para $status volta uma etapa (ex.: "Preparando" num pedido já entregue). */
    public function isStepBackTo(string $status): bool
    {
        return (self::FLOW_STEPS[$status] ?? 0) < (self::FLOW_STEPS[$this->status] ?? 0);
    }

    /** Cancelado/estornado: nenhuma mudança manual de status pode reabrir o pedido. */
    public function isClosed(): bool
    {
        return in_array($this->status, ['cancelled', 'refunded'], true);
    }

    public function getStatusLabelAttribute(): string
    {
        if ($this->awaitingAcceptance()) {
            return $this->status === 'scheduled' ? 'Agendado (aguardando aceite)' : 'Aguardando aceite';
        }

        if ($this->status === 'delivered' && $this->isMarketplaceOrder()) {
            return 'Concluído';
        }

        if ($this->payment_on_delivery && $this->status === 'awaiting_payment') {
            return $this->order_type === 'pickup' ? 'Pagamento na retirada' : 'Pagamento na entrega';
        }

        return static::statusLabel($this->status);
    }

    /** Cor do selo de status, a mesma em toda tela (x-admin.order-status). */
    public function statusTone(): string
    {
        if ($this->awaitingAcceptance()) {
            return 'red';
        }

        return match ($this->status) {
            'cancelled', 'refunded' => 'red',
            'paid', 'delivered' => 'green',
            'preparing', 'ready' => 'blue',
            'out_for_delivery' => 'purple',
            'awaiting_payment' => 'yellow',
            'scheduled' => 'amber',
            default => 'neutral',
        };
    }

    /** Snapshot e regras do pedido iFood; null pra pedidos de outros canais. */
    public function ifoodDetails(): ?IfoodOrderDetails
    {
        return IfoodOrderDetails::for($this);
    }

    /** Snapshot e regras do pedido 99Food; null pra pedidos de outros canais. */
    public function food99Details(): ?Food99OrderDetails
    {
        return Food99OrderDetails::for($this);
    }

    /** Snapshot e regras do pedido Keeta; null pra pedidos de outros canais. */
    public function keetaDetails(): ?KeetaOrderDetails
    {
        return KeetaOrderDetails::for($this);
    }

    /** Nome da linha de orders.service_fee: na Keeta é a taxa que a loja recebe (pedido mínimo...), nunca a "Taxa de serviço" que o cliente paga à Keeta. */
    public function serviceFeeLabel(): string
    {
        return $this->keetaDetails()?->serviceFeeLabel() ?? 'Taxa de serviço';
    }

    /** Pedido que nasceu num marketplace (iFood, 99Food, Keeta). */
    public function isMarketplaceOrder(): bool
    {
        return OrderChannel::isMarketplaceValue($this->channel);
    }

    /** Snapshot e regras do pedido de marketplace, qualquer que seja a plataforma; null pros demais canais. */
    public function marketplaceDetails(): ?MarketplaceOrderDetails
    {
        return $this->ifoodDetails() ?? $this->food99Details() ?? $this->keetaDetails();
    }

    /** Senha de retirada do totem ("001"): é o que o cliente ouve chamar e vê na TV. Nulo nos outros canais. */
    public function totemTicket(): ?string
    {
        return $this->channel === OrderChannel::Totem->value && $this->pickup_code
            ? PickupCodeGenerator::format((int) $this->pickup_code)
            : null;
    }

    /** Número pra exibir: "iFood #1234"/"99Food #12" no marketplace, order_number nos demais. */
    public function displayNumber(): string
    {
        $marketplace = $this->marketplaceDetails();

        return $marketplace ? $marketplace->channelLabel().' #'.$marketplace->displayId() : (string) $this->order_number;
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'pending' => 'Pendente',
            'awaiting_payment' => 'Aguardando Pagamento',
            'scheduled' => 'Agendado',
            'paid' => 'Pago',
            'preparing' => 'Preparando',
            'ready' => 'Pronto',
            'out_for_delivery' => 'A caminho',
            'delivered' => 'Entregue',
            'cancelled' => 'Cancelado',
            'refunded' => 'Reembolsado',
            default => $status,
        };
    }

    /** Pedido é de entrega tanto pelo fluxo normal (order_type=delivery) quanto por entrega lançada no PDV. */
    public function isDeliveryOrder(): bool
    {
        return $this->order_type === 'delivery' || ($this->order_type === 'pdv' && $this->delivery_address_id !== null);
    }

    /** Restringe a query a pedidos de entrega, mesmo critério de {@see isDeliveryOrder()}. */
    /** Consumo de funcionário (PDV): débito do funcionário, não é venda nem receita da loja. */
    public function isStaffConsumption(): bool
    {
        return $this->staff_user_id !== null;
    }

    public function staffUser(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_user_id');
    }

    /** Só vendas de verdade: tira o consumo de funcionário de faturamento, ticket médio e relatórios. */
    public function scopeExcludingStaffConsumption(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereNull($query->getModel()->qualifyColumn('staff_user_id'));
    }

    /** Filtro por forma de pagamento dos relatórios: o chat grava 'card' e o PDV 'credit_card'. */
    public function scopeOfPaymentMethod(\Illuminate\Database\Eloquent\Builder $query, string $method): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereIn('payment_method', $method === 'card' ? ['card', 'credit_card'] : [$method]);
    }

    /** Filtro "Tipo" dos relatórios (delivery, pickup, on_premises), mesmo critério de OrderFulfillment::kind(). */
    public function scopeOfFulfillment(\Illuminate\Database\Eloquent\Builder $query, string $type): \Illuminate\Database\Eloquent\Builder
    {
        return match ($type) {
            'delivery' => $query->handoff()->deliveryOnly(),
            'pickup' => $query->handoff()->where(fn ($q) => $q
                ->where('order_type', 'pickup')
                ->orWhere(fn ($pdv) => $pdv->where('order_type', 'pdv')->whereNull('delivery_address_id'))),
            'on_premises' => $query->onPremises(),
            default => $query->where('order_type', $type),
        };
    }

    public function scopeDeliveryOnly(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(function ($q) {
            $q->where('order_type', 'delivery')
                ->orWhere(function ($q2) {
                    $q2->where('order_type', 'pdv')->whereNotNull('delivery_address_id');
                });
        });
    }

    /**
     * Entrega ou retirada (marketplace, chat ou PDV), mesmo critério de OrderFulfillment::isHandoff().
     * COALESCE nas colunas anuláveis: comparação com NULL sumiria com o pedido das duas listas.
     */
    public function scopeHandoff(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(fn ($q) => $q
            ->whereIn('order_type', ['delivery', 'pickup'])
            ->orWhere(fn ($pdv) => $pdv
                ->where('order_type', 'pdv')
                ->whereRaw('COALESCE(is_open_tab, 0) = 0')
                ->whereRaw("COALESCE(table_label, '') = ''")
                ->where(fn ($out) => $out->whereNotNull('delivery_address_id')->orWhereRaw("COALESCE(delivery_type, '') = 'retirar'"))));
    }

    /** Balcão, mesa e comanda do PDV: complemento exato de {@see scopeHandoff()}. */
    public function scopeOnPremises(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('order_type', 'pdv')->where(fn ($q) => $q
            ->whereRaw('COALESCE(is_open_tab, 0) <> 0')
            ->orWhereRaw("COALESCE(table_label, '') <> ''")
            ->orWhere(fn ($counter) => $counter->whereNull('delivery_address_id')->whereRaw("COALESCE(delivery_type, '') <> 'retirar'")));
    }

    /** Pedido tem ao menos um item que pertence à estação, mesmo critério de {@see OrderItem::matchesStation()}. */
    public function hasItemsForStation(string $station): bool
    {
        return $this->items->contains(fn (OrderItem $item) => $item->matchesStation($station));
    }

    /** Restringe a query a pedidos com ao menos um item da estação (cozinha/bar), mesmo critério de {@see OrderItem::matchesStation()}. */
    public function scopeForStation(\Illuminate\Database\Eloquent\Builder $query, string $station): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereHas('items', function ($q) use ($station) {
            $q->whereDoesntHave('product')
                ->orWhereHas('product', function ($pq) use ($station) {
                    $pq->whereDoesntHave('category')
                        ->orWhereHas('category', fn ($cq) => $cq->whereNull('station')->orWhere('station', $station));
                });
        });
    }

    /** Human-readable label for the order's origin/channel (chat, PDV balcão, mesa/comanda, delivery via PDV). */
    public function getOriginLabelAttribute(): string
    {
        if ($this->isMarketplaceOrder()) {
            return OrderChannel::from($this->channel)->label();
        }

        if ($this->channel === OrderChannel::Totem->value) {
            // A senha é o que o operador procura no caixa: sai junto do canal.
            return OrderChannel::Totem->label().($this->pickup_code ? ' · Senha '.str_pad((string) $this->pickup_code, 3, '0', STR_PAD_LEFT) : '');
        }

        if ($this->order_type === 'pdv') {
            if ($this->is_open_tab) {
                return $this->restaurant_table_id ? 'Mesa' : 'Comanda';
            }

            if ($this->delivery_type === 'retirar') {
                return 'Retirada (PDV)';
            }

            if ($this->delivery_address_id) {
                return 'Entrega (PDV)';
            }

            return 'Balcão';
        }

        return match ($this->order_type) {
            'delivery' => 'Delivery (Chat)',
            'pickup' => 'Retirada (Chat)',
            default => 'Chat',
        };
    }
}
