<?php

namespace App\Livewire\Admin\Stock;

use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\StockItem;
use App\Models\StockItemBarcode;
use App\Services\Supply\BarcodeResolver;
use App\Services\Supply\StockCountService;
use App\Support\Stock\StockUserPreferences;
use DomainException;
use Flux\Flux;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Count extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;
    use EnsuresSupplyStockModule;
    use WithPagination;

    // List mode
    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    #[Url(as: 'open')]
    public ?int $openFilter = null;

    // Active count
    #[Locked]
    public ?int $countId = null;

    public bool $countOpen = false;

    // Create form
    public string $new_branch_id = '';

    public string $new_scope = '';

    public bool $new_blind = false;

    // Per-item counting: [ line_id => counted_value ]
    public array $counted = [];

    // Modo bipagem na contagem: 'increment' (+1) ou 'locate' (localizar e digitar)
    public string $scanMode = 'increment';

    // Filtros e UX da contagem ativa
    public string $activeSearch = '';

    public string $activeFilter = 'all'; // all | pending | divergent

    public ?int $lastSavedLineId = null;

    // Micro-modal: vínculo de código desconhecido na contagem
    public bool $showBarcodeLinkModal = false;

    public string $unknownBarcode = '';

    public string $linkStockItemId = '';

    #[Locked]
    public bool $canCount = false;

    public ?int $viewingCountId = null;

    public bool $showViewModal = false;

    public function mount(): void
    {
        $company = $this->ensureSupplyStockModule();

        $this->canCount = Gate::allows('supplies.count');

        if (! Gate::allows('supplies.view') && ! $this->canCount) {
            abort(403);
        }

        $defaultBranch = StockUserPreferences::defaultBranchId(auth()->user(), $company, $this->branches());
        $this->new_branch_id = $defaultBranch ? (string) $defaultBranch : '';

        if ($this->openFilter) {
            $lockedBranchId = auth()->user()?->lockedBranchId($company);
            $target = StockCount::where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
                ->find($this->openFilter);

            if ($target) {
                if ($target->status === 'open') {
                    $this->openCount($target->id);
                } else {
                    $this->viewingCountId = $target->id;
                    $this->showViewModal = true;
                }
            }
        }
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->branchFilter = null;
        $this->openFilter = null;
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->authorize('supplies.count');

        $company = app('current.company');
        $defaultBranch = StockUserPreferences::defaultBranchId(auth()->user(), $company, $this->branches());

        $this->new_branch_id = $defaultBranch ? (string) $defaultBranch : '';
        $this->new_scope = '';
        $this->new_blind = false;
        $this->resetErrorBag();
        Flux::modal('new-count')->show();
    }

    public function createCount(): void
    {
        $this->authorize('supplies.count');

        $this->validate([
            'new_branch_id' => ['required', 'integer'],
        ]);

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $branch = Branch::withModule('stock')->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->findOrFail($this->new_branch_id);

        $scope = trim($this->new_scope) ?: null;

        try {
            $count = app(StockCountService::class)->create($company, $branch, $scope, $this->new_blind);
        } catch (DomainException $e) {
            $this->addError('new_scope', $e->getMessage());

            return;
        }

        if (! $count) {
            $this->addError('new_scope', 'Já existe uma contagem em andamento para esta filial e escopo. Continue ou descarte a contagem aberta antes de iniciar outra.');

            return;
        }

        StockUserPreferences::rememberBranchId(auth()->user(), $company, $branch->id);

        $this->openCount($count->id);
        Flux::modal('new-count')->close();
        session()->flash('status', 'Contagem iniciada.');
    }

    public function openCount(int $id): void
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $count = StockCount::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->find($id);
        abort_unless($count !== null, 404);

        if ($count->status !== 'open') {
            $this->closeCountPanel();
            $this->viewingCountId = $count->id;
            $this->showViewModal = true;

            return;
        }

        $this->countId = $count->id;
        $this->countOpen = true;
        $this->activeSearch = '';
        $this->activeFilter = 'all';
        $this->lastSavedLineId = null;
        $this->counted = [];

        $lines = StockCountLine::where('stock_count_id', $count->id)->get();
        foreach ($lines as $line) {
            $this->counted[$line->id] = $line->counted !== null ? (string) $line->counted : '';
        }
    }

    public function closeCountPanel(): void
    {
        $this->countOpen = false;
        $this->countId = null;
        $this->counted = [];
    }

    public function updatedCounted(mixed $value, string $key): void
    {
        if (! $this->canCount || ! $this->countOpen) {
            return;
        }

        $lineId = (int) $key;
        $this->resetErrorBag("counted.{$lineId}");

        if ($value === null || (is_string($value) && trim($value) === '')) {
            $this->counted[$lineId] = '';
            $this->saveLine($lineId, '', flash: false);

            return;
        }

        if (! is_numeric($value) || (float) $value < 0) {
            $this->addError("counted.{$lineId}", 'Informe um número maior ou igual a zero.');

            return;
        }

        $this->saveLine($lineId, flash: false);
    }

    public function adjustLineBy(int $lineId, float $delta): void
    {
        $this->authorize('supplies.count');

        $current = isset($this->counted[$lineId]) && is_numeric($this->counted[$lineId])
            ? (float) $this->counted[$lineId]
            : 0.0;

        $next = max(0.0, round($current + $delta, 3));
        $this->counted[$lineId] = (string) $next;
        $this->saveLine($lineId, flash: false);
    }

    public function confirmExpected(int $lineId): void
    {
        $this->authorize('supplies.count');

        $count = $this->activeCount();
        if (! $count || $count->blind) {
            return;
        }

        $line = StockCountLine::where('stock_count_id', $count->id)->findOrFail($lineId);
        $liveQty = BranchStockItem::withoutGlobalScopes()
            ->where('branch_id', $count->branch_id)
            ->where('stock_item_id', $line->stock_item_id)
            ->value('quantity');

        $expected = round($liveQty !== null ? (float) $liveQty : (float) ($line->expected ?? 0.0), 3);

        $line->update([
            'expected' => $expected,
            'counted' => $expected,
            'counted_at' => now(),
        ]);

        $this->counted[$lineId] = (string) $expected;
        $this->lastSavedLineId = $line->id;
    }

    public function saveLine(int $lineId, mixed $value = null, bool $flash = true): void
    {
        $this->authorize('supplies.count');

        $count = $this->activeCount();
        if (! $count) {
            return;
        }

        if ($value !== null) {
            $raw = $value;
            $this->counted[$lineId] = is_string($value) ? trim($value) : (string) $value;
        } else {
            $raw = $this->counted[$lineId] ?? '';
        }

        $line = StockCountLine::where('stock_count_id', $count->id)
            ->findOrFail($lineId);

        if ($raw === '' || (is_string($raw) && trim($raw) === '')) {
            $line->update([
                'counted' => null,
                'counted_at' => null,
            ]);
            $this->counted[$lineId] = '';
            if ($this->lastSavedLineId === $line->id) {
                $this->lastSavedLineId = null;
            }

            return;
        }

        if (! is_numeric($raw) || (float) $raw < 0) {
            $this->addError("counted.{$lineId}", 'Informe um número maior ou igual a zero.');

            return;
        }

        $this->resetErrorBag("counted.{$lineId}");

        // §6.8: expected é o saldo no momento em que o item é contado (vendas durante a contagem não viram diferença falsa).
        $liveQty = BranchStockItem::withoutGlobalScopes()
            ->where('branch_id', $count->branch_id)
            ->where('stock_item_id', $line->stock_item_id)
            ->value('quantity');

        $line->update([
            'expected' => $liveQty !== null ? (float) $liveQty : 0.0,
            'counted' => (float) $raw,
            'counted_at' => now(),
        ]);

        $this->lastSavedLineId = $line->id;

        if ($flash) {
            session()->flash('status', 'Item salvo.');
        }
    }

    public function handleBarcodeScan(string $rawCode): void
    {
        if (! $this->canCount || ! $this->countOpen) {
            return;
        }

        $count = $this->activeCount();
        if (! $count) {
            return;
        }

        $code = BarcodeResolver::normalize($rawCode);
        if ($code === '') {
            return;
        }

        $company = app('current.company');
        $resolved = app(BarcodeResolver::class)->resolve($company, $code, $count->branch);

        if (! $resolved->found || ! $resolved->stockItem) {
            $this->unknownBarcode = $code;
            $this->linkStockItemId = '';
            $this->showBarcodeLinkModal = true;
            $this->dispatch(
                'stock-scan-feedback',
                status: 'warn',
                message: "Código {$code} não encontrado. Vincule a um item desta contagem."
            );

            return;
        }

        $line = StockCountLine::where('stock_count_id', $count->id)
            ->where('stock_item_id', $resolved->stockItem->id)
            ->first();

        if (! $line) {
            $this->dispatch(
                'stock-scan-feedback',
                status: 'error',
                message: "{$resolved->label()} não faz parte desta contagem."
            );

            return;
        }

        if ($this->scanMode === 'locate') {
            $this->dispatch(
                'stock-scan-feedback',
                status: 'ok',
                message: "Localizado: {$resolved->label()}",
                highlightSelector: "#count-line-{$line->id}",
                focusSelector: "#count-input-{$line->id}"
            );

            return;
        }

        // Modo +1 (respeitando factor_override quando bipou caixa/fardo)
        $step = $resolved->factorOverride ?? 1.0;
        $current = isset($this->counted[$line->id]) && $this->counted[$line->id] !== ''
            ? (float) $this->counted[$line->id]
            : 0.0;
        $newTotal = round($current + $step, 3);
        $this->counted[$line->id] = (string) $newTotal;
        $this->saveLine($line->id);

        $this->dispatch(
            'stock-scan-feedback',
            status: 'ok',
            message: "{$resolved->label()}: total contado {$newTotal} {$resolved->stockItem->unit}",
            highlightSelector: "#count-line-{$line->id}"
        );
    }

    public function linkUnknownBarcodeToItem(): void
    {
        $this->authorize('supplies.count');

        $code = BarcodeResolver::normalize($this->unknownBarcode);
        $itemId = (int) $this->linkStockItemId;

        if ($code === '' || $itemId <= 0) {
            $this->addError('linkStockItemId', 'Selecione um item desta contagem.');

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

        $this->showBarcodeLinkModal = false;
        $this->unknownBarcode = '';
        $this->linkStockItemId = '';
        $this->handleBarcodeScan($code);
    }

    public function closeCount(): void
    {
        $this->authorize('supplies.count');

        $count = $this->activeCount();
        if (! $count) {
            return;
        }

        $closed = app(StockCountService::class)->close($count, auth()->id());

        if (! $closed) {
            return;
        }

        $this->countOpen = false;
        $this->countId = null;
        $this->counted = [];
        session()->flash('status', 'Contagem fechada. Saldos ajustados.');
    }

    public function discardCount(int $id): void
    {
        $this->authorize('supplies.count');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $count = StockCount::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('status', 'open')
            ->findOrFail($id);

        $count->lines()->delete();
        $count->delete();

        if ($this->countId === $id) {
            $this->countOpen = false;
            $this->countId = null;
        }

        session()->flash('status', 'Contagem descartada.');
    }

    private function activeCount(): ?StockCount
    {
        if (! $this->countId) {
            return null;
        }

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return StockCount::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('status', 'open')
            ->find($this->countId);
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

        $counts = StockCount::with(['branch'])
            ->where('company_id', $company->id)
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->when($this->openFilter && ! $this->countOpen, fn ($q) => $q->whereKey($this->openFilter))
            ->latest()
            ->paginate(15);

        $allActiveCountLines = collect();
        $activeCountLines = null;
        $activeCount = null;
        $totalActiveLines = 0;
        $countedActiveLines = 0;

        if ($this->countOpen && $this->countId) {
            $activeCount = StockCount::with(['branch'])
                ->where('company_id', $company->id)
                ->where('status', 'open')
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
                ->find($this->countId);

            if (! $activeCount) {
                $this->closeCountPanel();
            } else {
                $allActiveCountLines = StockCountLine::with('stockItem')
                    ->where('stock_count_id', $activeCount->id)
                    ->get();

                $totalActiveLines = $allActiveCountLines->count();
                $countedActiveLines = $allActiveCountLines->filter(fn ($l) => $l->counted_at !== null)->count();

                $searchTerm = mb_strtolower(trim($this->activeSearch));
                $activeCountLines = $allActiveCountLines->filter(function ($line) use ($searchTerm, $activeCount) {
                    if ($searchTerm !== '') {
                        $name = mb_strtolower((string) ($line->stockItem?->name ?? ''));
                        $barcode = mb_strtolower((string) ($line->stockItem?->barcode ?? ''));
                        if (! str_contains($name, $searchTerm) && ! str_contains($barcode, $searchTerm)) {
                            return false;
                        }
                    }

                    if ($this->activeFilter === 'pending') {
                        return $line->counted_at === null;
                    }

                    if ($this->activeFilter === 'divergent' && ! $activeCount->blind) {
                        if ($line->counted_at === null) {
                            return false;
                        }

                        return abs((float) $line->counted - (float) ($line->expected ?? 0)) > 0.0001;
                    }

                    return true;
                })->values();
            }
        }

        $locationSuggestions = BranchStockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->when($this->new_branch_id !== '', fn ($q) => $q->where('branch_id', (int) $this->new_branch_id))
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->orderBy('location')
            ->pluck('location')
            ->all();

        $viewingCount = null;
        if ($this->viewingCountId) {
            $viewingCount = StockCount::where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
                ->with(['branch', 'lines.stockItem'])
                ->find($this->viewingCountId);
        }

        return view('livewire.admin.stock.count', [
            'counts' => $counts,
            'branches' => $this->branches(),
            'activeCount' => $activeCount,
            'activeCountLines' => $activeCountLines,
            'allActiveCountLines' => $allActiveCountLines,
            'totalActiveLines' => $totalActiveLines,
            'countedActiveLines' => $countedActiveLines,
            'viewingCount' => $viewingCount,
            'locationSuggestions' => $locationSuggestions,
            'hasFilters' => $this->branchFilter !== null || $this->openFilter !== null,
        ])->layout('layouts.app', ['title' => 'Contagens']);
    }

    public function openView(int $id): void
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $count = StockCount::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->findOrFail($id);

        $this->viewingCountId = $count->id;
        $this->showViewModal = true;
    }

    public function closeView(): void
    {
        $this->showViewModal = false;
        $this->viewingCountId = null;
    }
}
