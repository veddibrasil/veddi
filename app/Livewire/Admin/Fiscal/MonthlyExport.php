<?php

namespace App\Livewire\Admin\Fiscal;

use App\Models\Branch;
use App\Models\FiscalExport;
use App\Services\Fiscal\FiscalMonthlyExportService;
use Illuminate\Validation\Rule;
use Livewire\Component;

class MonthlyExport extends Component
{
    public string $month = '';

    public string $environment = 'producao';

    public string $branchId = '';

    public function mount(): void
    {
        $this->authorizeExport();
        $this->month = now()->subMonthNoOverflow()->format('Y-m');
        $this->branchId = (string) (auth()->user()->lockedBranchId(app('current.company')) ?? '');
    }

    private function authorizeExport(): void
    {
        $company = app('current.company');
        abort_unless($company->fiscal_notes_enabled && auth()->user()->hasPermission('fiscal.view', $company), 403);
    }

    public function generate(): void
    {
        $this->authorizeExport();
        $company = app('current.company');
        $this->validate([
            'month' => ['required', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m')],
            'environment' => ['required', Rule::in(['producao', 'homologacao'])],
            'branchId' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('company_id', $company->id)],
        ]);
        $branchId = $this->branchId !== '' ? (int) $this->branchId : null;
        $lockedBranchId = auth()->user()->lockedBranchId($company);
        abort_if($lockedBranchId !== null && $branchId !== $lockedBranchId, 403);
        try {
            $export = app(FiscalMonthlyExportService::class)->start($company->id, auth()->id(), $this->month, $this->environment, $branchId);
        } catch (\Throwable $e) {
            report($e);
            $this->addError('month', 'Não foi possível iniciar o lote. Tente novamente.');

            return;
        }
        if (! $export) {
            $this->addError('month', 'Nenhuma nota autorizada ou cancelada encontrada nesta competência, filial e ambiente.');
        }
    }

    public function render()
    {
        $this->authorizeExport();
        $company = app('current.company');
        $lockedBranchId = auth()->user()->lockedBranchId($company);

        return view('livewire.admin.fiscal.monthly-export', [
            'branches' => Branch::where('company_id', $company->id)->when($lockedBranchId, fn ($q) => $q->whereKey($lockedBranchId))->orderBy('name')->get(),
            'lockedBranchId' => $lockedBranchId,
            'exports' => FiscalExport::where('company_id', $company->id)->when($lockedBranchId, fn ($q) => $q->where('branch_id', $lockedBranchId))->latest('id')->limit(5)->get(),
        ]);
    }
}
