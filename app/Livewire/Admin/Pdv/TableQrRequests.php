<?php

namespace App\Livewire\Admin\Pdv;

use App\Exceptions\OrderPlacementException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\TableQrRequest;
use App\Services\Pdv\TableQrOrderService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Pedidos do QR da mesa aguardando o garçom (tela de comandas). Aprovar lança os itens na comanda
 * da mesa e manda para a produção; recusar só descarta. Cada ação reconfere papel, empresa e
 * filial: o id do pedido e a filial chegam do navegador.
 */
class TableQrRequests extends Component
{
    #[Locked]
    public ?int $branchId = null;

    public ?string $notice = null;

    public ?string $error = null;

    public function mount(?int $branchId = null): void
    {
        $this->branchId = $branchId;
    }

    #[Computed]
    public function enabled(): bool
    {
        return $this->authorizedBranch() !== null;
    }

    /** @return Collection<int, TableQrRequest> */
    #[Computed]
    public function pending(): Collection
    {
        $branch = $this->authorizedBranch();

        if (! $branch) {
            return collect();
        }

        return TableQrRequest::query()
            ->with('table:id,number')
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('status', TableQrRequest::STATUS_PENDING)
            ->where('created_at', '>=', now()->subHours(6))
            ->orderBy('id')
            ->limit(20)
            ->get();
    }

    public function approve(int $requestId): void
    {
        $this->resetMessages();
        $request = $this->findPending($requestId);

        if (! $request) {
            $this->error = 'Pedido não encontrado ou já tratado.';

            return;
        }

        try {
            app(TableQrOrderService::class)->approve($request, auth()->user());
            $this->notice = "Pedido da mesa {$request->table?->number} enviado para a produção.";
        } catch (OrderPlacementException $e) {
            $this->error = $e->getMessage();
        }

        unset($this->pending);
        $this->dispatch('table-qr-approved');
    }

    public function reject(int $requestId): void
    {
        $this->resetMessages();
        $request = $this->findPending($requestId);

        if ($request && app(TableQrOrderService::class)->reject($request, auth()->user())) {
            $this->notice = "Pedido da mesa {$request->table?->number} recusado.";
        }

        unset($this->pending);
    }

    public function render()
    {
        return view('livewire.admin.pdv.table-qr-requests');
    }

    private function findPending(int $requestId): ?TableQrRequest
    {
        $branch = $this->authorizedBranch();

        if (! $branch) {
            abort(403);
        }

        return TableQrRequest::query()
            ->with('table:id,number')
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('status', TableQrRequest::STATUS_PENDING)
            ->find($requestId);
    }

    /** Filial da tela, só se o usuário opera comandas nela e o recurso está ligado. */
    private function authorizedBranch(): ?Branch
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        if (! $company instanceof Company || ! $user || ! $this->branchId || ! TableQrOrderService::enabledFor($company)) {
            return null;
        }

        $canOperate = $user->hasPermission('pdv.operate', $company)
            || ($user->hasPermission('pdv.waiter_operate', $company) && $company->waiter_module_enabled);

        if (! $canOperate || ! $user->canAccessBranch($company, $this->branchId)) {
            return null;
        }

        $branch = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereKey($this->branchId)
            ->first();

        return $branch && $branch->table_qr_enabled ? $branch : null;
    }

    private function resetMessages(): void
    {
        $this->notice = null;
        $this->error = null;
    }
}
