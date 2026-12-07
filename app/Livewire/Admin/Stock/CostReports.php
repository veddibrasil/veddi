<?php

namespace App\Livewire\Admin\Stock;

use App\Http\Middleware\CheckCompanyRole;
use App\Models\Branch;
use App\Models\Company;
use App\Services\Supply\StockCostReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class CostReports extends Component
{
    public string $branchFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    #[Locked]
    public array $appliedFilters = [];

    public function mount(): void
    {
        $company = $this->authorizeReport();
        $this->branchFilter = (string) $this->branches($company)->value('id');
        $this->dateFrom = today()->subDays(29)->toDateString();
        $this->dateTo = today()->toDateString();

        if ($this->branchFilter !== '') {
            $this->applyFilters();
        }
    }

    public function applyFilters(): void
    {
        $company = $this->authorizeReport();
        $filters = $this->validate([
            'branchFilter' => ['required', 'integer'],
            'dateFrom' => ['required', 'date_format:Y-m-d'],
            'dateTo' => ['required', 'date_format:Y-m-d', 'after_or_equal:dateFrom'],
        ], [
            'dateTo.after_or_equal' => 'A data final deve ser igual ou posterior à inicial.',
        ]);

        if (! $this->branches($company)->whereKey($filters['branchFilter'])->exists()) {
            throw ValidationException::withMessages(['branchFilter' => 'Selecione uma filial à qual você tem acesso.']);
        }

        $this->appliedFilters = $filters;
    }

    private function authorizeReport(): Company
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        abort_unless($company && $user && $company->canUseSupplyStock() && $company->stock_module_enabled
            && CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager'])
            && Gate::any(['supplies.manage', 'supplies.receive']), 403);

        return $company;
    }

    private function branches(Company $company): Builder
    {
        $lockedBranchId = auth()->user()->lockedBranchId($company);

        return Branch::where('company_id', $company->id)
            ->when($lockedBranchId !== null, fn (Builder $query) => $query->whereKey($lockedBranchId))
            ->orderBy('name');
    }

    public function render(StockCostReport $report)
    {
        $company = $this->authorizeReport();
        $branches = $this->branches($company)->get(['id', 'name']);
        $results = null;

        if ($this->appliedFilters !== []) {
            $branchId = (int) $this->appliedFilters['branchFilter'];
            abort_unless($branches->contains('id', $branchId), 403);

            $results = $report->build(
                $company->id,
                $branchId,
                CarbonImmutable::parse($this->appliedFilters['dateFrom'])->startOfDay(),
                CarbonImmutable::parse($this->appliedFilters['dateTo'])->addDay()->startOfDay(),
            );
        }

        return view('livewire.admin.stock.cost-reports', compact('branches', 'results'))
            ->layout('layouts.app', ['title' => 'Relatórios de custo']);
    }
}
