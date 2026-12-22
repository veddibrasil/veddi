<?php

namespace App\Livewire\Admin\Users;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\Company\UserCreationService;
use App\Services\Company\UserDeletionService;
use App\Services\Company\UserPermissionService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
#[Title('Usuários')]
class Index extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;
    use WithPagination;

    private const BRANCH_SCOPED_ROLES = ['branch_manager', 'cozinha', 'caixa', 'bar', 'entrega', 'garcom'];

    private const WAITER_MODULE_MESSAGE = 'Módulo Garçom não habilitado. Adicione essa funcionalidade ao módulo PDV em Configurações > Faturamento antes de atribuir esse tipo de usuário.';

    #[Url]
    public string $roleFilter = '';

    #[Url]
    public string $branchFilter = '';

    #[Url]
    public string $search = '';

    // Formulário de criação de usuário
    public string $newName = '';

    public string $newEmail = '';

    public string $newRole = '';

    public int $newBranchId = 0;

    public string $newPassword = '';

    public bool $showCreateForm = false;

    // Edição de role de um usuário existente
    public ?int $editUserId = null;

    public string $editRole = '';

    public int $editBranchId = 0;

    // Vincular usuário existente por e-mail
    public string $linkEmail = '';

    public string $linkRole = '';

    public int $linkBranchId = 0;

    public bool $showLinkForm = false;

    // Exclusão (desvincular)
    public ?int $removingUserId = null;

    #[Locked]
    public bool $canView = false;

    #[Locked]
    public bool $canManage = false;

    public function mount(?string $defaultRole = null, ?int $defaultBranchId = null): void
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            $this->canView = $this->canManage = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            $this->canView = $user->hasPermission('users.view', $company);
            $this->canManage = $user->hasPermission('users.manage', $company);
        }

        abort_unless($this->canView || $this->canManage, 403);

        if ($this->setupStep !== null && $this->canManage && $defaultRole !== null && app()->bound('current.company')) {
            $company = app('current.company');
            if (in_array($defaultRole, $this->availableRoleSlugs($company), true)) {
                $this->newRole = $defaultRole;
                $this->newBranchId = $defaultBranchId ?? 0;
                $this->showCreateForm = true;
            }
        }
    }

    private function authorizeManage(): void
    {
        $user = auth()->user();

        if ($user?->isSuperAdmin()) {
            return;
        }

        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($user && $company && $user->hasPermission('users.manage', $company), 403);
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    /**
     * Papeis cuja permissao pdv.waiter_operate exige o modulo Garçom habilitado na empresa.
     */
    private function availableRoleSlugs(Company $company): array
    {
        return Role::forCompany($company)
            ->with('permissions')
            ->get()
            ->reject(fn (Role $role) => ! $company->waiter_module_enabled
                && $role->permissions->pluck('name')->contains('pdv.waiter_operate')
            )
            ->pluck('slug')
            ->all();
    }

    public function createUser(): void
    {
        $this->authorizeManage();

        $company = app('current.company');

        $this->validate([
            'newName' => 'required|string|max:255',
            'newEmail' => 'required|email|unique:users,email',
            'newRole' => ['required', 'string', Rule::in($this->availableRoleSlugs($company))],
            'newPassword' => 'required|string|min:8',
            'newBranchId' => $this->branchRule($company),
        ], [
            'newName.required' => 'Informe o nome.',
            'newEmail.required' => 'Informe o e-mail.',
            'newEmail.unique' => 'Este e-mail já está em uso.',
            'newRole.required' => 'Selecione o tipo de usuário.',
            'newRole.in' => self::WAITER_MODULE_MESSAGE,
            'newPassword.required' => 'Informe a senha.',
            'newPassword.min' => 'A senha deve ter no mínimo 8 caracteres.',
        ]);

        UserCreationService::create($company, $this->newName, $this->newEmail, $this->newRole, $this->newBranchId, $this->newPassword);

        $this->reset(['newName', 'newEmail', 'newRole', 'newBranchId', 'newPassword', 'showCreateForm']);
        session()->flash('status', 'Usuário criado e e-mail de boas-vindas enviado.');
        $this->returnToSetup();
    }

    public function linkUser(): void
    {
        $this->authorizeManage();

        $company = app('current.company');

        $this->validate([
            'linkEmail' => 'required|email',
            'linkRole' => ['required', 'string', Rule::in($this->availableRoleSlugs($company))],
            'linkBranchId' => $this->branchRule($company),
        ], [
            'linkEmail.required' => 'Informe o e-mail.',
            'linkRole.required' => 'Selecione o tipo de usuário.',
            'linkRole.in' => self::WAITER_MODULE_MESSAGE,
        ]);

        // Sem seletor de empresa, o login cai sempre na empresa de menor id do usuário: vincular
        // alguém de outra empresa (ou o super admin) trocava o painel dele sem consentimento.
        // Mensagem única para não revelar quais e-mails existem na plataforma.
        $user = User::where('email', $this->linkEmail)
            ->where('is_super_admin', false)
            ->whereDoesntHave('companies', fn ($q) => $q->where('companies.id', '!=', $company->id))
            ->first();

        if (! $user) {
            $this->addError('linkEmail', 'Não é possível vincular este e-mail. Use "Novo usuário" para criar o acesso.');

            return;
        }

        $user->companies()->syncWithoutDetaching([
            $company->id => [
                'role' => $this->linkRole,
                'branch_id' => in_array($this->linkRole, self::BRANCH_SCOPED_ROLES) && $this->linkBranchId
                    ? $this->linkBranchId
                    : null,
            ],
        ]);

        UserPermissionService::assignRolePermissions($user, $company, $this->linkRole);

        $this->reset(['linkEmail', 'linkRole', 'linkBranchId', 'showLinkForm']);
        session()->flash('status', 'Usuário vinculado com sucesso.');
        $this->returnToSetup();
    }

    public function openEditRole(int $userId): void
    {
        $this->authorizeManage();

        $company = app('current.company');
        $user = User::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))
            ->when(! auth()->user()->isSuperAdmin(), fn ($q) => $q->where('is_super_admin', false))
            ->findOrFail($userId);
        $pivot = $user->companies()->where('companies.id', $company->id)->first()?->pivot;

        $this->editUserId = $userId;
        $this->editRole = $pivot?->role ?? '';
        $this->editBranchId = $pivot?->branch_id ?? 0;
    }

    /** 0 = sem filial; qualquer outro id precisa ser filial desta empresa. */
    private function branchRule(Company $company): array
    {
        return ['integer', Rule::in([0, ...Branch::where('company_id', $company->id)->pluck('id')->all()])];
    }

    public function saveEditRole(): void
    {
        $this->authorizeManage();

        $company = app('current.company');

        $this->validate([
            'editRole' => ['required', 'string', Rule::in($this->availableRoleSlugs($company))],
            'editBranchId' => $this->branchRule($company),
        ], [
            'editRole.required' => 'Selecione o tipo de usuário.',
            'editRole.in' => self::WAITER_MODULE_MESSAGE,
        ]);

        $user = User::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))
            ->when(! auth()->user()->isSuperAdmin(), fn ($q) => $q->where('is_super_admin', false))
            ->findOrFail($this->editUserId);

        $user->companies()->updateExistingPivot($company->id, [
            'role' => $this->editRole,
            'branch_id' => in_array($this->editRole, self::BRANCH_SCOPED_ROLES) && $this->editBranchId
                ? $this->editBranchId
                : null,
        ]);

        UserPermission::where('user_id', $this->editUserId)
            ->where('company_id', $company->id)
            ->delete();

        UserPermissionService::assignRolePermissions($user, $company, $this->editRole);

        User::clearPermissionCache($this->editUserId, $company->id);

        $this->reset(['editUserId', 'editRole', 'editBranchId']);
        session()->flash('status', 'Tipo de usuário atualizado.');
    }

    public function cancelEdit(): void
    {
        $this->reset(['editUserId', 'editRole', 'editBranchId']);
    }

    public function confirmRemove(int $userId): void
    {
        $this->authorizeManage();
        $this->removingUserId = $userId;
    }

    public function cancelRemove(): void
    {
        $this->removingUserId = null;
    }

    public function removeUser(): void
    {
        $this->authorizeManage();
        abort_if($this->removingUserId === auth()->id(), 403);

        if (auth()->user()->isSuperAdmin()) {
            $user = User::findOrFail($this->removingUserId);
            UserDeletionService::delete($user);
            $message = 'Usuário excluído da plataforma.';
        } else {
            $company = app('current.company');
            $user = User::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))
                ->where('is_super_admin', false)
                ->findOrFail($this->removingUserId);

            UserDeletionService::removeFromCompany($user, $company);
            $message = $user->companies()->exists() ? 'Usuário removido da empresa.' : 'Usuário excluído da plataforma.';
        }

        $this->removingUserId = null;
        session()->flash('status', $message);
    }

    public function updatingRoleFilter(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('roleFilter', 'branchFilter', 'search');
        $this->resetPage();
    }

    public function render()
    {
        $company = app('current.company');

        $users = User::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id)
            ->when($this->roleFilter !== '', fn ($q) => $q->where('company_user.role', $this->roleFilter))
            ->when($this->branchFilter !== '', fn ($q) => $q->where('company_user.branch_id', (int) $this->branchFilter))
        )
            // Agrupado: um orWhere solto escapava do whereHas da empresa (User não tem escopo global).
            ->when($this->search, fn ($q) => $q->where(fn ($s) => $s->where('name', 'like', "%{$this->search}%")
                ->orWhere('email', 'like', "%{$this->search}%")
            ))
            ->with(['companies' => fn ($q) => $q->where('companies.id', $company->id)])
            ->orderBy('name')
            ->paginate(20);

        $roles = Role::forCompany($company)->with('permissions')->orderBy('is_system', 'desc')->orderBy('name')->get();
        $branches = Branch::orderBy('name')->get();

        $removing = $this->canManage && $this->removingUserId
            ? User::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))
                ->withCount('companies')->find($this->removingUserId)
            : null;

        return view('livewire.admin.users.index', [
            'removing' => $removing,
            'deleteAccount' => auth()->user()->isSuperAdmin() || $removing?->companies_count === 1,
            'users' => $users,
            'roles' => $roles,
            'branches' => $branches,
            'company' => $company,
        ]);
    }
}
