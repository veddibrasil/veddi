<?php

namespace App\Livewire\Admin\Concerns;

use App\Models\BranchPrinter;
use App\Support\Printing\PrintAccess;
use Livewire\Attributes\Renderless;

trait HasPrinterPanel
{
    protected function printerPanelConfig(): ?array
    {
        return $this->printAgentConfig;
    }

    /** Carrega os destinos apenas quando o operador abre o painel. */
    #[Renderless]
    public function printerPanel(): array
    {
        $config = $this->printerPanelConfig();
        if (! $config || ! app()->bound('current.company')) {
            return [];
        }

        $company = app('current.company');
        $user = auth()->user();
        abort_unless($config['company'] === $company->id, 403);
        $stations = array_intersect($config['stations'], PrintAccess::stations($user, $company));
        if (! $stations) {
            return [];
        }

        $branches = $company->branches()->whereKey($config['branches'])->orderBy('name')->get(['id', 'name']);
        $lockedBranch = $user->lockedBranchId($company);
        abort_if($lockedBranch !== null && $branches->contains(fn ($branch) => $branch->id !== $lockedBranch), 403);

        $canTest = $user->isSuperAdmin() || $user->hasPermission('branches.update', $company);
        $printers = BranchPrinter::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('branch_id', $branches->modelKeys())
            ->whereIn('station', $stations)
            ->where('active', true)
            ->orderBy('station')
            ->get()
            ->groupBy('branch_id');

        return $branches->map(fn ($branch) => [
            'id' => $branch->id,
            'name' => $branch->name,
            'settingsUrl' => $canTest ? route('admin.branches.printer', $branch) : null,
            'printers' => $printers->get($branch->id, collect())->map(fn (BranchPrinter $printer) => [
                'station' => $printer->station,
                'name' => $printer->connection_type === 'usb' ? $printer->printer_name : $printer->name,
                'usb' => $printer->connection_type === 'usb',
                'width' => $printer->paper_width,
                'columns' => $printer->receiptColumns(),
                'automatic' => $printer->auto_print,
                'testUrl' => $canTest ? route('admin.pdv.print.test', $printer) : null,
            ])->values()->all(),
        ])->all();
    }
}
