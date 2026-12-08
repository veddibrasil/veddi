<?php

namespace App\Livewire\Admin\Users;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.app')]
#[Title('Permissões do usuário')]
class Permissions extends Component
{
    public User $user;

    public array $overrides = [];

    public function mount(User $user): void
    {
        $company = app('current.company');
        // O binding de {user} não tem escopo de empresa: sem esta checagem, qualquer admin
        // abria (e gravava overrides para) usuários de outras empresas e o super admin.
        abort_unless($user->companies()->whereKey($company->id)->exists(), 404);
        abort_if(! auth()->user()->isSuperAdmin() && $user->isSuperAdmin(), 403);
        $this->authorizeManage();

        $this->user = $user;
        $this->loadOverrides();
    }

    private function authorizeManage(): void
    {
        abort_unless(auth()->user()->hasPermission('users.manage', app('current.company')), 403);
    }

    private function loadOverrides(): void
    {
        $company = app('current.company');

        $userPerms = UserPermission::where('user_id', $this->user->id)
            ->where('company_id', $company->id)
            ->with('permission')
            ->get()
            ->keyBy(fn ($up) => $up->permission->name);

        foreach ($userPerms as $permName => $up) {
            $this->overrides[str_replace('.', '__', $permName)] = $up->granted ? 'grant' : 'deny';
        }
    }

    public function save(): void
    {
        $this->authorizeManage();
        $company = app('current.company');
        $actor = auth()->user();

        abort_unless($this->user->companies()->whereKey($company->id)->exists(), 404);
        abort_if(! $actor->isSuperAdmin() && ($this->user->isSuperAdmin() || $this->user->id === $actor->id), 403);

        $targetIsCompanyAdmin = $this->user->isCompanyAdmin($company);

        foreach ($this->overrides as $permKey => $value) {
            $permName = str_replace('__', '.', $permKey);
            $permission = Permission::where('name', $permName)->first();
            if (! $permission) {
                continue;
            }

            if (! $targetIsCompanyAdmin && $value === 'grant' && in_array($permName, Role::ADMIN_ONLY_PERMISSIONS, true)) {
                continue;
            }

            if ($value === 'default') {
                UserPermission::where('user_id', $this->user->id)
                    ->where('company_id', $company->id)
                    ->where('permission_id', $permission->id)
                    ->delete();
            } else {
                UserPermission::updateOrCreate(
                    [
                        'user_id' => $this->user->id,
                        'company_id' => $company->id,
                        'permission_id' => $permission->id,
                    ],
                    ['granted' => $value === 'grant']
                );
            }
        }

        User::clearPermissionCache($this->user->id, $company->id);

        Log::channel('audit')->info('Permissões de usuário atualizadas', [
            'admin_id' => auth()->id(),
            'user_id' => $this->user->id,
            'company_id' => $company->id,
            'overrides' => $this->overrides,
        ]);

        session()->flash('status', 'Permissões atualizadas com sucesso.');
    }

    public function render()
    {
        $company = app('current.company');
        $permissions = Permission::orderBy('group')->orderBy('label')->get()->groupBy('group');

        $roleSlug = $this->user->roleForCompany($company);
        $roleDefaults = [];

        if ($roleSlug) {
            $role = Role::where('slug', $roleSlug)
                ->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $company->id))
                ->first();

            if ($role) {
                $roleDefaults = $role->permissions()->pluck('name')->toArray();
            }
        }

        return view('livewire.admin.users.permissions', [
            'permissions' => $permissions,
            'roleDefaults' => $roleDefaults,
        ]);
    }
}
