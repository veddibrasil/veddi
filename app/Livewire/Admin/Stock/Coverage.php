<?php

namespace App\Livewire\Admin\Stock;

use App\Jobs\SyncOrderSuppliesJob;
use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\MarketplaceItemLink;
use App\Models\Order;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\StockItem;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

class Coverage extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;
    use EnsuresSupplyStockModule;

    #[Url(as: 'from')]
    public string $dateFrom = '';

    #[Url(as: 'to')]
    public string $dateTo = '';

    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    public bool $showReconcilePrompt = false;

    // Modal: vincular item avulso a um item de estoque
    public bool $showLinkModal = false;

    #[Locked]
    public string $linkChannel = '';

    #[Locked]
    public string $linkExternalName = '';

    public string $linkStockItemId = '';

    public string $linkQty = '1';

    // Bloco inline: criação rápida de insumo no modal de vínculo
    public bool $showInlineItemForm = false;

    public string $quickItemName = '';

    public string $quickItemKind = 'ingredient';

    public string $quickItemUnit = 'un';

    public function mount(): void
    {
        $company = $this->ensureSupplyStockModule();

        $user = auth()->user();
        if (! $user->isSuperAdmin()) {
            abort_unless($user->hasPermission('supplies.view', $company), 403);
        }

        if ($this->validDate($this->dateFrom) === null) {
            $this->dateFrom = now()->subDays(30)->format('Y-m-d');
        }
        if ($this->validDate($this->dateTo) === null) {
            $this->dateTo = now()->format('Y-m-d');
        }
    }

    public function reconcileRecentOrders(): void
    {
        $company = $this->ensureSupplyStockModule();
        $this->authorize('supplies.manage');

        $allowedBranchIds = $this->stockEnabledBranches($company)->pluck('id')->all();
        if ($allowedBranchIds === []) {
            session()->flash('status', 'Nenhuma filial com módulo de estoque encontrada.');

            return;
        }

        $effectiveBranchId = $this->resolveScopedStockBranchId($company, $this->branchFilter);

        $orderIds = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('branch_id', $effectiveBranchId ? [$effectiveBranchId] : $allowedBranchIds)
            ->where('created_at', '>=', now()->subHours(48))
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->pluck('id');

        foreach ($orderIds as $orderId) {
            SyncOrderSuppliesJob::dispatch((int) $orderId);
        }

        $this->showReconcilePrompt = false;
        session()->flash(
            'status',
            $orderIds->isEmpty()
                ? 'Nenhum pedido encontrado nas últimas 48h para reconciliar.'
                : $orderIds->count().' pedido(s) das últimas 48h enviados para reconciliação de consumo.'
        );
    }

    public function resetFilters(): void
    {
        $this->dateFrom = now()->subDays(30)->format('Y-m-d');
        $this->dateTo = now()->format('Y-m-d');
        $this->branchFilter = null;
    }

    private function currentCompany(): \App\Models\Company
    {
        return app()->bound('current.company') ? app('current.company') : auth()->user()->companies()->firstOrFail();
    }

    public function openLinkModal(string $channel, string $externalName): void
    {
        $this->authorize('supplies.manage');
        $this->linkChannel = $channel;
        $this->linkExternalName = $externalName;
        $this->linkStockItemId = '';
        $this->linkQty = '1';
        $this->showInlineItemForm = false;
        $this->quickItemName = '';
        $this->quickItemKind = 'ingredient';
        $this->quickItemUnit = 'un';
        $this->showLinkModal = true;
    }

    public function toggleInlineItemForm(): void
    {
        $this->authorize('supplies.manage');
        $this->showInlineItemForm = ! $this->showInlineItemForm;
        if ($this->showInlineItemForm && $this->quickItemName === '') {
            $this->quickItemName = $this->linkExternalName;
        }
        $this->resetErrorBag(['quickItemName', 'quickItemKind', 'quickItemUnit']);
    }

    public function saveInlineItem(): void
    {
        $this->authorize('supplies.manage');

        $validated = $this->validate([
            'quickItemName' => ['required', 'string', 'max:150'],
            'quickItemKind' => ['required', 'in:ingredient,packaging,cleaning,disposable,other'],
            'quickItemUnit' => ['required', 'in:un,g,ml'],
        ], [
            'quickItemName.required' => 'Informe o nome do insumo.',
        ]);

        $company = $this->currentCompany();
        $itemName = trim($validated['quickItemName']);
        $existing = StockItem::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->where('name', $itemName)
            ->first();

        if ($existing) {
            $this->addError(
                'quickItemName',
                $existing->trashed()
                    ? 'Já existe um insumo arquivado com este nome. Restaure-o na aba Itens.'
                    : 'Já existe um insumo cadastrado com este nome.'
            );

            return;
        }

        $item = StockItem::create([
            'company_id' => $company->id,
            'name' => $itemName,
            'kind' => $validated['quickItemKind'],
            'unit' => $validated['quickItemUnit'],
            'purchase_unit_factor' => 1,
            'active' => true,
        ]);

        $this->linkStockItemId = (string) $item->id;
        $this->showInlineItemForm = false;
        $this->quickItemName = '';
    }

    private function validDate(string $value): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);

        return $parsed && $parsed->format('Y-m-d') === $trimmed ? $trimmed : null;
    }

    public function saveLink(): void
    {
        $this->authorize('supplies.manage');

        $this->validate([
            'linkStockItemId' => ['required', 'integer'],
            'linkQty' => ['required', 'numeric', 'min:0.001'],
        ]);

        $company = $this->currentCompany();

        $itemBelongs = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereKey((int) $this->linkStockItemId)
            ->exists();
        abort_unless($itemBelongs, 403);

        $normalizedName = mb_strtolower(trim($this->linkExternalName));
        $existing = MarketplaceItemLink::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('channel', $this->linkChannel)
            ->get()
            ->first(fn (MarketplaceItemLink $l) => mb_strtolower(trim($l->external_name)) === $normalizedName);

        if ($existing) {
            $existing->update([
                'external_name' => $normalizedName,
                'stock_item_id' => (int) $this->linkStockItemId,
                'quantity_per_unit' => (float) $this->linkQty,
            ]);
        } else {
            MarketplaceItemLink::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'channel' => $this->linkChannel,
                'external_name' => $normalizedName,
                'stock_item_id' => (int) $this->linkStockItemId,
                'quantity_per_unit' => (float) $this->linkQty,
            ]);
        }

        $this->showLinkModal = false;
        $this->showReconcilePrompt = true;
        session()->flash('status', 'Vínculo salvo. Próximos pedidos já baixarão o insumo.');
    }

    public function removeLink(string $channel, string $externalName): void
    {
        $this->authorize('supplies.manage');

        $company = $this->currentCompany();
        $normalizedName = mb_strtolower(trim($externalName));

        $idsToDelete = MarketplaceItemLink::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('channel', $channel)
            ->get(['id', 'external_name'])
            ->filter(fn (MarketplaceItemLink $l) => mb_strtolower(trim($l->external_name)) === $normalizedName)
            ->pluck('id')
            ->all();

        if ($idsToDelete !== []) {
            MarketplaceItemLink::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereIn('id', $idsToDelete)
                ->delete();
        }
    }

    public function render()
    {
        $company = $this->currentCompany();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $branches = $this->stockEnabledBranches($company);
        $allowedBranchIds = $branches->pluck('id')->all();

        $dateFrom = $this->validDate($this->dateFrom) ?? now()->subDays(30)->format('Y-m-d');
        $dateTo = $this->validDate($this->dateTo) ?? now()->format('Y-m-d');

        // Produtos com order_items no período (ignora pedidos cancelados/estornados e filiais sem módulo stock).
        $orderItemQuery = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.company_id', $company->id)
            ->whereIn('orders.branch_id', $allowedBranchIds ?: [0])
            ->whereNotIn('orders.status', ['cancelled', 'refunded'])
            ->whereBetween('orders.created_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);

        if ($effectiveBranchId) {
            $orderItemQuery->where('orders.branch_id', $effectiveBranchId);
        }

        // Produtos sem ficha (exclui produtos de revenda com track_stock = true).
        $productData = (clone $orderItemQuery)
            ->whereNotNull('order_items.product_id')
            ->select('order_items.product_id', DB::raw('SUM(order_items.quantity) as total_qty'))
            ->groupBy('order_items.product_id')
            ->get();

        $productIds = $productData->pluck('product_id')->unique();
        $withRecipe = RecipeLine::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('product_option_id')
            ->whereIn('product_id', $productIds)
            ->pluck('product_id')
            ->unique();

        $trackedResale = $productIds->isNotEmpty()
            ? DB::table('branch_product')
                ->whereIn('product_id', $productIds)
                ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
                ->where('track_stock', true)
                ->pluck('product_id')
                ->unique()
            : collect();

        $withoutRecipeIds = $productIds->diff($withRecipe)->diff($trackedResale);

        $productsWithoutRecipe = collect();
        if ($withoutRecipeIds->isNotEmpty()) {
            $productsMap = Product::withoutGlobalScopes()
                ->whereIn('id', $withoutRecipeIds)
                ->pluck('name', 'id');

            foreach ($productData->whereIn('product_id', $withoutRecipeIds->all()) as $row) {
                $productsWithoutRecipe->push([
                    'id' => $row->product_id,
                    'name' => $productsMap[$row->product_id] ?? '(produto removido)',
                    'qty' => (int) $row->total_qty,
                ]);
            }
        }

        // No guia de primeiros passos, uma loja nova ainda não tem vendas: lista produtos ativos
        // sem ficha técnica para o lojista conseguir concluir o passo sem beco sem saída.
        if ($this->setupStep !== null && $productsWithoutRecipe->isEmpty()) {
            $activeProducts = Product::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->orderBy('name')
                ->limit(30)
                ->get(['id', 'name']);

            $activeIds = $activeProducts->pluck('id');
            $activeWithRecipe = $activeIds->isNotEmpty()
                ? RecipeLine::withoutGlobalScopes()->where('company_id', $company->id)->whereNull('product_option_id')->whereIn('product_id', $activeIds)->pluck('product_id')->unique()
                : collect();
            $activeTracked = $activeIds->isNotEmpty()
                ? DB::table('branch_product')->whereIn('product_id', $activeIds)->where('track_stock', true)->pluck('product_id')->unique()
                : collect();

            foreach ($activeProducts as $prod) {
                if (! $activeWithRecipe->contains($prod->id) && ! $activeTracked->contains($prod->id)) {
                    $productsWithoutRecipe->push([
                        'id' => $prod->id,
                        'name' => $prod->name,
                        'qty' => 0,
                    ]);
                }
            }
        }

        // Itens avulsos de marketplace (product_id IS NULL).
        $avulsos = (clone $orderItemQuery)
            ->whereNull('order_items.product_id')
            ->whereNotNull('order_items.product_name')
            ->select('orders.channel', 'order_items.product_name as external_name', DB::raw('SUM(order_items.quantity) as total_qty'))
            ->groupBy('orders.channel', 'order_items.product_name')
            ->orderByDesc('total_qty')
            ->limit(100)
            ->get();

        // Vínculos existentes para marcar quais já têm insumo vinculado.
        $existingLinks = MarketplaceItemLink::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->get()
            ->keyBy(fn ($l) => $l->channel.'|'.mb_strtolower(trim($l->external_name)));

        $stockItems = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit']);

        $totalSold = $productIds->count();
        $noRecipe = $withoutRecipeIds->count();
        $user = auth()->user();
        $stockModuleEnabled = $company->canUseSupplyStock() && $company->stock_module_enabled;
        $canOpenRecipe = $user?->isSuperAdmin() || ($stockModuleEnabled && $user?->hasPermission('supplies.manage', $company));
        $canManageLinks = $user?->isSuperAdmin() || $user?->hasPermission('supplies.manage', $company);
        $isCompanyAdmin = $user?->isSuperAdmin() || $user?->isCompanyAdmin($company);
        $hasFilters = $this->branchFilter !== null
            || $this->dateFrom !== now()->subDays(30)->format('Y-m-d')
            || $this->dateTo !== now()->format('Y-m-d');

        return view('livewire.admin.stock.coverage', compact(
            'branches', 'productsWithoutRecipe', 'avulsos', 'existingLinks', 'stockItems',
            'totalSold', 'noRecipe', 'canOpenRecipe', 'canManageLinks', 'stockModuleEnabled', 'isCompanyAdmin', 'hasFilters'
        ))->layout('layouts.app', ['title' => 'Fichas pendentes']);
    }
}
