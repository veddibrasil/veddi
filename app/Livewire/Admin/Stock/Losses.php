<?php

namespace App\Livewire\Admin\Stock;

use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Product;
use App\Models\StockItem;
use App\Models\StockItemBarcode;
use App\Models\StockItemLot;
use App\Models\StockItemMovement;
use App\Services\Supply\BarcodeResolver;
use App\Services\Supply\StockLossService;
use App\Support\Modules\ModuleAccess;
use App\Support\Stock\StockCsvBuilder;
use App\Support\Stock\StockUserPreferences;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Losses extends Component
{
    use EnsuresSupplyStockModule;
    use WithPagination;

    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    #[Url(as: 'item')]
    public ?int $itemFilter = null;

    // Form
    public bool $showForm = false;

    public string $form_target_type = 'supply'; // supply | resale

    public string $form_branch_id = '';

    public ?int $form_stock_item_id = null;

    public ?int $form_lot_id = null;

    public ?int $form_product_id = null;

    public string $form_quantity = '';

    public string $form_reason = '';

    public string $form_notes = '';

    public string $unknownBarcode = '';

    public string $linkStockItemId = '';

    // Micro-modal: criação rápida de insumo sem sair de Perdas
    public bool $showQuickItemModal = false;

    public string $quickItemName = '';

    public string $quickItemKind = 'ingredient';

    public string $quickItemUnit = 'un';

    public string $quickItemBarcode = '';

    #[Locked]
    public bool $canLoss = false;

    #[Locked]
    public bool $canManage = false;

    public function mount(): void
    {
        $company = $this->ensureSupplyStockModule();

        $this->canLoss = Gate::allows('supplies.loss');
        $this->canManage = Gate::allows('supplies.manage');

        if (! Gate::allows('supplies.view') && ! $this->canLoss) {
            abort(403);
        }

        $defaultBranch = StockUserPreferences::defaultBranchId(auth()->user(), $company, $this->branches());
        $this->form_branch_id = $defaultBranch ? (string) $defaultBranch : '';
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatingItemFilter(): void
    {
        $this->resetPage();
    }

    public function discardExpiringLot(int $lotId): void
    {
        abort_unless($this->canLoss, 403);
        $company = app('current.company');
        $lot = \App\Models\StockItemLot::query()
            ->where('company_id', $company->id)
            ->findOrFail($lotId);

        abort_unless(auth()->user()->canAccessBranch($company, (int) $lot->branch_id), 403);

        app(\App\Services\Supply\StockLotService::class)->discardLot($lot, auth()->id());
        session()->flash('status', "Lote {$lot->lot_code} descartado e baixado como perda.");
    }

    public function resetFilters(): void
    {
        $this->branchFilter = null;
        $this->itemFilter = null;
        $this->resetPage();
    }

    protected function rules(): array
    {
        if ($this->form_target_type === 'resale') {
            return [
                'form_branch_id' => ['required', 'integer'],
                'form_product_id' => ['required', 'integer'],
                'form_quantity' => ['required', 'integer', 'min:1'],
                'form_reason' => ['required', 'string', 'max:200'],
                'form_notes' => ['nullable', 'string', 'max:500'],
            ];
        }

        return [
            'form_branch_id' => ['required', 'integer'],
            'form_stock_item_id' => ['required', 'integer'],
            'form_quantity' => ['required', 'numeric', 'min:0.001'],
            'form_reason' => ['required', 'string', 'max:200'],
            'form_notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function updatedFormBranchId(): void
    {
        $this->form_lot_id = null;
    }

    public function updatedFormStockItemId(): void
    {
        $this->form_lot_id = null;
    }

    public function openForm(): void
    {
        $this->authorize('supplies.loss');

        $company = app('current.company');
        $defaultBranch = StockUserPreferences::defaultBranchId(auth()->user(), $company, $this->branches());

        $this->form_target_type = 'supply';
        $this->form_branch_id = $defaultBranch ? (string) $defaultBranch : '';
        $this->form_stock_item_id = null;
        $this->form_lot_id = null;
        $this->form_product_id = null;
        $this->form_quantity = '';
        $this->form_reason = '';
        $this->form_notes = '';
        $this->unknownBarcode = '';
        $this->showForm = true;
    }

    public function handleBarcodeScan(string $rawCode): void
    {
        if (! $this->canLoss) {
            return;
        }

        $code = BarcodeResolver::normalize($rawCode);
        if ($code === '') {
            return;
        }

        if (! $this->showForm) {
            $this->openForm();
        }

        $company = app('current.company');
        $resolved = app(BarcodeResolver::class)->resolve($company, $code);

        if (! $resolved->found || ! $resolved->stockItem) {
            $this->unknownBarcode = $code;
            $this->linkStockItemId = '';
            $this->dispatch(
                'stock-scan-feedback',
                status: 'warn',
                message: "Código {$code} não encontrado. Vincule a um insumo abaixo."
            );

            return;
        }

        $this->unknownBarcode = '';
        $step = $resolved->factorOverride ?? 1.0;

        if ($this->form_stock_item_id === $resolved->stockItem->id) {
            $current = is_numeric($this->form_quantity) ? (float) $this->form_quantity : 0.0;
            $this->form_quantity = (string) round($current + $step, 3);
        } else {
            $this->form_stock_item_id = $resolved->stockItem->id;
            $this->form_quantity = (string) $step;
        }

        $this->dispatch(
            'stock-scan-feedback',
            status: 'ok',
            message: "Selecionado: {$resolved->label()} (qtd: {$this->form_quantity} {$resolved->stockItem->unit})",
            focusSelector: '#loss-qty-input'
        );
    }

    public function linkUnknownBarcodeToItem(): void
    {
        $this->authorize('supplies.loss');
        $code = BarcodeResolver::normalize($this->unknownBarcode);
        $itemId = (int) $this->linkStockItemId;

        if ($code === '' || $itemId <= 0) {
            return;
        }

        $company = app('current.company');
        $resolver = app(BarcodeResolver::class);
        $item = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($itemId);

        if (! $item->barcode && ! $resolver->isBarcodeTakenInCompany($company->id, $code, $item->id)) {
            $item->update(['barcode' => $code]);
        } elseif ($item->barcode !== $code && ! $resolver->isBarcodeTakenInCompany($company->id, $code)) {
            StockItemBarcode::create([
                'company_id' => $company->id,
                'stock_item_id' => $item->id,
                'barcode' => $code,
            ]);
        }

        $this->unknownBarcode = '';
        $this->linkStockItemId = '';
        $this->handleBarcodeScan($code);
    }

    public function openQuickItemModal(string $prefillBarcode = ''): void
    {
        $this->authorize('supplies.manage');
        $this->quickItemName = '';
        $this->quickItemKind = 'ingredient';
        $this->quickItemUnit = 'un';
        $this->quickItemBarcode = BarcodeResolver::normalize($prefillBarcode);
        $this->resetErrorBag(['quickItemName', 'quickItemKind', 'quickItemUnit', 'quickItemBarcode']);
        $this->showQuickItemModal = true;
    }

    public function saveQuickItem(): void
    {
        $this->authorize('supplies.manage');

        $validated = $this->validate([
            'quickItemName' => ['required', 'string', 'max:150'],
            'quickItemKind' => ['required', 'in:ingredient,packaging,cleaning,disposable,other'],
            'quickItemUnit' => ['required', 'in:un,g,ml'],
            'quickItemBarcode' => ['nullable', 'string', 'max:60'],
        ], [
            'quickItemName.required' => 'Informe o nome do insumo.',
        ]);

        $company = app('current.company');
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

        $barcode = BarcodeResolver::normalize((string) ($validated['quickItemBarcode'] ?? ''));
        if ($barcode !== '' && app(BarcodeResolver::class)->isBarcodeTakenInCompany($company->id, $barcode)) {
            $this->addError('quickItemBarcode', 'Este código de barras já está em uso na empresa.');

            return;
        }

        $item = StockItem::create([
            'company_id' => $company->id,
            'name' => trim($validated['quickItemName']),
            'kind' => $validated['quickItemKind'],
            'unit' => $validated['quickItemUnit'],
            'purchase_unit_factor' => 1,
            'barcode' => $barcode !== '' ? $barcode : null,
            'active' => true,
        ]);

        $this->form_stock_item_id = $item->id;
        $this->unknownBarcode = '';
        $this->showQuickItemModal = false;
        session()->flash('status', "Insumo '{$item->name}' criado e selecionado.");
    }

    public function saveLoss(): void
    {
        $this->persistLoss();
        $this->showForm = false;
        session()->flash('status', 'Perda lançada.');
    }

    public function saveAndAddAnother(): void
    {
        $this->persistLoss();
        // Preserva filial e motivo para lançamentos em sequência (ex.: vários itens vencidos).
        $this->form_stock_item_id = null;
        $this->form_lot_id = null;
        $this->form_product_id = null;
        $this->form_quantity = '';
        $this->form_notes = '';
        $this->showForm = true;
        session()->flash('status', 'Perda lançada. Informe o próximo item.');
    }

    private function persistLoss(): void
    {
        $this->authorize('supplies.loss');
        $this->validate();

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $branch = Branch::withModule('stock')->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->findOrFail($this->form_branch_id);

        $lossService = app(StockLossService::class);

        if ($this->form_target_type === 'resale') {
            $product = Product::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->findOrFail($this->form_product_id);

            try {
                $lossService->recordResaleLoss(
                    $branch,
                    $product,
                    (int) $this->form_quantity,
                    $this->form_reason,
                    $this->form_notes ?: null,
                    auth()->user(),
                );
            } catch (DomainException $e) {
                $this->addError('form_product_id', $e->getMessage());
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'form_product_id' => $e->getMessage(),
                ]);
            }

            StockUserPreferences::rememberBranchId(auth()->user(), $company, $branch->id);

            return;
        }

        $item = StockItem::where('company_id', $company->id)
            ->findOrFail($this->form_stock_item_id);

        $lossService->recordSupplyLoss(
            $company,
            $branch,
            $item,
            (float) $this->form_quantity,
            $this->form_reason,
            $this->form_notes ?: null,
            $this->form_lot_id,
            auth()->id(),
        );

        StockUserPreferences::rememberBranchId(auth()->user(), $company, $branch->id);
    }

    public function reverseLoss(int $movementId): void
    {
        $this->authorize('supplies.loss');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $movement = StockItemMovement::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('type', StockItemMovement::TYPE_LOSS)
            ->findOrFail($movementId);

        $reversed = app(StockLossService::class)->reverseSupplyLoss($company, $movement, auth()->id());

        session()->flash('status', $reversed ? 'Perda estornada.' : 'Esta perda já foi estornada anteriormente.');
    }

    public function exportCsv(): mixed
    {
        if (! Gate::allows('supplies.view') && ! $this->canLoss) {
            abort(403);
        }

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $query = StockItemMovement::with(['stockItem', 'branch', 'user'])
            ->where('company_id', $company->id)
            ->whereIn('type', [StockItemMovement::TYPE_LOSS, StockItemMovement::TYPE_LOSS_REVERSAL])
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->when($this->itemFilter, fn ($q) => $q->where('stock_item_id', $this->itemFilter));

        return StockCsvBuilder::streamDownload(
            'perdas-estoque.csv',
            ['data', 'item', 'unidade', 'filial', 'tipo', 'quantidade', 'motivo', 'observacoes', 'usuario'],
            function (callable $emit) use ($query): void {
                foreach ($query->lazyByIdDesc(500) as $mov) {
                    $emit([
                        $mov->created_at?->format('Y-m-d H:i:s') ?? '',
                        $mov->stockItem?->name ?? '',
                        $mov->stockItem?->unit ?? '',
                        $mov->branch?->name ?? '',
                        $mov->type === StockItemMovement::TYPE_LOSS ? 'Perda' : 'Estorno',
                        StockCsvBuilder::decimal((float) $mov->quantity, 3),
                        $mov->reason ?? '',
                        $mov->notes ?? '',
                        $mov->user?->name ?? '',
                    ]);
                }
            }
        );
    }

    public function branches()
    {
        return $this->stockEnabledBranches();
    }

    public function render()
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $query = StockItemMovement::with(['stockItem', 'branch', 'user'])
            ->where('company_id', $company->id)
            ->whereIn('type', [StockItemMovement::TYPE_LOSS, StockItemMovement::TYPE_LOSS_REVERSAL])
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->when($this->itemFilter, fn ($q) => $q->where('stock_item_id', $this->itemFilter))
            ->latest();

        $stockItems = StockItem::where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'track_expiration']);

        $movements = $query->paginate(20);
        $lossIds = $movements->where('type', StockItemMovement::TYPE_LOSS)->pluck('id');
        $reversedReasons = $lossIds->isNotEmpty()
            ? StockItemMovement::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('type', StockItemMovement::TYPE_LOSS_REVERSAL)
                ->whereIn('reason', $lossIds->map(fn ($id) => "Estorno da perda #{$id}")->all())
                ->pluck('reason')
                ->flip()
                ->all()
            : [];

        $defaultReasons = [
            'Vencido',
            'Queimado / erro preparo',
            'Quebrado / derramado',
            'Uso interno / equipe',
            'Cortesia / amostra',
            'Avaria entrega',
        ];

        $recentCustomReasons = StockItemMovement::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('type', StockItemMovement::TYPE_LOSS)
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->whereNotNull('reason')
            ->where('reason', '!=', '')
            ->whereNotIn('reason', $defaultReasons)
            ->latest('id')
            ->limit(20)
            ->pluck('reason')
            ->unique()
            ->take(3)
            ->values()
            ->all();

        $reasonChips = array_values(array_unique(array_merge($defaultReasons, $recentCustomReasons)));

        $effectiveFormBranchId = $lockedBranchId ?? ($this->form_branch_id !== '' ? (int) $this->form_branch_id : null);

        $branchBalances = $effectiveFormBranchId !== null
            ? BranchStockItem::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $effectiveFormBranchId)
                ->pluck('quantity', 'stock_item_id')
                ->all()
            : [];

        $resaleProducts = $effectiveFormBranchId !== null
            ? DB::table('branch_product')
                ->join('products', 'products.id', '=', 'branch_product.product_id')
                ->where('products.company_id', $company->id)
                ->where('products.active', true)
                ->where('branch_product.branch_id', $effectiveFormBranchId)
                ->where('branch_product.track_stock', true)
                ->orderBy('products.name')
                ->get(['products.id', 'products.name', 'branch_product.quantity'])
            : collect();

        $allowedBranches = $this->branches();
        $allowedBranchIds = $allowedBranches->pluck('id')->all();
        $moduleAccess = app(ModuleAccess::class);

        // Lotes dentro da janela de aviso de cada insumo (`expiration_alert_days`, padrão 7) ou já vencidos.
        $expiringLots = config('stock.fefo_enabled', true) && $allowedBranchIds !== []
            ? StockItemLot::query()
                ->with(['stockItem', 'branch'])
                ->where('company_id', $company->id)
                ->whereIn('branch_id', $allowedBranchIds)
                ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
                ->whereHas('stockItem', fn ($q) => $q->withoutGlobalScopes()->whereNull('deleted_at')->where('active', true))
                ->whereIn('status', [StockItemLot::STATUS_OPEN, StockItemLot::STATUS_EXPIRED])
                ->where('remaining_quantity', '>', 0)
                ->whereDate('expires_at', '<=', now()->addDays(365)->toDateString())
                ->orderBy('expires_at')
                ->limit(300)
                ->get()
                ->filter(function (StockItemLot $lot) use ($moduleAccess) {
                    if (! $lot->stockItem || ! $lot->stockItem->active || $lot->stockItem->trashed()) {
                        return false;
                    }
                    if (! $moduleAccess->has((int) $lot->branch_id, 'stock')) {
                        return false;
                    }
                    $days = max(1, (int) ($lot->stockItem->expiration_alert_days ?: 7));

                    return $lot->expires_at->lte(now()->addDays($days)->endOfDay());
                })
                ->take(30)
                ->values()
            : collect();

        $availableLots = ($this->form_target_type === 'supply' && $this->form_stock_item_id && $effectiveFormBranchId !== null && config('stock.fefo_enabled', true))
            ? StockItemLot::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $effectiveFormBranchId)
                ->where('stock_item_id', $this->form_stock_item_id)
                ->whereIn('status', [StockItemLot::STATUS_OPEN, StockItemLot::STATUS_EXPIRED])
                ->where('remaining_quantity', '>', 0)
                ->orderBy('expires_at')
                ->orderBy('id')
                ->get(['id', 'lot_code', 'expires_at', 'remaining_quantity', 'status'])
            : collect();

        return view('livewire.admin.stock.losses', [
            'movements' => $movements,
            'expiringLots' => $expiringLots,
            'availableLots' => $availableLots,
            'branches' => $allowedBranches,
            'stockItems' => $stockItems,
            'resaleProducts' => $resaleProducts,
            'reversedReasons' => $reversedReasons,
            'reasonChips' => $reasonChips,
            'branchBalances' => $branchBalances,
            'hasFilters' => $this->branchFilter !== null || $this->itemFilter !== null,
        ])->layout('layouts.app', ['title' => 'Perdas e uso interno']);
    }
}
