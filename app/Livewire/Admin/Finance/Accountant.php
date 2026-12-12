<?php

namespace App\Livewire\Admin\Finance;

use App\Exceptions\Finance\FinanceException;
use App\Jobs\BuildAccountingPackageJob;
use App\Models\FinanceAccount;
use App\Models\FinanceAccountingPackage;
use App\Models\FinanceCategory;
use App\Models\FinancePeriodCloseLog;
use App\Models\User;
use App\Services\Finance\Accountant\AccountingPackageService;
use App\Services\Finance\Accountant\PeriodCloseService;
use App\Services\Finance\FinanceSetupService;
use Carbon\CarbonImmutable;
use Livewire\Component;

/**
 * Contador (docs/plano-modulo-financeiro.md §11 e §12): fechamento do mês, pacote mensal, de-para contábil
 * e quem tem acesso de contador. Ver é do contador e do admin (finance.export); fechar, reabrir e editar
 * o de-para é do admin (finance.settings). Config da empresa toda: gerente de filial não abre.
 */
class Accountant extends Component
{
    public string $month = '';

    public bool $acceptPending = false;

    public string $reopenReason = '';

    /** @var array<int, string> */
    public array $categoryCodes = [];

    /** @var array<int, string> */
    public array $accountCodes = [];

    public function mount(): void
    {
        $company = app('current.company');
        $user = auth()->user();

        abort_unless($company->hasFinanceModule() && $user->hasPermission('finance.view', $company) && $user->hasPermission('finance.export', $company) && ! $user->lockedBranchId($company), 403);

        app(FinanceSetupService::class)->ensure($company);

        $this->month = now()->subMonthNoOverflow()->format('Y-m');
        $this->loadCodes();
    }

    private function monthDate(): CarbonImmutable
    {
        $this->validate(['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']], [], ['month' => 'mês']);

        return CarbonImmutable::createFromFormat('Y-m-d', $this->month.'-01')->startOfMonth();
    }

    private function loadCodes(): void
    {
        $this->categoryCodes = FinanceCategory::query()->where('active', true)->pluck('accounting_code', 'id')->map(fn ($v) => (string) $v)->all();
        $this->accountCodes = FinanceAccount::query()->where('active', true)->pluck('accounting_code', 'id')->map(fn ($v) => (string) $v)->all();
    }

    private function canSettings(): bool
    {
        return auth()->user()->hasPermission('finance.settings', app('current.company'));
    }

    private function guardSettings(): void
    {
        $company = app('current.company');
        abort_unless($company->hasFinanceModule() && $this->canSettings(), 403);
    }

    public function closeMonth(): void
    {
        $this->guardSettings();

        try {
            app(PeriodCloseService::class)->close(app('current.company'), $this->monthDate(), auth()->user(), $this->acceptPending);
        } catch (FinanceException $e) {
            $this->addError('month', $e->getMessage());

            return;
        }

        $this->acceptPending = false;
        $this->queuePackage();
        session()->flash('status', 'Mês fechado. O pacote do contador está sendo gerado.');
    }

    public function reopenMonth(): void
    {
        $this->guardSettings();

        try {
            app(PeriodCloseService::class)->reopen(app('current.company'), $this->monthDate(), auth()->user(), $this->reopenReason);
        } catch (FinanceException $e) {
            $this->addError('reopenReason', $e->getMessage());

            return;
        }

        $this->reopenReason = '';
        session()->flash('status', 'Mês reaberto. A reabertura ficou registrada.');
    }

    public function generatePackage(): void
    {
        $company = app('current.company');
        abort_unless($company->hasFinanceModule() && auth()->user()->hasPermission('finance.export', $company), 403);

        $this->queuePackage();
        session()->flash('status', 'Pacote em geração. Ele aparece abaixo quando ficar pronto.');
    }

    private function queuePackage(): void
    {
        $company = app('current.company');
        $month = $this->monthDate();

        // Um pacote em andamento por mês: clique repetido não enfileira outro.
        $running = FinanceAccountingPackage::query()->whereDate('month', $month->toDateString())
            ->whereIn('status', [FinanceAccountingPackage::STATUS_PENDING, FinanceAccountingPackage::STATUS_BUILDING])->exists();

        if ($running) {
            return;
        }

        $package = app(AccountingPackageService::class)->request($company, $month, auth()->id());
        BuildAccountingPackageJob::dispatch($package->id);
    }

    public function saveCodes(): void
    {
        $this->guardSettings();

        $this->validate([
            'categoryCodes.*' => ['nullable', 'string', 'max:40'],
            'accountCodes.*' => ['nullable', 'string', 'max:40'],
        ], [], ['categoryCodes.*' => 'código', 'accountCodes.*' => 'código']);

        // Só ids da própria empresa (o escopo global filtra); id estranho no payload é ignorado.
        foreach (FinanceCategory::query()->whereIn('id', array_keys($this->categoryCodes))->get() as $category) {
            $code = trim((string) ($this->categoryCodes[$category->id] ?? ''));
            $category->update(['accounting_code' => $code === '' ? null : $code]);
        }
        foreach (FinanceAccount::query()->whereIn('id', array_keys($this->accountCodes))->get() as $account) {
            $code = trim((string) ($this->accountCodes[$account->id] ?? ''));
            $account->update(['accounting_code' => $code === '' ? null : $code]);
        }

        session()->flash('status', 'De-para contábil salvo.');
    }

    public function render()
    {
        $company = app('current.company');
        $date = null;

        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $this->month.'-01')->startOfMonth();
        } catch (\Throwable) {
            $date = CarbonImmutable::now()->subMonthNoOverflow()->startOfMonth();
        }

        $packages = FinanceAccountingPackage::query()->with('requester:id,name')->latest('id')->limit(12)->get();

        $accountants = User::query()
            ->whereHas('companies', fn ($q) => $q->where('companies.id', $company->id)->where('company_user.role', 'contador'))
            ->orderBy('name')->get(['id', 'name', 'email']);

        return view('livewire.admin.finance.accountant', [
            'status' => app(PeriodCloseService::class)->status($company, $date),
            'packages' => $packages,
            'polling' => $packages->contains(fn ($p) => in_array($p->status, [FinanceAccountingPackage::STATUS_PENDING, FinanceAccountingPackage::STATUS_BUILDING], true)),
            'logs' => FinancePeriodCloseLog::query()->with('user:id,name')->latest('id')->limit(10)->get(),
            'categories' => FinanceCategory::query()->where('active', true)->orderBy('direction')->orderBy('sort')->orderBy('name')->get(['id', 'name', 'direction', 'dre_group']),
            'accounts' => FinanceAccount::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'type']),
            'accountants' => $accountants,
            'canSettings' => $this->canSettings(),
        ])->layout('layouts.app', ['title' => 'Contador']);
    }
}
