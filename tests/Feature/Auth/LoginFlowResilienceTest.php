<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    RateLimiter::clear('login');
});

function resilienceUser(string $role = 'cozinha', string $email = 'cozinha@teste.com'): User
{
    $company = Company::create([
        'name' => 'Resiliência '.uniqid(), 'slug' => 'res-'.uniqid(), 'order_prefix' => 'RES',
        'active' => true, 'plan' => 'pro', 'pdv_module_enabled' => true, 'waiter_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Filial', 'address' => 'Rua A', 'city' => 'SP',
        'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);
    $user = User::factory()->create(['email' => $email]);
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => $role === 'company_admin' ? null : $branch->id]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return $user;
}

/** Os testes pulam o CSRF por padrão; aqui ele precisa valer como em produção. */
function withRealCsrf(): void
{
    app()['env'] = 'production';
}

// ─── Sessão vencida em tela de entrada ──────────────────────────────────────

test('login enviado com sessão/CSRF vencidos volta ao login com aviso, sem página 419', function () {
    $user = resilienceUser();
    withRealCsrf();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email')
        ->assertSessionHasInput('email', $user->email);

    $this->assertGuest();
});

test('logout com sessão vencida volta ao login em vez de 419', function () {
    resilienceUser();
    withRealCsrf();

    $this->post(route('logout'))->assertRedirect(route('login'));
});

test('desafio de 2FA com sessão vencida volta ao login em vez de 419', function () {
    withRealCsrf();

    $this->post(route('two-factor.login.store'), ['code' => '123456'])->assertRedirect(route('login'));
});

test('muitas tentativas de login voltam à tela com aviso e segundos, sem página 429', function () {
    $user = resilienceUser();

    foreach (range(1, 5) as $i) {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'errada']);
    }

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    expect(session('errors')->first('email'))->toContain('Muitas tentativas');

    $this->assertGuest();
});

test('telas de entrada não vão para o cache do navegador', function () {
    $this->get(route('login'))->assertHeader('Cache-Control', 'no-store, private');
});

// ─── Link guardado ──────────────────────────────────────────────────────────

test('endpoint de JSON chamado por aba velha não vira destino do login', function () {
    $caixa = resilienceUser('caixa', 'caixa@teste.com');

    $this->get('/admin/pdv/fiscal-note-status/1')->assertRedirect(route('login'));

    $this->post(route('login.store'), ['email' => $caixa->email, 'password' => 'password'])
        ->assertRedirect(route('admin.pdv', absolute: false));
});

test('tela (Livewire) guardada continua sendo o destino quando o papel pode abri-la', function () {
    $caixa = resilienceUser('caixa', 'caixa@teste.com');

    $this->get(route('admin.pdv.report'))->assertRedirect(route('login'));

    $this->post(route('login.store'), ['email' => $caixa->email, 'password' => 'password'])
        ->assertRedirect(route('admin.pdv.report', absolute: false));
});

// ─── Cache de permissões ────────────────────────────────────────────────────

test('trocar o papel do usuário vale na hora, sem esperar o cache de permissões', function () {
    $user = resilienceUser('cozinha');
    $company = $user->companies()->first();

    // Esquenta o cache com as permissões da cozinha.
    expect($user->hasPermission('orders.view', $company))->toBeTrue()
        ->and($user->hasPermission('branches.view', $company))->toBeFalse();

    // Sem passar por nenhum ponto que limpe o cache (ex.: SQL direto, atualização em lote).
    $user->companies()->updateExistingPivot($company->id, ['role' => 'branch_manager']);
    \App\Models\UserPermission::where('user_id', $user->id)->delete();

    expect($user->hasPermission('branches.view', $company))->toBeTrue()
        ->and($user->hasPermission('pdv.sell', $company))->toBeFalse();
});

test('limpar o cache de permissões vale para papel que nem existe na tabela de papéis', function () {
    $user = resilienceUser('cozinha');
    $company = $user->companies()->first();
    $user->companies()->updateExistingPivot($company->id, ['role' => 'viewer']);
    \App\Models\UserPermission::where('user_id', $user->id)->delete();

    expect($user->hasPermission('orders.update', $company))->toBeFalse();

    \App\Models\UserPermission::create([
        'user_id' => $user->id, 'company_id' => $company->id,
        'permission_id' => \App\Models\Permission::where('name', 'orders.update')->value('id'), 'granted' => true,
    ]);
    User::clearPermissionCache($user->id, $company->id);

    expect($user->hasPermission('orders.update', $company))->toBeTrue();
});

test('limpar o cache de permissões esquece o papel atual do usuário', function () {
    $user = resilienceUser('cozinha');
    $company = $user->companies()->first();

    $user->hasPermission('orders.view', $company);
    \App\Models\UserPermission::where('user_id', $user->id)->delete();
    User::clearPermissionCache($user->id, $company->id);

    // Papel da cozinha segue valendo pelo papel (sem as cópias em user_permissions).
    expect($user->hasPermission('orders.view', $company))->toBeTrue();
});

test('permissão negada para o usuário vale na hora depois do login seguinte', function () {
    $user = resilienceUser('caixa', 'caixa@teste.com');
    $company = $user->companies()->first();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('admin.pdv', absolute: false));
    $this->get(route('admin.pdv.report'))->assertOk();

    $perm = \App\Models\Permission::where('name', 'pdv.operate')->first();
    \App\Models\UserPermission::updateOrCreate(
        ['user_id' => $user->id, 'company_id' => $company->id, 'permission_id' => $perm->id],
        ['granted' => false],
    );
    User::clearPermissionCache($user->id, $company->id);

    $this->get(route('admin.pdv.report'))->assertForbidden();
});
