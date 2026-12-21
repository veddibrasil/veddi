<?php

namespace App\Services\Pdv;

use App\Events\NewOrderPlaced;
use App\Exceptions\OrderPlacementException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RestaurantTable;
use App\Models\TableQrRequest;
use App\Models\User;
use App\Services\Order\CartOptionPricing;
use App\Services\Order\OrderService;
use App\Support\Catalog\PriceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pedido pelo QR Code da mesa: o cliente abre /m/{token}, escolhe os itens e o pedido entra na
 * comanda da mesa (mesmo fluxo do garçom: OrderService + envio à produção incremental).
 *
 * Regras:
 * - o tenant vem só do token da mesa; nada que o celular manda escolhe empresa, filial ou preço;
 * - cardápio = o mesmo do PDV (available_in_pdv) com preço do canal "pdv";
 * - a filial escolhe se o garçom aprova o pedido que abre a comanda ("first"), todos ("always")
 *   ou nenhum ("none"); aprovação é reservada com UPDATE condicional (um pedido entra uma vez);
 * - cliente do QR não tem login: toda consulta leva company_id/branch_id explícitos.
 */
class TableQrOrderService
{
    public const APPROVAL_NONE = 'none';

    public const APPROVAL_FIRST = 'first';

    public const APPROVAL_ALWAYS = 'always';

    public const APPROVAL_MODES = [self::APPROVAL_NONE, self::APPROVAL_FIRST, self::APPROVAL_ALWAYS];

    public function __construct(
        private readonly OrderService $orders,
        private readonly CartOptionPricing $optionPricing,
        private readonly TabProductionService $production,
    ) {}

    /** Recurso liberado para a empresa (flag da plataforma + allowlist do piloto + PDV/Garçom). */
    public static function enabledFor(?Company $company): bool
    {
        if (! $company || ! config('catalog.table_qr.enabled')) {
            return false;
        }

        $allowed = (array) config('catalog.table_qr.company_ids', []);

        if ($allowed !== [] && ! in_array((int) $company->id, array_map('intval', $allowed), true)) {
            return false;
        }

        return (bool) $company->pdv_module_enabled;
    }

    /** Mesa do token, só se ela, a filial e a empresa ainda aceitam pedido pelo QR. */
    public function resolve(?string $token): ?RestaurantTable
    {
        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return null;
        }

        $table = RestaurantTable::query()->where('qr_token', $token)->where('active', true)->first();

        if (! $table) {
            return null;
        }

        $branch = Branch::withoutGlobalScopes()
            ->where('company_id', $table->company_id)
            ->whereKey($table->branch_id)
            ->where('active', true)
            ->first();
        $company = Company::find($table->company_id);

        if (! $branch || ! $company || ! $company->active || ! $branch->table_qr_enabled || ! self::enabledFor($company) || ! $branch->hasModule('pdv')) {
            return null;
        }

        $table->setRelation('branch', $branch);

        return $table;
    }

    public function ensureToken(RestaurantTable $table): string
    {
        if (! $table->qr_token) {
            $this->rotateToken($table);
        }

        return (string) $table->qr_token;
    }

    /** Troca o token: o QR impresso antes deixa de abrir (mesa trocada, foto do QR circulando). */
    public function rotateToken(RestaurantTable $table): string
    {
        $table->forceFill(['qr_token' => Str::random(40)])->save();

        return (string) $table->qr_token;
    }

    public function url(RestaurantTable $table): string
    {
        return route('table.qr', ['token' => $this->ensureToken($table)]);
    }

    // ── Cardápio ────────────────────────────────────────────────────────────

    /** @return array<int, array{id: int, name: string, products: array<int, array<string, mixed>>}> */
    public function categories(RestaurantTable $table): array
    {
        return PriceContext::using('pdv', (int) $table->branch_id, function () use ($table) {
            $products = $this->sellableQuery($table)
                ->withCount('optionGroups')
                ->orderBy('products.sort_order')
                ->get()
                ->groupBy('product_category_id');

            return ProductCategory::withoutGlobalScopes()
                ->where('company_id', $table->company_id)
                ->where('active', true)
                ->orderBy('sort_order')
                ->get()
                ->map(fn (ProductCategory $category) => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'products' => ($products[$category->id] ?? collect())->map(fn (Product $product) => [
                        'id' => $product->id,
                        'name' => $product->name,
                        'description' => $product->description ? Str::limit(trim(strip_tags((string) $product->description)), 140) : null,
                        'price' => (float) $product->effective_price,
                        'image_url' => $product->image_url,
                        'has_options' => $product->option_groups_count > 0,
                    ])->values()->all(),
                ])
                ->filter(fn (array $category) => $category['products'] !== [])
                ->values()
                ->all();
        });
    }

    /** @return array<string, mixed>|null */
    public function sheet(RestaurantTable $table, int $productId): ?array
    {
        return PriceContext::using('pdv', (int) $table->branch_id, function () use ($table, $productId) {
            $product = $this->sellable($table, $productId);

            if (! $product) {
                return null;
            }

            return [
                'id' => $product->id,
                'name' => $product->name,
                'description' => $product->description ? trim(strip_tags((string) $product->description)) : null,
                'price' => (float) $product->effective_price,
                'is_variant' => (bool) $product->is_variant,
                'min_price' => $product->is_variant && $product->optionGroups->isNotEmpty()
                    ? (float) $this->optionPricing->minimumUnitPrice($product)
                    : (float) $product->effective_price,
                'image_url' => $product->image_url,
                'groups' => $product->optionGroups->values()->map(function ($group, int $index) use ($product) {
                    $variantPrice = $product->is_variant && $index === 0;

                    return [
                        'id' => $group->id,
                        'name' => $group->name,
                        'max' => (int) $group->total_qty,
                        'min' => (int) $group->min_qty,
                        'fixed' => (bool) $group->fixed,
                        'allow_skip' => (bool) $group->allow_skip,
                        'options' => $group->options->map(fn ($option) => [
                            'id' => $option->id,
                            'name' => $option->name,
                            'price' => ($variantPrice || ! $group->fixed) ? (float) $option->additional_price : 0.0,
                            'max' => $option->max_qty !== null ? (int) $option->max_qty : null,
                            'default' => (int) ($option->default_qty ?? 0),
                        ])->values()->all(),
                    ];
                })->all(),
            ];
        });
    }

    /**
     * Linha do carrinho validada e com preço do servidor. Lança OrderPlacementException (mensagem
     * segura para a tela) para produto indisponível, opção inválida ou escolha obrigatória faltando.
     *
     * @param  array<int|string, mixed>  $selections  grupo => [opção => qty]
     * @return array{product_id: int, qty: int, options: array<int, mixed>, notes: ?string, name: string, summary: string, unit: float, subtotal: float}
     */
    public function line(RestaurantTable $table, int $productId, int $qty, array $selections, ?string $notes = null): array
    {
        return PriceContext::using('pdv', (int) $table->branch_id, function () use ($table, $productId, $qty, $selections, $notes) {
            $product = $this->sellable($table, $productId);

            if (! $product) {
                throw new OrderPlacementException('Este produto não está disponível agora.');
            }

            $qty = max(1, min((int) config('catalog.table_qr.max_qty', 20), $qty));
            $raw = $this->rawOptions($selections);
            $resolved = $this->optionPricing->resolve($product, ['options' => $raw]);
            $this->optionPricing->assertRequiredGroupsSelected($product, $resolved['options']);

            $unit = (float) $product->effective_price + (float) $resolved['extra'];

            if ($unit <= 0) {
                throw new OrderPlacementException("\"{$product->name}\" está sem preço: escolha as opções do produto.");
            }

            return [
                'product_id' => $product->id,
                'qty' => $qty,
                'options' => $raw,
                'notes' => self::cleanText($notes, 140),
                'name' => $product->name,
                'summary' => $this->summary($product, $resolved['options']),
                'unit' => round($unit, 2),
                'subtotal' => round($unit * $qty, 2),
            ];
        });
    }

    // ── Envio ───────────────────────────────────────────────────────────────

    public function needsApproval(RestaurantTable $table): bool
    {
        $mode = $table->branch?->table_qr_approval ?? self::APPROVAL_FIRST;

        return match ($mode) {
            self::APPROVAL_NONE => false,
            self::APPROVAL_ALWAYS => true,
            default => ! $this->openTabsQuery($table)->exists(),
        };
    }

    /**
     * Registra o pedido do cliente. Sem aprovação, entra direto na comanda e vai à produção.
     *
     * @param  array<int, array<string, mixed>>  $lines  linhas do carrinho (só intenção: revalidadas aqui)
     */
    public function submit(RestaurantTable $table, array $lines, ?string $customerName, string $sessionHash): TableQrRequest
    {
        $lines = array_values($lines);

        if ($lines === []) {
            throw new OrderPlacementException('Escolha ao menos um item.');
        }

        if (count($lines) > (int) config('catalog.table_qr.max_lines', 30)) {
            throw new OrderPlacementException('Pedido grande demais: chame o garçom.');
        }

        $hasPending = TableQrRequest::query()
            ->where('company_id', $table->company_id)
            ->where('restaurant_table_id', $table->id)
            ->where('session_hash', $sessionHash)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $p) => $p->where('status', TableQrRequest::STATUS_PENDING)->where('created_at', '>=', now()->subHours(6)))
                ->orWhere(fn (Builder $p) => $p->where('status', TableQrRequest::STATUS_PROCESSING)->where('updated_at', '>=', now()->subMinutes(5))))
            ->exists();

        if ($hasPending) {
            throw new OrderPlacementException('Seu pedido anterior ainda aguarda o garçom confirmar.');
        }

        // Revalida cada linha (produto, opções, quantidade) contra o cardápio de agora.
        $validated = array_map(fn (array $line) => $this->line(
            $table,
            (int) ($line['product_id'] ?? 0),
            (int) ($line['qty'] ?? 1),
            $this->selectionsFromRaw((array) ($line['options'] ?? [])),
            isset($line['notes']) ? (string) $line['notes'] : null,
        ), $lines);

        $request = TableQrRequest::create([
            'company_id' => $table->company_id,
            'branch_id' => $table->branch_id,
            'restaurant_table_id' => $table->id,
            'items' => array_map(fn (array $line) => [
                'product_id' => $line['product_id'],
                'qty' => $line['qty'],
                'options' => $line['options'],
                'notes' => $line['notes'],
                'name' => $line['name'],
                'summary' => $line['summary'],
            ], $validated),
            'customer_name' => self::cleanText($customerName, 40),
            'status' => TableQrRequest::STATUS_PENDING,
            'session_hash' => $sessionHash,
        ]);

        Log::channel('orders')->info('[table-qr] pedido recebido', [
            'request_id' => $request->id,
            'company_id' => $table->company_id,
            'branch_id' => $table->branch_id,
            'restaurant_table_id' => $table->id,
            'lines' => count($validated),
        ]);

        if (! $this->needsApproval($table)) {
            return $this->approve($request, null);
        }

        return $request;
    }

    /** Aprova (garçom) ou executa direto (sem aprovação): itens na comanda e envio à produção. */
    public function approve(TableQrRequest $request, ?User $user): TableQrRequest
    {
        $claimed = TableQrRequest::query()
            ->whereKey($request->id)
            ->where('company_id', $request->company_id)
            ->where('status', TableQrRequest::STATUS_PENDING)
            ->update([
                'status' => TableQrRequest::STATUS_PROCESSING,
                'decided_by' => $user?->id,
                'decided_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            throw new OrderPlacementException('Este pedido da mesa já foi tratado.');
        }

        $request->refresh();
        $table = RestaurantTable::query()
            ->where('company_id', $request->company_id)
            ->whereKey($request->restaurant_table_id)
            ->firstOrFail();
        $table->setRelation('branch', Branch::withoutGlobalScopes()->where('company_id', $request->company_id)->findOrFail($request->branch_id));

        try {
            [$order, $opened] = $this->withCompany((int) $request->company_id, fn () => $this->placeOnTab($table, $request));
        } catch (\Throwable $e) {
            // Só mensagem pensada para a tela (estoque, item indisponível); erro de banco leva SQL.
            $reason = $e instanceof \RuntimeException && ! $e instanceof \PDOException
                ? Str::limit($e->getMessage(), 250)
                : 'Não foi possível lançar o pedido.';

            $request->update(['status' => TableQrRequest::STATUS_FAILED, 'failure_reason' => $reason]);

            Log::channel('orders')->warning('[table-qr] falha ao lançar pedido na comanda', [
                'request_id' => $request->id,
                'company_id' => $request->company_id,
                'exception' => $e::class,
            ]);

            throw new OrderPlacementException($reason);
        }

        $request->update(['status' => TableQrRequest::STATUS_APPROVED, 'order_id' => $order->id]);

        if ($opened) {
            NewOrderPlaced::dispatch($order->load('customer'));
        }

        $this->production->send($order->fresh());

        return $request->fresh();
    }

    public function reject(TableQrRequest $request, User $user): bool
    {
        return TableQrRequest::query()
            ->whereKey($request->id)
            ->where('company_id', $request->company_id)
            ->where('status', TableQrRequest::STATUS_PENDING)
            ->update([
                'status' => TableQrRequest::STATUS_REJECTED,
                'decided_by' => $user->id,
                'decided_at' => now(),
                'updated_at' => now(),
            ]) === 1;
    }

    // ── Conta ───────────────────────────────────────────────────────────────

    /** @return Collection<int, Order> comandas abertas da mesa, com itens */
    public function openTabs(RestaurantTable $table): Collection
    {
        return $this->openTabsQuery($table)
            ->with('items:id,order_id,product_name,quantity,subtotal')
            ->orderBy('id')
            ->get(['id', 'company_id', 'branch_id', 'table_label', 'subtotal', 'service_fee', 'couvert_fee', 'discount', 'manual_discount', 'total', 'bill_requested_at']);
    }

    /** "Pedir a conta": marca as comandas da mesa (aparece no mapa de mesas do PDV). */
    public function requestBill(RestaurantTable $table): int
    {
        return $this->openTabsQuery($table)->whereNull('bill_requested_at')->update(['bill_requested_at' => now()]);
    }

    // ── Internos ────────────────────────────────────────────────────────────

    /** @return array{0: Order, 1: bool} comanda e se ela foi aberta agora */
    private function placeOnTab(RestaurantTable $table, TableQrRequest $request): array
    {
        $items = (array) $request->items;

        [$order, $opened] = DB::transaction(function () use ($table, $request, $items) {
            // Trava a mesa para evitar abrir duas comandas paralelas no mesmo instante.
            RestaurantTable::query()->whereKey($table->id)->lockForUpdate()->first();

            $tab = $this->targetTab($table, $request);

            if ($tab) {
                foreach ($items as $line) {
                    $product = $this->sellable($table, (int) $line['product_id']);

                    if (! $product) {
                        throw new OrderPlacementException('Um dos itens ficou indisponível: chame o garçom.');
                    }

                    $this->orders->addOrIncrementItem($tab, $product, (array) ($line['options'] ?? []), (int) $line['qty'], $line['notes'] ?? null);
                }

                return [$tab->fresh(), false];
            }

            $cart = [];
            foreach ($items as $index => $line) {
                if (! $this->sellable($table, (int) $line['product_id'])) {
                    throw new OrderPlacementException('Um dos itens ficou indisponível: chame o garçom.');
                }

                $cart[$line['product_id'].'_qr'.$index] = [
                    'product_id' => (int) $line['product_id'],
                    'qty' => (int) $line['qty'],
                    'options' => (array) ($line['options'] ?? []),
                    'notes' => $line['notes'] ?? null,
                ];
            }

            $order = $this->orders->createOrder(
                customerId: $this->guestCustomerId((int) $table->company_id),
                branchId: (int) $table->branch_id,
                cart: $cart,
                notes: '',
                paymentMethod: '',
                fiscalRecipient: null,
                orderType: 'pdv',
                status: 'pending',
            );

            $order->update([
                'is_open_tab' => true,
                'table_label' => $this->tabLabel($table, $request->customer_name),
                'restaurant_table_id' => $table->id,
            ]);

            return [$order, true];
        });

        if ($opened) {
            // Taxa de serviço/couvert da filial sai do recálculo, como na comanda aberta pelo PDV.
            $this->orders->applyManualDiscountToOrder($order, 0.0);
        }

        return [$order->fresh(), $opened];
    }

    /** Comanda que recebe o pedido: a que esta pessoa já usou na mesa, senão a mais recente da mesa. */
    private function targetTab(RestaurantTable $table, TableQrRequest $request): ?Order
    {
        $previousOrderId = TableQrRequest::query()
            ->where('company_id', $table->company_id)
            ->where('restaurant_table_id', $table->id)
            ->where('session_hash', $request->session_hash)
            ->where('status', TableQrRequest::STATUS_APPROVED)
            ->whereNotNull('order_id')
            ->latest('id')
            ->value('order_id');

        if ($previousOrderId) {
            $tab = $this->openTabsQuery($table)->whereKey($previousOrderId)->first();

            if ($tab) {
                return $tab;
            }
        }

        return $this->openTabsQuery($table)->latest('id')->first();
    }

    private function openTabsQuery(RestaurantTable $table): Builder
    {
        return Order::withoutGlobalScopes()
            ->where('company_id', $table->company_id)
            ->where('branch_id', $table->branch_id)
            ->where('restaurant_table_id', $table->id)
            ->where('is_open_tab', true);
    }

    private function tabLabel(RestaurantTable $table, ?string $customerName): string
    {
        $name = trim((string) $customerName);

        if ($name !== '') {
            return "Mesa {$table->number} · {$name}";
        }

        return "Mesa {$table->number}";
    }

    /** Cliente balcão anônimo da empresa (o mesmo do PDV). */
    private function guestCustomerId(int $companyId): int
    {
        $guest = Customer::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('phone', 'pdv-guest')
            ->first();

        $guest ??= Customer::forceCreate([
            'company_id' => $companyId,
            'phone' => 'pdv-guest',
            'name' => 'Cliente Balcão',
        ]);

        return (int) $guest->id;
    }

    private function sellable(RestaurantTable $table, int $productId): ?Product
    {
        return $this->sellableQuery($table)
            ->where('products.id', $productId)
            ->with(['optionGroups.options' => fn ($q) => $q->where('active', true)])
            ->first();
    }

    private function sellableQuery(RestaurantTable $table): Builder
    {
        return Product::withoutGlobalScopes()
            ->select('products.*')
            ->join('branch_product as bp', function ($join) use ($table) {
                $join->on('bp.product_id', '=', 'products.id')->where('bp.branch_id', $table->branch_id);
            })
            ->where('products.company_id', $table->company_id)
            ->where('products.active', true)
            ->where('products.available_in_pdv', true)
            ->where('bp.available', true)
            ->whereNull('bp.system_paused_at')
            ->where(fn ($q) => $q->where('bp.track_stock', false)->orWhere('bp.quantity', '>', 0));
    }

    /**
     * @param  array<int|string, mixed>  $selections  grupo => [opção => qty]
     * @return array<int, array{selections: array<int, array{qty: int}>}>
     */
    private function rawOptions(array $selections): array
    {
        $options = [];

        foreach ($selections as $groupId => $perOption) {
            foreach ((array) $perOption as $optionId => $qty) {
                if ((int) $qty > 0) {
                    $options[(int) $groupId]['selections'][(int) $optionId] = ['qty' => min(99, (int) $qty)];
                }
            }
        }

        return $options;
    }

    /**
     * Inverso de rawOptions (linha do carrinho guardada no componente).
     *
     * @param  array<int|string, mixed>  $raw
     * @return array<int, array<int, int>>
     */
    private function selectionsFromRaw(array $raw): array
    {
        $selections = [];

        foreach ($raw as $groupId => $group) {
            foreach ((array) ($group['selections'] ?? []) as $optionId => $selection) {
                $selections[(int) $groupId][(int) $optionId] = (int) ($selection['qty'] ?? 0);
            }
        }

        return $selections;
    }

    private function summary(Product $product, array $normalized): string
    {
        $names = [];

        foreach ($normalized as $groupId => $group) {
            foreach ($group['selections'] ?? [] as $optionId => $selection) {
                $option = $product->optionGroups->firstWhere('id', $groupId)?->options->firstWhere('id', $optionId);
                if ($option) {
                    $names[] = ($selection['qty'] > 1 ? $selection['qty'].'× ' : '').$option->name;
                }
            }
        }

        return implode(', ', $names);
    }

    private static function cleanText(?string $text, int $limit): ?string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $text)) ?? '');

        return $clean !== '' ? mb_substr($clean, 0, $limit) : null;
    }

    /**
     * O OrderService lê current.company (taxa da plataforma). Garante a empresa da mesa durante o
     * lançamento e devolve a anterior depois (job/super admin podem ter outra vinculada).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withCompany(int $companyId, callable $callback): mixed
    {
        $previous = app()->bound('current.company') ? app('current.company') : null;

        if ($previous && (int) $previous->id === $companyId) {
            return $callback();
        }

        app()->instance('current.company', Company::findOrFail($companyId));

        try {
            return $callback();
        } finally {
            $previous ? app()->instance('current.company', $previous) : app()->forgetInstance('current.company');
        }
    }
}
