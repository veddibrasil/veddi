<?php

namespace App\Livewire\Admin\Stock;

use App\Contracts\CnpjLookupInterface;
use App\Contracts\GtinLookupInterface;
use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\CompanyFiscalConfig;
use App\Models\Product;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\StockItem;
use App\Models\StockItemBarcode;
use App\Models\StockItemSupplier;
use App\Models\Supplier;
use App\Services\Supply\BarcodeResolver;
use App\Services\Supply\FocusReceivedNfeService;
use App\Services\Supply\NfeXmlParser;
use App\Services\Supply\StockEntryService;
use App\Support\Stock\StockCsvBuilder;
use App\Support\Stock\StockUserPreferences;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Entries extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;
    use EnsuresSupplyStockModule;
    use WithFileUploads;
    use WithPagination;

    #[Url(as: 'status')]
    public string $statusFilter = '';

    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    #[Url(as: 'entry')]
    public ?int $entryFilter = null;

    // Form state
    #[Locked]
    public ?int $editingId = null;

    public bool $showForm = false;

    public string $form_branch_id = '';

    public string $form_supplier_id = '';

    public string $form_reference_number = '';

    public string $form_entry_date = '';

    public string $form_notes = '';

    public string $form_source = 'manual';

    /** @var array<int, array{id: ?int, stock_item_id: ?int, product_id: ?int, is_product?: bool, supplier_code?: ?string, supplier_name?: ?string, supplier_ean?: ?string, item_label: string, qty: string, checked_qty?: float, unit_name: string, factor: string, unit_cost: string}> */
    public array $lines = [];

    // Micro-modal: vínculo em 1 passo para código desconhecido
    public bool $showBarcodeLinkModal = false;

    public string $unknownBarcode = '';

    public string $linkTarget = '';

    public string $quickItemName = '';

    public string $quickItemKind = 'ingredient';

    public string $quickItemUnit = 'un';

    #[Locked]
    public bool $canReceive = false;

    #[Locked]
    public bool $canManage = false;

    #[Locked]
    public bool $canManageSuppliers = false;

    // Micro-modal: cadastro rápido de fornecedor sem perder o rascunho
    public bool $showQuickSupplierModal = false;

    public string $quickSupplierDocument = '';

    public string $quickSupplierName = '';

    public string $quickSupplierPhone = '';

    public string $quickSupplierCnpjFeedback = '';

    // Micro-modal: cadastro rápido de insumo (busca manual ou linha de NF-e sem vínculo)
    public bool $showQuickItemModal = false;

    public ?int $quickItemLinkLineIndex = null;

    public string $quickModalItemName = '';

    public string $quickModalItemKind = 'ingredient';

    public string $quickModalItemUnit = 'un';

    public string $quickModalItemBarcode = '';

    // XML import state
    public bool $showXmlImport = false;

    public string $xmlBranchId = '';

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $xmlFile = null;

    public string $xmlError = '';

    // Visualização read-only de entrada lançada/estornada
    public ?int $viewingEntryId = null;

    public bool $showViewModal = false;

    public function hydrate(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);
    }

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);

        $this->canReceive = Gate::allows('supplies.receive');
        $this->canManage = Gate::allows('supplies.manage');
        $this->canManageSuppliers = Gate::allows('suppliers.manage');

        if (! Gate::allows('supplies.view') && ! $this->canReceive) {
            abort(403);
        }

        $this->form_entry_date = now()->toDateString();

        $editId = filter_var(request()->query('edit'), FILTER_VALIDATE_INT);
        if ($editId && $this->canReceive) {
            try {
                $this->openEdit((int) $editId);
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                // Ignora ID inválido/de outra empresa na query string.
            }

            return;
        }

        if ($this->entryFilter) {
            $company = app('current.company');
            $lockedBranchId = auth()->user()?->lockedBranchId($company);
            $target = StockEntry::where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
                ->find($this->entryFilter);
            if ($target && $target->status !== 'draft') {
                $this->viewingEntryId = $target->id;
                $this->showViewModal = true;
            }
        }

        $newFlag = request()->boolean('new');
        $supplierId = filter_var(request()->query('supplier'), FILTER_VALIDATE_INT);
        if ($newFlag && $this->canReceive) {
            $this->openCreate();
            if ($supplierId) {
                $exists = Supplier::withoutGlobalScopes()
                    ->where('company_id', app('current.company')->id)
                    ->whereKey((int) $supplierId)
                    ->exists();
                if ($exists) {
                    $this->form_supplier_id = (string) $supplierId;
                }
            }
        }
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
        $this->entryFilter = null;
        $this->resetPage();
    }

    public function openQuickSupplierModal(): void
    {
        $this->authorize('suppliers.manage');
        $this->quickSupplierDocument = '';
        $this->quickSupplierName = '';
        $this->quickSupplierPhone = '';
        $this->quickSupplierCnpjFeedback = '';
        $this->resetErrorBag(['quickSupplierName', 'quickSupplierDocument', 'quickSupplierPhone']);
        $this->showQuickSupplierModal = true;
    }

    public function lookupQuickSupplierCnpj(CnpjLookupInterface $cnpjLookup): void
    {
        $this->authorize('suppliers.manage');
        $this->quickSupplierCnpjFeedback = '';

        $digits = preg_replace('/\D/', '', $this->quickSupplierDocument) ?? '';
        if (strlen($digits) !== 14) {
            $this->quickSupplierCnpjFeedback = 'Informe um CNPJ com 14 dígitos para buscar.';

            return;
        }

        $data = $cnpjLookup->find($digits);
        if (! $data) {
            $this->quickSupplierCnpjFeedback = 'CNPJ não encontrado na consulta pública. Preencha manualmente.';

            return;
        }

        if (! empty($data['name'])) {
            $this->quickSupplierName = (string) $data['name'];
        }
        $this->quickSupplierCnpjFeedback = 'Dados preenchidos pelo CNPJ. Revise e salve.';
    }

    public function saveQuickSupplier(): void
    {
        $this->authorize('suppliers.manage');

        $validated = $this->validate([
            'quickSupplierName' => ['required', 'string', 'max:150'],
            'quickSupplierDocument' => ['nullable', 'string', 'max:30'],
            'quickSupplierPhone' => ['nullable', 'string', 'max:20'],
        ], [
            'quickSupplierName.required' => 'Informe o nome do fornecedor.',
        ]);

        $company = app('current.company');
        $name = trim($validated['quickSupplierName']);
        $docDigits = preg_replace('/\D/', '', trim((string) ($validated['quickSupplierDocument'] ?? ''))) ?? '';

        if ($docDigits !== '') {
            $duplicateDoc = Supplier::withoutGlobalScopes()
                ->withTrashed()
                ->where('company_id', $company->id)
                ->whereNotNull('document')
                ->get(['id', 'document', 'deleted_at'])
                ->first(fn (Supplier $s) => (preg_replace('/\D/', '', (string) $s->document) ?? '') === $docDigits);

            if ($duplicateDoc) {
                $this->addError(
                    'quickSupplierDocument',
                    $duplicateDoc->trashed()
                        ? 'Já existe um fornecedor arquivado com este CNPJ/CPF.'
                        : 'Já existe um fornecedor com este CNPJ/CPF.'
                );

                return;
            }
        }

        $existing = Supplier::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->where('name', $name)
            ->first();

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
                $supplier = $existing;
            } else {
                $this->addError('quickSupplierName', 'Já existe um fornecedor com este nome.');

                return;
            }
        } else {
            $supplier = Supplier::create([
                'company_id' => $company->id,
                'name' => $name,
                'document' => $docDigits !== '' ? $docDigits : null,
                'phone' => trim((string) ($validated['quickSupplierPhone'] ?? '')) ?: null,
            ]);
        }

        $this->form_supplier_id = (string) $supplier->id;
        $this->showQuickSupplierModal = false;
        session()->flash('status', "Fornecedor '{$supplier->name}' cadastrado e selecionado.");
    }

    public function openQuickItemModal(string $prefillName = '', ?int $linkLineIndex = null): void
    {
        $this->authorize('supplies.manage');

        $this->quickItemLinkLineIndex = $linkLineIndex;
        $this->quickModalItemName = trim($prefillName);
        $this->quickModalItemKind = 'ingredient';
        $this->quickModalItemUnit = 'un';
        $this->quickModalItemBarcode = '';

        if ($linkLineIndex !== null && isset($this->lines[$linkLineIndex])) {
            $line = $this->lines[$linkLineIndex];
            if ($this->quickModalItemName === '') {
                $this->quickModalItemName = trim((string) ($line['supplier_name'] ?? ''));
            }
            $ean = BarcodeResolver::normalize((string) ($line['supplier_ean'] ?? ''));
            if ($ean !== '') {
                $this->quickModalItemBarcode = $ean;
            }
        }

        $this->resetErrorBag(['quickModalItemName', 'quickModalItemKind', 'quickModalItemUnit', 'quickModalItemBarcode']);
        $this->showQuickItemModal = true;
    }

    public function saveQuickItem(): void
    {
        $this->authorize('supplies.manage');

        $validated = $this->validate([
            'quickModalItemName' => ['required', 'string', 'max:150'],
            'quickModalItemKind' => ['required', 'in:ingredient,packaging,cleaning,disposable,other'],
            'quickModalItemUnit' => ['required', 'in:un,g,ml'],
            'quickModalItemBarcode' => ['nullable', 'string', 'max:60'],
        ], [
            'quickModalItemName.required' => 'Informe o nome do insumo.',
        ]);

        $company = app('current.company');
        $itemName = trim($validated['quickModalItemName']);
        $existingItem = StockItem::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->where('name', $itemName)
            ->first();

        if ($existingItem) {
            $this->addError(
                'quickModalItemName',
                $existingItem->trashed()
                    ? 'Já existe um insumo arquivado com este nome. Restaure-o na aba Itens.'
                    : 'Já existe um insumo cadastrado com este nome.'
            );

            return;
        }

        $barcode = BarcodeResolver::normalize((string) ($validated['quickModalItemBarcode'] ?? ''));
        if ($barcode !== '' && app(BarcodeResolver::class)->isBarcodeTakenInCompany($company->id, $barcode)) {
            $this->addError('quickModalItemBarcode', 'Este código de barras já está em uso na empresa.');

            return;
        }

        $supplierId = $this->form_supplier_id !== '' ? (int) $this->form_supplier_id : null;
        if ($supplierId !== null) {
            $validSupplier = Supplier::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereKey($supplierId)
                ->exists();
            if (! $validSupplier) {
                $supplierId = null;
            }
        }

        $item = StockItem::create([
            'company_id' => $company->id,
            'name' => trim($validated['quickModalItemName']),
            'kind' => $validated['quickModalItemKind'],
            'unit' => $validated['quickModalItemUnit'],
            'purchase_unit_factor' => 1,
            'barcode' => $barcode !== '' ? $barcode : null,
            'default_supplier_id' => $supplierId,
            'active' => true,
        ]);

        if ($this->quickItemLinkLineIndex !== null && isset($this->lines[$this->quickItemLinkLineIndex])) {
            $this->linkLine($this->quickItemLinkLineIndex, 'item:'.$item->id);
            session()->flash('status', "Insumo '{$item->name}' criado e vinculado à linha.");
        } else {
            $this->addLine($item->id);
            session()->flash('status', "Insumo '{$item->name}' criado e adicionado à entrada.");
        }

        $this->quickItemLinkLineIndex = null;
        $this->showQuickItemModal = false;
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
            'lines.*.factor' => ['required', 'numeric', 'min:0.001', 'max:1000000'],
            'lines.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'lines.*.lot_code' => ['nullable', 'string', 'max:64'],
            'lines.*.expires_at' => ['nullable', 'date'],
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
            'lines.*.factor.required' => 'Informe o fator de conversão.',
            'lines.*.factor.min' => 'O fator deve ser maior que zero.',
            'lines.*.unit_cost.required' => 'Informe o custo unitário.',
            'lines.*.unit_cost.min' => 'O custo não pode ser negativo.',
            'lines.*.lot_code.max' => 'O lote aceita até 64 caracteres.',
            'lines.*.expires_at.date' => 'Informe uma data de validade válida.',
        ];
    }

    public function openCreate(): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $defaultBranchId = StockUserPreferences::defaultBranchId(auth()->user(), $company, $this->branches());

        $this->editingId = null;
        $this->form_branch_id = $defaultBranchId ? (string) $defaultBranchId : '';
        $this->form_supplier_id = '';
        $this->form_reference_number = '';
        $this->form_entry_date = now()->toDateString();
        $this->form_notes = '';
        $this->form_source = 'manual';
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
        $this->form_source = $entry->source ?? 'manual';

        $this->lines = $entry->lines->map(function (StockEntryLine $l) {
            return [
                'id' => $l->id,
                'stock_item_id' => $l->stock_item_id,
                'product_id' => $l->product_id,
                'is_product' => (bool) $l->product_id,
                'supplier_code' => $l->supplier_code,
                'supplier_name' => $l->supplier_name,
                'supplier_ean' => $l->supplier_ean,
                'item_label' => $l->stock_item_id
                    ? ($l->stockItem?->name ?? '')
                    : ($l->product_id ? ($l->product?->name ?? '') : ($l->supplier_name ?: 'Item sem vínculo')),
                'qty' => (string) $l->quantity,
                'checked_qty' => (float) ($l->checked_quantity ?? 0),
                'unit_name' => $l->purchase_unit_name ?? '',
                'base_unit' => $l->stock_item_id ? ($l->stockItem?->unit ?? 'un') : 'un',
                'factor' => (string) $l->purchase_unit_factor,
                'unit_cost' => (string) $l->unit_cost,
                'lot_code' => $l->lot_code ?? '',
                'expires_at' => $l->expires_at?->toDateString() ?? '',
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
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $item = StockItem::where('company_id', $company->id)
            ->where('active', true)
            ->find($stockItemId);

        if (! $item) {
            return;
        }

        $factor = (float) ($item->purchase_unit_factor ?: 1);
        $branchId = auth()->user()?->lockedBranchId($company) ?? ($this->form_branch_id !== '' ? (int) $this->form_branch_id : null);
        $lastCost = $this->resolveLastUnitCost($company->id, $branchId, $item->id, null, $factor);

        $this->lines[] = [
            'id' => null,
            'stock_item_id' => $item->id,
            'product_id' => null,
            'is_product' => false,
            'item_label' => $item->name,
            'qty' => '1',
            'checked_qty' => 0.0,
            'unit_name' => $item->purchase_unit_name ?? $item->unit,
            'base_unit' => $item->unit,
            'factor' => (string) $factor,
            'unit_cost' => $lastCost !== null ? (string) round($lastCost, 2) : '',
            'last_unit_cost' => $lastCost !== null ? round($lastCost, 2) : null,
            'lot_code' => '',
            'expires_at' => '',
        ];
    }

    public function addProductLine(int $productId): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $product = Product::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->find($productId);

        if (! $product) {
            return;
        }

        $branchId = auth()->user()?->lockedBranchId($company) ?? ($this->form_branch_id !== '' ? (int) $this->form_branch_id : null);
        $lastCost = $this->resolveLastUnitCost($company->id, $branchId, null, $product->id, 1.0);

        $this->lines[] = [
            'id' => null,
            'stock_item_id' => null,
            'product_id' => $product->id,
            'is_product' => true,
            'item_label' => $product->name,
            'qty' => '1',
            'unit_name' => 'un',
            'factor' => '1',
            'unit_cost' => $lastCost !== null ? (string) round($lastCost, 2) : '',
            'last_unit_cost' => $lastCost !== null ? round($lastCost, 2) : null,
        ];
    }

    private function resolveLastUnitCost(int $companyId, ?int $branchId, ?int $stockItemId, ?int $productId, float $factor): ?float
    {
        $last = StockEntryLine::withoutGlobalScopes()
            ->join('stock_entries', 'stock_entries.id', '=', 'stock_entry_lines.stock_entry_id')
            ->where('stock_entries.company_id', $companyId)
            ->when($branchId !== null, fn ($q) => $q->where('stock_entries.branch_id', $branchId))
            ->where('stock_entries.status', 'posted')
            ->when($stockItemId !== null, fn ($q) => $q->where('stock_entry_lines.stock_item_id', $stockItemId))
            ->when($productId !== null, fn ($q) => $q->where('stock_entry_lines.product_id', $productId))
            ->orderByDesc('stock_entries.entry_date')
            ->orderByDesc('stock_entry_lines.id')
            ->value('stock_entry_lines.unit_cost');

        if ($last !== null) {
            return (float) $last;
        }

        if ($stockItemId !== null && $branchId !== null) {
            $avgCost = BranchStockItem::withoutGlobalScopes()
                ->where('branch_id', $branchId)
                ->where('stock_item_id', $stockItemId)
                ->value('avg_cost');

            if ($avgCost !== null) {
                return (float) $avgCost * $factor;
            }
        }

        return null;
    }

    public function duplicate(int $id): void
    {
        $this->authorize('supplies.receive');

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $source = StockEntry::with(['lines.stockItem', 'lines.product'])
            ->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->findOrFail($id);

        $newEntry = DB::transaction(function () use ($company, $source) {
            $entry = StockEntry::create([
                'company_id' => $company->id,
                'branch_id' => $source->branch_id,
                'supplier_id' => $source->supplier_id,
                'reference_number' => null,
                'access_key' => null,
                'entry_date' => now()->toDateString(),
                'total' => $source->total,
                'status' => 'draft',
                'source' => 'manual',
                'notes' => $source->notes,
            ]);

            foreach ($source->lines as $line) {
                $entry->lines()->create([
                    'company_id' => $company->id,
                    'stock_item_id' => $line->stock_item_id,
                    'product_id' => $line->product_id,
                    'purchase_unit_name' => $line->purchase_unit_name,
                    'purchase_unit_factor' => $line->purchase_unit_factor,
                    'quantity' => $line->quantity,
                    'unit_cost' => $line->unit_cost,
                ]);
            }

            return $entry;
        });

        $this->openEdit($newEntry->id);
        session()->flash('status', 'Entrada duplicada como novo rascunho. Revise e lance.');
    }

    public function loadLastFromSupplier(): void
    {
        $this->authorize('supplies.receive');

        if ($this->form_supplier_id === '') {
            return;
        }

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $lastEntry = StockEntry::with(['lines.stockItem', 'lines.product'])
            ->where('company_id', $company->id)
            ->where('supplier_id', (int) $this->form_supplier_id)
            ->where('status', 'posted')
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->latest('entry_date')
            ->latest('id')
            ->first();

        if (! $lastEntry) {
            return;
        }

        $this->lines = $lastEntry->lines
            ->filter(fn (StockEntryLine $l) => $l->stock_item_id || $l->product_id)
            ->map(function (StockEntryLine $l) {
                $cost = round((float) $l->unit_cost, 2);

                return [
                    'id' => null,
                    'stock_item_id' => $l->stock_item_id,
                    'product_id' => $l->product_id,
                    'is_product' => (bool) $l->product_id,
                    'item_label' => $l->stock_item_id
                        ? ($l->stockItem?->name ?? '')
                        : ($l->product?->name ?? ''),
                    'qty' => (string) (float) $l->quantity,
                    'unit_name' => $l->purchase_unit_name ?? '',
                    'base_unit' => $l->stock_item_id ? ($l->stockItem?->unit ?? 'un') : 'un',
                    'factor' => (string) (float) $l->purchase_unit_factor,
                    'unit_cost' => (string) $cost,
                    'last_unit_cost' => $cost,
                ];
            })
            ->values()
            ->all();

        session()->flash('status', 'Itens da última compra deste fornecedor carregados.');
    }

    public function linkLine(int $index, string $target): void
    {
        $this->authorize('supplies.receive');

        if (! isset($this->lines[$index])) {
            return;
        }

        $company = app('current.company');

        if ($target === '') {
            $this->lines[$index]['stock_item_id'] = null;
            $this->lines[$index]['product_id'] = null;
            $this->lines[$index]['is_product'] = false;

            return;
        }

        if (str_starts_with($target, 'item:')) {
            $itemId = (int) substr($target, 5);
            $item = StockItem::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->find($itemId);
            if (! $item) {
                return;
            }
            $this->lines[$index]['stock_item_id'] = $item->id;
            $this->lines[$index]['product_id'] = null;
            $this->lines[$index]['is_product'] = false;
            $this->lines[$index]['item_label'] = $item->name;
            $this->lines[$index]['base_unit'] = $item->unit;
            $xmlUnit = (string) ($this->lines[$index]['unit_name'] ?? '');
            $inferred = StockEntryService::inferXmlPurchaseFactor($xmlUnit, $item->unit);
            if ($inferred !== null) {
                $this->lines[$index]['factor'] = (string) $inferred;
            } elseif ($item->purchase_unit_name) {
                $this->lines[$index]['unit_name'] = $item->purchase_unit_name;
                $this->lines[$index]['factor'] = (string) ($item->purchase_unit_factor ?: 1);
            } else {
                $this->lines[$index]['factor'] = '1';
            }
        } elseif (str_starts_with($target, 'product:')) {
            $productId = (int) substr($target, 8);
            $product = Product::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->find($productId);
            if (! $product) {
                return;
            }
            $this->lines[$index]['stock_item_id'] = null;
            $this->lines[$index]['product_id'] = $product->id;
            $this->lines[$index]['is_product'] = true;
            $this->lines[$index]['item_label'] = $product->name;
            $this->lines[$index]['unit_name'] = 'un';
            $this->lines[$index]['factor'] = '1';
        }
    }

    public function removeLine(int $index): void
    {
        $this->authorize('supplies.receive');

        array_splice($this->lines, $index, 1);
        $this->lines = array_values($this->lines);
    }

    public function handleBarcodeScan(string $rawCode): void
    {
        if (! $this->canReceive) {
            return;
        }

        $code = BarcodeResolver::normalize($rawCode);
        if ($code === '') {
            return;
        }

        if (! $this->showForm) {
            $this->openCreate();
        }

        $company = app('current.company');
        $branch = $this->form_branch_id !== ''
            ? Branch::withModule('stock')->withoutGlobalScopes()->where('company_id', $company->id)->find((int) $this->form_branch_id)
            : null;

        $resolved = app(BarcodeResolver::class)->resolve($company, $code, $branch);

        if (! $resolved->found) {
            // Verifica se existe linha de NF-e com esse cEAN
            foreach ($this->lines as $idx => $line) {
                if (! empty($line['supplier_ean']) && $line['supplier_ean'] === $code) {
                    $this->lines[$idx]['checked_qty'] = (float) ($line['checked_qty'] ?? 0) + 1;
                    $this->dispatch(
                        'stock-scan-feedback',
                        status: 'ok',
                        message: "Conferido: {$line['item_label']} ({$this->lines[$idx]['checked_qty']}/{$line['qty']})",
                        highlightSelector: "#entry-line-{$idx}"
                    );

                    return;
                }
            }

            $this->unknownBarcode = $code;
            $this->linkTarget = '';
            $this->quickItemName = '';
            $this->quickItemKind = 'ingredient';
            $this->quickItemUnit = 'un';

            // Pré-preenche sugestão pelo catálogo GTIN/EAN se habilitado (falha silenciosa).
            if (config('stock.gtin_lookup_enabled', true)) {
                $suggestion = app(GtinLookupInterface::class)->find($code, $company->id);
                if ($suggestion) {
                    $this->quickItemName = (string) ($suggestion['name'] ?? '');
                    if (! empty($suggestion['unit']) && in_array($suggestion['unit'], ['un', 'g', 'ml'], true)) {
                        $this->quickItemUnit = $suggestion['unit'];
                    }
                }
            }

            $this->showBarcodeLinkModal = true;

            $this->dispatch(
                'stock-scan-feedback',
                status: 'warn',
                message: "Código {$code} não cadastrado. Vincule ou crie o item."
            );

            return;
        }

        // Modo conferência de NF-e (XML ou Focus): atualiza contador checked_qty
        if (in_array($this->form_source, ['xml', 'focus'], true)) {
            $matchedIdx = null;
            foreach ($this->lines as $idx => $line) {
                if ($resolved->stockItem && (int) ($line['stock_item_id'] ?? 0) === $resolved->stockItem->id) {
                    $matchedIdx = $idx;
                    break;
                }
                if ($resolved->product && (int) ($line['product_id'] ?? 0) === $resolved->product->id) {
                    $matchedIdx = $idx;
                    break;
                }
                if (! empty($line['supplier_ean']) && $line['supplier_ean'] === $code) {
                    $matchedIdx = $idx;
                    break;
                }
            }

            if ($matchedIdx !== null) {
                $this->lines[$matchedIdx]['checked_qty'] = (float) ($this->lines[$matchedIdx]['checked_qty'] ?? 0) + 1;
                $checked = $this->lines[$matchedIdx]['checked_qty'];
                $expected = (float) ($this->lines[$matchedIdx]['qty'] ?? 0);
                $status = $checked > $expected ? 'warn' : 'ok';
                $this->dispatch(
                    'stock-scan-feedback',
                    status: $status,
                    message: "Conferido {$resolved->label()}: {$checked} de {$expected}",
                    highlightSelector: "#entry-line-{$matchedIdx}"
                );

                return;
            }

            $this->dispatch(
                'stock-scan-feedback',
                status: 'error',
                message: "{$resolved->label()} não consta nesta NF-e."
            );

            return;
        }

        // Modo manual: incrementa linha existente ou adiciona nova linha
        $this->addOrIncrementResolved($resolved);
    }

    private function addOrIncrementResolved(\App\Services\Supply\BarcodeResolution $resolved): void
    {
        if ($resolved->stockItem) {
            $item = $resolved->stockItem;
            $factor = $resolved->factorOverride ?? (float) ($item->purchase_unit_factor ?: 1);
            $unitName = $resolved->unitLabel ?: ($item->purchase_unit_name ?? $item->unit);

            foreach ($this->lines as $idx => $line) {
                if ((int) ($line['stock_item_id'] ?? 0) === $item->id && abs((float) $line['factor'] - $factor) < 0.0001) {
                    $newQty = (float) $line['qty'] + 1;
                    $this->lines[$idx]['qty'] = (string) $newQty;
                    $this->dispatch(
                        'stock-scan-feedback',
                        status: 'ok',
                        message: "{$resolved->label()}: quantidade {$newQty}",
                        highlightSelector: "#entry-line-{$idx}"
                    );

                    return;
                }
            }

            $this->addLine($item->id);
            $idx = count($this->lines) - 1;
            if ($idx >= 0) {
                $this->lines[$idx]['unit_name'] = $unitName;
                $this->lines[$idx]['factor'] = (string) $factor;
                $this->dispatch(
                    'stock-scan-feedback',
                    status: 'ok',
                    message: "Adicionado: {$resolved->label()}",
                    highlightSelector: "#entry-line-{$idx}"
                );
            }

            return;
        }

        if ($resolved->product) {
            $product = $resolved->product;
            foreach ($this->lines as $idx => $line) {
                if ((int) ($line['product_id'] ?? 0) === $product->id) {
                    $newQty = (float) $line['qty'] + 1;
                    $this->lines[$idx]['qty'] = (string) $newQty;
                    $this->dispatch(
                        'stock-scan-feedback',
                        status: 'ok',
                        message: "{$product->name}: quantidade {$newQty}",
                        highlightSelector: "#entry-line-{$idx}"
                    );

                    return;
                }
            }

            $this->addProductLine($product->id);
            $idx = count($this->lines) - 1;
            $this->dispatch(
                'stock-scan-feedback',
                status: 'ok',
                message: "Adicionado: {$product->name} (revenda)",
                highlightSelector: "#entry-line-{$idx}"
            );
        }
    }

    public function linkUnknownBarcode(): void
    {
        $this->authorize('supplies.receive');

        $code = BarcodeResolver::normalize($this->unknownBarcode);
        if ($code === '' || $this->linkTarget === '') {
            $this->addError('linkTarget', 'Selecione um insumo ou produto para vincular.');

            return;
        }

        $company = app('current.company');
        $resolver = app(BarcodeResolver::class);

        if (str_starts_with($this->linkTarget, 'item:')) {
            $item = StockItem::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->findOrFail((int) substr($this->linkTarget, 5));

            $takenByOtherItem = $resolver->isBarcodeTakenInCompany($company->id, $code, $item->id);
            $takenByProduct = Product::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->where('barcode', $code)
                ->exists();

            if ($takenByOtherItem || $takenByProduct) {
                $this->addError('linkTarget', 'Este código de barras já está em uso por outro item ou produto desta empresa.');

                return;
            }

            if (! $item->barcode) {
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
            $this->linkTarget = '';
            $this->handleBarcodeScan($code);

            return;
        }

        if (str_starts_with($this->linkTarget, 'product:')) {
            $product = Product::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->findOrFail((int) substr($this->linkTarget, 8));

            if ($resolver->isProductBarcodeTakenInCompany($company->id, $code, $product->id)) {
                $this->addError('linkTarget', 'Este código de barras já está em uso por outro item ou produto desta empresa.');

                return;
            }

            if (! $product->barcode) {
                $product->update(['barcode' => $code]);
            }

            $this->showBarcodeLinkModal = false;
            $this->unknownBarcode = '';
            $this->linkTarget = '';
            $this->handleBarcodeScan($code);
        }
    }

    public function quickCreateBarcodeItem(): void
    {
        $this->authorize('supplies.manage');

        $this->validate([
            'quickItemName' => ['required', 'string', 'max:150'],
            'quickItemKind' => ['required', 'in:ingredient,packaging,cleaning,disposable,other'],
            'quickItemUnit' => ['required', 'in:un,g,ml'],
        ], [
            'quickItemName.required' => 'Informe o nome do item.',
        ]);

        $company = app('current.company');
        $itemName = trim($this->quickItemName);

        $existingByName = StockItem::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->where('name', $itemName)
            ->first();

        if ($existingByName) {
            $this->addError(
                'quickItemName',
                $existingByName->trashed()
                    ? 'Já existe um insumo arquivado com este nome. Restaure-o na aba Itens.'
                    : 'Já existe um insumo cadastrado com este nome.'
            );

            return;
        }

        $code = BarcodeResolver::normalize($this->unknownBarcode);
        if ($code !== '' && app(BarcodeResolver::class)->isProductBarcodeTakenInCompany($company->id, $code)) {
            $this->addError('quickItemName', 'Este código de barras já está em uso por outro item ou produto desta empresa.');

            return;
        }

        $item = StockItem::create([
            'company_id' => $company->id,
            'name' => $itemName,
            'kind' => $this->quickItemKind,
            'unit' => $this->quickItemUnit,
            'purchase_unit_factor' => 1,
            'barcode' => $code !== '' ? $code : null,
            'active' => true,
        ]);

        $this->showBarcodeLinkModal = false;
        $this->unknownBarcode = '';
        $this->quickItemName = '';

        $this->addLine($item->id);
        $idx = count($this->lines) - 1;
        $this->dispatch(
            'stock-scan-feedback',
            status: 'ok',
            message: "Item {$item->name} criado e adicionado à entrada.",
            highlightSelector: "#entry-line-{$idx}"
        );
    }

    public function saveDraft(): void
    {
        $this->authorize('supplies.receive');
        $this->persistDraft();

        $this->showForm = false;
        $this->editingId = null;
        $this->lines = [];
        session()->flash('status', 'Rascunho salvo.');
    }

    public function saveAndPost(): void
    {
        $this->authorize('supplies.receive');
        $this->validate();

        $hasUnlinked = collect($this->lines)->contains(
            fn ($l) => empty($l['stock_item_id']) && empty($l['product_id'])
        );

        if ($hasUnlinked) {
            session()->flash('error', 'Vincule todos os itens antes de lançar a entrada.');

            return;
        }

        if ($missing = $this->firstLineMissingLot()) {
            $line = $this->lines[$missing['index']] ?? [];
            if (trim((string) ($line['lot_code'] ?? '')) === '') {
                $this->addError("lines.{$missing['index']}.lot_code", 'Informe o lote.');
            }
            if (empty($line['expires_at'])) {
                $this->addError("lines.{$missing['index']}.expires_at", 'Informe a validade.');
            }
            session()->flash('error', "O insumo '{$missing['name']}' controla validade: informe lote e validade antes de lançar a entrada.");

            return;
        }

        $entry = $this->persistDraft();
        try {
            app(StockEntryService::class)->post($entry);
        } catch (\DomainException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

        $this->showForm = false;
        $this->editingId = null;
        $this->lines = [];
        session()->flash('status', 'Entrada salva e lançada com sucesso.');
    }

    /**
     * Insumos com controle de validade exigem lote e data (o lançamento falharia no servidor).
     *
     * @return array{index: int, name: string}|null
     */
    private function firstLineMissingLot(): ?array
    {
        if (! config('stock.fefo_enabled', true)) {
            return null;
        }

        $ids = collect($this->lines)->pluck('stock_item_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();
        if ($ids === []) {
            return null;
        }

        $tracked = StockItem::where('company_id', app('current.company')->id)
            ->whereIn('id', $ids)
            ->where('track_expiration', true)
            ->pluck('name', 'id');

        foreach ($this->lines as $i => $l) {
            $id = (int) ($l['stock_item_id'] ?? 0);
            if ($tracked->has($id) && (trim((string) ($l['lot_code'] ?? '')) === '' || empty($l['expires_at']))) {
                return ['index' => (int) $i, 'name' => (string) $tracked[$id]];
            }
        }

        return null;
    }

    private function persistDraft(): StockEntry
    {
        $this->validate();

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $branch = Branch::withModule('stock')->where('company_id', $company->id)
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

        $entry = DB::transaction(function () use ($company, $lockedBranchId, $branch, $supplierId) {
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

                // Frete, IPI, ST e descontos da nota (vNF menos a soma das linhas) não são linha do rascunho: sem guardar
                // essa diferença, salvar o rascunho derrubava o total da nota e as duplicatas deixavam de bater.
                $previousLinesSum = (float) $entry->lines()->get()->sum(fn ($line) => (float) $line->quantity * (float) $line->unit_cost);
                $noteExtras = (float) $entry->total > 0 ? round((float) $entry->total - $previousLinesSum, 2) : 0.0;
                if (abs($noteExtras) < 0.01) {
                    $noteExtras = 0.0; // arredondamento do total, não frete
                }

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

            $resolver = app(BarcodeResolver::class);

            foreach ($this->lines as $l) {
                $lineStockItemId = ! empty($l['stock_item_id']) ? (int) $l['stock_item_id'] : null;
                $lineProductId = ! empty($l['product_id']) ? (int) $l['product_id'] : null;
                $supplierCode = $l['supplier_code'] ?? null;
                $supplierName = $l['supplier_name'] ?? null;
                $supplierEan = ! empty($l['supplier_ean']) ? (string) $l['supplier_ean'] : null;

                $entry->lines()->create([
                    'company_id' => $company->id,
                    'stock_item_id' => $lineStockItemId,
                    'product_id' => $lineProductId,
                    'supplier_code' => $supplierCode,
                    'supplier_name' => $supplierName,
                    'supplier_ean' => $supplierEan,
                    'purchase_unit_name' => $l['unit_name'] ?: null,
                    'purchase_unit_factor' => (float) ($l['factor'] ?: 1),
                    'quantity' => (float) $l['qty'],
                    'checked_quantity' => (float) ($l['checked_qty'] ?? 0),
                    'unit_cost' => (float) $l['unit_cost'],
                    'lot_code' => ! empty($l['lot_code']) ? mb_substr(trim((string) $l['lot_code']), 0, 64) : null,
                    'expires_at' => ! empty($l['expires_at']) ? $l['expires_at'] : null,
                ]);

                // Backfill automático de barcode no insumo quando a linha de NF-e tem cEAN válido e o item ainda não possui código.
                if ($supplierEan && $lineStockItemId) {
                    $targetItem = StockItem::withoutGlobalScopes()
                        ->where('company_id', $company->id)
                        ->find($lineStockItemId);
                    if ($targetItem && empty($targetItem->barcode) && ! $resolver->isBarcodeTakenInCompany($company->id, $supplierEan, $targetItem->id)) {
                        $targetItem->update(['barcode' => $supplierEan]);
                    }
                }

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

            $entry->update(['total' => max(0, round($total + ($noteExtras ?? 0.0), 2))]);

            return $entry;
        });

        StockUserPreferences::rememberBranchId(auth()->user(), $company, $branch->id);

        return $entry;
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

        try {
            app(StockEntryService::class)->post($entry);
        } catch (\DomainException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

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

        $keptFinanceEntries = app(StockEntryService::class)->reverse($entry);

        if ($keptFinanceEntries > 0) {
            session()->flash('status', 'Entrada estornada.');
            session()->flash(
                'warning',
                "Atenção: {$keptFinanceEntries} título(s) financeiro(s) vinculado(s) a esta entrada já estava(m) pago(s) ou em mês fechado e permanece(m) ativo(s) no Financeiro."
            );
        } else {
            session()->flash('status', 'Entrada estornada.');
        }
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
        // Rascunho nunca gerou movimento: forceDelete libera access_key para reimportar a mesma NF-e se necessário.
        $entry->forceDelete();

        session()->flash('status', 'Rascunho excluído.');
    }

    public function openXmlImport(): void
    {
        $this->authorize('supplies.receive');
        $company = app('current.company');
        $defaultBranchId = StockUserPreferences::defaultBranchId(auth()->user(), $company, $this->branches());
        $this->xmlFile = null;
        $this->xmlBranchId = $defaultBranchId ? (string) $defaultBranchId : '';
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
            'xmlFile' => ['required', 'file', 'extensions:xml', 'max:2048'],
        ], [
            'xmlFile.required' => 'Selecione um arquivo XML.',
            'xmlFile.extensions' => 'O arquivo deve ter extensão .xml.',
            'xmlFile.max' => 'O arquivo não pode ter mais de 2 MB.',
        ]);

        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $branch = Branch::withModule('stock')->where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->findOrFail((int) $this->xmlBranchId);

        try {
            $xml = file_get_contents($this->xmlFile->getRealPath());
            $parsed = $parser->parse($xml, $branch);
            $entry = $entryService->importFromXml($branch, $parsed);

            $this->closeXmlImport();
            session()->flash('status', 'Nota importada. Confira os itens antes de lançar.');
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
            ->get();

        if ($lockedBranchId !== null) {
            $configs = $configs->filter(fn (CompanyFiscalConfig $config) => $this->fiscalConfigResolvesToBranch($config, $lockedBranchId));
        }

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

    private function fiscalConfigResolvesToBranch(CompanyFiscalConfig $config, int $targetBranchId): bool
    {
        if ($config->branch_id !== null) {
            return (int) $config->branch_id === $targetBranchId;
        }

        $cnpj = preg_replace('/\D/', '', (string) $config->issuer_cnpj);
        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $config->company_id)
            ->where('active', true)
            ->orderBy('id')
            ->get(['id', 'cnpj']);

        if ($cnpj !== '') {
            $matched = $branches->first(fn (Branch $b) => preg_replace('/\D/', '', (string) $b->cnpj) === $cnpj);
            if ($matched) {
                return (int) $matched->id === $targetBranchId;
            }
        }

        return (int) ($branches->first()?->id ?? 0) === $targetBranchId;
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

    public function suppliers()
    {
        return Supplier::where('company_id', app('current.company')->id)
            ->orderBy('name')
            ->get();
    }

    public function stockItems()
    {
        $supplierId = $this->form_supplier_id !== '' ? (int) $this->form_supplier_id : null;
        $items = StockItem::where('company_id', app('current.company')->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'purchase_unit_name', 'purchase_unit_factor', 'default_supplier_id', 'track_expiration']);

        if ($supplierId !== null) {
            return $items->sortBy(fn ($i) => [$i->default_supplier_id === $supplierId ? 0 : 1, mb_strtolower($i->name)])->values();
        }

        return $items;
    }

    public function trackableProducts()
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $branchIds = $lockedBranchId !== null
            ? [$lockedBranchId]
            : ($this->form_branch_id !== ''
                ? [(int) $this->form_branch_id]
                : $this->branches()->pluck('id')->all());

        if ($branchIds === []) {
            return collect();
        }

        $productIds = DB::table('branch_product')
            ->whereIn('branch_id', $branchIds)
            ->where('track_stock', true)
            ->distinct()
            ->pluck('product_id');

        if ($productIds->isEmpty()) {
            return collect();
        }

        return Product::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->whereIn('id', $productIds)
            ->orderBy('name')
            ->get(['id', 'name', 'barcode']);
    }

    public function exportCsv(): mixed
    {
        $company = $this->ensureSupplyStockModule();
        if (! Gate::allows('supplies.view') && ! Gate::allows('supplies.receive')) {
            abort(403);
        }

        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $query = StockEntry::with(['supplier', 'branch'])
            ->withCount('lines')
            ->where('company_id', $company->id)
            ->when($this->statusFilter, fn ($q) => $q->where('status', $this->statusFilter))
            ->when($effectiveBranchId, fn ($q) => $q->where('branch_id', $effectiveBranchId))
            ->when($this->entryFilter, fn ($q) => $q->whereKey($this->entryFilter));

        return StockCsvBuilder::streamDownload(
            'entradas-estoque.csv',
            ['id', 'data', 'filial', 'fornecedor', 'numero_nota', 'origem', 'status', 'qtd_itens', 'total', 'observacoes'],
            function (callable $emit) use ($query): void {
                foreach ($query->lazyByIdDesc(500) as $entry) {
                    $emit([
                        $entry->id,
                        $entry->entry_date?->format('Y-m-d') ?? '',
                        $entry->branch?->name ?? '',
                        $entry->supplier?->name ?? '',
                        $entry->reference_number ?? '',
                        $entry->source ?? 'manual',
                        $entry->status,
                        (string) ($entry->lines_count ?? 0),
                        StockCsvBuilder::money((float) $entry->total),
                        $entry->notes ?? '',
                    ]);
                }
            }
        );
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
            ->when($this->entryFilter, fn ($q) => $q->whereKey($this->entryFilter))
            ->latest('entry_date')
            ->latest('id');

        $focusConfigs = CompanyFiscalConfig::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('received_nfe_enabled', true)
            ->get();

        $hasFocusReceivedNfe = $lockedBranchId !== null
            ? $focusConfigs->contains(fn (CompanyFiscalConfig $config) => $this->fiscalConfigResolvesToBranch($config, $lockedBranchId))
            : $focusConfigs->isNotEmpty();

        $viewingEntry = null;
        if ($this->viewingEntryId) {
            $viewingEntry = StockEntry::with(['supplier', 'branch', 'lines.stockItem', 'lines.product'])
                ->where('company_id', $company->id)
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
                ->find($this->viewingEntryId);
        }

        $lastSupplierEntryDate = null;
        if ($this->showForm && ! $this->editingId && $this->form_supplier_id !== '') {
            $lastDate = StockEntry::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('supplier_id', (int) $this->form_supplier_id)
                ->where('status', 'posted')
                ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
                ->latest('entry_date')
                ->value('entry_date');
            $lastSupplierEntryDate = $lastDate ? \Illuminate\Support\Carbon::parse($lastDate)->format('d/m/Y') : null;
        }

        return view('livewire.admin.stock.entries', [
            'entries' => $query->paginate(20),
            'branches' => $this->branches(),
            'suppliers' => $this->suppliers(),
            'stockItems' => $this->stockItems(),
            'trackableProducts' => $this->trackableProducts(),
            'hasFocusReceivedNfe' => $hasFocusReceivedNfe,
            'viewingEntry' => $viewingEntry,
            'lastSupplierEntryDate' => $lastSupplierEntryDate,
            'hasFilters' => $this->statusFilter !== '' || $this->branchFilter !== null || $this->entryFilter !== null,
        ])->layout('layouts.app', ['title' => 'Entradas de Estoque']);
    }

    public function openView(int $id): void
    {
        $company = app('current.company');
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $entry = StockEntry::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->findOrFail($id);

        $this->viewingEntryId = $entry->id;
        $this->showViewModal = true;
    }

    public function closeView(): void
    {
        $this->showViewModal = false;
        $this->viewingEntryId = null;
    }
}
