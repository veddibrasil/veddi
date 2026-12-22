<?php

namespace App\Livewire\Admin\Products;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Catalog\ProductBulkUpdateService;
use App\Support\Money;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class BulkEdit extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;
    use WithPagination;

    #[Locked]
    public ?string $focusChannel = null;

    #[Url]
    public string $search = '';

    #[Url]
    public string $categoryFilter = '';

    #[Url]
    public string $channelFilter = '';

    #[Url]
    public string $statusFilter = '';

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $originalRows = [];

    /** @var array<int, string> */
    public array $selected = [];

    // Ações em lote
    public string $priceMode = 'percent_up';

    public string $priceAmount = '';

    public string $bulkCategoryId = '';

    public string $bulkChannel = 'available_in_delivery';

    public string $bulkChannelValue = '1';

    #[Locked]
    public ?int $lockedBranchId = null;

    #[Locked]
    public bool $pdvEnabled = false;

    #[Locked]
    public bool $totemEnabled = false;

    #[Locked]
    public bool $ifoodEnabled = false;

    public function mount(): void
    {
        abort_unless(app()->bound('current.company'), 403);

        $user = auth()->user();
        $company = app('current.company');

        abort_unless($user->isSuperAdmin() || $user->hasPermission('products.update', $company), 403);

        $this->lockedBranchId = $user->isSuperAdmin() ? null : $user->lockedBranchId($company);
        $this->pdvEnabled = (bool) $company->pdv_module_enabled;
        $this->totemEnabled = $company->canUseKiosk();
        $this->ifoodEnabled = $company->canUseIfoodIntegration();

        if ($this->focusChannel !== null) {
            $this->bulkChannel = $this->focusChannel;
        }

        $this->hydratePageRows();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
        $this->hydratePageRows();
    }

    public function updatedCategoryFilter(): void
    {
        $this->resetPage();
        $this->hydratePageRows();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
        $this->hydratePageRows();
    }

    public function updatedChannelFilter(): void
    {
        $this->resetPage();
        $this->hydratePageRows();
    }

    public function updatedPage(): void
    {
        $this->hydratePageRows();
    }

    public function selectAllOnPage(): void
    {
        $this->selected = array_map('strval', array_keys($this->rows));
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function applyBulkPrice(): void
    {
        $value = str_replace(',', '.', trim($this->priceAmount));
        $amount = (float) $value;
        if (! is_numeric($value) || ! is_finite($amount) || $amount <= 0 || $this->selected === []) {
            $this->addError('priceAmount', 'Selecione ao menos um produto e informe um valor maior que zero.');

            return;
        }

        $this->resetErrorBag('priceAmount');

        foreach ($this->selected as $id) {
            $key = (int) $id;
            if (! isset($this->rows[$key]) || ! empty($this->rows[$key]['is_variant'])) {
                continue;
            }
            $current = (float) str_replace(',', '.', (string) $this->rows[$key]['price']);
            $adjusted = ProductBulkUpdateService::adjustPrice($current, $this->priceMode, $amount);
            $this->rows[$key]['price'] = number_format($adjusted, 2, '.', '');
        }
    }

    public function applyBulkCategory(): void
    {
        if ($this->bulkCategoryId === '' || $this->selected === []) {
            return;
        }

        foreach ($this->selected as $id) {
            $key = (int) $id;
            if (isset($this->rows[$key])) {
                $this->rows[$key]['product_category_id'] = (int) $this->bulkCategoryId;
            }
        }
    }

    public function applyBulkChannel(): void
    {
        if ($this->selected === [] || ! in_array($this->bulkChannel, [...ProductBulkUpdateService::CHANNEL_COLUMNS, 'active'], true)) {
            return;
        }

        $value = $this->bulkChannelValue === '1';

        foreach ($this->selected as $id) {
            $key = (int) $id;
            if (isset($this->rows[$key])) {
                $this->rows[$key][$this->bulkChannel] = $value;
            }
        }
    }

    public function save(ProductBulkUpdateService $service): void
    {
        $user = auth()->user();
        $company = app('current.company');
        abort_unless($user->isSuperAdmin() || $user->hasPermission('products.update', $company), 403);

        $changes = $this->dirtyChanges();
        if ($changes === []) {
            session()->flash('status', 'Nenhuma alteração para salvar.');

            return;
        }

        foreach ($changes as $id => $row) {
            if (isset($row['price']) && (float) $row['price'] <= 0) {
                $this->addError("rows.{$id}.price", 'O preço deve ser maior que zero.');

                return;
            }
        }

        $result = $service->apply($company, $changes, $this->lockedBranchId);

        $this->hydratePageRows();
        session()->flash('status', "{$result['updated']} produto(s) atualizado(s).");
        $this->returnToSetup();
    }

    /** @return array<int, array<string, mixed>> */
    public function getDirtyChangesProperty(): array
    {
        return $this->dirtyChanges();
    }

    /** @return array<int, array<string, mixed>> */
    private function dirtyChanges(): array
    {
        $dirty = [];

        foreach ($this->rows as $id => $row) {
            $orig = $this->originalRows[$id] ?? null;
            if (! $orig) {
                continue;
            }

            $diff = [];
            $name = trim((string) ($row['name'] ?? $orig['name']));
            if ($name !== $orig['name']) {
                $diff['name'] = $name;
            }
            $price = (float) str_replace(',', '.', (string) ($row['price'] ?? '0'));
            if (empty($row['is_variant']) && Money::toCents($price) !== Money::toCents((float) $orig['price'])) {
                $diff['price'] = $price;
            }

            if ((int) ($row['product_category_id'] ?? 0) !== (int) $orig['product_category_id']) {
                $diff['product_category_id'] = (int) $row['product_category_id'];
            }

            if ((bool) ($row['active'] ?? false) !== (bool) $orig['active']) {
                $diff['active'] = (bool) $row['active'];
            }

            foreach (ProductBulkUpdateService::CHANNEL_COLUMNS as $col) {
                if ((bool) ($row[$col] ?? false) !== (bool) $orig[$col]) {
                    $diff[$col] = (bool) $row[$col];
                }
            }

            if ($diff !== []) {
                $dirty[(int) $id] = $diff;
            }
        }

        return $dirty;
    }

    private function productsQuery()
    {
        return Product::query()
            ->withCount('branches')
            ->when($this->lockedBranchId !== null, fn ($q) => $q->whereHas('branches', fn ($b) => $b->where('branches.id', $this->lockedBranchId)))
            ->when(trim($this->search) !== '', fn ($q) => $q->where('name', 'like', '%'.trim($this->search).'%'))
            ->when($this->categoryFilter !== '', fn ($q) => $q->where('product_category_id', (int) $this->categoryFilter))
            ->when(in_array($this->channelFilter, ProductBulkUpdateService::CHANNEL_COLUMNS, true), fn ($q) => $q->where($this->channelFilter, true))
            ->when($this->statusFilter === 'active', fn ($q) => $q->where('active', true))
            ->when($this->statusFilter === 'inactive', fn ($q) => $q->where('active', false))
            ->orderBy('name')->orderBy('id');
    }

    private function hydratePageRows(): void
    {
        $products = $this->productsQuery()->paginate(50);

        $rows = [];
        foreach ($products->items() as $product) {
            $rows[$product->id] = [
                'name' => $product->name,
                'is_variant' => (bool) $product->is_variant,
                'branches_count' => (int) ($product->branches_count ?? 0),
                'price' => number_format((float) $product->price, 2, '.', ''),
                'product_category_id' => (int) $product->product_category_id,
                'active' => (bool) $product->active,
                'available_in_pdv' => (bool) $product->available_in_pdv,
                'available_in_delivery' => (bool) $product->available_in_delivery,
                'available_in_ifood' => (bool) $product->available_in_ifood,
                'available_in_99food' => (bool) $product->available_in_99food,
                'available_in_keeta' => (bool) $product->available_in_keeta,
                'available_in_totem' => (bool) $product->available_in_totem,
            ];
        }

        $this->selected = [];
        $this->rows = $rows;
        $this->originalRows = $rows;
    }

    public function render()
    {
        $dirty = $this->dirtyChanges();
        $sharedChangedCount = count(array_filter(
            array_keys($dirty),
            fn (int $id) => (int) ($this->rows[$id]['branches_count'] ?? 0) > 1
        ));

        return view('livewire.admin.products.bulk-edit', [
            'products' => $this->productsQuery()->paginate(50),
            'categories' => ProductCategory::orderBy('name')->get(['id', 'name']),
            'changedCount' => count($dirty),
            'sharedChangedCount' => $sharedChangedCount,
        ])->layout('layouts.app', ['title' => 'Edição em massa de produtos']);
    }
}
