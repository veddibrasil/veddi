<?php

namespace App\Livewire\Admin\Stock;

use App\Http\Middleware\CheckCompanyRole;
use App\Livewire\Admin\Stock\Concerns\EnsuresSupplyStockModule;
use App\Models\Branch;
use App\Models\Company;
use App\Services\Supply\StockCostReport;
use App\Support\Stock\StockCsvBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

class CostReports extends Component
{
    use EnsuresSupplyStockModule;

    #[Url(as: 'branch')]
    public string $branchFilter = '';

    #[Url(as: 'from')]
    public string $dateFrom = '';

    #[Url(as: 'to')]
    public string $dateTo = '';

    #[Locked]
    public array $appliedFilters = [];

    public function mount(): void
    {
        $company = $this->authorizeReport();
        $allowedIds = $this->branches($company)->pluck('id')->map(fn ($id) => (string) $id);
        if ($this->branchFilter === '' || ! $allowedIds->contains($this->branchFilter)) {
            $this->branchFilter = (string) ($allowedIds->first() ?? '');
        }
        if ($this->dateFrom === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dateFrom)) {
            $this->dateFrom = today()->subDays(29)->toDateString();
        }
        if ($this->dateTo === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->dateTo)) {
            $this->dateTo = today()->toDateString();
        }

        if ($this->branchFilter !== '') {
            try {
                $this->applyFilters();
            } catch (ValidationException) {
                $this->dateFrom = today()->subDays(29)->toDateString();
                $this->dateTo = today()->toDateString();
                $this->applyFilters();
            }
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

    public function exportCsv(StockCostReport $report): mixed
    {
        $company = $this->authorizeReport();
        if ($this->appliedFilters === []) {
            return null;
        }

        $branchId = (int) $this->appliedFilters['branchFilter'];
        $branch = $this->branches($company)->whereKey($branchId)->first();
        abort_unless($branch !== null, 403);

        $results = $report->build(
            $company->id,
            $branchId,
            CarbonImmutable::parse($this->appliedFilters['dateFrom'])->startOfDay(),
            CarbonImmutable::parse($this->appliedFilters['dateTo'])->addDay()->startOfDay(),
        );

        return StockCsvBuilder::streamDownload(
            "relatorio-custos-{$this->appliedFilters['dateFrom']}-{$this->appliedFilters['dateTo']}.csv",
            ['secao', 'nome', 'detalhe', 'quantidade', 'receita', 'custo_ou_cmv_real', 'margem_ou_teorico', 'diferenca_ou_margem_pct'],
            function (callable $emit) use ($results): void {
                foreach ($results['consumption'] as $row) {
                    $emit([
                        'Consumo',
                        $row['name'],
                        $row['unit'],
                        StockCsvBuilder::decimal((float) $row['quantity'], 3),
                        '',
                        StockCsvBuilder::money($row['cost'] !== null ? (float) $row['cost'] : null),
                        '',
                        '',
                    ]);
                }

                foreach ($results['losses'] as $row) {
                    $emit([
                        'Perdas',
                        $row['name'],
                        $row['reason'] ?? '',
                        StockCsvBuilder::decimal((float) $row['quantity'], 3),
                        '',
                        StockCsvBuilder::money($row['cost'] !== null ? (float) $row['cost'] : null),
                        '',
                        '',
                    ]);
                }

                foreach ($results['margins'] as $row) {
                    $emit([
                        'Margem por produto',
                        $row['name'],
                        'un',
                        (string) $row['quantity'],
                        StockCsvBuilder::money((float) $row['revenue']),
                        StockCsvBuilder::money($row['cost'] !== null ? (float) $row['cost'] : null),
                        StockCsvBuilder::money($row['margin'] !== null ? (float) $row['margin'] : null),
                        $row['margin_percent'] !== null ? StockCsvBuilder::decimal((float) $row['margin_percent'], 1).'%' : '',
                    ]);
                }

                foreach ($results['comparison'] as $row) {
                    $diff = $row['real'] !== null && $row['theoretical'] !== null
                        ? $row['real'] - $row['theoretical']
                        : null;
                    $emit([
                        'CMV Real x Teorico',
                        $row['name'],
                        '',
                        '',
                        '',
                        StockCsvBuilder::money($row['real'] !== null ? (float) $row['real'] : null),
                        StockCsvBuilder::money($row['theoretical'] !== null ? (float) $row['theoretical'] : null),
                        StockCsvBuilder::money($diff !== null ? (float) $diff : null),
                    ]);
                }
            }
        );
    }

    private function authorizeReport(): Company
    {
        $company = $this->ensureSupplyStockModule();
        $user = auth()->user();

        abort_unless($user
            && CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager'])
            && Gate::any(['supplies.manage', 'supplies.receive']), 403);

        return $company;
    }

    private function branches(Company $company): Builder
    {
        $lockedBranchId = auth()->user()->lockedBranchId($company);

        return Branch::withModule('stock')->where('company_id', $company->id)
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
