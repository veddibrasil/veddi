<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Support\Finance\FinanceNavigation;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function fnavWorld(string $role = 'company_admin', bool $module = true): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create(['name' => 'Nav '.uniqid(), 'slug' => 'nav-'.uniqid(), 'order_prefix' => 'NV', 'active' => true, 'plan' => 'pro', 'finance_module_enabled' => $module]);
    Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);
    app()->instance('current.company', $company);

    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => null]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return [$company, $user];
}

it('admin vê todas as abas do financeiro, começando pelo painel', function () {
    [$company, $user] = fnavWorld();

    expect(array_keys(FinanceNavigation::tabs($user, $company)))->toBe([
        'dashboard', 'payables', 'receivables', 'sales-receivables', 'accounts', 'reconciliation', 'marketplace-settlements',
        'dre', 'cash-flow', 'taxes', 'accountant', 'settings',
    ])->and(FinanceNavigation::primaryRoute($user, $company))->toBe('admin.finance.dashboard');
});

it('contador só vê as abas de leitura e do pacote', function () {
    [$company, $user] = fnavWorld('contador');

    $tabs = array_keys(FinanceNavigation::tabs($user, $company));

    expect($tabs)->toContain('dashboard', 'dre', 'cash-flow', 'accountant')
        ->and($tabs)->not->toContain('settings');
});

it('sem o módulo contratado ou sem o papel não há aba', function () {
    [$company, $user] = fnavWorld('company_admin', false);
    expect(FinanceNavigation::tabs($user, $company))->toBe([])->and(FinanceNavigation::primaryRoute($user, $company))->toBeNull();

    [$company2, $cook] = fnavWorld('cozinha');
    expect(FinanceNavigation::tabs($cook, $company2))->toBe([]);
});

it('cada tela mostra as abas com a atual marcada e a sidebar tem um item só', function () {
    [$company, $user] = fnavWorld();
    $this->actingAs($user);

    foreach (['admin.finance.dashboard', 'admin.finance.payables', 'admin.finance.dre', 'admin.finance.accounts'] as $route) {
        $html = $this->get(route($route))->assertOk()->getContent();

        expect($html)->toContain('aria-label="Seções do financeiro"')->and($html)->toContain('aria-current="page"');
    }

    // Painel: um link na sidebar (item "Financeiro") e outro na aba.
    $html = $this->get(route('admin.finance.dre'))->getContent();
    expect(substr_count($html, 'href="'.route('admin.finance.dashboard').'"'))->toBeGreaterThanOrEqual(2)
        ->and(substr_count($html, 'href="'.route('admin.finance.payables').'"'))->toBe(1); // só a aba
});
