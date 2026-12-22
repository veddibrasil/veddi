<?php

namespace App\Livewire\Admin\Stock;

use App\Contracts\CnpjLookupInterface;
use App\Contracts\GtinLookupInterface;
use App\Jobs\PauseProductsBySupplyJob;
use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\OrderSupplyRule;
use App\Models\RecipeLine;
use App\Models\StockEntryLine;
use App\Models\StockItem;
use App\Models\StockItemBarcode;
use App\Models\StockItemMovement;
use App\Models\Supplier;
use App\Services\Supply\BarcodeResolver;
use App\Services\Supply\StockTransferService;
use App\Support\Stock\DefaultStockTemplates;
use App\Support\Stock\StockCsvBuilder;
use App\Support\Stock\StockCsvImporter;
use Flux\Flux;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Items extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;
    use EnsuresSupplyStockModule;
    use WithFileUploads;
    use WithPagination;

    #[Url(as: 'search')]
    public string $search = '';

    #[Url(as: 'kind')]
    public string $kindFilter = '';

    #[Url(as: 'branch')]
    public ?int $branchFilter = null;

    #[Url(as: 'supplier')]
    public ?int $supplierFilter = null;

    #[Url(as: 'archived')]
    public bool $showArchived = false;

    // Inline quick supplier create inside item-form modal
    public bool $showInlineSupplierForm = false;

    public string $quickSupplierDocument = '';

    public string $quickSupplierName = '';

    public string $quickSupplierPhone = '';

    public string $quickSupplierCnpjFeedback = '';

    // Form
    #[Locked]
    public ?int $editingId = null;

    public string $form_name = '';

    public string $form_kind = 'ingredient';

    public string $form_unit = 'un';

    public string $form_purchase_unit_name = '';

    public string $form_purchase_unit_factor = '1';

    public string $form_barcode = '';

    public ?int $form_supplier_id = null;

    public bool $form_active = true;

    public bool $form_track_expiration = false;

    public string $form_expiration_alert_days = '7';

    /** @var array<int, array{id: ?int, barcode: string, unit_label: string, factor_override: string}> */
    public array $form_extra_barcodes = [];

    // Transferência entre filiais
    public string $transferFromBranchId = '';

    public string $transferToBranchId = '';

    public string $transferItemId = '';

    public string $transferQuantity = '';

    /** @var array<int, array{stock_item_id: string, quantity: string}> */
    public array $transferLines = [];

    public string $transferNotes = '';

    #[Locked]
    public bool $canReceive = false;

    public ?string $unknownBarcode = null;

    public string $gtinFeedback = '';

    // Starter kits (lista pronta por segmento)
    public string $selectedKit = 'delivery_packaging';

    /** @var array<int, string> */
    public array $selectedKitItems = [];

    public bool $createKitPackagingRules = true;

    // Configuração por filial (branch_stock_item)
    #[Locked]
    public ?int $configItemId = null;

    public string $configItemName = '';

    public string $configItemUnit = 'un';

    /** @var array<int, array{branch_id: int, branch_name: string, quantity: float, min_quantity: string, par_quantity: string, location: string, pause_products_when_empty: bool}> */
    public array $branchConfigs = [];

    // CSV
    public mixed $csvFile = null;

    public string $csvError = '';

    public string $csvSuccess = '';

    /** @var list<array{line: int, reason: string}> */
    public array $csvSkippedRows = [];

    #[Locked]
    public bool $canManage = false;

    #[Locked]
    public bool $canManageSuppliers = false;

    protected function rules(): array
    {
        return [
            'form_name' => ['required', 'string', 'max:150'],
            'form_kind' => ['required', 'in:ingredient,packaging,cleaning,disposable,other'],
            'form_unit' => ['required', 'in:un,g,ml'],
            'form_purchase_unit_name' => ['nullable', 'string', 'max:50'],
            'form_purchase_unit_factor' => ['required', 'numeric', 'min:0.001'],
            'form_barcode' => ['nullable', 'string', 'max:60'],
            'form_supplier_id' => ['nullable', 'integer'],
            'form_active' => ['boolean'],
            'form_track_expiration' => ['boolean'],
            'form_expiration_alert_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'form_extra_barcodes' => ['array'],
            'form_extra_barcodes.*.barcode' => ['required', 'string', 'max:60'],
            'form_extra_barcodes.*.unit_label' => ['nullable', 'string', 'max:60'],
            'form_extra_barcodes.*.factor_override' => ['nullable', 'numeric', 'min:0.001'],
        ];
    }

    protected function messages(): array
    {
        return [
            'form_name.required' => 'Informe o nome do item.',
            'form_kind.required' => 'Selecione o tipo.',
            'form_unit.required' => 'Selecione a unidade.',
        ];
    }

    public function hydrate(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);
    }

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company && $company->canUseSupplyStock() && $company->stock_module_enabled, 403);

        $user = auth()->user();
        if (! $user->isSuperAdmin()) {
            $canView = (
                $user->hasPermission('supplies.manage', $company)
                || $user->hasPermission('supplies.view', $company)
                || $user->hasPermission('stock.view', $company)
            );
            abort_unless($canView, 403);
            $this->canManage = $user->hasPermission('supplies.manage', $company);
            $this->canReceive = $user->hasPermission('supplies.receive', $company);
            $this->canManageSuppliers = $user->hasPermission('suppliers.manage', $company);
        } else {
            $this->canManage = true;
            $this->canReceive = true;
            $this->canManageSuppliers = true;
        }
    }

    private function resolveScopedBranchId(\App\Models\Company $company, ?int $requestedBranchId = null): ?int
    {
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        if ($lockedBranchId !== null) {
            return $lockedBranchId;
        }

        if ($requestedBranchId === null) {
            return null;
        }

        $exists = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereKey($requestedBranchId)
            ->exists();

        return $exists ? $requestedBranchId : null;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingKindFilter(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatingSupplierFilter(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->kindFilter = '';
        $this->branchFilter = null;
        $this->supplierFilter = null;
        $this->showArchived = false;
        $this->unknownBarcode = null;
        $this->resetPage();
    }

    public function toggleInlineSupplierForm(): void
    {
        abort_unless($this->canManageSuppliers, 403);
        $this->showInlineSupplierForm = ! $this->showInlineSupplierForm;
        $this->quickSupplierDocument = '';
        $this->quickSupplierName = '';
        $this->quickSupplierPhone = '';
        $this->quickSupplierCnpjFeedback = '';
        $this->resetErrorBag(['quickSupplierName', 'quickSupplierDocument', 'quickSupplierPhone']);
    }

    public function lookupQuickSupplierCnpj(CnpjLookupInterface $cnpjLookup): void
    {
        abort_unless($this->canManageSuppliers, 403);
        $this->quickSupplierCnpjFeedback = '';

        $digits = preg_replace('/\D/', '', $this->quickSupplierDocument) ?? '';
        if (strlen($digits) !== 14) {
            $this->quickSupplierCnpjFeedback = 'Informe um CNPJ com 14 dígitos para buscar.';

            return;
        }

        $data = $cnpjLookup->find($digits);
        if (! $data) {
            $this->quickSupplierCnpjFeedback = 'CNPJ não encontrado. Preencha manualmente.';

            return;
        }

        if (! empty($data['name'])) {
            $this->quickSupplierName = (string) $data['name'];
        }
        $this->quickSupplierCnpjFeedback = 'Nome preenchido pelo CNPJ.';
    }

    public function saveInlineSupplier(): void
    {
        abort_unless($this->canManageSuppliers, 403);

        $validated = $this->validate([
            'quickSupplierName' => ['required', 'string', 'max:150'],
            'quickSupplierDocument' => ['nullable', 'string', 'max:30'],
            'quickSupplierPhone' => ['nullable', 'string', 'max:20'],
        ], [
            'quickSupplierName.required' => 'Informe o nome do fornecedor.',
        ]);

        $company = $this->currentCompany();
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

        $this->form_supplier_id = $supplier->id;
        $this->showInlineSupplierForm = false;
        $this->quickSupplierDocument = '';
        $this->quickSupplierName = '';
        $this->quickSupplierPhone = '';
        $this->quickSupplierCnpjFeedback = '';
    }

    public function handleBarcodeScan(string $rawCode): void
    {
        $company = $this->currentCompany();
        $resolver = app(BarcodeResolver::class);
        $code = BarcodeResolver::normalize($rawCode);

        if ($code === '') {
            return;
        }

        $resolved = $resolver->resolve($company, $code);

        if ($resolved->found && $resolved->stockItem) {
            $this->unknownBarcode = null;
            $this->search = $code;
            $this->resetPage();
            $this->dispatch(
                'stock-scan-feedback',
                status: 'ok',
                message: "Encontrado: {$resolved->label()}",
                highlightSelector: "#stock-item-row-{$resolved->stockItem->id}"
            );

            return;
        }

        $this->unknownBarcode = $code;
        $this->dispatch(
            'stock-scan-feedback',
            status: 'warn',
            message: "Código {$code} não encontrado nos insumos."
        );
    }

    public function openCreateWithBarcode(string $code): void
    {
        $this->openCreate();
        $this->form_barcode = BarcodeResolver::normalize($code);
        $this->unknownBarcode = null;
        if (config('stock.gtin_lookup_enabled', true)) {
            $this->lookupGtin(app(GtinLookupInterface::class));
        }
    }

    public function lookupGtin(GtinLookupInterface $lookup): void
    {
        abort_unless($this->canManage, 403);
        $this->gtinFeedback = '';

        $code = BarcodeResolver::normalize($this->form_barcode);
        if ($code === '') {
            $this->gtinFeedback = 'Informe um código de barras para consultar.';

            return;
        }

        $company = $this->currentCompany();
        $result = $lookup->find($code, $company->id);

        if (! $result) {
            $this->gtinFeedback = 'Código não encontrado no catálogo público. Preencha manualmente.';

            return;
        }

        if ($this->form_name === '' && ! empty($result['name'])) {
            $this->form_name = (string) $result['name'];
        }
        if (! empty($result['unit']) && in_array($result['unit'], ['un', 'g', 'ml'], true)) {
            $this->form_unit = $result['unit'];
        }
        if (! empty($result['quantity_value']) && (float) $result['quantity_value'] > 0) {
            $this->form_purchase_unit_factor = (string) (float) $result['quantity_value'];
        }
        if (! empty($result['purchase_unit_name'])) {
            $this->form_purchase_unit_name = (string) $result['purchase_unit_name'];
        }

        $this->gtinFeedback = "Sugerido via catálogo ({$result['source']}). Revise antes de salvar.";
    }

    public function openStarterKits(string $kitKey = 'delivery_packaging'): void
    {
        abort_unless($this->canManage, 403);
        $kits = DefaultStockTemplates::kits();
        $this->selectedKit = isset($kits[$kitKey]) ? $kitKey : 'delivery_packaging';
        $this->selectKit($this->selectedKit);
        $this->createKitPackagingRules = true;
        Flux::modal('starter-kits')->show();
    }

    public function selectKit(string $kitKey): void
    {
        $kits = DefaultStockTemplates::kits();
        if (! isset($kits[$kitKey])) {
            return;
        }
        $this->selectedKit = $kitKey;
        $this->selectedKitItems = array_map(fn ($i) => $i['key'], $kits[$kitKey]['items']);
    }

    public function installSelectedKit(): void
    {
        $company = $this->currentCompany();
        abort_unless(auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermission('supplies.manage', $company), 403);
        $targetBranchId = $this->resolveScopedBranchId($company, $this->branchFilter);

        $result = DefaultStockTemplates::install(
            company: $company,
            selectedKeys: $this->selectedKitItems,
            createPackagingRules: $this->createKitPackagingRules,
            branchId: $targetBranchId,
        );

        Flux::modal('starter-kits')->close();

        $parts = ["{$result['created']} item(ns) criado(s)"];
        if ($result['skipped'] > 0) {
            $parts[] = "{$result['skipped']} já existia(m)";
        }
        if ($result['rules_created'] > 0) {
            $parts[] = "{$result['rules_created']} regra(s) de embalagem criada(s)";
        }

        session()->flash('status', 'Lista pronta aplicada: '.implode(', ', $parts).'.');
    }

    public function addExtraBarcode(): void
    {
        $this->form_extra_barcodes[] = [
            'id' => null,
            'barcode' => '',
            'unit_label' => '',
            'factor_override' => '',
        ];
    }

    public function removeExtraBarcode(int $index): void
    {
        array_splice($this->form_extra_barcodes, $index, 1);
        $this->form_extra_barcodes = array_values($this->form_extra_barcodes);
    }

    public function openCreate(): void
    {
        abort_unless($this->canManage, 403);
        $this->editingId = null;
        $this->form_name = '';
        $this->form_kind = 'ingredient';
        $this->form_unit = 'un';
        $this->form_purchase_unit_name = '';
        $this->form_purchase_unit_factor = '1';
        $this->form_barcode = '';
        $this->form_supplier_id = null;
        $this->form_active = true;
        $this->form_track_expiration = false;
        $this->form_expiration_alert_days = '7';
        $this->form_extra_barcodes = [];
        $this->gtinFeedback = '';
        $this->showInlineSupplierForm = false;
        $this->resetErrorBag();
        Flux::modal('item-form')->show();
    }

    public function edit(int $id): void
    {
        abort_unless($this->canManage, 403);
        $item = $this->findItem($id);
        $this->editingId = $item->id;
        $this->form_name = $item->name;
        $this->form_kind = $item->kind;
        $this->form_unit = $item->unit;
        $this->form_purchase_unit_name = (string) ($item->purchase_unit_name ?? '');
        $this->form_purchase_unit_factor = (string) ($item->purchase_unit_factor ?? '1');
        $this->form_barcode = (string) ($item->barcode ?? '');
        $this->form_supplier_id = $item->default_supplier_id;
        $this->form_active = (bool) $item->active;
        $this->form_track_expiration = (bool) $item->track_expiration;
        $this->form_expiration_alert_days = (string) ($item->expiration_alert_days ?: 7);
        $this->form_extra_barcodes = $item->barcodes()
            ->orderBy('id')
            ->get()
            ->map(fn (StockItemBarcode $b) => [
                'id' => $b->id,
                'barcode' => $b->barcode,
                'unit_label' => (string) ($b->unit_label ?? ''),
                'factor_override' => $b->factor_override !== null ? (string) (float) $b->factor_override : '',
            ])
            ->values()
            ->all();
        $this->gtinFeedback = '';
        $this->showInlineSupplierForm = false;
        $this->resetErrorBag();
        Flux::modal('item-form')->show();
    }

    public function save(): void
    {
        if ($this->persistItem()) {
            $this->editingId = null;
            $this->form_extra_barcodes = [];
            Flux::modal('item-form')->close();
        }
    }

    public function saveAndCreateAnother(): void
    {
        if ($this->persistItem()) {
            // Preserva tipo, unidade base, unidade/fator de compra e fornecedor padrão
            $this->editingId = null;
            $this->form_name = '';
            $this->form_barcode = '';
            $this->form_extra_barcodes = [];
            $this->resetErrorBag();
            $this->dispatch('item-saved-another');
        }
    }

    public function applyPurchasePreset(string $unitName, string $factor): void
    {
        $this->form_purchase_unit_name = $unitName;
        $this->form_purchase_unit_factor = $factor;
    }

    private function persistItem(): bool
    {
        abort_unless($this->canManage, 403);
        $data = $this->validate($this->rules(), $this->messages());

        $company = $this->currentCompany();
        $resolver = app(BarcodeResolver::class);

        // §8.2: nome único por empresa (inclusive arquivados, pela constraint unique do banco).
        $existingByName = StockItem::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->where('name', $data['form_name'])
            ->when($this->editingId, fn ($q) => $q->where('id', '!=', $this->editingId))
            ->first();

        if ($existingByName) {
            $this->addError(
                'form_name',
                $existingByName->trashed()
                    ? 'Já existe um item arquivado com este nome. Ative "Mostrar arquivados" para restaurá-lo.'
                    : 'Já existe um item com este nome nesta empresa.'
            );

            return false;
        }

        // Unicidade do código de barras principal na empresa.
        $primaryBarcode = BarcodeResolver::normalize((string) ($data['form_barcode'] ?? ''));
        if ($primaryBarcode !== '' && $resolver->isBarcodeTakenInCompany($company->id, $primaryBarcode, $this->editingId)) {
            $this->addError('form_barcode', 'Este código de barras já está cadastrado em outro item desta empresa.');

            return false;
        }

        // Valida duplicidade dos códigos adicionais (entre si, com o principal e com outros itens da empresa).
        $seenExtraCodes = $primaryBarcode !== '' ? [$primaryBarcode] : [];
        $existingExtraIds = $this->editingId
            ? StockItemBarcode::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('stock_item_id', $this->editingId)
                ->pluck('id')
                ->all()
            : [];

        $normalizedExtras = [];
        foreach ($this->form_extra_barcodes as $idx => $extra) {
            $extraCode = BarcodeResolver::normalize((string) ($extra['barcode'] ?? ''));
            if ($extraCode === '') {
                continue;
            }
            if (in_array($extraCode, $seenExtraCodes, true)) {
                $this->addError("form_extra_barcodes.{$idx}.barcode", 'Código repetido neste formulário.');

                return false;
            }
            $ignoreExtraId = ! empty($extra['id']) && in_array((int) $extra['id'], $existingExtraIds, true)
                ? (int) $extra['id']
                : null;

            if ($resolver->isBarcodeTakenInCompany($company->id, $extraCode, $this->editingId, $ignoreExtraId)) {
                $this->addError("form_extra_barcodes.{$idx}.barcode", 'Este código já está em uso por outro item da empresa.');

                return false;
            }

            $seenExtraCodes[] = $extraCode;
            $normalizedExtras[] = [
                'barcode' => $extraCode,
                'unit_label' => trim((string) ($extra['unit_label'] ?? '')) ?: null,
                'factor_override' => ($extra['factor_override'] ?? '') !== '' ? (float) $extra['factor_override'] : null,
            ];
        }

        if ($data['form_supplier_id'] !== null) {
            $supplierBelongs = Supplier::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereKey($data['form_supplier_id'])
                ->exists();
            abort_unless($supplierBelongs, 403);
        }

        $fill = [
            'company_id' => $company->id,
            'name' => $data['form_name'],
            'kind' => $data['form_kind'],
            'unit' => $data['form_unit'],
            'purchase_unit_name' => $data['form_purchase_unit_name'] ?: null,
            'purchase_unit_factor' => $data['form_purchase_unit_factor'],
            'barcode' => $primaryBarcode !== '' ? $primaryBarcode : null,
            'default_supplier_id' => $data['form_supplier_id'],
            'active' => $data['form_active'],
            'track_expiration' => (bool) ($data['form_track_expiration'] ?? false),
            'expiration_alert_days' => max(1, (int) ($data['form_expiration_alert_days'] ?: 7)),
        ];

        $deactivated = false;
        if ($this->editingId) {
            $item = $this->findItem($this->editingId);
            $wasActive = (bool) $item->active;
            // Unidade não muda após primeiro movimento.
            if (StockItemMovement::withoutGlobalScopes()->where('stock_item_id', $item->id)->exists()) {
                unset($fill['unit']);
            }
            $item->update($fill);
            $deactivated = $wasActive && ! $item->active;
            session()->flash('status', 'Item atualizado.');
        } else {
            $item = StockItem::create($fill);
            session()->flash('status', 'Item criado.');
        }

        // Sincroniza códigos adicionais do item.
        $item->barcodes()->delete();
        foreach ($normalizedExtras as $extraRow) {
            $item->barcodes()->create([
                'company_id' => $company->id,
                'barcode' => $extraRow['barcode'],
                'unit_label' => $extraRow['unit_label'],
                'factor_override' => $extraRow['factor_override'],
            ]);
        }

        if ($deactivated) {
            $branchIds = Branch::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->pluck('id');
            foreach ($branchIds as $bId) {
                PauseProductsBySupplyJob::dispatch((int) $bId, $company->id);
            }
        }

        return true;
    }

    public function openBranchConfig(int $id): void
    {
        abort_unless($this->canManage, 403);
        $item = $this->findItem($id);
        $company = $this->currentCompany();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $branches = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get();

        $pivots = BranchStockItem::withoutGlobalScopes()
            ->where('stock_item_id', $item->id)
            ->whereIn('branch_id', $branches->pluck('id'))
            ->get()
            ->keyBy('branch_id');

        $this->configItemId = $item->id;
        $this->configItemName = $item->name;
        $this->configItemUnit = $item->unit;
        $this->branchConfigs = [];

        foreach ($branches as $branch) {
            $pivot = $pivots->get($branch->id);
            $this->branchConfigs[$branch->id] = [
                'branch_id' => $branch->id,
                'branch_name' => $branch->name,
                'quantity' => (float) ($pivot?->quantity ?? 0),
                'min_quantity' => $pivot && $pivot->min_quantity !== null ? (string) (float) $pivot->min_quantity : '',
                'par_quantity' => $pivot && $pivot->par_quantity !== null ? (string) (float) $pivot->par_quantity : '',
                'location' => (string) ($pivot?->location ?? ''),
                'pause_products_when_empty' => (bool) ($pivot?->pause_products_when_empty ?? false),
            ];
        }

        $this->resetErrorBag();
        Flux::modal('branch-config')->show();
    }

    public function saveBranchConfig(): void
    {
        abort_unless($this->canManage, 403);
        if (! $this->configItemId) {
            return;
        }

        $item = $this->findItem($this->configItemId);
        $company = $this->currentCompany();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);

        $this->validate([
            'branchConfigs.*.min_quantity' => ['nullable', 'numeric', 'min:0'],
            'branchConfigs.*.par_quantity' => ['nullable', 'numeric', 'min:0'],
            'branchConfigs.*.location' => ['nullable', 'string', 'max:100'],
            'branchConfigs.*.pause_products_when_empty' => ['boolean'],
        ], [
            'branchConfigs.*.min_quantity.min' => 'O estoque mínimo não pode ser negativo.',
            'branchConfigs.*.par_quantity.min' => 'O estoque ideal não pode ser negativo.',
        ]);

        // Valida par_quantity >= min_quantity quando ambos preenchidos.
        foreach ($this->branchConfigs as $branchId => $cfg) {
            $min = $cfg['min_quantity'] !== '' && $cfg['min_quantity'] !== null ? (float) $cfg['min_quantity'] : null;
            $par = $cfg['par_quantity'] !== '' && $cfg['par_quantity'] !== null ? (float) $cfg['par_quantity'] : null;

            if ($min !== null && $par !== null && $par < $min) {
                $this->addError("branchConfigs.{$branchId}.par_quantity", 'O estoque ideal deve ser maior ou igual ao mínimo.');

                return;
            }
        }

        $allowedBranchIds = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->pluck('id')
            ->all();

        foreach ($this->branchConfigs as $branchId => $cfg) {
            $branchIdInt = (int) $branchId;
            if (! in_array($branchIdInt, $allowedBranchIds, true)) {
                abort(403);
            }

            $min = $cfg['min_quantity'] !== '' && $cfg['min_quantity'] !== null ? (float) $cfg['min_quantity'] : null;
            $par = $cfg['par_quantity'] !== '' && $cfg['par_quantity'] !== null ? (float) $cfg['par_quantity'] : null;
            $location = trim((string) ($cfg['location'] ?? '')) ?: null;
            $pause = (bool) ($cfg['pause_products_when_empty'] ?? false);

            $existing = BranchStockItem::withoutGlobalScopes()
                ->where('branch_id', $branchIdInt)
                ->where('stock_item_id', $item->id)
                ->first();

            $pauseChanged = (bool) ($existing?->pause_products_when_empty ?? false) !== $pause;

            if ($existing) {
                $existing->update([
                    'min_quantity' => $min,
                    'par_quantity' => $par,
                    'location' => $location,
                    'pause_products_when_empty' => $pause,
                ]);
            } elseif ($min !== null || $par !== null || $location !== null || $pause) {
                BranchStockItem::create([
                    'company_id' => $company->id,
                    'branch_id' => $branchIdInt,
                    'stock_item_id' => $item->id,
                    'quantity' => 0,
                    'min_quantity' => $min,
                    'par_quantity' => $par,
                    'location' => $location,
                    'pause_products_when_empty' => $pause,
                ]);
            }

            if ($pauseChanged) {
                PauseProductsBySupplyJob::dispatch($branchIdInt, $company->id);
            }
        }

        $this->configItemId = null;
        $this->branchConfigs = [];
        Flux::modal('branch-config')->close();
        session()->flash('status', 'Configuração por filial atualizada.');
    }

    public function archive(int $id): void
    {
        abort_unless($this->canManage, 403);
        $item = $this->findItem($id);

        // §8.2: nos dois casos (excluir ou arquivar), sai das receitas e regras de embalagem.
        RecipeLine::withoutGlobalScopes()->where('stock_item_id', $item->id)->delete();
        OrderSupplyRule::withoutGlobalScopes()->where('stock_item_id', $item->id)->delete();
        // Libera códigos adicionais e barcode para reutilização na empresa.
        $item->barcodes()->delete();

        $companyId = $item->company_id;
        $hasHistory = StockItemMovement::withoutGlobalScopes()->where('stock_item_id', $item->id)->exists()
            || StockEntryLine::withoutGlobalScopes()->where('stock_item_id', $item->id)->exists();

        if ($hasHistory) {
            if ($item->barcode !== null) {
                $item->update(['barcode' => null]);
            }
            $item->delete(); // soft delete
            session()->flash('status', 'Item arquivado e removido das fichas e regras.');
        } else {
            $item->forceDelete();
            session()->flash('status', 'Item removido.');
        }

        // Reavalia produtos que estavam bloqueados por falta deste insumo em todas as filiais.
        $branchIds = Branch::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->pluck('id');
        foreach ($branchIds as $bId) {
            PauseProductsBySupplyJob::dispatch((int) $bId, $companyId);
        }
    }

    public function openTransferModal(?int $itemId = null): void
    {
        abort_unless($this->canManage || $this->canReceive, 403);
        $company = $this->currentCompany();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $branches = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get();

        if ($branches->count() < 2) {
            return;
        }

        $this->transferFromBranchId = (string) ($this->branchFilter ?: $branches->first()->id);
        $second = $branches->first(fn ($b) => (string) $b->id !== $this->transferFromBranchId) ?? $branches->get(1);
        $this->transferToBranchId = $second ? (string) $second->id : '';
        $this->transferItemId = $itemId ? (string) $itemId : '';
        $this->transferQuantity = '';
        $this->transferLines = [
            ['stock_item_id' => $itemId ? (string) $itemId : '', 'quantity' => ''],
        ];
        $this->transferNotes = '';
        $this->resetErrorBag(['transferFromBranchId', 'transferToBranchId', 'transferItemId', 'transferQuantity', 'transferLines', 'transferNotes']);
        Flux::modal('transfer-stock')->show();
    }

    public function addTransferLine(): void
    {
        $this->transferLines[] = ['stock_item_id' => '', 'quantity' => ''];
    }

    public function removeTransferLine(int $index): void
    {
        if (count($this->transferLines) > 1) {
            array_splice($this->transferLines, $index, 1);
        }
    }

    public function executeTransfer(StockTransferService $transferService): void
    {
        abort_unless($this->canManage || $this->canReceive, 403);

        // Compatibilidade: aceita tanto multi-linha ($transferLines) quanto campos únicos ($transferItemId / $transferQuantity).
        $usingMultiLines = count($this->transferLines) > 1
            || ($this->transferLines !== [] && ($this->transferItemId === '' || (string) ($this->transferLines[0]['stock_item_id'] ?? '') !== '' && (string) ($this->transferLines[0]['quantity'] ?? '') !== ''));

        if ($usingMultiLines) {
            $validated = $this->validate([
                'transferFromBranchId' => ['required', 'integer'],
                'transferToBranchId' => ['required', 'integer', 'different:transferFromBranchId'],
                'transferLines' => ['required', 'array', 'min:1'],
                'transferLines.*.stock_item_id' => ['required', 'integer', 'distinct'],
                'transferLines.*.quantity' => ['required', 'numeric', 'min:0.001'],
                'transferNotes' => ['nullable', 'string', 'max:500'],
            ], [
                'transferToBranchId.different' => 'A filial de destino deve ser diferente da origem.',
                'transferLines.*.stock_item_id.required' => 'Selecione o insumo para transferir.',
                'transferLines.*.stock_item_id.distinct' => 'Este insumo já foi adicionado na transferência.',
                'transferLines.*.quantity.required' => 'Informe a quantidade.',
                'transferLines.*.quantity.min' => 'A quantidade deve ser maior que zero.',
            ]);

            $payloadLines = array_map(fn (array $line) => [
                'stock_item_id' => (int) $line['stock_item_id'],
                'quantity' => (float) $line['quantity'],
            ], $validated['transferLines']);
        } else {
            $validated = $this->validate([
                'transferFromBranchId' => ['required', 'integer'],
                'transferToBranchId' => ['required', 'integer', 'different:transferFromBranchId'],
                'transferItemId' => ['required', 'integer'],
                'transferQuantity' => ['required', 'numeric', 'min:0.001'],
                'transferNotes' => ['nullable', 'string', 'max:500'],
            ], [
                'transferToBranchId.different' => 'A filial de destino deve ser diferente da origem.',
                'transferItemId.required' => 'Selecione o insumo para transferir.',
                'transferQuantity.required' => 'Informe a quantidade.',
                'transferQuantity.min' => 'A quantidade deve ser maior que zero.',
            ]);

            $payloadLines = [[
                'stock_item_id' => (int) $validated['transferItemId'],
                'quantity' => (float) $validated['transferQuantity'],
            ]];
        }

        $company = $this->currentCompany();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        if ($lockedBranchId !== null) {
            abort(403);
        }

        try {
            $ref = $transferService->transfer(
                $company->id,
                (int) $validated['transferFromBranchId'],
                (int) $validated['transferToBranchId'],
                $payloadLines,
                (int) auth()->id(),
                $validated['transferNotes'] ?: null,
            );
        } catch (\DomainException $e) {
            $this->addError($usingMultiLines ? 'transferLines.0.quantity' : 'transferQuantity', $e->getMessage());

            return;
        }

        Flux::modal('transfer-stock')->close();
        session()->flash('status', "Transferência {$ref} registrada com sucesso.");
    }

    public function restore(int $id): void
    {
        abort_unless($this->canManage, 403);
        $item = StockItem::withoutGlobalScopes()->withTrashed()->findOrFail($id);
        abort_unless($item->company_id === $this->currentCompany()->id, 404);
        $item->restore();
        session()->flash('status', "Item '{$item->name}' restaurado.");
    }

    public function downloadCsvTemplate(): mixed
    {
        abort_unless($this->canManage, 403);

        return StockCsvBuilder::download(
            'modelo-itens-estoque.csv',
            StockCsvImporter::templateHeader(),
            StockCsvImporter::templateSampleRows(),
        );
    }

    public function importCsv(): void
    {
        abort_unless($this->canManage, 403);
        $this->csvError = '';
        $this->csvSuccess = '';
        $this->csvSkippedRows = [];

        $this->validate(['csvFile' => ['required', 'file', 'mimes:csv,txt', 'max:1024']]);

        $path = $this->csvFile->getRealPath();
        $rawContent = @file_get_contents($path);
        if ($rawContent === false) {
            $this->csvError = 'Não foi possível ler o arquivo.';

            return;
        }

        $company = $this->currentCompany();
        $targetBranchId = $this->resolveScopedBranchId($company, $this->branchFilter);
        $result = app(StockCsvImporter::class)->import($company, $rawContent, $targetBranchId);
        $this->csvSkippedRows = $result['skipped_rows'];

        if ($result['errors'] !== []) {
            $this->csvError = implode(' ', $result['errors']);
        } else {
            $summary = "{$result['count']} itens importados/atualizados.";
            if ($result['skipped'] > 0) {
                $summary .= " {$result['skipped']} linha(s) ignorada(s).";
            }
            $this->csvSuccess = $summary;
            session()->flash('status', $summary);
        }
        $this->csvFile = null;
    }

    public function exportCsv(): mixed
    {
        $user = auth()->user();
        $company = $this->currentCompany();
        if (! $user->isSuperAdmin()) {
            abort_unless(
                $user->hasPermission('supplies.manage', $company)
                || $user->hasPermission('supplies.view', $company)
                || $user->hasPermission('stock.view', $company),
                403
            );
        }

        $effectiveBranchId = $this->resolveScopedBranchId($company, $this->branchFilter);
        $query = StockItem::withoutGlobalScopes()
            ->when($this->showArchived, fn ($q) => $q->onlyTrashed())
            ->where('company_id', $company->id)
            ->with(['defaultSupplier', 'branchPivots' => function ($q) use ($effectiveBranchId) {
                if ($effectiveBranchId !== null) {
                    $q->where('branch_id', $effectiveBranchId);
                }
            }]);

        if ($this->search !== '') {
            $term = '%'.$this->search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                    ->orWhere('barcode', 'like', $term)
                    ->orWhereHas('barcodes', fn ($b) => $b->where('barcode', 'like', $term));
            });
        }
        if ($this->kindFilter !== '') {
            $query->where('kind', $this->kindFilter);
        }
        if ($this->supplierFilter) {
            $query->where('default_supplier_id', $this->supplierFilter);
        }

        $header = ['nome', 'tipo', 'unidade', 'unidade_compra', 'fator_compra', 'codigo_barras', 'fornecedor', 'estoque_minimo', 'estoque_ideal', 'local', 'saldo_total'];

        return StockCsvBuilder::streamDownload('itens-estoque.csv', $header, function (callable $emit) use ($query): void {
            foreach ($query->orderBy('name')->cursor() as $item) {
                $total = (float) $item->branchPivots->sum('quantity');
                $firstPivot = $item->branchPivots->first();
                $emit([
                    $item->name,
                    $item->kind,
                    $item->unit,
                    $item->purchase_unit_name ?? '',
                    StockCsvBuilder::decimal((float) $item->purchase_unit_factor, 3),
                    $item->barcode ?? '',
                    $item->defaultSupplier?->name ?? '',
                    $firstPivot?->min_quantity !== null ? StockCsvBuilder::decimal((float) $firstPivot->min_quantity, 3) : '',
                    $firstPivot?->par_quantity !== null ? StockCsvBuilder::decimal((float) $firstPivot->par_quantity, 3) : '',
                    $firstPivot?->location ?? '',
                    StockCsvBuilder::decimal($total, 3),
                ]);
            }
        });
    }

    private function findItem(int $id): StockItem
    {
        $item = StockItem::withoutGlobalScopes()->findOrFail($id);
        abort_unless($item->company_id === $this->currentCompany()->id, 404);

        return $item;
    }

    private function currentCompany(): \App\Models\Company
    {
        return app()->bound('current.company') ? app('current.company') : auth()->user()->companies()->firstOrFail();
    }

    public function render()
    {
        $company = $this->currentCompany();
        $lockedBranchId = auth()->user()?->lockedBranchId($company);
        $effectiveBranchId = $lockedBranchId ?? $this->branchFilter;

        $branches = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->when($lockedBranchId !== null, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get();

        $suppliers = Supplier::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->orderBy('name')
            ->get();

        $pivotBranchIds = $effectiveBranchId
            ? [$effectiveBranchId]
            : $branches->pluck('id')->all();

        $query = StockItem::withoutGlobalScopes()
            ->when($this->showArchived, fn ($q) => $q->onlyTrashed())
            ->where('company_id', $company->id)
            ->with(['defaultSupplier', 'barcodes', 'branchPivots' => function ($q) use ($pivotBranchIds) {
                $q->whereIn('branch_id', $pivotBranchIds);
            }]);

        if ($this->search) {
            $term = '%'.$this->search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                    ->orWhere('barcode', 'like', $term)
                    ->orWhereHas('barcodes', fn ($b) => $b->where('barcode', 'like', $term));
            });
        }
        if ($this->kindFilter) {
            $query->where('kind', $this->kindFilter);
        }
        if ($this->supplierFilter) {
            $query->where('default_supplier_id', $this->supplierFilter);
        }

        $items = $query->orderBy('name')->paginate(25);

        $kinds = [
            'ingredient' => 'Ingrediente',
            'packaging' => 'Embalagem',
            'cleaning' => 'Limpeza',
            'disposable' => 'Descartável',
            'other' => 'Outro',
        ];

        $canViewMovements = auth()->user()?->isSuperAdmin()
            || auth()->user()?->hasPermission('supplies.view', $company);

        $existingLocations = BranchStockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->pluck('location')
            ->all();

        $locationSuggestions = array_values(array_unique(array_merge(
            $existingLocations,
            ['Freezer', 'Geladeira', 'Estoque seco', 'Bar', 'Cozinha', 'Embalagens', 'Limpeza']
        )));

        $purchasePresets = [
            'g' => [
                ['label' => '1 kg (1000g)', 'name' => 'kg', 'factor' => '1000'],
                ['label' => '500 g', 'name' => 'pacote 500g', 'factor' => '500'],
                ['label' => '2 kg', 'name' => 'pacote 2kg', 'factor' => '2000'],
                ['label' => '5 kg', 'name' => 'saco 5kg', 'factor' => '5000'],
                ['label' => '25 kg', 'name' => 'saco 25kg', 'factor' => '25000'],
            ],
            'ml' => [
                ['label' => '1 L (1000ml)', 'name' => 'L', 'factor' => '1000'],
                ['label' => '2 L', 'name' => 'garrafa 2L', 'factor' => '2000'],
                ['label' => '5 L', 'name' => 'galão 5L', 'factor' => '5000'],
                ['label' => '350 ml', 'name' => 'lata 350ml', 'factor' => '350'],
            ],
            'un' => [
                ['label' => 'Pacote 10', 'name' => 'pacote 10', 'factor' => '10'],
                ['label' => 'Fardo 12', 'name' => 'fardo 12', 'factor' => '12'],
                ['label' => 'Caixa 24', 'name' => 'caixa 24', 'factor' => '24'],
                ['label' => 'Pacote 50', 'name' => 'pacote 50', 'factor' => '50'],
                ['label' => 'Cento 100', 'name' => 'cento', 'factor' => '100'],
            ],
        ];

        $hasFilters = $this->search !== '' || $this->kindFilter !== '' || $this->branchFilter !== null || $this->supplierFilter !== null || $this->showArchived;
        $totalActiveItems = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->count();
        $archivedCount = StockItem::withoutGlobalScopes()
            ->onlyTrashed()
            ->where('company_id', $company->id)
            ->count();
        $transferItems = ($this->canManage || $this->canReceive) && $branches->count() >= 2
            ? StockItem::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'unit'])
            : collect();
        $starterKits = DefaultStockTemplates::kits();
        $gtinLookupEnabled = (bool) config('stock.gtin_lookup_enabled', true);

        return view('livewire.admin.stock.items', compact('items', 'branches', 'suppliers', 'kinds', 'canViewMovements', 'hasFilters', 'totalActiveItems', 'archivedCount', 'transferItems', 'locationSuggestions', 'purchasePresets', 'starterKits', 'gtinLookupEnabled'))
            ->layout('layouts.app', ['title' => 'Estoque']);
    }
}
