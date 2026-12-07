<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\CompanyFiscalConfig;
use App\Models\Product;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\StockItem;
use App\Models\StockItemSupplier;
use App\Models\Supplier;
use App\Services\Supply\FocusReceivedNfeService;
use App\Services\Supply\NfeXmlParser;
use App\Services\Supply\StockEntryService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Entries extends Component
{
    use WithFileUploads;
    use WithPagination;

    #[Url(as: 'status')]
    public string $statusFilter = '';

    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    // Form state
    #[Locked]
    public ?int $editingId = null;

    public bool $showForm = false;

    public string $form_branch_id = '';

    public string $form_supplier_id = '';

    public string $form_reference_number = '';

    public string $form_entry_date = '';

    public string $form_notes = '';

    /** @var array<int, array{id: ?int, stock_item_id: ?int, product_id: ?int, item_label: string, qty: string, unit_name: string, factor: string, unit_cost: string}> */
    public array $lines = [];

    #[Locked]
    public bool $canReceive = false;

    #[Locked]
    public bool $canManage = false;

    // XML import state
    public bool $showXmlImport = false;

    public string $xmlBranchId = '';

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $xmlFile = null;

    public string $xmlError = '';

    public function mount(): void
    {
        $this->canReceive = Gate::allows('supplies.receive');
        $this->canManage = Gate::allows('supplies.manage');

        if (! Gate::allows('supplies.view') && ! $this->canReceive) {
            abort(403);
        }

        $this->form_entry_date = now()->toDateString();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->statusFilter = '';
        $this->branchFilter = null;
        $this->resetPage();
    }

    protected function rules(): array
    {
        return [
            'form_branch_id' => ['required', 'integer'],
            'form_supplier_id' => ['nullable', 'integer'],
            'form_reference_number' => ['nullable', 'string', 'max:100'],
            'form_entry_date' => ['required', 'date'],
            'form_notes' => ['nullable', 'string', 'max:500'],
            'lines' => ['array', 'min:1'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.001'],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ];
    }

    protected function messages(): array
    {
        return [
            'form_branch_id.required' => 'Selecione a filial.',
            'form_entry_date.required' => 'Informe a data da entrada.',
            'lines.min' => 'Adicione ao menos um item à entrada.',
            'lines.*.qty.required' => 'Informe a quantidade.',
            'lines.*.qty.min' => 'A quantidade deve ser maior que zero.',
            'lines.*.unit_cost.required' => 'Informe o custo unitário.',
            'lines.*.unit_cost.min' => 'O custo não pode ser negativo.',
        ];
    }

    public function openCreate(): void
    {
        $this->authorize('supplies.receive');

        $this->editingId = null;
        $this->form_branch_id = (string) $this->branches()->first()?->id ?? '';
        $this->form_supplier_id = '';
        $this->form_reference_number = '';
        $this->form_entry_date = now()->toDateString();
        $this->form_notes = '';
        $this->lines = [];
        $this->showForm = true;
    }

    public function openEdit(int $id): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $entry = StockEntry::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('status', 'draft')
            ->findOrFail($id);

        $this->editingId = $entry->id;
        $this->form_branch_id = (string) $entry->branch_id;
        $this->form_supplier_id = $entry->supplier_id ? (string) $entry->supplier_id : '';
        $this->form_reference_number = $entry->reference_number ?? '';
        $this->form_entry_date = $entry->entry_date->toDateString();
        $this->form_notes = $entry->notes ?? '';

        $this->lines = $entry->lines->map(function (StockEntryLine $l) {
            return [
                'id' => $l->id,
                'stock_item_id' => $l->stock_item_id,
                'product_id' => $l->product_id,
                'supplier_code' => $l->supplier_code,
                'supplier_name' => $l->supplier_name,
                'item_label' => $l->stock_item_id
                    ? ($l->stockItem?->name ?? '')
                    : ($l->product_id ? ($l->product?->name ?? '') : ($l->supplier_name ?: 'Item sem vínculo')),
                'qty' => (string) $l->quantity,
                'unit_name' => $l->purchase_unit_name ?? '',
                'factor' => (string) $l->purchase_unit_factor,
                'unit_cost' => (string) $l->unit_cost,
            ];
        })->values()->toArray();

        $this->showForm = true;
    }

    public function closeForm(): void
    {
        $this->showForm = false;
        $this->editingId = null;
        $this->lines = [];
    }

    public function addLine(int $stockItemId): void
    {
        $item = StockItem::where('company_id', app('current.company')->id)
            ->where('active', true)
            ->find($stockItemId);

        if (! $item) {
            return;
        }

        $this->lines[] = [
            'id' => null,
            'stock_item_id' => $item->id,
            'product_id' => null,
            'item_label' => $item->name,
            'qty' => '1',
            'unit_name' => $item->purchase_unit_name ?? $item->unit,
            'factor' => (string) $item->purchase_unit_factor,
            'unit_cost' => '',
        ];
    }

    public function removeLine(int $index): void
    {
        array_splice($this->lines, $index, 1);
        $this->lines = array_values($this->lines);
    }

    public function saveDraft(): void
    {
        $this->authorize('supplies.receive');
        $this->validate();

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $branch = Branch::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->findOrFail((int) $this->form_branch_id);

        $supplierId = null;
        if ($this->form_supplier_id !== '') {
            $supplierId = Supplier::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->findOrFail((int) $this->form_supplier_id)
                ->id;
        }

        // Valida isolamento multi-tenant de todos os itens/produtos nas linhas.
        $stockItemIds = collect($this->lines)->pluck('stock_item_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();
        if ($stockItemIds !== []) {
            $validCount = StockItem::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereIn('id', $stockItemIds)
                ->count();
            abort_unless($validCount === count($stockItemIds), 403);
        }

        $productIds = collect($this->lines)->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();
        if ($productIds !== []) {
            $validCount = Product::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereIn('id', $productIds)
                ->count();
            abort_unless($validCount === count($productIds), 403);
        }

        if ($this->editingId) {
            $entry = StockEntry::where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
                ->where('status', 'draft')
                ->findOrFail($this->editingId);

            $entry->update([
                'branch_id' => $branch->id,
                'supplier_id' => $supplierId,
                'reference_number' => $this->form_reference_number ?: null,
                'entry_date' => $this->form_entry_date,
                'notes' => $this->form_notes ?: null,
            ]);

            $entry->lines()->delete();
        } else {
            $entry = StockEntry::create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'supplier_id' => $supplierId,
                'reference_number' => $this->form_reference_number ?: null,
                'entry_date' => $this->form_entry_date,
                'status' => 'draft',
                'source' => 'manual',
                'notes' => $this->form_notes ?: null,
            ]);
        }

        foreach ($this->lines as $l) {
            $lineStockItemId = ! empty($l['stock_item_id']) ? (int) $l['stock_item_id'] : null;
            $lineProductId = ! empty($l['product_id']) ? (int) $l['product_id'] : null;
            $supplierCode = $l['supplier_code'] ?? null;
            $supplierName = $l['supplier_name'] ?? null;

            $entry->lines()->create([
                'company_id' => $company->id,
                'stock_item_id' => $lineStockItemId,
                'product_id' => $lineProductId,
                'supplier_code' => $supplierCode,
                'supplier_name' => $supplierName,
                'purchase_unit_name' => $l['unit_name'] ?: null,
                'purchase_unit_factor' => (float) ($l['factor'] ?: 1),
                'quantity' => (float) $l['qty'],
                'unit_cost' => (float) $l['unit_cost'],
            ]);

            // Se a linha veio de XML/Focus e o usuário vinculou ao item, lembra o vínculo para as próximas notas.
            if ($supplierId && $supplierCode && ($lineStockItemId || $lineProductId)) {
                StockItemSupplier::withoutGlobalScopes()->updateOrCreate(
                    ['supplier_id' => $supplierId, 'supplier_code' => $supplierCode],
                    [
                        'company_id' => $company->id,
                        'supplier_name' => $supplierName,
                        'stock_item_id' => $lineStockItemId,
                        'product_id' => $lineProductId,
                    ]
                );
            }
        }

        $total = collect($this->lines)
            ->sum(fn ($l) => (float) $l['qty'] * (float) $l['unit_cost']);

        $entry->update(['total' => $total]);

        $this->showForm = false;
        $this->editingId = null;
        $this->lines = [];
        session()->flash('status', 'Rascunho salvo.');
    }

    public function post(int $id): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $entry = StockEntry::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('status', 'draft')
            ->findOrFail($id);

        if ($entry->lines()->count() === 0) {
            session()->flash('error', 'Adicione ao menos uma linha antes de lançar.');

            return;
        }

        $hasUnlinked = $entry->lines()
            ->whereNull('stock_item_id')
            ->whereNull('product_id')
            ->exists();

        if ($hasUnlinked) {
            session()->flash('error', 'Há itens sem vínculo neste rascunho. Edite e vincule todos os itens antes de lançar.');

            return;
        }

        app(StockEntryService::class)->post($entry);

        session()->flash('status', 'Entrada lançada com sucesso.');
    }

    public function reverse(int $id): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $entry = StockEntry::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('status', 'posted')
            ->findOrFail($id);

        app(StockEntryService::class)->reverse($entry);

        session()->flash('status', 'Entrada estornada.');
    }

    public function correct(int $id): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $entry = StockEntry::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('status', 'posted')
            ->findOrFail($id);

        $newEntry = app(StockEntryService::class)->correct($entry);

        $this->openEdit($newEntry->id);
        session()->flash('status', 'Rascunho de correção aberto.');
    }

    public function deleteDraft(int $id): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $entry = StockEntry::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->where('status', 'draft')
            ->findOrFail($id);

        $entry->lines()->delete();
        $entry->delete();

        session()->flash('status', 'Rascunho excluído.');
    }

    public function openXmlImport(): void
    {
        $this->authorize('supplies.receive');
        $this->xmlFile = null;
        $this->xmlBranchId = '';
        $this->xmlError = '';
        $this->showXmlImport = true;
    }

    public function closeXmlImport(): void
    {
        $this->showXmlImport = false;
        $this->xmlFile = null;
        $this->xmlError = '';
    }

    public function importXml(NfeXmlParser $parser, StockEntryService $entryService): void
    {
        $this->authorize('supplies.receive');

        $this->validate([
            'xmlBranchId' => ['required', 'integer'],
            'xmlFile' => ['required', 'file', 'mimes:xml', 'max:2048'],
        ], [
            'xmlFile.required' => 'Selecione um arquivo XML.',
            'xmlFile.mimes' => 'O arquivo deve ser XML.',
            'xmlFile.max' => 'O arquivo não pode ter mais de 2 MB.',
        ]);

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $branch = Branch::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->findOrFail((int) $this->xmlBranchId);

        try {
            $xml = file_get_contents($this->xmlFile->getRealPath());
            $parsed = $parser->parse($xml, $branch);
            $entry = $entryService->importFromXml($branch, $parsed);

            $this->closeXmlImport();
            session()->flash('status', 'Nota importada. Confira os itens antes de postar.');
            $this->openEdit($entry->id);
        } catch (\RuntimeException $e) {
            $this->xmlError = $e->getMessage();
        }
    }

    public function syncFocusNfes(FocusReceivedNfeService $service): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $configs = CompanyFiscalConfig::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('received_nfe_enabled', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->get();

        $created = 0;
        foreach ($configs as $config) {
            try {
                $created += $service->syncForConfig($config);
            } catch (\Throwable $e) {
                session()->flash('error', 'Erro ao sincronizar Focus NFe: '.$e->getMessage());

                return;
            }
        }

        session()->flash('status', $created > 0
            ? "{$created} rascunho(s) recebido(s) da Focus NFe."
            : 'Nenhuma nota nova completa encontrada na Focus NFe.');
    }

    public function branches()
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        return Branch::where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get();
    }

    public function suppliers()
    {
        return Supplier::where('company_id', app('current.company')->id)
            ->orderBy('name')
            ->get();
    }

    public function stockItems()
    {
        return StockItem::where('company_id', app('current.company')->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'purchase_unit_name', 'purchase_unit_factor']);
    }

    public function render()
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $query = StockEntry::with(['supplier', 'branch'])
            ->where('company_id', $company->id)
            ->when($this->statusFilter, fn ($q) => $q->where('status', $this->statusFilter))
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->latest('entry_date')
            ->latest('id');

        $hasFocusReceivedNfe = CompanyFiscalConfig::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('received_nfe_enabled', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->exists();

        return view('livewire.admin.stock.entries', [
            'entries' => $query->paginate(20),
            'branches' => $this->branches(),
            'suppliers' => $this->suppliers(),
            'stockItems' => $this->stockItems(),
            'hasFocusReceivedNfe' => $hasFocusReceivedNfe,
            'hasFilters' => $this->statusFilter !== '' || $this->branchFilter !== null,
        ])->layout('layouts.app', ['title' => 'Entradas de Estoque']);
    }
}
