<?php

namespace App\Livewire\Admin\Branches;

use App\Models\Branch;
use App\Models\RestaurantTable;
use App\Services\Pdv\TableQrOrderService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class RestaurantTables extends Component
{
    public Branch $branch;

    #[Locked]
    public bool $canSave = false;

    public string $newCount = '';

    /** Pedido pelo QR da mesa liberado para a empresa (flag + piloto + PDV). */
    #[Locked]
    public bool $qrAvailable = false;

    public bool $qrEnabled = false;

    public string $qrApproval = TableQrOrderService::APPROVAL_FIRST;

    public function mount(Branch $branch): void
    {
        $this->branch = $branch;

        $user = auth()->user();
        if ($user->isSuperAdmin()) {
            $this->canSave = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            abort_unless($branch->hasModule('pdv'), 403, 'O módulo PDV não está ativo nesta filial.');
            $this->canSave = $user->hasPermission('branches.update', $company);
            // Sem ver filiais a tela nem abre (antes abria em modo leitura pela URL).
            abort_unless($this->canSave || $user->hasPermission('branches.view', $company), 403);

            if ($user->isBranchScoped($company) && $user->branchIdForCompany($company) !== $branch->id) {
                abort(403);
            }
        }

        $company = app()->bound('current.company') ? app('current.company') : $branch->company;
        $this->qrAvailable = TableQrOrderService::enabledFor($company);
        $this->qrEnabled = (bool) $branch->table_qr_enabled;
        $this->qrApproval = in_array($branch->table_qr_approval, TableQrOrderService::APPROVAL_MODES, true)
            ? $branch->table_qr_approval
            : TableQrOrderService::APPROVAL_FIRST;
    }

    public function saveQrSettings(): void
    {
        $this->authorizeSave();
        abort_unless($this->qrAvailable && TableQrOrderService::enabledFor($this->branch->company), 404);

        $this->validate([
            'qrEnabled' => ['boolean'],
            'qrApproval' => ['required', Rule::in(TableQrOrderService::APPROVAL_MODES)],
        ], [], ['qrApproval' => 'Aprovação do garçom']);

        $this->branch->update([
            'table_qr_enabled' => $this->qrEnabled,
            'table_qr_approval' => $this->qrApproval,
        ]);

        session()->flash('status', 'Pedido pelo QR da mesa salvo.');
    }

    /** Troca o QR da mesa: o impresso antes para de abrir (foto do QR circulando, mesa trocada). */
    public function rotateQr(int $tableId): void
    {
        $this->authorizeSave();
        abort_unless($this->qrAvailable, 404);

        $table = $this->branch->restaurantTables()->findOrFail($tableId);
        app(TableQrOrderService::class)->rotateToken($table);

        session()->flash('status', "QR da mesa {$table->number} trocado. Imprima o novo cartão.");
    }

    public function generate(): void
    {
        $this->authorizeSave();

        $this->validate([
            'newCount' => ['required', 'integer', 'min:1', 'max:200'],
        ], [], ['newCount' => 'Quantidade de mesas']);

        $count = (int) $this->newCount;
        $existingNumbers = $this->branch->restaurantTables()->pluck('number');

        for ($number = 1; $number <= $count; $number++) {
            if ($existingNumbers->contains($number)) {
                continue;
            }

            RestaurantTable::create([
                'company_id' => $this->branch->company_id,
                'branch_id' => $this->branch->id,
                'number' => $number,
                'active' => true,
            ]);
        }

        $this->newCount = '';
        session()->flash('status', 'Mesas geradas com sucesso.');
    }

    public function toggleActive(int $tableId): void
    {
        $this->authorizeSave();

        $table = $this->branch->restaurantTables()->findOrFail($tableId);
        $table->update(['active' => ! $table->active]);
    }

    /**
     * canSave vem do mount e só desenha a tela; quem grava é reconferido aqui (permissão do
     * papel e filial do gerente), sem confiar no estado que volta do navegador.
     */
    private function authorizeSave(): void
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            return;
        }

        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless(
            $this->canSave
                && $company
                && (int) $this->branch->company_id === (int) $company->id
                && $user->hasPermission('branches.update', $company)
                && $user->canAccessBranch($company, $this->branch->id),
            403
        );
    }

    public function getTablesProperty()
    {
        return $this->branch->restaurantTables()->orderBy('number')->get();
    }

    public function render()
    {
        return view('livewire.admin.branches.restaurant-tables')
            ->layout('layouts.app', ['title' => 'Mesas e comandas — '.$this->branch->name]);
    }
}
