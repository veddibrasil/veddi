<?php

namespace App\Livewire\Admin\Stock;

use App\Contracts\CnpjLookupInterface;
use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\Supplier;
use App\Support\Stock\StockCsvBuilder;
use Flux\Flux;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Suppliers extends Component
{
    use EnsuresSupplyStockModule;
    use WithPagination;

    #[Url(as: 'search')]
    public string $search = '';

    #[Url(as: 'archived')]
    public bool $showArchived = false;

    #[Locked]
    public ?int $editingId = null;

    public string $form_name = '';

    public string $form_document = '';

    public string $form_phone = '';

    public string $form_email = '';

    public string $form_notes = '';

    public string $cnpjFeedback = '';

    public string $form_pix_key = '';

    public string $form_default_category_id = '';

    #[Locked]
    public bool $canManage = false;

    protected function rules(): array
    {
        return [
            'form_name' => ['required', 'string', 'max:150'],
            'form_document' => ['nullable', 'string', 'max:30'],
            'form_phone' => ['nullable', 'string', 'max:20'],
            'form_email' => ['nullable', 'email', 'max:150'],
            'form_notes' => ['nullable', 'string', 'max:500'],
            'form_pix_key' => ['nullable', 'string', 'max:140'],
            'form_default_category_id' => ['nullable', 'integer'],
        ];
    }

    protected function messages(): array
    {
        return [
            'form_name.required' => 'Informe o nome do fornecedor.',
            'form_email.email' => 'E-mail inválido.',
        ];
    }

    public function mount(): void
    {
        $company = $this->ensureSupplyStockModule();

        $user = auth()->user();
        if (! $user->isSuperAdmin()) {
            abort_unless($user->hasPermission('supplies.view', $company), 403);
            $this->canManage = $user->hasPermission('suppliers.manage', $company);
        } else {
            $this->canManage = true;
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingShowArchived(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->search = '';
        $this->showArchived = false;
        $this->resetPage();
    }

    public function openCreate(): void
    {
        abort_unless($this->canManage, 403);
        $this->editingId = null;
        $this->form_name = '';
        $this->form_document = '';
        $this->form_phone = '';
        $this->form_email = '';
        $this->form_notes = '';
        $this->form_pix_key = '';
        $this->form_default_category_id = '';
        $this->cnpjFeedback = '';
        $this->resetErrorBag();
        Flux::modal('supplier-form')->show();
    }

    public function lookupCnpj(CnpjLookupInterface $cnpjLookup): void
    {
        abort_unless($this->canManage, 403);
        $this->cnpjFeedback = '';

        $digits = preg_replace('/\D/', '', $this->form_document) ?? '';
        if (strlen($digits) !== 14) {
            $this->cnpjFeedback = 'Informe um CNPJ com 14 dígitos para buscar.';

            return;
        }

        $data = $cnpjLookup->find($digits);
        if (! $data) {
            $this->cnpjFeedback = 'CNPJ não encontrado na consulta pública. Preencha manualmente.';

            return;
        }

        if (! empty($data['name'])) {
            $this->form_name = (string) $data['name'];
        }
        if (! empty($data['email']) && $this->form_email === '') {
            $this->form_email = (string) $data['email'];
        }
        if ($this->form_notes === '' && (! empty($data['city']) || ! empty($data['street']))) {
            $addr = trim(implode(', ', array_filter([
                $data['street'] ?? null,
                $data['number'] ?? null,
                $data['neighborhood'] ?? null,
                trim(implode('/', array_filter([$data['city'] ?? null, $data['state'] ?? null]))),
            ])));
            if ($addr !== '') {
                $this->form_notes = $addr;
            }
        }

        $this->cnpjFeedback = 'Dados preenchidos pelo CNPJ. Revise antes de salvar.';
    }

    public function edit(int $id): void
    {
        abort_unless($this->canManage, 403);
        $sup = $this->findSupplier($id);
        $this->editingId = $sup->id;
        $this->form_name = $sup->name;
        $this->form_document = (string) ($sup->document ?? '');
        $this->form_phone = (string) ($sup->phone ?? '');
        $this->form_email = (string) ($sup->email ?? '');
        $this->form_notes = (string) ($sup->notes ?? '');
        $this->form_pix_key = (string) ($sup->pix_key ?? '');
        $this->form_default_category_id = (string) ($sup->default_category_id ?? '');
        $this->cnpjFeedback = '';
        $this->resetErrorBag();
        Flux::modal('supplier-form')->show();
    }

    public function save(): void
    {
        abort_unless($this->canManage, 403);
        $data = $this->validate($this->rules(), $this->messages());
        $company = $this->currentCompany();
        $name = trim($data['form_name']);
        $docDigits = preg_replace('/\D/', '', trim((string) ($data['form_document'] ?? ''))) ?? '';

        if ($docDigits !== '') {
            $duplicateDoc = Supplier::withoutGlobalScopes()
                ->withTrashed()
                ->where('company_id', $company->id)
                ->whereNotNull('document')
                ->when($this->editingId, fn ($q) => $q->where('id', '!=', $this->editingId))
                ->get(['id', 'document', 'deleted_at'])
                ->first(fn (Supplier $s) => (preg_replace('/\D/', '', (string) $s->document) ?? '') === $docDigits);

            if ($duplicateDoc) {
                $this->addError(
                    'form_document',
                    $duplicateDoc->trashed()
                        ? 'Já existe um fornecedor arquivado com este CNPJ/CPF nesta empresa.'
                        : 'Já existe um fornecedor com este CNPJ/CPF nesta empresa.'
                );

                return;
            }
        }

        $existing = Supplier::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->where('name', $name)
            ->when($this->editingId, fn ($q) => $q->where('id', '!=', $this->editingId))
            ->first();

        if ($existing) {
            $this->addError(
                'form_name',
                $existing->trashed()
                    ? 'Já existe um fornecedor arquivado com este nome nesta empresa.'
                    : 'Já existe um fornecedor com este nome nesta empresa.'
            );

            return;
        }

        $fill = [
            'company_id' => $company->id,
            'name' => $name,
            'document' => $docDigits !== '' ? $docDigits : null,
            'phone' => $data['form_phone'] ?: null,
            'email' => $data['form_email'] ?: null,
            'notes' => $data['form_notes'] ?: null,
        ];

        if ($company->hasFinanceModule()) {
            $fill['pix_key'] = $data['form_pix_key'] ?: null;
            // Só categoria de despesa da própria empresa (o global scope barra id de outra).
            $fill['default_category_id'] = $data['form_default_category_id']
                ? \App\Models\FinanceCategory::where('direction', 'out')->whereKey((int) $data['form_default_category_id'])->value('id')
                : null;
        }

        if ($this->editingId) {
            $this->findSupplier($this->editingId)->update($fill);
            session()->flash('status', 'Fornecedor atualizado.');
        } else {
            Supplier::create($fill);
            session()->flash('status', 'Fornecedor criado.');
        }

        $this->editingId = null;
        Flux::modal('supplier-form')->close();
    }

    public function archive(int $id): void
    {
        abort_unless($this->canManage, 403);
        $this->findSupplier($id)->delete();
        session()->flash('status', 'Fornecedor arquivado.');
    }

    public function restore(int $id): void
    {
        abort_unless($this->canManage, 403);
        $sup = Supplier::withoutGlobalScopes()->withTrashed()->findOrFail($id);
        abort_unless($sup->company_id === $this->currentCompany()->id, 404);
        $sup->restore();
        session()->flash('status', 'Fornecedor restaurado.');
    }

    public function exportCsv(): mixed
    {
        $company = $this->ensureSupplyStockModule();
        $user = auth()->user();
        if (! $user->isSuperAdmin()) {
            abort_unless($user->hasPermission('supplies.view', $company), 403);
        }

        $query = Supplier::withoutGlobalScopes()
            ->when($this->showArchived, fn ($q) => $q->onlyTrashed())
            ->where('company_id', $company->id)
            ->when($this->search, fn ($q) => $q->where('name', 'like', '%'.$this->search.'%'))
            ->orderBy('name');

        return StockCsvBuilder::streamDownload(
            'fornecedores.csv',
            ['nome', 'documento', 'telefone', 'email', 'observacoes', 'status'],
            function (callable $emit) use ($query): void {
                foreach ($query->cursor() as $sup) {
                    $emit([
                        $sup->name,
                        $sup->document ?? '',
                        $sup->phone ?? '',
                        $sup->email ?? '',
                        $sup->notes ?? '',
                        $sup->trashed() ? 'Arquivado' : 'Ativo',
                    ]);
                }
            }
        );
    }

    private function findSupplier(int $id): Supplier
    {
        $sup = Supplier::withoutGlobalScopes()->findOrFail($id);
        abort_unless($sup->company_id === $this->currentCompany()->id, 404);

        return $sup;
    }

    private function currentCompany(): \App\Models\Company
    {
        return app()->bound('current.company') ? app('current.company') : auth()->user()->companies()->firstOrFail();
    }

    public function render()
    {
        $company = $this->currentCompany();

        $suppliers = Supplier::withoutGlobalScopes()
            ->when($this->showArchived, fn ($q) => $q->onlyTrashed())
            ->where('company_id', $company->id)
            ->when($this->search, fn ($q) => $q->where('name', 'like', '%'.$this->search.'%'))
            ->orderBy('name')
            ->paginate(25);

        $financeCategories = $company->hasFinanceModule()
            ? \App\Models\FinanceCategory::where('direction', 'out')->whereNotNull('parent_id')->where('active', true)->orderBy('sort')->get(['id', 'name'])
            : collect();

        return view('livewire.admin.stock.suppliers', compact('suppliers', 'financeCategories'))
            ->layout('layouts.app', ['title' => 'Fornecedores']);
    }
}
