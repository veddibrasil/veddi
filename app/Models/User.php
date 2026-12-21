<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, SoftDeletes, TwoFactorAuthenticatable;

    /** Chave da sessão com a empresa escolhida no seletor (ver IdentifyCompany). */
    public const ACTIVE_COMPANY_SESSION_KEY = 'active_company_id';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'is_super_admin',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'marketing_opt_in_at' => 'datetime',
            'marketing_opt_out_at' => 'datetime',
        ];
    }

    /** Aceita receber e-mail marketing da plataforma (LGPD: consentimento com data). */
    public function wantsMarketingEmails(): bool
    {
        return $this->marketing_opt_in_at !== null && $this->marketing_opt_out_at === null;
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'company_user')
            ->withPivot(['role', 'branch_id'])
            ->withTimestamps();
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->is_super_admin;
    }

    public function roleForCompany(Company $company): ?string
    {
        $pivot = $this->companies()->where('companies.id', $company->id)->first()?->pivot;

        return $pivot?->role;
    }

    public function branchIdForCompany(Company $company): ?int
    {
        $pivot = $this->companies()->where('companies.id', $company->id)->first()?->pivot;

        return $pivot?->branch_id;
    }

    public function isBranchManager(Company $company): bool
    {
        return $this->roleForCompany($company) === 'branch_manager';
    }

    public function isCompanyAdmin(Company $company): bool
    {
        return $this->roleForCompany($company) === 'company_admin';
    }

    /** Totais e relatórios de fechamento (financeiro) só pra administrador da empresa. */
    public function canManageClosing(Company $company): bool
    {
        return $this->isSuperAdmin() || $this->isCompanyAdmin($company);
    }

    public function canPauseProducts(Company $company): bool
    {
        return in_array($this->roleForCompany($company), ['company_admin', 'caixa', 'bar', 'cozinha'], true)
            && $this->hasPermission('products.pause', $company);
    }

    public function isBranchScoped(Company $company): bool
    {
        return in_array($this->roleForCompany($company), ['branch_manager', 'cozinha', 'caixa', 'bar', 'entrega', 'garcom']);
    }

    /**
     * Papel preso a uma filial só enxerga registros dela — mesma regra do filtro de
     * Orders/Index (sem filial vinculada no pivot, não restringe).
     */
    public function canAccessBranch(Company $company, ?int $branchId): bool
    {
        $ownBranchId = $this->lockedBranchId($company);

        return $ownBranchId === null || $ownBranchId === $branchId;
    }

    /** Filial fixa do papel preso a uma filial; null quando o usuário vê todas. */
    public function lockedBranchId(Company $company): ?int
    {
        if ($this->isSuperAdmin() || ! $this->isBranchScoped($company)) {
            return null;
        }

        return $this->branchIdForCompany($company);
    }

    /** Papéis do sistema que operam só a própria tela de trabalho (sem dashboard nem painel administrativo). */
    public const OPERATIONAL_ROLES = ['garcom', 'caixa', 'cozinha', 'bar', 'entrega'];

    /** Rota para quem está logado mas não tem nenhuma tela liberada (sem papel na empresa, tipo sem permissões). */
    public const NO_ACCESS_ROUTE = 'admin.no-access';

    /**
     * Dashboard é do painel administrativo: administrador, gerente e tipo criado pela empresa
     * (que só enxerga nele o que as próprias permissões liberam). Papéis operacionais
     * (garçom, caixa, cozinha, bar, entrega) nunca entram: abrem a própria tela de trabalho.
     */
    public function canAccessDashboard(Company $company): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $role = $this->roleForCompany($company);

        return in_array($role, ['company_admin', 'branch_manager'], true) || $this->isCustomRole($company);
    }

    /** O papel do usuário na empresa é um tipo criado por ela (não um papel do sistema)? */
    public function isCustomRole(Company $company): bool
    {
        $role = $this->roleForCompany($company);

        return $role !== null
            && ! in_array($role, ['company_admin', 'branch_manager', ...self::OPERATIONAL_ROLES], true)
            && Role::where('slug', $role)->where('company_id', $company->id)->exists();
    }

    /**
     * Empresa que vale para o destino pós-login: a escolhida no seletor (sessão), a da request
     * só se o usuário tiver vínculo com ela (no login a request ainda era anônima e o
     * IdentifyCompany pode ter resolvido outra empresa por subdomínio/debug) e, por fim, a de menor id.
     */
    public function homeCompany(): ?Company
    {
        $selectedId = (int) session(self::ACTIVE_COMPANY_SESSION_KEY, 0);

        if ($selectedId > 0 && ($selected = $this->companies()->where('companies.id', $selectedId)->first())) {
            return $selected;
        }

        if (app()->bound('current.company')) {
            $bound = app('current.company');

            if ($bound instanceof Company && ($linked = $this->companies()->where('companies.id', $bound->id)->first())) {
                return $linked;
            }
        }

        return $this->companies()->orderBy('companies.id')->first();
    }

    /**
     * Nome da rota pra onde o usuário deve ser levado após login/acesso à raiz: a tela
     * principal do papel, nunca uma que ele não possa abrir.
     */
    public function homeRouteName(): string
    {
        if ($this->isSuperAdmin()) {
            return 'superadmin.dashboard';
        }

        $company = $this->homeCompany();

        if (! $company) {
            return self::NO_ACCESS_ROUTE;
        }

        $role = $this->roleForCompany($company);

        if ($role === null) {
            return self::NO_ACCESS_ROUTE;
        }

        if (! $this->isCustomRole($company)) {
            // PDV é módulo pago: com ele desligado a tela do caixa/garçom devolveria 403.
            if ($role === 'caixa' && ! $this->canReachModule($company, 'pdv')) {
                return $this->hasPermission('orders.view', $company) ? 'admin.orders.index' : self::NO_ACCESS_ROUTE;
            }

            if ($role === 'garcom' && ! $this->canReachModule($company, 'waiter')) {
                return self::NO_ACCESS_ROUTE;
            }

            // Financeiro é módulo pago: contador sem ele não tem tela para abrir.
            if ($role === 'contador' && ! $company->hasFinanceModule()) {
                return self::NO_ACCESS_ROUTE;
            }

            if ($role === 'entrega' && \App\Support\CompanyFeature::enabled('delivery', $company->id) && $this->canReachModule($company, 'delivery')
 && DeliveryDriver::withoutGlobalScopes()->where('company_id', $company->id)->where('branch_id', $this->lockedBranchId($company))->where('user_id', $this->id)->where('active', true)->exists()) {
                return 'driver.home';
            }

            return self::homeRouteForRole($role);
        }

        return $this->customRoleHomeRoute($company);
    }

    /**
     * PDV ou Garçom ao alcance do usuário: quem é preso a uma filial depende do módulo nela;
     * os demais, de alguma filial da empresa.
     */
    public function canReachModule(Company $company, string $module): bool
    {
        $branchId = $this->lockedBranchId($company);

        return $branchId !== null
            ? app(\App\Support\Modules\ModuleAccess::class)->has($branchId, $module)
            : (bool) $company->{\App\Services\Company\AddonModulePricing::MODULES[$module]['column']};
    }

    /** Tela inicial de cada papel do sistema (ver homeRouteName). */
    public static function homeRouteForRole(?string $role): string
    {
        return match ($role) {
            'company_admin', 'branch_manager' => 'admin.dashboard',
            'garcom' => 'admin.pdv.tabs',
            'caixa' => 'admin.pdv',
            'entrega', 'cozinha', 'bar' => 'admin.orders.index',
            'contador' => 'admin.finance.dashboard',
            default => self::NO_ACCESS_ROUTE,
        };
    }

    /**
     * Tipo criado pela empresa: primeira tela, na ordem de importância, que as permissões
     * marcadas nele abrem. Sem nenhuma, vai para a tela de "sem acesso".
     */
    private function customRoleHomeRoute(Company $company): string
    {
        // Dashboard só vale como início para quem vê pedidos (é o que ele mostra); senão, a primeira tela liberada.
        if ($this->hasPermission('orders.view', $company)) {
            return 'admin.dashboard';
        }

        $pdv = $this->canReachModule($company, 'pdv');
        $stockPrimaryRoute = \App\Support\Stock\StockNavigation::primaryRoute($this, $company);
        $financeRoute = \App\Support\Finance\FinanceNavigation::primaryRoute($this, $company);
        $candidates = [
            ['pdv.operate', 'admin.pdv', $pdv],
            ['pdv.sell', 'admin.pdv', $pdv],
            ['pdv.waiter_operate', 'admin.pdv.tabs', $this->canReachModule($company, 'waiter')],
            ['products.view', 'admin.products.index', true],
            ['categories.view', 'admin.categories.index', true],
            ['stock.view', 'admin.stock.index', true],
            ['coupons.view', 'admin.coupons.index', true],
            ['branches.view', 'admin.branches.index', true],
            ['orders.report', 'admin.orders.report', true],
            // Tipo de contador criado pela empresa: primeira aba do financeiro que ele abre (módulo pago).
            ['finance.view', $financeRoute ?? 'admin.finance.dashboard', $financeRoute !== null],
            ['fiscal.view', 'admin.fiscal.notes', (bool) $company->canUseFiscalNotes()],
        ];

        foreach ($candidates as [$permission, $route, $enabled]) {
            if ($enabled && $this->hasPermission($permission, $company)) {
                return $route;
            }
        }

        if ($stockPrimaryRoute !== null) {
            return $stockPrimaryRoute;
        }

        if (\App\Support\Stock\StockNavigation::canViewCostReports($this, $company)) {
            return 'admin.stock.cost-reports';
        }

        return self::NO_ACCESS_ROUTE;
    }

    /** Tem pelo menos uma das permissões na empresa? */
    public function hasAnyPermission(array $permissions, Company $company): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission, $company)) {
                return true;
            }
        }

        return false;
    }

    public function hasPermission(string $permission, Company $company): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $roleSlug = $this->roleForCompany($company);
        if (! $roleSlug) {
            return false;
        }

        // O papel entra na chave: trocar o papel do usuário nunca devolve as permissões do papel antigo.
        $cacheKey = self::permissionCacheKey($this->id, $company->id, $roleSlug);
        $userId = $this->id;
        $companyId = $company->id;

        // self::clearPermissionCache($userId, $companyId);
        $perms = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($userId, $companyId, $roleSlug) {
            $overrides = UserPermission::where('user_id', $userId)
                ->where('company_id', $companyId)
                ->with('permission')
                ->get()
                ->filter(fn ($up) => $up->permission !== null)
                ->mapWithKeys(fn ($up) => [$up->permission->name => (bool) $up->granted])
                ->toArray();

            $role = Role::where('slug', $roleSlug)
                ->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $companyId))
                ->with('permissions')
                ->first();

            $rolePermissions = $role ? $role->permissions->pluck('name')->toArray() : [];

            return ['overrides' => $overrides, 'role' => $rolePermissions];
        });

        if (array_key_exists($permission, $perms['overrides'])) {
            return $perms['overrides'][$permission];
        }

        return in_array($permission, $perms['role']);
    }

    public static function clearPermissionCache(int $userId, int $companyId): void
    {
        // Troca a versão da chave: o cache de qualquer papel que o usuário teve nesta empresa morre
        // junto (sem precisar saber quais papéis existem) e a próxima consulta recalcula.
        Cache::forever(self::permissionVersionKey($userId, $companyId), hrtime(true));
    }

    private static function permissionVersionKey(int $userId, int $companyId): string
    {
        return "user:{$userId}:permissions:company:{$companyId}:version";
    }

    /** Papel e versão entram na chave: trocar o papel ou limpar o cache nunca devolve permissões antigas. */
    private static function permissionCacheKey(int $userId, int $companyId, string $roleSlug): string
    {
        $version = Cache::get(self::permissionVersionKey($userId, $companyId), 0);

        return "user:{$userId}:permissions:company:{$companyId}:v{$version}:role:{$roleSlug}";
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn ($word) => Str::substr($word, 0, 1))
            ->implode('');
    }
}
