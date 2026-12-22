<?php

namespace App\Livewire\Admin\Finance;

use App\Exceptions\Finance\FinanceException;
use App\Models\BankTransactionMatch;
use App\Models\Branch;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceEntry;
use App\Models\FinanceRecurrence;
use App\Models\FinanceSettlement;
use App\Models\Supplier;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use App\Services\Finance\ManualEntryService;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Contas a pagar (direction=out) e a receber (direction=in): lista, lançamento, baixa e estorno. */
class Entries extends Component
{
    use WithPagination;

    #[Locked]
    public string $direction = 'out';

    /** Filial fixa do gerente; null = todas. Vem do servidor, nunca do cliente. */
    #[Locked]
    public ?int $lockedBranchId = null;

    #[Locked]
    public bool $canManage = false;

    #[Locked]
    public bool $canSettle = false;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $settlingId = null;

    #[Url(as: 'status')]
    public string $statusFilter = 'open';

    #[Url(as: 'search')]
    public string $search = '';

    #[Url(as: 'filial')]
    public string $branchFilter = '';

    #[Url(as: 'de')]
    public string $dueFrom = '';

    #[Url(as: 'ate')]
    public string $dueTo = '';

    public string $form_description = '';

    public string $form_amount = '';

    public string $form_due_date = '';

    public string $form_competence_date = '';

    public string $form_category_id = '';

    public string $form_supplier_id = '';

    public string $form_counterparty = '';

    public string $form_branch_id = '';

    public string $form_account_id = '';

    public string $form_document = '';

    public string $form_notes = '';

    public int $form_installments = 1;

    public string $form_recurrence = '';

    public string $form_ends_on = '';

    public string $settle_account_id = '';

    public string $settle_date = '';

    public string $settle_amount = '';

    public string $settle_interest = '';

    public string $settle_fine = '';

    public string $settle_discount = '';

    public string $settle_fee = '';

    public string $settle_notes = '';

    public function mount(string $direction = 'out'): void
    {
        $this->direction = $direction === 'in' ? 'in' : 'out';

        $user = auth()->user();
        $company = app('current.company');

        abort_unless($company->hasFinanceModule() && $user->hasPermission('finance.view', $company), 403);

        $this->canManage = $user->hasPermission('finance.manage', $company);
        $this->canSettle = $user->hasPermission('finance.settle', $company);
        $this->lockedBranchId = $user->lockedBranchId($company);

        app(FinanceSetupService::class)->ensure($company);
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatingDueFrom(): void
    {
        $this->resetPage();
    }

    public function updatingDueTo(): void
    {
        $this->resetPage();
    }

    public function dueToday(): void
    {
        $this->dueFrom = $this->dueTo = today()->toDateString();
        $this->statusFilter = 'open';
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'dueFrom', 'dueTo');
        $this->statusFilter = 'open';
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->guard('finance.manage');
        $this->resetForm();
        $this->form_due_date = today()->toDateString();
        $this->form_branch_id = (string) ($this->lockedBranchId ?? '');
        Flux::modal('entry-form')->show();
    }

    public function edit(int $id): void
    {
        $this->guard('finance.manage');
        $entry = $this->findEntry($id);

        if ($entry->status !== FinanceEntry::STATUS_OPEN || $entry->source_type !== 'manual') {
            $this->addError('form_description', 'Só dá para editar título manual e sem baixa.');

            return;
        }

        $this->resetForm();
        $this->editingId = $entry->id;
        $this->form_description = $entry->description;
        $this->form_amount = number_format($entry->amountCents() / 100, 2, ',', '.');
        $this->form_due_date = $entry->due_date->toDateString();
        $this->form_competence_date = $entry->competence_date->toDateString();
        $this->form_category_id = (string) ($entry->category_id ?? '');
        $this->form_supplier_id = (string) ($entry->supplier_id ?? '');
        $this->form_counterparty = (string) ($entry->counterparty_name ?? '');
        $this->form_branch_id = (string) ($entry->branch_id ?? '');
        $this->form_account_id = (string) ($entry->account_id ?? '');
        $this->form_document = (string) ($entry->document_number ?? '');
        $this->form_notes = (string) ($entry->notes ?? '');
        Flux::modal('entry-form')->show();
    }

    public function save(): void
    {
        $this->guard('finance.manage');
        $company = app('current.company');

        $this->validate([
            'form_description' => ['required', 'string', 'max:255'],
            'form_amount' => ['required', 'string'],
            'form_due_date' => ['required', 'date'],
            'form_competence_date' => ['nullable', 'date'],
            'form_category_id' => ['nullable', 'integer'],
            'form_supplier_id' => ['nullable', 'integer'],
            'form_counterparty' => ['nullable', 'string', 'max:160'],
            'form_branch_id' => ['nullable', 'integer'],
            'form_account_id' => ['nullable', 'integer'],
            'form_document' => ['nullable', 'string', 'max:60'],
            'form_notes' => ['nullable', 'string', 'max:2000'],
            'form_installments' => ['integer', 'min:1', 'max:60'],
            'form_recurrence' => ['nullable', 'in:monthly,weekly,yearly'],
            'form_ends_on' => ['nullable', 'date'],
        ], [], [
            'form_description' => 'descrição', 'form_amount' => 'valor', 'form_due_date' => 'vencimento',
        ]);

        try {
            $cents = Money::toCents($this->form_amount);
        } catch (\InvalidArgumentException) {
            $this->addError('form_amount', 'Valor inválido.');

            return;
        }

        $branchId = $this->resolveBranchId();
        $categoryId = $this->ownedId(FinanceCategory::class, $this->form_category_id, ['direction' => $this->direction]);
        $accountId = $this->availableAccounts()->whereKey((int) $this->form_account_id)->value('id');
        if ($this->form_account_id !== '' && ! $accountId) {
            $this->addError('form_account_id', 'Escolha uma conta ativa disponível para sua filial.');

            return;
        }
        if (! $this->lockedBranchId && $this->form_branch_id !== '' && ! $branchId) {
            $this->addError('form_branch_id', 'Escolha uma filial válida.');

            return;
        }
        $supplierId = $this->direction === 'out' ? $this->ownedId(Supplier::class, $this->form_supplier_id) : null;

        $data = [
            'direction' => $this->direction,
            'description' => trim($this->form_description),
            'amount' => $cents,
            'due_date' => $this->form_due_date,
            'competence_date' => $this->form_competence_date ?: $this->form_due_date,
            'branch_id' => $branchId,
            'category_id' => $categoryId,
            'account_id' => $accountId,
            'supplier_id' => $supplierId,
            'counterparty_name' => $this->form_counterparty ?: null,
            'document_number' => $this->form_document ?: null,
            'notes' => $this->form_notes ?: null,
            'created_by' => auth()->id(),
        ];

        try {
            if ($this->editingId) {
                $this->updateEntry($this->findEntry($this->editingId), $data);
                session()->flash('status', 'Título atualizado.');
            } else {
                $created = app(ManualEntryService::class)->create($company, $data + [
                    'installments' => $this->form_installments,
                    'recurrence' => $this->form_recurrence ?: null,
                    'ends_on' => $this->form_ends_on ?: null,
                ]);
                session()->flash('status', count($created) > 1 ? count($created).' títulos criados.' : 'Título criado.');
            }
        } catch (FinanceException $e) {
            $this->addError('form_description', $e->getMessage());

            return;
        }

        $this->editingId = null;
        Flux::modal('entry-form')->close();
    }

    public function openSettle(int $id): void
    {
        $this->guard('finance.settle');
        $entry = $this->findEntry($id);

        if (! in_array($entry->status, [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL, FinanceEntry::STATUS_SETTLED], true)) {
            return;
        }

        $this->settlingId = $entry->id;
        $this->settle_account_id = $entry->account_id && $this->availableAccounts()->whereKey($entry->account_id)->exists()
            ? (string) $entry->account_id : '';
        $this->settle_date = today()->toDateString();
        $this->settle_amount = number_format($entry->openCents() / 100, 2, ',', '.');
        $this->settle_interest = $this->settle_fine = $this->settle_discount = $this->settle_fee = $this->settle_notes = '';
        $this->resetErrorBag();
        Flux::modal('entry-settle')->show();
    }

    public function settle(): void
    {
        $this->guard('finance.settle');
        $entry = $this->findEntry((int) $this->settlingId);

        $this->validate([
            'settle_account_id' => ['required', 'integer'],
            'settle_date' => ['required', 'date'],
            'settle_amount' => ['required', 'string'],
        ], [], ['settle_account_id' => 'conta', 'settle_date' => 'data', 'settle_amount' => 'valor']);

        $account = $this->availableAccounts()->find((int) $this->settle_account_id);
        if (! $account) {
            $this->addError('settle_account_id', 'Conta inválida.');

            return;
        }

        try {
            app(FinanceLedger::class)->settle(
                $entry,
                $account,
                Money::toCents($this->settle_amount),
                $this->settle_date,
                [
                    'interest' => Money::toCents($this->settle_interest),
                    'fine' => Money::toCents($this->settle_fine),
                    'discount' => Money::toCents($this->settle_discount),
                    'fee' => Money::toCents($this->settle_fee),
                    'notes' => $this->settle_notes ?: null,
                    'user_id' => auth()->id(),
                ]
            );
        } catch (FinanceException|\InvalidArgumentException $e) {
            $this->addError('settle_amount', $e->getMessage());

            return;
        }

        session()->flash('status', 'Baixa registrada.');
        $this->settlingId = null;
        Flux::modal('entry-settle')->close();
    }

    public function reverseSettlement(int $settlementId): void
    {
        $this->guard('finance.settle');
        $settlement = FinanceSettlement::findOrFail($settlementId);
        $this->findEntry($settlement->entry_id);
        abort_if($this->lockedBranchId && $settlement->account?->branch_id !== $this->lockedBranchId, 404);

        $this->resetErrorBag();
        if (BankTransactionMatch::where('settlement_id', $settlement->id)->exists()) {
            $this->addError('reversal', 'Desfaça a conciliação bancária antes de estornar esta baixa.');

            return;
        }

        try {
            app(FinanceLedger::class)->reverseSettlement($settlement, auth()->id());
        } catch (FinanceException $e) {
            $this->addError('reversal', $e->getMessage());

            return;
        }

        $this->openSettle($settlement->entry_id);
        session()->flash('status', 'Baixa estornada.');
    }

    public function cancelEntry(int $id): void
    {
        $this->guard('finance.manage');

        try {
            app(FinanceLedger::class)->cancelEntry($this->findEntry($id), auth()->id(), 'Cancelado pelo usuário');
            session()->flash('status', 'Título cancelado.');
        } catch (FinanceException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function stopRecurrence(int $id): void
    {
        $this->guard('finance.manage');
        $entry = $this->findEntry($id);

        if ($entry->recurrence_id) {
            FinanceRecurrence::where('id', $entry->recurrence_id)->update(['active' => false]);
            session()->flash('status', 'Recorrência encerrada. Os títulos já criados continuam.');
        }
    }

    private function updateEntry(FinanceEntry $entry, array $data): void
    {
        if (! app('current.company')->hasFinanceModule()) {
            throw new FinanceException('O módulo Financeiro não está ativo para esta empresa.');
        }

        if ($entry->status !== FinanceEntry::STATUS_OPEN) {
            throw new FinanceException('Título com baixa não pode ser editado.');
        }

        $competence = Carbon::parse($data['competence_date']);
        foreach ([Carbon::parse($entry->competence_date), $competence] as $month) {
            if (app(FinanceLedger::class)->isMonthClosed($entry->company_id, $month)) {
                throw new FinanceException('O mês '.$month->format('m/Y').' está fechado.');
            }
        }

        if ($data['amount'] <= 0) {
            throw new FinanceException('O valor do título precisa ser maior que zero.');
        }

        $entry->update([
            'description' => $data['description'],
            'amount' => Money::toDecimal($data['amount']),
            'due_date' => $data['due_date'],
            'competence_date' => $competence->toDateString(),
            'branch_id' => $data['branch_id'],
            'category_id' => $data['category_id'],
            'account_id' => $data['account_id'],
            'supplier_id' => $data['supplier_id'],
            'counterparty_name' => $data['counterparty_name'],
            'document_number' => $data['document_number'],
            'notes' => $data['notes'],
        ]);
    }

    private function guard(string $permission): void
    {
        $company = app('current.company');

        abort_unless($company->hasFinanceModule() && auth()->user()->hasPermission($permission, $company), 403);
    }

    private function findEntry(int $id): FinanceEntry
    {
        $entry = FinanceEntry::findOrFail($id);

        abort_unless($entry->direction === $this->direction, 404);
        abort_if($this->lockedBranchId && $entry->branch_id !== $this->lockedBranchId, 404);

        return $entry;
    }

    /** Filial do lançamento: a travada do gerente, ou a escolhida se for da empresa. */
    private function resolveBranchId(): ?int
    {
        if ($this->lockedBranchId) {
            return $this->lockedBranchId;
        }

        return $this->ownedId(Branch::class, $this->form_branch_id);
    }

    /** Id só se o registro existir no tenant atual (global scope); evita id de outra empresa vindo do cliente. */
    private function ownedId(string $model, string $value, array $where = []): ?int
    {
        if ($value === '' || ! ctype_digit($value)) {
            return null;
        }

        return $model::query()->where($where)->whereKey((int) $value)->value('id');
    }

    private function availableAccounts(): Builder
    {
        return FinanceAccount::query()->where('active', true)
            ->when($this->lockedBranchId, fn ($q) => $q->where('branch_id', $this->lockedBranchId));
    }

    private function resetForm(): void
    {
        $this->reset([
            'editingId', 'form_description', 'form_amount', 'form_due_date', 'form_competence_date', 'form_category_id',
            'form_supplier_id', 'form_counterparty', 'form_branch_id', 'form_account_id', 'form_document', 'form_notes',
            'form_recurrence', 'form_ends_on',
        ]);
        $this->form_installments = 1;
        $this->resetErrorBag();
    }

    public function render()
    {
        $query = FinanceEntry::query()
            ->where('direction', $this->direction)
            ->when($this->lockedBranchId, fn ($q) => $q->where('branch_id', $this->lockedBranchId))
            ->when(! $this->lockedBranchId && $this->branchFilter !== '', fn ($q) => $q->where('branch_id', (int) $this->branchFilter))
            ->when($this->search !== '', function ($q) {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], $this->search).'%';
                $q->where(fn ($w) => $w->where('description', 'like', $term)->orWhere('counterparty_name', 'like', $term)->orWhere('document_number', 'like', $term));
            })
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/D', $this->dueFrom), fn ($q) => $q->whereDate('due_date', '>=', $this->dueFrom))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/D', $this->dueTo), fn ($q) => $q->whereDate('due_date', '<=', $this->dueTo));

        $query = match ($this->statusFilter) {
            'open' => $query->whereIn('status', ['open', 'partial']),
            'overdue' => $query->whereIn('status', ['open', 'partial'])->whereDate('due_date', '<', today()),
            'settled' => $query->where('status', 'settled'),
            'cancelled' => $query->where('status', 'cancelled'),
            default => $query,
        };

        $entries = (clone $query)->with(['category:id,name', 'supplier:id,name', 'branch:id,name'])->orderBy('due_date')->orderBy('id')->paginate(25);

        $openCents = Money::toCents((clone $query)->whereIn('status', ['open', 'partial'])->sum('amount'))
            - Money::toCents((clone $query)->whereIn('status', ['open', 'partial'])->sum('settled_amount'));

        $settling = $this->settlingId ? FinanceEntry::with([
            'settlements.account' => fn ($q) => $q->select('id', 'name')->when($this->lockedBranchId, fn ($q) => $q->where('branch_id', $this->lockedBranchId)),
        ])->when($this->lockedBranchId, fn ($q) => $q->where('branch_id', $this->lockedBranchId))->find($this->settlingId) : null;

        return view('livewire.admin.finance.entries', [
            'entries' => $entries,
            'openTotal' => Money::format($openCents),
            'categories' => FinanceCategory::where('direction', $this->direction)->whereNotNull('parent_id')->where('active', true)->orderBy('sort')->get(['id', 'name']),
            'suppliers' => $this->direction === 'out' ? Supplier::orderBy('name')->get(['id', 'name']) : collect(),
            'accounts' => $this->availableAccounts()->orderBy('name')->get(['id', 'name']),
            'branches' => $this->lockedBranchId ? collect() : Branch::orderBy('name')->get(['id', 'name']),
            'settling' => $settling,
            'matchedIds' => $settling ? BankTransactionMatch::whereIn('settlement_id', $settling->settlements->modelKeys())->pluck('settlement_id') : collect(),
        ])->layout('layouts.app', ['title' => $this->direction === 'out' ? 'Contas a pagar' : 'Contas a receber']);
    }
}
