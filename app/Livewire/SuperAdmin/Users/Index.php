<?php

namespace App\Livewire\SuperAdmin\Users;

use App\Livewire\SuperAdmin\Concerns\RequiresSuperAdmin;
use App\Models\Company;
use App\Models\Scopes\CompanyScope;
use App\Models\User;
use App\Services\Company\CompanyAccessGranter;
use App\Services\Company\UserPermissionService;
use App\Services\SuperAdmin\AuditLog;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use RequiresSuperAdmin;
    use WithPagination;

    #[Url(as: 'busca', except: '')]
    public string $search = '';

    public bool $showModal = false;

    public ?int $editUserId = null;

    public int $assignCompanyId = 0;

    public string $assignRole = 'company_admin';

    public int $assignBranchId = 0;

    #[\Livewire\Attributes\Locked]
    public ?int $togglingSuperAdminId = null;

    public ?int $grantAllUserId = null;

    public function openAssign(int $userId): void
    {
        $this->editUserId = $userId;
        $this->assignCompanyId = 0;
        $this->assignRole = 'company_admin';
        $this->assignBranchId = 0;
        $this->showModal = true;
    }

    public function saveAssign(): void
    {
        $this->validate([
            'assignCompanyId' => ['required', 'integer', 'exists:companies,id'],
            'assignRole' => ['required', 'in:company_admin,branch_manager'],
            'assignBranchId' => ['nullable', 'integer'],
        ]);

        $user = User::findOrFail($this->editUserId);
        $company = Company::withoutGlobalScope(CompanyScope::class)->findOrFail($this->assignCompanyId);

        $branchId = null;
        if ($this->assignRole === 'branch_manager' && $this->assignBranchId) {
            $branchExists = \App\Models\Branch::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereKey($this->assignBranchId)
                ->exists();
            abort_unless($branchExists, 422);
            $branchId = $this->assignBranchId;
        }

        $user->companies()->syncWithoutDetaching([
            $this->assignCompanyId => [
                'role' => $this->assignRole,
                'branch_id' => $branchId,
            ],
        ]);

        UserPermissionService::assignRolePermissions($user, $company, $this->assignRole);

        $this->showModal = false;
        session()->flash('status', 'Usuário vinculado à empresa.');
    }

    public function confirmToggleSuperAdmin(int $userId): void
    {
        $this->togglingSuperAdminId = $userId;
    }

    public function cancelToggleSuperAdmin(): void
    {
        $this->togglingSuperAdminId = null;
    }

    public function openGrantAll(int $userId): void
    {
        $this->grantAllUserId = $userId;
    }

    public function cancelGrantAll(): void
    {
        $this->grantAllUserId = null;
    }

    /** Vincula o usuário como admin de todas as empresas (suporte). Vínculos existentes ficam como estão. */
    public function grantAllCompanies(): void
    {
        $user = User::findOrFail($this->grantAllUserId);
        $companies = Company::withoutGlobalScope(CompanyScope::class)->orderBy('id')->get();

        $added = CompanyAccessGranter::grant($user, $companies, 'company_admin');

        AuditLog::companyAccessGranted(
            auth()->user(),
            $user,
            $added->pluck('name')->all(),
            'company_admin',
        );

        $this->grantAllUserId = null;
        session()->flash('status', $added->isEmpty()
            ? 'O usuário já tinha vínculo com todas as empresas.'
            : "Acesso de administrador concedido em {$added->count()} empresa(s).");
    }

    public function toggleSuperAdmin(): void
    {
        $user = User::findOrFail($this->togglingSuperAdminId);

        // Ninguém tira o próprio acesso: sem outro super admin ativo a plataforma ficaria sem governança.
        if ($user->is(auth()->user())) {
            $this->togglingSuperAdminId = null;
            session()->flash('error', 'Você não pode alterar o seu próprio privilégio de super admin.');

            return;
        }

        $granted = ! $user->is_super_admin;

        $user->update(['is_super_admin' => $granted]);

        AuditLog::privilegeChanged(auth()->user(), $user, $granted);

        $this->togglingSuperAdminId = null;
        session()->flash('status', $granted ? 'Usuário promovido a super admin.' : 'Privilégio de super admin revogado.');
    }

    public function render()
    {
        $users = User::when($this->search, fn ($q) => $q->where('name', 'like', "%{$this->search}%")
            ->orWhere('email', 'like', "%{$this->search}%"))
            ->with('companies')
            ->orderBy('name')
            ->paginate(20);

        $companies = Company::withoutGlobalScope(CompanyScope::class)
            ->where('active', true)
            ->orderBy('name')
            ->get();

        // Nome do papel por empresa: tipos criados por uma empresa podem repetir o slug de outra.
        $roleNames = \App\Models\Role::query()->get(['name', 'slug', 'company_id'])
            ->mapWithKeys(fn ($role) => [($role->company_id ?? 0).':'.$role->slug => $role->name]);

        return view('livewire.super-admin.users.index', compact('users', 'companies', 'roleNames'))
            ->layout('layouts.app', ['title' => 'Super Admin — Usuários']);
    }
}
