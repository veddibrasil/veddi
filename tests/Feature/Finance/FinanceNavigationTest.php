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

it('cada tela mostra as abas; a sidebar tem um item só e a busca acha todas as seções', function () {
    [$company, $user] = fnavWorld();
    $this->actingAs($user);

    foreach (['admin.finance.dashboard', 'admin.finance.payables', 'admin.finance.dre', 'admin.finance.accounts'] as $route) {
        $html = $this->get(route($route))->assertOk()->getContent();

        expect($html)->toContain('aria-label="Seções do financeiro"')->and($html)->toContain('aria-current="page"');
    }

    $html = $this->get(route('admin.finance.dre'))->getContent();
    preg_match('#<ui-sidebar.*?</ui-sidebar>#s', $html, $match);
    $sidebar = $match[0];

    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$sidebar);
    $xpath = new DOMXPath($document);

    // Financeiro vira submenus por grupo (Dia a dia, Bancos, Resultados...); só o grupo da tela atual (Resultados) nasce aberto.
    $group = $xpath->query('//ui-disclosure[@data-flux-sidebar-group][.//a[@href="'.route('admin.finance.dashboard').'"]]')->item(0);
    expect($group)->not->toBeNull()->and($group->hasAttribute('open'))->toBeTrue();

    $sub = fn (string $heading) => $xpath->query('.//ui-disclosure[@data-flux-sidebar-group][normalize-space(./button)="'.$heading.'"]', $group)->item(0);

    foreach (['Dia a dia', 'Bancos', 'Resultados', 'Impostos e contador'] as $heading) {
        expect($sub($heading))->not->toBeNull();
    }
    expect($sub('Resultados')->hasAttribute('open'))->toBeTrue()
        ->and($sub('Dia a dia')->hasAttribute('open'))->toBeFalse()
        ->and($sub('Bancos')->hasAttribute('open'))->toBeFalse();

    // Cada aba aparece uma vez; grupos de aba única (Visão geral, Configuração) são itens diretos.
    foreach (FinanceNavigation::tabs($user, $company) as $tab) {
        expect($xpath->query('.//a[@href="'.route($tab['route']).'"]', $group)->length)->toBe(1);
    }
    expect($xpath->query('./div//a[@href="'.route('admin.finance.settings').'"]', $group)->length)->toBe(1);
    // Com o módulo, a Carteira só redireciona para os Recebíveis: sai do menu.
    expect($sidebar)->not->toContain('href="'.route('admin.wallet').'"');
    // O item atual (DRE) deixa o grupo do Financeiro destacado.
    expect($xpath->query('.//a[@data-current]', $group)->length)->toBe(1);

    // Busca (Ctrl+K): todas as seções permitidas, com o caminho "Financeiro › ...".
    preg_match('#<div hidden[^>]*data-palette-index>(.*?)</div>#s', $html, $index);
    foreach (FinanceNavigation::tabs($user, $company) as $tab) {
        expect($index[1])->toContain('href="'.route($tab['route']).'"')->toContain('Financeiro › '.$tab['label']);
    }
});

it('sidebar do contador não expõe configurações financeiras nem filiais', function () {
    [$company, $user] = fnavWorld('contador');
    $html = $this->actingAs($user)->get(route('admin.finance.dashboard'))->assertOk()->getContent();
    preg_match('#<ui-sidebar.*?</ui-sidebar>#s', $html, $match);

    expect($match[0])->toContain(route('admin.finance.dashboard'))
        ->not->toContain('href="'.route('admin.finance.settings').'"')
        ->not->toContain('href="'.route('admin.branches.index').'"');
});

it('abas do financeiro se agrupam sem perder nem inventar aba', function () {
    [$company, $user] = fnavWorld();

    $groups = FinanceNavigation::groups($user, $company);
    $grouped = collect($groups)->flatMap(fn ($group) => array_keys($group['tabs']))->all();

    expect(array_keys($groups))->toBe(['overview', 'daily', 'banks', 'reports', 'tax', 'settings'])
        ->and($grouped)->toBe(array_keys(FinanceNavigation::tabs($user, $company)));

    [$company2, $accountant] = fnavWorld('contador');
    $accountantGroups = FinanceNavigation::groups($accountant, $company2);
    $accountantTabs = collect($accountantGroups)->flatMap(fn ($group) => array_keys($group['tabs']))->all();

    expect($accountantGroups)->not->toHaveKey('settings')
        ->and($accountantTabs)->toBe(array_keys(FinanceNavigation::tabs($accountant, $company2)));
});

it('tela mostra os grupos e só as abas do grupo ativo', function () {
    [$company, $user] = fnavWorld();
    $this->actingAs($user);

    $html = $this->get(route('admin.finance.dre'))->assertOk()->getContent();

    expect($html)->toContain('aria-label="Seções do financeiro"')
        ->and($html)->toContain('aria-label="Seções do financeiro: Resultados"')
        ->and($html)->toContain('href="'.route('admin.finance.cash-flow').'"')
        ->and($html)->toContain('href="'.route('admin.finance.channel-results').'"')
        ->and($html)->not->toContain('Seções do financeiro: Dia a dia');
});
