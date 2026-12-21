<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Product;
use App\Models\StockItem;
use App\Models\StockItemBarcode;
use App\Models\StockItemMovement;
use App\Services\Order\StockService;
use App\Services\Supply\BarcodeResolver;
use App\Support\Stock\StockUserPreferences;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Losses extends Component
{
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
        $this->canLoss = Gate::allows('supplies.loss');
        $this->canManage = Gate::allows('supplies.manage');

        if (! Gate::allows('supplies.view') && ! $this->canLoss) {
            abort(403);
        }

        $company = app('current.company');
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

    public function openForm(): void
    {
        $this->authorize('supplies.loss');

        $company = app('current.company');
        $defaultBranch = StockUserPreferences::defaultBranchId(auth()->user(), $company, $this->branches());

        $this->form_target_type = 'supply';
        $this->form_branch_id = $defaultBranch ? (string) $defaultBranch : '';
        $this->form_stock_item_id = null;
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

        if ($this->form_target_type === 'resale') {
            $product = Product::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->findOrFail($this->form_product_id);

            $tracks = DB::table('branch_product')
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->where('track_stock', true)
                ->exists();

            if (! $tracks) {
                $this->addError('form_product_id', 'Este produto não está com controle de estoque ativo nesta filial.');
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'form_product_id' => 'Este produto não está com controle de estoque ativo nesta filial.',
                ]);
            }

            $note = 'Perda ('.trim($this->form_reason).')';
            if (trim($this->form_notes) !== '') {
                $note .= ' — '.trim($this->form_notes);
            }

            app(StockService::class)->adjust($branch, $product, -((int) $this->form_quantity), $note, auth()->user());
            StockUserPreferences::rememberBranchId(auth()->user(), $company, $branch->id);

            return;
        }

        $item = StockItem::where('company_id', $company->id)
            ->findOrFail($this->form_stock_item_id);

        $qty = (float) $this->form_quantity;

        DB::transaction(function () use ($company, $branch, $item, $qty) {
            $pivot = BranchStockItem::where('branch_id', $branch->id)
                ->where('stock_item_id', $item->id)
                ->lockForUpdate()
                ->first();

            $currentQty = $pivot ? (float) $pivot->quantity : 0.0;
            $newQty = round($currentQty - $qty, 3);

            if ($pivot) {
                $pivot->update(['quantity' => $newQty]);
            } else {
                BranchStockItem::create([
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'stock_item_id' => $item->id,
                    'quantity' => $newQty,
                    'avg_cost' => null,
                ]);
            }

            StockItemMovement::create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'stock_item_id' => $item->id,
                'type' => StockItemMovement::TYPE_LOSS,
                'quantity' => -$qty,
                'quantity_after' => $newQty,
                'unit_cost' => $pivot?->avg_cost,
                'user_id' => auth()->id(),
                'reason' => $this->form_reason,
                'notes' => $this->form_notes ?: null,
            ]);

            \App\Jobs\PauseProductsBySupplyJob::dispatch($branch->id, $company->id)->afterCommit();
        });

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

        $qty = abs((float) $movement->quantity);
        $reversalReason = "Estorno da perda #{$movement->id}";

        $reversed = DB::transaction(function () use ($company, $movement, $qty, $reversalReason) {
            $pivot = BranchStockItem::where('branch_id', $movement->branch_id)
                ->where('stock_item_id', $movement->stock_item_id)
                ->lockForUpdate()
                ->first();

            $alreadyReversed = StockItemMovement::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $movement->branch_id)
                ->where('stock_item_id', $movement->stock_item_id)
                ->where('type', StockItemMovement::TYPE_LOSS_REVERSAL)
                ->where('reason', $reversalReason)
                ->exists();

            if ($alreadyReversed) {
                return false;
            }

            $currentQty = $pivot ? (float) $pivot->quantity : 0.0;
            $newQty = round($currentQty + $qty, 3);

            if ($pivot) {
                $pivot->update(['quantity' => $newQty]);
            } else {
                BranchStockItem::create([
                    'company_id' => $company->id,
                    'branch_id' => $movement->branch_id,
                    'stock_item_id' => $movement->stock_item_id,
                    'quantity' => $newQty,
                    'avg_cost' => null,
                ]);
            }

            StockItemMovement::create([
                'company_id' => $company->id,
                'branch_id' => $movement->branch_id,
                'stock_item_id' => $movement->stock_item_id,
                'type' => StockItemMovement::TYPE_LOSS_REVERSAL,
                'quantity' => $qty,
                'quantity_after' => $newQty,
                'unit_cost' => $movement->unit_cost,
                'user_id' => auth()->id(),
                'reason' => $reversalReason,
            ]);

            \App\Jobs\PauseProductsBySupplyJob::dispatch($movement->branch_id, $company->id)->afterCommit();

            return true;
        });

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

        $rows = StockItemMovement::with(['stockItem', 'branch', 'user'])
            ->where('company_id', $company->id)
            ->whereIn('type', [StockItemMovement::TYPE_LOSS, StockItemMovement::TYPE_LOSS_REVERSAL])
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->when($this->itemFilter, fn ($q) => $q->where('stock_item_id', $this->itemFilter))
            ->latest('id')
            ->limit(5000)
            ->get();

        $cell = fn (mixed $v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'{$v}" : (string) $v;

        return response()->streamDownload(function () use ($rows, $cell) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['data', 'item', 'unidade', 'filial', 'tipo', 'quantidade', 'motivo', 'observacoes', 'usuario'], ';');
            foreach ($rows as $mov) {
                fputcsv($handle, [
                    $mov->created_at?->format('Y-m-d H:i:s') ?? '',
                    $cell($mov->stockItem?->name ?? ''),
                    $mov->stockItem?->unit ?? '',
                    $cell($mov->branch?->name ?? ''),
                    $mov->type === StockItemMovement::TYPE_LOSS ? 'Perda' : 'Estorno',
                    number_format((float) $mov->quantity, 3, '.', ''),
                    $cell($mov->reason ?? ''),
                    $cell($mov->notes ?? ''),
                    $cell($mov->user?->name ?? ''),
                ], ';');
            }
            fclose($handle);
        }, 'perdas-estoque.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function branches()
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Branch::withModule('stock')->where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get();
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
            ->get(['id', 'name', 'unit']);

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

        // Lotes dentro da janela de aviso de cada insumo (`expiration_alert_days`, padrão 7) ou já vencidos.
        $expiringLots = config('stock.fefo_enabled', true)
            ? \App\Models\StockItemLot::query()
                ->with(['stockItem', 'branch'])
                ->where('company_id', $company->id)
                ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
                ->whereIn('status', [\App\Models\StockItemLot::STATUS_OPEN, \App\Models\StockItemLot::STATUS_EXPIRED])
                ->where('remaining_quantity', '>', 0)
                ->whereDate('expires_at', '<=', now()->addDays(365)->toDateString())
                ->orderBy('expires_at')
                ->limit(300)
                ->get()
                ->filter(function (\App\Models\StockItemLot $lot) {
                    $days = max(1, (int) ($lot->stockItem?->expiration_alert_days ?: 7));

                    return $lot->expires_at->lte(now()->addDays($days)->endOfDay());
                })
                ->take(30)
                ->values()
            : collect();

        return view('livewire.admin.stock.losses', [
            'movements' => $movements,
            'expiringLots' => $expiringLots,
            'branches' => $this->branches(),
            'stockItems' => $stockItems,
            'resaleProducts' => $resaleProducts,
            'reversedReasons' => $reversedReasons,
            'reasonChips' => $reasonChips,
            'branchBalances' => $branchBalances,
            'hasFilters' => $this->branchFilter !== null || $this->itemFilter !== null,
        ])->layout('layouts.app', ['title' => 'Perdas e uso interno']);
    }
}
