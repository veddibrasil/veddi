<?php

namespace App\Livewire\Admin\Branches;

use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Services\Printing\PrintMonitor as PrintMonitorService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Controle das filas e registro de impressão da filial (tela de impressoras): quais
 * computadores estão imprimindo cada estação, vias paradas e cada envio ao QZ Tray, com
 * o papel repetido marcado. Mesmo acesso da tela de impressoras; descartar vias exige
 * branches.update.
 */
class PrintMonitor extends Component
{
    #[Locked]
    public Branch $branch;

    #[Locked]
    public bool $canManage = false;

    /** Resultado do último descarte (aviso dentro do card). */
    public ?string $notice = null;

    public function mount(Branch $branch): void
    {
        $this->branch = $branch;
        $this->canManage = $this->authorizeView();
    }

    #[Computed]
    public function stations(): Collection
    {
        return app(PrintMonitorService::class)->stations($this->branch);
    }

    #[Computed]
    public function agents(): Collection
    {
        return app(PrintMonitorService::class)->agents($this->branch);
    }

    #[Computed]
    public function logs(): Collection
    {
        return app(PrintMonitorService::class)->logs($this->branch);
    }

    public function discardPending(string $station): void
    {
        abort_unless(in_array($station, BranchPrinter::STATIONS, true), 422);
        abort_unless($this->authorizeView(), 403);

        $count = app(PrintMonitorService::class)->discardPending($this->branch, $station);

        unset($this->stations);
        $this->notice = ($count > 0
            ? "{$count} via(s) parada(s) de ".ucfirst($station).' descartada(s): não vão mais sair.'
            : 'Nenhuma via parada nesta estação.');
    }

    public function render()
    {
        return view('livewire.admin.branches.print-monitor');
    }

    /** Pode ver (senão 403); devolve se pode mexer na fila (branches.update). */
    private function authorizeView(): bool
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            return true;
        }

        abort_unless(app()->bound('current.company'), 403);
        $company = app('current.company');

        abort_unless((int) $this->branch->company_id === (int) $company->id, 403);

        $canManage = $user->hasPermission('branches.update', $company);
        abort_unless($canManage || $user->hasPermission('branches.view', $company), 403);
        abort_unless($user->canAccessBranch($company, $this->branch->id), 403);

        return $canManage;
    }
}
