<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array{0: Company, 1: User} */
function menuWorld(): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Menu '.uniqid(),
        'slug' => 'menu-'.uniqid(),
        'order_prefix' => 'MNU',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'pro',
        'pdv_module_enabled' => true,
        'fiscal_notes_enabled' => true,
        'kiosk_module_enabled' => true,
        'stock_module_enabled' => true,
    ]);
    app()->instance('current.company', $company);

    Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Centro',
        'address' => 'Rua A, 1',
        'city' => 'Maringá',
        'state' => 'PR',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return [$company, $admin];
}

function menuXpath(string $html): DOMXPath
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

    return new DOMXPath($document);
}

/** @return list<string> */
function menuTexts(DOMXPath $xpath, string $query): array
{
    return array_values(array_map(
        fn (DOMNode $node) => trim(preg_replace('/\s+/u', ' ', $node->textContent)),
        iterator_to_array($xpath->query($query)),
    ));
}

dataset('telas do menu', [
    ['admin.reports.chat-funnel', 'Funil do chat'],
    ['admin.dashboard', 'Dashboard'],
    ['admin.orders.index', 'Pedidos'],
    ['admin.orders.report', 'Relatório de pedidos'],
    ['admin.reports.sold-items', 'Itens vendidos'],
    ['admin.pdv.report', 'Relatório PDV'],
    ['admin.pdv.service-charges', 'Taxa de serviço e gorjetas'],
    ['admin.branches.index', 'Filiais'],
    ['admin.categories.index', 'Categorias'],
    ['admin.products.index', 'Produtos'],
    ['admin.coupons.index', 'Cupons'],
    // O menu do Estoque tem submenus por grupo (Cadastros, Compras...); a tela de itens abre pelo item "Itens".
    ['admin.stock.index', 'Estoque', 'Itens'],
    ['admin.fiscal.control', 'Controle de notas'],
    ['admin.fiscal.notes', 'Notas Fiscais'],
    ['admin.fiscal.templates', 'Tributação em lote'],
    ['admin.fiscal.config', 'Dados fiscais'],
    ['admin.users.index', 'Usuários'],
    ['admin.roles.index', 'Tipos de Usuário'],
    ['admin.billing', 'Assinatura'],
    ['admin.wallet', 'Carteira'],
    ['admin.pdv.card-reconcile', 'Conciliar maquininha'],
    ['admin.settings', 'Empresa'],
    ['admin.integrations.index', 'Integrações'],
    ['admin.kiosks.index', 'Totens'],
    ['admin.settings.whatsapp', 'WhatsApp'],
]);

test('menu, título da tela e título da aba usam o mesmo nome', function (string $route, string $name, ?string $menuName = null) {
    [, $admin] = menuWorld();

    $xpath = menuXpath($this->actingAs($admin)->get(route($route))->assertOk()->getContent());

    expect(menuTexts($xpath, '//*[@data-flux-sidebar]//a[@href="'.route($route).'"]'))->toContain($menuName ?? $name);
    expect(menuTexts($xpath, '//h1'))->toBe([$name]);
    expect(menuTexts($xpath, '//head/title')[0])->toStartWith($name.' - ');
})->with('telas do menu');

test('pausar produtos, tela da cozinha, usa o mesmo nome nos três lugares', function () {
    [$company] = menuWorld();
    $cook = User::factory()->create();
    $cook->companies()->attach($company->id, ['role' => 'cozinha', 'branch_id' => $company->branches()->first()->id]);

    $xpath = menuXpath($this->actingAs($cook)->get(route('admin.products.pauses'))->assertOk()->getContent());

    expect(menuTexts($xpath, '//*[@data-flux-sidebar]//a[@href="'.route('admin.products.pauses').'"]'))->toContain('Pausar produtos');
    expect(menuTexts($xpath, '//h1'))->toBe(['Pausar produtos']);
    expect(menuTexts($xpath, '//head/title')[0])->toStartWith('Pausar produtos - ');
});

test('o PDV se chama PDV no menu, no título e na aba', function () {
    [, $admin] = menuWorld();

    $dashboard = menuXpath($this->actingAs($admin)->get(route('admin.dashboard'))->getContent());
    expect(menuTexts($dashboard, '//*[@data-flux-sidebar]//a[@href="'.route('admin.pdv').'"]'))->toBe(['PDV']);

    $selector = menuXpath($this->actingAs($admin)->get(route('admin.pdv'))->assertOk()->getContent());
    expect(menuTexts($selector, '//h1'))->toBe(['PDV']);
    expect(menuTexts($selector, '//head/title')[0])->toStartWith('PDV - ');
});

test('aba do estoque e tela que ela abre têm o mesmo nome', function (string $route, string $name) {
    [, $admin] = menuWorld();

    $xpath = menuXpath($this->actingAs($admin)->get(route($route))->assertOk()->getContent());

    expect(menuTexts($xpath, '//nav[starts-with(@aria-label, "Seções do estoque")]//a[@aria-current="page"]'))->toBe([$name]);
    expect(menuTexts($xpath, '//h1'))->toBe([$name]);
})->with([
    ['admin.stock.shopping', 'Lista de compras'],
    ['admin.stock.coverage', 'Fichas pendentes'],
    ['admin.stock.cost-reports', 'Relatórios de custo'],
]);

test('todos os relatórios ficam num grupo só, separado da operação de vendas', function () {
    [, $admin] = menuWorld();

    $xpath = menuXpath($this->actingAs($admin)->get(route('admin.dashboard'))->getContent());
    $groupOf = fn (string $route) => $xpath->query('ancestor::*[@data-flux-sidebar-group][1]', $xpath->query('//*[@data-flux-sidebar]//a[@href="'.route($route).'"]')->item(0))->item(0);

    $reports = $groupOf('admin.orders.report');
    expect($reports->textContent)->toContain('Relatórios')
        ->toContain('Relatório de pedidos')->toContain('Relatório PDV')->toContain('Itens vendidos')->toContain('Funil do chat');
    foreach (['admin.pdv.report', 'admin.reports.sold-items', 'admin.reports.chat-funnel'] as $route) {
        expect($groupOf($route)->isSameNode($reports))->toBeTrue();
    }

    // Pedidos é o dia a dia (grupo Vendas, aberto); os relatórios nascem fechados até alguém procurar.
    $sales = $groupOf('admin.orders.index');
    expect($sales->textContent)->toContain('Vendas')->not->toContain('Relatório de pedidos');
    expect($sales->hasAttribute('open'))->toBeTrue()->and($reports->hasAttribute('open'))->toBeFalse();
});

test('a tela de totens leva à fila do caixa', function () {
    [, $admin] = menuWorld();

    $this->actingAs($admin)
        ->get(route('admin.kiosks.index'))
        ->assertOk()
        ->assertSee('href="'.route('admin.kiosks.counter').'"', false)
        ->assertSee('Fila do caixa');
});

test('atalho de suporte aparece uma vez, no menu, sem botão flutuante', function () {
    [, $admin] = menuWorld();
    config(['services.support.whatsapp_number' => '5544999990000']);

    $xpath = menuXpath($this->actingAs($admin)->get(route('admin.orders.index'))->assertOk()->getContent());
    $links = $xpath->query('//a[starts-with(@href, "https://wa.me/5544999990000")]');

    expect($links->length)->toBe(1);
    expect($xpath->query('ancestor::*[@data-flux-sidebar]', $links->item(0))->length)->toBeGreaterThan(0);
});
