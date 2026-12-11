<?php

namespace App\Livewire\Admin\Branches;

use App\Exceptions\SubscriptionBillingException;
use App\Models\Branch;
use App\Models\Scopes\CompanyScope;
use App\Services\Company\SubscriptionBillingService;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Index extends Component
{
    public ?int $deletingId = null;

    public string $deletingName = '';

    #[Locked]
    public bool $canCreate = false;

    #[Locked]
    public bool $canUpdate = false;

    #[Locked]
    public bool $canDelete = false;

    #[Locked]
    public bool $canView = false;

    #[Locked]
    public bool $canCreateMoreBranches = false;

    /** Papéis travados numa filial (ex.: gerente) só enxergam a própria. */
    #[Locked]
    public bool $branchScoped = false;

    #[Locked]
    public int $branchCount = 0;

    #[Locked]
    public ?int $branchLimit = 1;

    #[Locked]
    public int $includedBranches = 1;

    public function mount(): void
    {
        $user = auth()->user();
        if ($user->isSuperAdmin()) {
            $this->canCreate = $this->canUpdate = $this->canDelete = true;
            $this->canCreateMoreBranches = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            $this->authorize('viewAny', Branch::class);
            $this->canCreate = $user->hasPermission('branches.create', $company);
            $this->canUpdate = $user->hasPermission('branches.update', $company);
            $this->canDelete = $user->hasPermission('branches.delete', $company);

            $this->branchLimit = $company->maxBranches();
            $this->branchCount = $company->branches()->count();
            $this->canCreateMoreBranches = $this->canCreate && $company->canAddBranch();
            $this->includedBranches = $company->plan?->includedBranches() ?? 1;
            $this->branchScoped = $user->isBranchScoped($company);
        }
    }

    public function confirmDelete(int $id): void
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($user && ($user->isSuperAdmin() || ($company && $user->hasPermission('branches.delete', $company))), 403);

        $lockedBranchId = $company ? $user->lockedBranchId($company) : null;
        abort_if($lockedBranchId !== null && $lockedBranchId !== $id, 403);

        $this->deletingId = $id;

        // Só o nome, para o modal dizer o que será removido; a autorização real fica em delete().
        $query = $user->isSuperAdmin()
            ? Branch::withoutGlobalScope(CompanyScope::class)
            : Branch::query();
        $this->deletingName = (string) $query->whereKey($id)->value('name');
    }

    public function cancelDelete(): void
    {
        $this->deletingId = null;
        $this->deletingName = '';
    }

    public function delete(): void
    {
        $branch = Branch::withoutGlobalScope(CompanyScope::class)->findOrFail($this->deletingId);
        $this->authorize('delete', $branch);

        $totalBranches = Branch::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $branch->company_id)
            ->count();

        abort_if($totalBranches <= 1, 422, 'Não é possível excluir a única filial.');

        // Filial ativa sai da assinatura com os módulos e a cobrança de filial extra; super admin não mexe na cobrança.
        $billedCompany = $branch->active && ! auth()->user()->isSuperAdmin() && app()->bound('current.company')
            ? app('current.company')
            : null;

        try {
            $billedCompany
                ? app(SubscriptionBillingService::class)->removeBranch($billedCompany, fn () => $branch->delete(), $branch)
                : $branch->delete();
        } catch (\Throwable $e) {
            if (! $e instanceof SubscriptionBillingException) {
                report($e);
            }

            $this->cancelDelete();
            session()->flash('error', $e instanceof SubscriptionBillingException
                ? $e->getMessage()
                : 'Não foi possível atualizar sua assinatura agora. A filial não foi removida.');

            return;
        }

        $this->deletingId = null;
        $this->deletingName = '';
        session()->flash('status', 'Filial removida.');
    }

    public function render()
    {
        $user = auth()->user();
        $isSuperAdmin = $user->isSuperAdmin();

        $query = $isSuperAdmin
            ? Branch::withoutGlobalScope(CompanyScope::class)->with(['company', 'addressRecord'])->orderBy('name')
            : Branch::with(['addressRecord', 'company'])->orderBy('name');

        if ($this->branchScoped) {
            $query->whereKey($user->branchIdForCompany(app('current.company')));
        }

        $branches = $query->get();

        $branchCountPerCompany = $isSuperAdmin
            ? Branch::withoutGlobalScope(CompanyScope::class)
                ->selectRaw('company_id, count(*) as total')
                ->groupBy('company_id')
                ->pluck('total', 'company_id')
            : collect([$this->branchCount]);

        return view('livewire.admin.branches.index', [
            'branches' => $branches,
            'isSuperAdmin' => $isSuperAdmin,
            'branchCountPerCompany' => $branchCountPerCompany,
        ])->layout('layouts.app', ['title' => 'Filiais']);
    }
}
