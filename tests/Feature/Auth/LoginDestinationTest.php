<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

function destCompany(array $attrs = []): Company
{
    return Company::create(array_merge([
        'name' => 'Destino '.uniqid(), 'slug' => 'destino-'.uniqid(), 'order_prefix' => 'DST',
        'active' => true, 'plan' => 'pro', 'pdv_module_enabled' => true, 'waiter_module_enabled' => true,
        'fiscal_notes_enabled' => true,
    ], $attrs));
}

function destBranch(Company $company): Branch
{
    return Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Filial', 'address' => 'Rua A', 'city' => 'SP',
        'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);
}

function destUser(Company $company, string $role, ?Branch $branch = null, array $userAttrs = []): User
{
    $user = User::factory()->create($userAttrs);
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => $branch?->id]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return $user;
}

function destCustomRole(Company $company, string $name, array $permissions): Role
{
    $role = Role::create(['name' => $name, 'slug' => str($name)->slug()->value(), 'company_id' => $company->id]);
    $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));

    return $role;
}

function loginAs(User $user)
{
    return test()->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
}

// ─── Destino por papel ──────────────────────────────────────────────────────

dataset('papel e tela inicial', [
    'company_admin' => ['company_admin', 'admin.dashboard'],
    'branch_manager' => ['branch_manager', 'admin.dashboard'],
    'cozinha' => ['cozinha', 'admin.orders.index'],
    'bar' => ['bar', 'admin.orders.index'],
    'entrega' => ['entrega', 'admin.orders.index'],
    'caixa' => ['caixa', 'admin.pdv'],
    'garcom' => ['garcom', 'admin.pdv.tabs'],
]);

test('login leva cada papel direto à tela principal dele', function (string $role, string $route) {
    $company = destCompany();
    $user = destUser($company, $role, destBranch($company));

    loginAs($user)->assertRedirect(route($route, absolute: false));

    // A tela de destino precisa abrir (sem 403 nem redirecionamento em cadeia para outro lugar).
    $page = $this->get(route($route));
    expect($page->status())->toBeIn([200, 302]);
})->with('papel e tela inicial');

test('raiz do site também leva cada papel à tela principal', function (string $role, string $route) {
    $company = destCompany();
    $user = destUser($company, $role, destBranch($company));

    $this->actingAs($user)->get('/')->assertRedirect(route($route));
})->with('papel e tela inicial');

test('usuário já logado que abre a tela de login vai para a tela principal do papel', function () {
    $company = destCompany();
    $cozinha = destUser($company, 'cozinha', destBranch($company));

    $response = $this->actingAs($cozinha)->get(route('login'));
    $response->assertRedirect();

    $this->get($response->headers->get('Location'))->assertRedirect(route('admin.orders.index'));
});

test('super admin vai para o dashboard da plataforma', function () {
    $super = User::factory()->create(['is_super_admin' => true]);

    loginAs($super)->assertRedirect(route('superadmin.dashboard', absolute: false));
});

test('sem vínculo com empresa ou sem permissões vai para a página de sem acesso', function () {
    $semEmpresa = User::factory()->create();
    loginAs($semEmpresa)->assertRedirect(route('admin.no-access', absolute: false));

    $company = destCompany();
    destCustomRole($company, 'Vazio', []);
    $vazio = destUser($company, 'vazio');
    auth()->logout();
    loginAs($vazio)->assertRedirect(route('admin.no-access', absolute: false));

    $this->get(route('admin.no-access'))->assertOk()->assertSee('Seu acesso ainda não foi liberado');
});

test('tipo da empresa vai para a primeira tela que as permissões liberam', function (array $permissions, string $route) {
    $company = destCompany();
    destBranch($company);
    destCustomRole($company, 'Atendente', $permissions);
    $user = destUser($company, 'atendente');

    loginAs($user)->assertRedirect(route($route, absolute: false));

    $page = $this->get(route($route));
    expect($page->status())->toBeIn([200, 302]);
})->with([
    'pedidos' => [['orders.view'], 'admin.dashboard'],
    'PDV completo' => [['pdv.operate', 'orders.view'], 'admin.dashboard'],
    'só PDV completo' => [['pdv.operate'], 'admin.pdv'],
    'só venda direta' => [['pdv.sell'], 'admin.pdv'],
    'só garçom' => [['pdv.waiter_operate'], 'admin.pdv.tabs'],
    'só produtos' => [['products.view'], 'admin.products.index'],
    'só estoque' => [['stock.view'], 'admin.stock.index'],
    // Pausar é só de caixa, cozinha e bar: tipo da empresa com essa permissão não tem tela para abrir.
    'só pausar produto' => [['products.pause'], 'admin.no-access'],
    'só cupons' => [['coupons.view'], 'admin.coupons.index'],
]);

test('caixa e garçom sem o módulo PDV não caem em tela que daria 403', function () {
    $company = destCompany(['pdv_module_enabled' => false, 'waiter_module_enabled' => false]);
    $branch = destBranch($company);

    $caixa = destUser($company, 'caixa', $branch);
    loginAs($caixa)->assertRedirect(route('admin.orders.index', absolute: false));

    auth()->logout();
    $garcom = destUser($company, 'garcom', $branch);
    loginAs($garcom)->assertRedirect(route('admin.no-access', absolute: false));
});

// ─── Link guardado (intended) ───────────────────────────────────────────────

test('favorito do dashboard não leva a cozinha ao dashboard depois do login', function () {
    $company = destCompany();
    $cozinha = destUser($company, 'cozinha', destBranch($company));

    // Visitante tenta o dashboard: o middleware auth guarda a URL como intended.
    $this->get(route('admin.dashboard'))->assertRedirect(route('login'));

    loginAs($cozinha)->assertRedirect(route('admin.orders.index', absolute: false));
});

test('link guardado que o papel pode abrir é respeitado', function () {
    $company = destCompany();
    $caixa = destUser($company, 'caixa', destBranch($company));

    $this->get(route('admin.orders.index'))->assertRedirect(route('login'));

    loginAs($caixa)->assertRedirect(route('admin.orders.index', absolute: false));
});

test('link guardado de tela do admin é descartado para o garçom', function () {
    $company = destCompany();
    $garcom = destUser($company, 'garcom', destBranch($company));

    $this->get(route('admin.products.index'))->assertRedirect(route('login'));

    loginAs($garcom)->assertRedirect(route('admin.pdv.tabs', absolute: false));
});

test('link guardado para outro site nunca é seguido', function () {
    $company = destCompany();
    $admin = destUser($company, 'company_admin');

    $this->withSession(['url.intended' => 'https://evil.example.com/admin/dashboard']);

    loginAs($admin)->assertRedirect(route('admin.dashboard', absolute: false));
});

test('link guardado de tela do super admin é descartado para quem não é super admin', function () {
    $company = destCompany();
    $admin = destUser($company, 'company_admin');

    $this->get(route('superadmin.dashboard'))->assertRedirect(route('login'));

    loginAs($admin)->assertRedirect(route('admin.dashboard', absolute: false));
});

test('o link guardado é consumido: não reaparece no login seguinte', function () {
    $company = destCompany();
    $cozinha = destUser($company, 'cozinha', destBranch($company));

    $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
    loginAs($cozinha);

    expect(session('url.intended'))->toBeNull();
});

// ─── 2FA ────────────────────────────────────────────────────────────────────

test('login com 2FA termina na tela principal do papel, não no dashboard', function () {
    $company = destCompany();
    $user = destUser($company, 'cozinha', destBranch($company), []);
    $user->forceFill([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
    loginAs($user)->assertRedirect(route('two-factor.login'));

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])
        ->assertRedirect(route('admin.orders.index', absolute: false));

    $this->assertAuthenticatedAs($user);
});

// ─── Várias empresas ────────────────────────────────────────────────────────

test('empresa da request que não é do usuário não decide o destino', function () {
    $minha = destCompany();
    $outra = destCompany();
    $cozinha = destUser($minha, 'cozinha', destBranch($minha));

    // Subdomínio/fallback de debug do IdentifyCompany pode ter resolvido outra empresa antes do login.
    app()->instance('current.company', $outra);

    expect($cozinha->homeRouteName())->toBe('admin.orders.index');
});

test('empresa escolhida no seletor decide o destino', function () {
    $a = destCompany();
    $b = destCompany();
    $user = User::factory()->create();
    $user->companies()->attach($a->id, ['role' => 'company_admin']);
    $user->companies()->attach($b->id, ['role' => 'cozinha', 'branch_id' => destBranch($b)->id]);

    expect($user->homeRouteName())->toBe('admin.dashboard');

    $this->withSession([User::ACTIVE_COMPANY_SESSION_KEY => $b->id]);
    $this->actingAs($user)->get('/')->assertRedirect(route('admin.orders.index'));
});

// ─── Dashboard só do painel administrativo ──────────────────────────────────

test('papéis operacionais não abrem o dashboard nem veem o link', function (string $role) {
    $company = destCompany();
    $user = destUser($company, $role, destBranch($company));

    $this->actingAs($user)->get(route('admin.dashboard'))->assertForbidden();

    $html = $this->actingAs($user)->get(route('admin.orders.index'))->getContent();
    expect($html)->not->toContain('href="'.route('admin.dashboard').'"');
})->with(['cozinha', 'bar', 'entrega', 'caixa']);

test('garçom não abre dashboard nem pedidos', function () {
    $company = destCompany();
    $garcom = destUser($company, 'garcom', destBranch($company));

    $this->actingAs($garcom)->get(route('admin.dashboard'))->assertForbidden();
    $this->actingAs($garcom)->get(route('admin.orders.index'))->assertForbidden();
});

test('administrador e gerente veem o link do dashboard', function (string $role) {
    $company = destCompany();
    $user = destUser($company, $role, $role === 'company_admin' ? null : destBranch($company));

    $this->actingAs($user)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('href="'.route('admin.dashboard').'"', false);
})->with(['company_admin', 'branch_manager']);

// ─── Permissão removida/negada na hora ──────────────────────────────────────

test('permissão negada individualmente fecha a tela mesmo estando no papel', function () {
    $company = destCompany();
    $caixa = destUser($company, 'caixa', destBranch($company));

    $this->actingAs($caixa)->get(route('admin.pdv.report'))->assertOk();

    $perm = Permission::where('name', 'pdv.operate')->first();
    \App\Models\UserPermission::updateOrCreate(
        ['user_id' => $caixa->id, 'company_id' => $company->id, 'permission_id' => $perm->id],
        ['granted' => false],
    );
    User::clearPermissionCache($caixa->id, $company->id);

    $this->actingAs($caixa)->get(route('admin.pdv.report'))->assertForbidden();
});

test('vínculo removido da empresa tira o acesso na hora', function () {
    $company = destCompany();
    $cozinha = destUser($company, 'cozinha', destBranch($company));

    $this->actingAs($cozinha)->get(route('admin.orders.index'))->assertOk();

    $cozinha->companies()->detach($company->id);

    $this->actingAs($cozinha->fresh())->get(route('admin.orders.index'))->assertForbidden();
});
