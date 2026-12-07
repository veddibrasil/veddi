<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\CompanyFiscalConfig;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\StockItem;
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

        $entry = StockEntry::where('company_id', app('current.company')->id)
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
                'item_label' => $l->stock_item_id
                    ? ($l->stockItem?->name ?? '')
                    : ($l->product?->name ?? ''),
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
            ->active()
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

        if ($this->editingId) {
            $entry = StockEntry::where('company_id', $company->id)
                ->where('status', 'draft')
                ->findOrFail($this->editingId);

            $entry->update([
                'branch_id' => $this->form_branch_id,
                'supplier_id' => $this->form_supplier_id ?: null,
                'reference_number' => $this->form_reference_number ?: null,
                'entry_date' => $this->form_entry_date,
                'notes' => $this->form_notes ?: null,
            ]);

            $entry->lines()->delete();
        } else {
            $entry = StockEntry::create([
                'company_id' => $company->id,
                'branch_id' => $this->form_branch_id,
                'supplier_id' => $this->form_supplier_id ?: null,
                'reference_number' => $this->form_reference_number ?: null,
                'entry_date' => $this->form_entry_date,
                'status' => 'draft',
                'source' => 'manual',
                'notes' => $this->form_notes ?: null,
            ]);
        }

        foreach ($this->lines as $l) {
            $entry->lines()->create([
                'company_id' => $company->id,
                'stock_item_id' => $l['stock_item_id'],
                'product_id' => $l['product_id'],
                'purchase_unit_name' => $l['unit_name'] ?: null,
                'purchase_unit_factor' => (float) ($l['factor'] ?: 1),
                'quantity' => (float) $l['qty'],
                'unit_cost' => (float) $l['unit_cost'],
            ]);
        }

        $total = collect($this->lines)
            ->sum(fn ($l) => (float) $l['qty'] * (float) $l['unit_cost']);

        $entry->update(['total' => $total]);

        $this->showForm = false;
        $this->editingId = null;
        $this->lines = [];
        $this->dispatch('notify', message: 'Rascunho salvo.');
    }

    public function post(int $id): void
    {
        $this->authorize('supplies.receive');

        $entry = StockEntry::where('company_id', app('current.company')->id)
            ->where('status', 'draft')
            ->findOrFail($id);

        if ($entry->lines()->count() === 0) {
            $this->dispatch('notify', message: 'Adicione ao menos uma linha antes de lançar.', type: 'error');

            return;
        }

        app(StockEntryService::class)->post($entry);

        $this->dispatch('notify', message: 'Entrada lançada com sucesso.');
    }

    public function reverse(int $id): void
    {
        $this->authorize('supplies.receive');

        $entry = StockEntry::where('company_id', app('current.company')->id)
            ->where('status', 'posted')
            ->findOrFail($id);

        app(StockEntryService::class)->reverse($entry);

        $this->dispatch('notify', message: 'Entrada estornada.');
    }

    public function correct(int $id): void
    {
        $this->authorize('supplies.receive');

        $entry = StockEntry::where('company_id', app('current.company')->id)
            ->where('status', 'posted')
            ->findOrFail($id);

        $newEntry = app(StockEntryService::class)->correct($entry);

        $this->openEdit($newEntry->id);
        $this->dispatch('notify', message: 'Rascunho de correção aberto.');
    }

    public function deleteDraft(int $id): void
    {
        $this->authorize('supplies.receive');

        $entry = StockEntry::where('company_id', app('current.company')->id)
            ->where('status', 'draft')
            ->findOrFail($id);

        $entry->lines()->delete();
        $entry->delete();

        $this->dispatch('notify', message: 'Rascunho excluído.');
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

        $branch = Branch::where('company_id', app('current.company')->id)
            ->findOrFail((int) $this->xmlBranchId);

        try {
            $xml = file_get_contents($this->xmlFile->getRealPath());
            $parsed = $parser->parse($xml, $branch);
            $entry = $entryService->importFromXml($branch, $parsed);

            $this->closeXmlImport();
            $this->dispatch('toast', message: 'Nota importada. Confira os itens antes de postar.', type: 'success');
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
                $this->dispatch('toast', message: 'Erro ao sincronizar Focus NFe: '.$e->getMessage(), type: 'error');

                return;
            }
        }

        $this->dispatch('toast', message: $created > 0
            ? "{$created} rascunho(s) recebido(s) da Focus NFe."
            : 'Nenhuma nota nova completa encontrada na Focus NFe.', type: 'success');
    }

    public function branches()
    {
        return Branch::where('company_id', app('current.company')->id)
            ->where('active', true)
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

        $query = StockEntry::with(['supplier', 'branch'])
            ->where('company_id', $company->id)
            ->when($this->statusFilter, fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->branchFilter, fn ($q) => $q->where('branch_id', $this->branchFilter))
            ->latest('entry_date')
            ->latest('id');

        $lockedBranchId = auth()->user()?->lockedBranchId($company);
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
        ]);
    }
}
