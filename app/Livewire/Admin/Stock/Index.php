<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Scopes\CompanyScope;
use App\Models\StockMovement;
use App\Services\Order\StockService;
use App\Services\Supply\BarcodeResolver;
use App\Support\Stock\StockCsvBuilder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    #[Url(as: 'search')]
    public string $search = '';

    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    #[Url(as: 'low')]
    public bool $showLowStockOnly = false;

    // Modal de ajuste
    public ?int $adjustingProductId = null;

    public ?int $adjustingBranchId = null;

    public string $adjustProductName = '';

    public string $adjustMode = 'add';

    public string $adjustQuantity = '';

    public string $adjustNotes = '';

    public int $currentQuantity = 0;

    // Modal de histórico de movimentações de revenda
    public ?int $historyProductId = null;

    public ?int $historyBranchId = null;

    public string $historyProductName = '';

    public bool $showHistoryModal = false;

    // Travados: o navegador reescrevia isSuperAdmin=true e pulava as checagens de empresa.
    #[Locked]
    public bool $isSuperAdmin = false;

    #[Locked]
    public bool $canAdjust = false;

    #[Locked]
    public bool $canToggle = false;

    protected function rules(): array
    {
        return [
            'adjustMode' => ['required', 'in:add,subtract,set'],
            'adjustQuantity' => ['required', 'integer', 'min:0'],
            'adjustNotes' => ['required', 'string', 'max:500'],
        ];
    }

    protected function messages(): array
    {
        return [
            'adjustQuantity.required' => 'Informe a quantidade.',
            'adjustQuantity.integer' => 'Informe um número inteiro.',
            'adjustQuantity.min' => 'A quantidade deve ser zero ou maior.',
            'adjustNotes.required' => 'Informe a observação para auditoria.',
        ];
    }

    public function mount(): void
    {
        $user = auth()->user();
        $this->isSuperAdmin = $user->isSuperAdmin();

        if ($this->isSuperAdmin) {
            $this->canAdjust = $this->canToggle = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            // Sem stock.view a tela some do menu; sem isto ainda abria pela URL.
            abort_unless($user->hasPermission('stock.view', $company), 403);
            $this->canAdjust = $user->hasPermission('stock.adjust', $company);
            $this->canToggle = $user->hasPermission('stock.toggle', $company);
        }

        if ($fixedBranchId = $this->scopedBranchId()) {
            // Papel preso à filial: filtra fixo para a filial vinculada
            $this->branchFilter = $fixedBranchId;
        } else {
            $branches = Branch::where('active', true)->get();
            // ?filial= vem dos atalhos das sugestões de venda; só vale filial ativa do tenant.
            $requested = filter_var(request()->query('filial'), FILTER_VALIDATE_INT);
            if ($branches->count() === 1) {
                $this->branchFilter = $branches->first()->id;
            } elseif ($requested && $branches->contains('id', $requested)) {
                $this->branchFilter = $requested;
            }
        }
    }

    /** Filial fixa de papéis presos a uma filial (não depende do middleware, que não roda nos updates). */
    private function scopedBranchId(): ?int
    {
        return app()->bound('current.company')
            ? auth()->user()->lockedBranchId(app('current.company'))
            : null;
    }

    private function currentCompanyId(): ?int
    {
        if (auth()->user()->isSuperAdmin()) {
            return null;
        }

        return app()->bound('current.company')
            ? app('current.company')->id
            : auth()->user()->companies()->first()?->id;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatingShowLowStockOnly(): void
    {
        $this->resetPage();
    }

    public function handleBarcodeScan(string $rawCode): void
    {
        $code = BarcodeResolver::normalize($rawCode);
        if ($code === '') {
            return;
        }

        $company = app()->bound('current.company')
            ? app('current.company')
            : auth()->user()->companies()->first();

        if (! $company) {
            return;
        }

        $branch = $this->branchFilter
            ? Branch::withoutGlobalScope(CompanyScope::class)->where('company_id', $company->id)->find($this->branchFilter)
            : null;

        $resolved = app(BarcodeResolver::class)->resolve($company, $code, $branch);

        if ($resolved->found && $resolved->product) {
            $this->search = $code;
            $this->resetPage();

            if ($branch && $resolved->tracksProductStock && $this->canAdjust) {
                $this->openAdjustModal($resolved->product->id, $branch->id);
            }

            $highlightBranchId = $branch?->id ?? DB::table('branch_product')
                ->where('product_id', $resolved->product->id)
                ->whereIn('branch_id', $this->scopedBranchId()
                    ? [$this->scopedBranchId()]
                    : Branch::where('active', true)->pluck('id'))
                ->orderBy('branch_id')
                ->value('branch_id');

            $highlightSelector = $highlightBranchId
                ? "#stock-product-row-{$resolved->product->id}-{$highlightBranchId}"
                : "#stock-product-row-{$resolved->product->id}";

            $this->dispatch(
                'stock-scan-feedback',
                status: 'ok',
                message: "Produto encontrado: {$resolved->product->name}",
                highlightSelector: $highlightSelector
            );

            return;
        }

        $this->dispatch(
            'stock-scan-feedback',
            status: 'warn',
            message: "Código {$code} não encontrado nos produtos de revenda."
        );
    }

    private function checkPermission(string $permission): void
    {
        if (auth()->user()->isSuperAdmin()) {
            return;
        }

        $company = app()->bound('current.company')
            ? app('current.company')
            : auth()->user()->companies()->first();

        if (! $company || ! auth()->user()->hasPermission($permission, $company)) {
            $this->dispatch('notify', type: 'error', message: 'Sem permissão para esta ação.');
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }
    }

    /**
     * Garante que produto/filial informados (potencialmente vindos de um método
     * público Livewire) pertencem à empresa do ator — nunca confiar no ID sozinho.
     */
    private function assertBelongsToCurrentCompany(?int $productId = null, ?int $branchId = null): void
    {
        if (auth()->user()->isSuperAdmin()) {
            return;
        }

        $companyId = $this->currentCompanyId();

        if (! $companyId) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        if ($productId && Product::withoutGlobalScope(CompanyScope::class)
            ->where('id', $productId)->where('company_id', $companyId)->doesntExist()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        if ($branchId && Branch::withoutGlobalScope(CompanyScope::class)
            ->where('id', $branchId)->where('company_id', $companyId)->doesntExist()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        if ($branchId && ($fixed = $this->scopedBranchId()) && $fixed !== $branchId) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }
    }

    public function openAdjustModal(int $productId, int $branchId): void
    {
        $this->checkPermission('stock.adjust');
        $this->assertBelongsToCurrentCompany($productId, $branchId);

        $pivot = DB::table('branch_product')
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->first();

        $product = Product::withoutGlobalScope(CompanyScope::class)->find($productId);

        $this->adjustingProductId = $productId;
        $this->adjustingBranchId = $branchId;
        $this->adjustProductName = $product?->name ?? '';
        $this->currentQuantity = $pivot?->quantity ?? 0;
        $this->adjustMode = 'add';
        $this->adjustQuantity = '';
        $this->adjustNotes = '';
    }

    public function applyAdjustment(): void
    {
        $this->checkPermission('stock.adjust');
        $this->assertBelongsToCurrentCompany($this->adjustingProductId, $this->adjustingBranchId);
        $this->validate($this->rules(), $this->messages());

        $branch = Branch::withoutGlobalScope(CompanyScope::class)->findOrFail($this->adjustingBranchId);
        $product = Product::withoutGlobalScope(CompanyScope::class)->findOrFail($this->adjustingProductId);
        $qty = (int) $this->adjustQuantity;

        $service = app(StockService::class);

        match ($this->adjustMode) {
            'add' => $service->adjust($branch, $product, $qty, $this->adjustNotes, auth()->user()),
            'subtract' => $service->adjust($branch, $product, -$qty, $this->adjustNotes, auth()->user()),
            'set' => $service->setQuantity($branch, $product, $qty, $this->adjustNotes, auth()->user()),
        };

        $this->reset(['adjustingProductId', 'adjustingBranchId', 'adjustProductName', 'adjustQuantity', 'adjustNotes', 'currentQuantity']);
        session()->flash('status', 'Estoque atualizado com sucesso.');
    }

    public function openHistoryModal(int $productId, int $branchId): void
    {
        $this->assertBelongsToCurrentCompany($productId, $branchId);
        $product = Product::withoutGlobalScope(CompanyScope::class)->find($productId);

        $this->historyProductId = $productId;
        $this->historyBranchId = $branchId;
        $this->historyProductName = $product?->name ?? '';
        $this->showHistoryModal = true;
    }

    public function closeHistoryModal(): void
    {
        $this->showHistoryModal = false;
        $this->historyProductId = null;
        $this->historyBranchId = null;
        $this->historyProductName = '';
    }

    public function toggleTracking(int $productId, int $branchId): void
    {
        $this->checkPermission('stock.toggle');
        $this->assertBelongsToCurrentCompany($productId, $branchId);

        $pivot = DB::table('branch_product')
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->first();

        $branch = Branch::withoutGlobalScope(CompanyScope::class)->findOrFail($branchId);
        $product = Product::withoutGlobalScope(CompanyScope::class)->findOrFail($productId);

        try {
            app(StockService::class)->toggleTracking($branch, $product, ! ($pivot?->track_stock ?? false));
        } catch (\RuntimeException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    private function hasSupplyModule(): bool
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        return (bool) ($company?->canUseSupplyStock() && $company->stock_module_enabled);
    }

    public function exportCsv(): mixed
    {
        $fixedBranchId = $this->scopedBranchId();
        $branches = $fixedBranchId
            ? Branch::where('id', $fixedBranchId)->where('active', true)->get()
            : Branch::where('active', true)->orderBy('name')->get();
        $branchIds = $branches->pluck('id');
        $branchNames = $branches->pluck('name', 'id');

        $query = DB::table('branch_product')
            ->join('products', 'products.id', '=', 'branch_product.product_id')
            ->join('product_categories', 'product_categories.id', '=', 'products.product_category_id')
            ->where('products.active', true)
            ->whereIn('branch_product.branch_id', $branchIds);

        if (! $this->isSuperAdmin && $this->currentCompanyId()) {
            $query->where('products.company_id', $this->currentCompanyId());
        }
        $effectiveBranch = $fixedBranchId ?? $this->branchFilter;
        if ($effectiveBranch) {
            $query->where('branch_product.branch_id', $effectiveBranch);
        }
        if ($this->search) {
            $term = '%'.$this->search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('products.name', 'like', $term)
                    ->orWhere('products.barcode', 'like', $term);
            });
        }
        if ($this->showLowStockOnly) {
            $query->where('branch_product.track_stock', true)
                ->whereColumn('branch_product.quantity', '<=', 'branch_product.min_quantity');
        }

        $query->select(
            'branch_product.branch_id',
            'products.name as product_name',
            'products.barcode as product_barcode',
            'product_categories.name as category_name',
            'branch_product.track_stock',
            'branch_product.quantity',
            'branch_product.min_quantity',
            'branch_product.available',
        )->orderBy('product_categories.name')->orderBy('products.name');

        return StockCsvBuilder::streamDownload(
            'estoque-revenda.csv',
            ['filial', 'categoria', 'produto', 'codigo_barras', 'controla_estoque', 'saldo', 'minimo', 'disponivel'],
            function (callable $emit) use ($query, $branchNames): void {
                foreach ($query->cursor() as $row) {
                    $emit([
                        $branchNames->get($row->branch_id, ''),
                        $row->category_name,
                        $row->product_name,
                        $row->product_barcode ?? '',
                        $row->track_stock ? 'Sim' : 'Não',
                        (string) (int) $row->quantity,
                        (string) (int) $row->min_quantity,
                        $row->available ? 'Sim' : 'Não',
                    ]);
                }
            }
        );
    }

    public function render()
    {
        // Filiais da empresa (CompanyScope aplicado automaticamente)
        // Branch manager: restringe à filial vinculada
        $fixedBranchId = $this->scopedBranchId();
        if ($fixedBranchId) {
            $this->branchFilter = $fixedBranchId;
        }

        $branches = $fixedBranchId
            ? Branch::where('id', $fixedBranchId)->where('active', true)->get()
            : Branch::where('active', true)->orderBy('name')->get();
        $branchIds = $branches->pluck('id');

        $query = DB::table('branch_product')
            ->join('products', 'products.id', '=', 'branch_product.product_id')
            ->join('product_categories', 'product_categories.id', '=', 'products.product_category_id')
            ->where('products.active', true)
            ->whereIn('branch_product.branch_id', $branchIds); // garante escopo da empresa

        // Filtro adicional por company_id nos produtos (dupla garantia)
        if (! $this->isSuperAdmin && $this->currentCompanyId()) {
            $query->where('products.company_id', $this->currentCompanyId());
        }

        if ($this->branchFilter) {
            $query->where('branch_product.branch_id', $this->branchFilter);
        }

        if ($this->search) {
            $term = '%'.$this->search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('products.name', 'like', $term)
                    ->orWhere('products.barcode', 'like', $term);
            });
        }

        if ($this->showLowStockOnly) {
            $query->where('branch_product.track_stock', true)
                ->whereColumn('branch_product.quantity', '<=', 'branch_product.min_quantity');
        }

        $items = $query
            ->select(
                'branch_product.branch_id',
                'branch_product.product_id',
                'branch_product.quantity',
                'branch_product.min_quantity',
                'branch_product.track_stock',
                'branch_product.available',
                'products.name as product_name',
                'products.barcode as product_barcode',
                'product_categories.name as category_name'
            )
            ->orderBy('product_categories.name')
            ->orderBy('products.name')
            ->paginate(20);

        $lowStockCount = DB::table('branch_product')
            ->join('products', 'products.id', '=', 'branch_product.product_id')
            ->whereIn('branch_product.branch_id', $branchIds)
            ->where('branch_product.track_stock', true)
            ->whereColumn('branch_product.quantity', '<=', 'branch_product.min_quantity')
            ->when(! $this->isSuperAdmin && $this->currentCompanyId(), fn ($q) => $q->where('products.company_id', $this->currentCompanyId()))
            ->count();

        $historyMovements = collect();
        $effectiveHistoryBranchId = $fixedBranchId ?? $this->historyBranchId;
        if ($this->showHistoryModal && $this->historyProductId && $effectiveHistoryBranchId) {
            $historyMovements = StockMovement::withoutGlobalScopes()
                ->with(['user', 'order'])
                ->where('branch_id', $effectiveHistoryBranchId)
                ->where('product_id', $this->historyProductId)
                ->when(! $this->isSuperAdmin && $this->currentCompanyId(), fn ($q) => $q->where('company_id', $this->currentCompanyId()))
                ->latest('id')
                ->limit(30)
                ->get();
        }

        return view('livewire.admin.stock.index', compact('items', 'branches', 'lowStockCount', 'historyMovements'))
            // Mesmo nome do título da tela: com o módulo de insumos esta é a aba "Revenda".
            ->layout('layouts.app', ['title' => $this->hasSupplyModule() ? 'Revenda' : 'Estoque']);
    }
}
