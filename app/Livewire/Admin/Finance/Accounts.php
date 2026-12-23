<?php

namespace App\Livewire\Admin\Finance;

use App\Livewire\Admin\Concerns\EmbeddedInSetup;
use App\Models\Branch;
use App\Models\FinanceAccount;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use App\Support\Money;
use Flux\Flux;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Contas financeiras: onde o dinheiro está (banco, caixa, Vindi, adquirente, marketplace, cartão). */
class Accounts extends Component
{
    use EmbeddedInSetup;

    /** Tipos que o lojista cria à mão; os de sistema (Vindi, caixa, marketplace) nascem sozinhos. */
    public const MANUAL_TYPES = ['bank', 'cash', 'acquirer', 'credit_card', 'other'];

    #[Locked]
    public bool $canManage = false;

    #[Locked]
    public ?int $lockedBranchId = null;

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public bool $systemAccount = false;

    public string $form_name = '';

    public string $form_type = 'bank';

    public string $form_branch_id = '';

    public string $form_bank_code = '';

    public string $form_agency = '';

    public string $form_account_number = '';

    public string $form_opening_balance = '';

    public string $form_opening_date = '';

    public function mount(): void
    {
        $user = auth()->user();
        $company = app('current.company');

        abort_unless($company->hasFinanceModule() && $user->hasPermission('finance.view', $company), 403);

        $this->canManage = $user->hasPermission('finance.manage', $company);
        $this->lockedBranchId = $user->lockedBranchId($company);

        app(FinanceSetupService::class)->ensure($company);
    }

    public function openCreate(): void
    {
        $this->guard();
        $this->reset('editingId', 'systemAccount', 'form_name', 'form_bank_code', 'form_agency', 'form_account_number', 'form_opening_balance', 'form_opening_date', 'form_branch_id');
        $this->form_type = 'bank';
        $this->form_branch_id = (string) ($this->lockedBranchId ?? '');
        $this->resetErrorBag();
        Flux::modal('account-form')->show();
    }

    public function edit(int $id): void
    {
        $this->guard();
        $account = $this->findAccount($id);

        $this->editingId = $account->id;
        $this->systemAccount = (bool) $account->system_key;
        $this->form_name = $account->name;
        $this->form_type = $account->type;
        $this->form_branch_id = (string) ($account->branch_id ?? '');
        $this->form_bank_code = (string) ($account->bank_code ?? '');
        $this->form_agency = (string) ($account->agency ?? '');
        $this->form_account_number = (string) ($account->account_number ?? '');
        $this->form_opening_balance = number_format(Money::toCents($account->opening_balance) / 100, 2, ',', '.');
        $this->form_opening_date = $account->opening_date?->toDateString() ?? '';
        $this->resetErrorBag();
        Flux::modal('account-form')->show();
    }

    public function save(): void
    {
        $this->guard();
        $company = app('current.company');

        $this->validate([
            'form_name' => ['required', 'string', 'max:120'],
            'form_type' => ['required', 'in:'.implode(',', self::MANUAL_TYPES).',vindi,marketplace'],
            'form_branch_id' => ['nullable', 'integer'],
            'form_bank_code' => ['nullable', 'string', 'max:10'],
            'form_agency' => ['nullable', 'string', 'max:20'],
            'form_account_number' => ['nullable', 'string', 'max:30'],
            'form_opening_balance' => ['nullable', 'string'],
            'form_opening_date' => ['nullable', 'date'],
        ], [], ['form_name' => 'nome']);

        try {
            $opening = Money::toDecimal(Money::toCents($this->form_opening_balance));
        } catch (\InvalidArgumentException) {
            $this->addError('form_opening_balance', 'Valor inválido.');

            return;
        }

        $branchId = $this->lockedBranchId
            ?: (ctype_digit($this->form_branch_id) ? Branch::whereKey((int) $this->form_branch_id)->value('id') : null);

        if ($this->form_branch_id !== '' && ! $branchId) {
            $this->addError('form_branch_id', 'Escolha uma filial válida.');

            return;
        }

        $data = [
            'name' => trim($this->form_name),
            'branch_id' => $branchId,
            'bank_code' => $this->form_bank_code ?: null,
            'agency' => $this->form_agency ?: null,
            'account_number' => $this->form_account_number ?: null,
            'opening_balance' => $opening,
            'opening_date' => $this->form_opening_date ?: null,
        ];

        if ($this->editingId) {
            $account = $this->findAccount($this->editingId);
            if ($account->system_key && $account->branch_id !== $branchId) {
                $this->addError('form_branch_id', 'A filial de uma conta do sistema não pode ser alterada.');

                return;
            }
            $account->update($data);
        } else {
            abort_unless(in_array($this->form_type, self::MANUAL_TYPES, true), 422);
            $account = FinanceAccount::create($data + ['company_id' => $company->id, 'type' => $this->form_type, 'active' => true]);
        }

        app(FinanceLedger::class)->touchBalance($account);

        session()->flash('status', $this->editingId ? 'Conta atualizada.' : 'Conta criada.');
        $this->editingId = null;
        Flux::modal('account-form')->close();
        $this->returnToSetup();
    }

    public function toggleActive(int $id): void
    {
        $this->guard();
        $account = $this->findAccount($id);

        if ($account->system_key && $account->active) {
            session()->flash('error', 'Conta do sistema não pode ser desativada.');

            return;
        }

        $account->update(['active' => ! $account->active]);
    }

    private function guard(): void
    {
        $company = app('current.company');

        abort_unless($company->hasFinanceModule() && auth()->user()->hasPermission('finance.manage', $company), 403);
    }

    private function findAccount(int $id): FinanceAccount
    {
        $account = FinanceAccount::findOrFail($id);
        abort_if($this->lockedBranchId && $account->branch_id !== $this->lockedBranchId, 404);

        return $account;
    }

    public function render()
    {
        $ledger = app(FinanceLedger::class);

        $accounts = FinanceAccount::query()
            ->with('branch:id,name')
            ->when($this->lockedBranchId, fn ($q) => $q->where('branch_id', $this->lockedBranchId))
            ->orderByDesc('active')->orderBy('type')->orderBy('name')
            ->get()
            ->each(fn (FinanceAccount $a) => $a->setAttribute('balance_cents', $ledger->balance($a)));

        return view('livewire.admin.finance.accounts', [
            'accounts' => $accounts,
            'branches' => $this->lockedBranchId ? collect() : Branch::orderBy('name')->get(['id', 'name']),
            'total' => Money::format($accounts->where('active', true)->sum('balance_cents')),
        ])->layout('layouts.app', ['title' => 'Contas financeiras']);
    }
}
