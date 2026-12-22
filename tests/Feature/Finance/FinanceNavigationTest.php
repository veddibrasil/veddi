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

it('abre cada cartão do painel com o mesmo recorte de vencimento', function () {
    [, $user] = fnavWorld();
    $this->freezeTime();
    $response = $this->actingAs($user)->get(route('admin.finance.dashboard'))->assertOk();

    foreach (['admin.finance.payables', 'admin.finance.receivables'] as $route) {
        $response->assertSee(route($route, ['status' => 'overdue']));
        foreach ([7, 30] as $days) {
            $response->assertSee(route($route, ['de' => today()->toDateString(), 'ate' => today()->addDays($days)->toDateString()]));
        }
    }
});

it('gerente restrito à filial encontra conciliação mas não repasses de toda a empresa', function () {
    [$company, $manager] = fnavWorld('branch_manager');
    $manager->companies()->updateExistingPivot($company->id, ['branch_id' => Branch::firstOrFail()->id]);
    $manager = $manager->fresh();

    expect(FinanceNavigation::tabs($manager, $company))->toHaveKey('reconciliation')->not->toHaveKey('marketplace-settlements');
    $this->actingAs($manager)->get(route('admin.finance.marketplace-settlements'))->assertForbidden();
});

it('resultado por canal impede exportação de período invertido e permite corrigir pelo atalho', function () {
    [, $user] = fnavWorld();
    \Livewire\Livewire::actingAs($user)->test(\App\Livewire\Admin\Finance\ChannelResults::class)
        ->set('from', '2026-04-30')->set('to', '2026-04-01')
        ->assertSee('A data final deve ser igual ou posterior à inicial.')
        ->call('exportCsv')->assertNoFileDownloaded()
        ->call('preset', 'last_7d')->call('exportCsv')->assertFileDownloaded();
});

it('menu móvel inclui cada destino permitido uma vez e marca apenas a tela atual', function (string $role) {
    [$company, $user] = fnavWorld($role);
    $html = $this->actingAs($user)->get(route('admin.finance.cash-flow'))->assertOk()->getContent();
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
    $xpath = new DOMXPath($document);
    $menu = $xpath->query('//nav[@aria-label="Navegação do financeiro"]')->item(0);

    expect($menu)->not->toBeNull();
    $links = $xpath->query('.//a', $menu);
    $period = ['de' => now()->subDays(7)->toDateString(), 'ate' => now()->addDays(30)->toDateString()];
    $expected = collect(FinanceNavigation::tabs($user, $company))->map(fn ($tab, $key) => route(
        $tab['route'], in_array($key, ['dre', 'cash-flow', 'channel-results'], true) ? $period : []
    ))->values()->all();
    expect(collect($links)->map(fn ($link) => $link->getAttribute('href'))->all())->toBe($expected);
    $current = $xpath->query('.//a[@aria-current="page"]', $menu);
    expect($current->length)->toBe(1)->and($current->item(0)->getAttribute('href'))->toBe(route('admin.finance.cash-flow', $period));
})->with(['company_admin', 'contador']);

it('mantém o período do link de recebíveis ao recarregar a tela', function () {
    [, $user] = fnavWorld();
    $this->actingAs($user)->get(route('admin.finance.sales-receivables', ['de' => '2026-02-28', 'ate' => '2026-02-01']))
        ->assertOk()->assertSee('A data final deve ser igual ou posterior à inicial.');
});

it('inclui hoje e o último dia de cada cartão e separa vencidos', function () {
    [$company, $user] = fnavWorld();
    $this->freezeTime();
    foreach ([-1, 0, 7, 8, 30, 31] as $day) {
        app(\App\Services\Finance\FinanceLedger::class)->createEntry($company, [
            'direction' => 'out', 'description' => "Título [{$day}]", 'amount' => 100,
            'competence_date' => today()->toDateString(), 'due_date' => today()->addDays($day)->toDateString(),
        ]);
    }

    $this->actingAs($user)->get(route('admin.finance.payables', ['status' => 'overdue']))
        ->assertOk()->assertSee('Título [-1]')->assertDontSee('Título [0]');
    foreach ([7, 30] as $days) {
        $this->get(route('admin.finance.payables', ['de' => today()->toDateString(), 'ate' => today()->addDays($days)->toDateString()]))
            ->assertOk()->assertSee('Título [0]')->assertSee("Título [{$days}]")
            ->assertDontSee('Título [-1]')->assertDontSee('Título ['.($days + 1).']');
    }
});
