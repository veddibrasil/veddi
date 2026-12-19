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
        'dre', 'cash-flow', 'channel-results', 'taxes', 'accountant', 'settings',
    ])->and(FinanceNavigation::primaryRoute($user, $company))->toBe('admin.finance.dashboard');
});

it('contador só vê as abas de leitura e do pacote', function () {
    [$company, $user] = fnavWorld('contador');

    $tabs = array_keys(FinanceNavigation::tabs($user, $company));

    expect($tabs)->toContain('dashboard', 'dre', 'cash-flow', 'channel-results', 'accountant')
        ->and($tabs)->not->toContain('settings');
});

it('sem o módulo contratado ou sem o papel não há aba', function () {
    [$company, $user] = fnavWorld('company_admin', false);
    expect(FinanceNavigation::tabs($user, $company))->toBe([])->and(FinanceNavigation::primaryRoute($user, $company))->toBeNull();

    [$company2, $cook] = fnavWorld('cozinha');
    expect(FinanceNavigation::tabs($cook, $company2))->toBe([]);
});

it('cada tela mostra as abas e a sidebar expõe todas as seções permitidas', function () {
    [$company, $user] = fnavWorld();
    $this->actingAs($user);

    foreach (['admin.finance.dashboard', 'admin.finance.payables', 'admin.finance.dre', 'admin.finance.accounts'] as $route) {
        $html = $this->get(route($route))->assertOk()->getContent();

        expect($html)->toContain('aria-label="Seções do financeiro"')->and($html)->toContain('aria-current="page"');
    }

    $html = $this->get(route('admin.finance.dre'))->getContent();
    preg_match('#<ui-sidebar.*?</ui-sidebar>#s', $html, $match);
    $sidebar = $match[0];
    foreach (FinanceNavigation::tabs($user, $company) as $tab) {
        expect($sidebar)->toContain('href="'.route($tab['route']).'"');
    }
    expect($sidebar)->toContain('<ui-disclosure')->toContain(' open ');

    $document = new DOMDocument;
    @$document->loadHTML($sidebar);
    $xpath = new DOMXPath($document);
    foreach ([
        'payables' => 'movements',
        'reconciliation' => 'reconciliation',
        'dre' => 'reports',
        'taxes' => 'accounting',
        'accounts' => 'settings',
    ] as $section => $group) {
        $submenu = $xpath->query('//ui-disclosure[@data-sidebar-submenu="finance-'.$group.'"]')->item(0);
        expect($submenu)->not->toBeNull();
        expect($submenu->hasAttribute('open'))->toBeFalse();
        expect($xpath->query('.//a[@href="'.route('admin.finance.'.$section).'"]', $submenu)->length)->toBe(1);
    }
});

it('sidebar do contador não expõe configurações financeiras nem filiais', function () {
    [$company, $user] = fnavWorld('contador');
    $html = $this->actingAs($user)->get(route('admin.finance.dashboard'))->assertOk()->getContent();
    preg_match('#<ui-sidebar.*?</ui-sidebar>#s', $html, $match);

    expect($match[0])->toContain(route('admin.finance.accountant'))
        ->not->toContain('href="'.route('admin.finance.settings').'"')
        ->not->toContain('href="'.route('admin.branches.index').'"');
});
