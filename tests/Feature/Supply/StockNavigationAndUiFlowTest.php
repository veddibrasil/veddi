<?php

use App\Livewire\Admin\Products\Recipe;
use App\Livewire\Admin\Stock\Count;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\Settings;
use App\Livewire\Admin\Stock\Suppliers;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockItem;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Support\Stock\StockNavigation;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function stockNavWorld(bool $stockEnabled = true): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Stock Nav '.uniqid(),
        'slug' => 'stock-nav-'.uniqid(),
        'order_prefix' => 'SNV',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => $stockEnabled,
    ]);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'address' => 'Rua A, 1',
        'city' => 'Curitiba',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Salgados',
        'active' => true,
        'sort_order' => 1,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Coxinha',
        'price' => 10.00,
        'active' => true,
        'sort_order' => 1,
    ]);

    $makeUser = function (string $role) use ($company, $branch): User {
        $user = User::factory()->create();
        $user->companies()->attach($company->id, [
            'role' => $role,
            'branch_id' => $role === 'company_admin' ? null : $branch->id,
        ]);
        UserPermissionService::assignRolePermissions($user, $company, $role);

        return $user;
    };

    return [
        'company' => $company,
        'branch' => $branch,
        'product' => $product,
        'admin' => $makeUser('company_admin'),
        'manager' => $makeUser('branch_manager'),
        'cook' => $makeUser('cozinha'),
        'bar' => $makeUser('bar'),
        'cashier' => $makeUser('caixa'),
    ];
}

test('sidebar tem no maximo 2 links de estoque e as demais telas ficam em abas', function () {
    $w = stockNavWorld(stockEnabled: true);

    $html = $this->actingAs($w['admin'])
        ->get(route('admin.stock.index'))
        ->assertOk()
        ->getContent();

    // Extrai apenas o bloco da sidebar para validar a quantidade de links /admin/stock.
    preg_match('#<ui-sidebar.*?</ui-sidebar>#s', $html, $sidebarMatch);
    $sidebar = $sidebarMatch[0] ?? $html;

    expect($sidebar)->toContain(route('admin.stock.index'))
        ->toContain(route('admin.stock.cost-reports'))
        ->not->toContain(route('admin.stock.products'))
        ->not->toContain(route('admin.stock.suppliers'))
        ->not->toContain(route('admin.stock.entries'))
        ->not->toContain(route('admin.stock.counts'))
        ->not->toContain(route('admin.stock.losses'))
        ->not->toContain(route('admin.stock.movements'))
        ->not->toContain(route('admin.stock.shopping'))
        ->not->toContain(route('admin.stock.coverage'))
        ->not->toContain(route('admin.stock.settings'));

    // Na pagina interna, as abas contêm todas as 10 secoes operacionais (incluindo Produtos revenda).
    expect($html)->toContain('aria-label="Seções do estoque"')
        ->toContain(route('admin.stock.products'))
        ->toContain(route('admin.stock.entries'))
        ->toContain(route('admin.stock.counts'))
        ->toContain(route('admin.stock.losses'))
        ->toContain(route('admin.stock.shopping'))
        ->toContain(route('admin.stock.movements'))
        ->toContain(route('admin.stock.suppliers'))
        ->toContain(route('admin.stock.coverage'))
        ->toContain(route('admin.stock.settings'));
});

test('cada papel ve apenas abas de estoque que realmente consegue abrir sem 403', function (string $roleKey, int $expectedTabCount) {
    $w = stockNavWorld(stockEnabled: true);
    $user = $w[$roleKey];

    $tabs = StockNavigation::tabs($user, $w['company']);
    expect($tabs)->toHaveCount($expectedTabCount);

    foreach ($tabs as $tab) {
        $this->actingAs($user)
            ->get(route($tab['route']))
            ->assertOk();
    }
})->with([
    'company_admin' => ['admin', 11],
    'branch_manager' => ['manager', 10],
    'cozinha' => ['cook', 2],
    'bar' => ['bar', 2],
    'caixa' => ['cashier', 1],
]);

test('Entries::addLine adiciona insumo ativo sem erro de scopeActive', function () {
    $w = stockNavWorld();
    app()->instance('current.company', $w['company']);

    $item = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Farinha',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'active' => true,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->call('addLine', $item->id)
        ->assertSet('lines.0.stock_item_id', $item->id)
        ->assertSet('lines.0.item_label', 'Farinha');
});

test('modais de estoque e ficha tecnica fecham com modal-close do Flux ao salvar', function () {
    $w = stockNavWorld();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Suppliers::class)
        ->call('openCreate')
        ->set('form_name', 'Fornecedor A')
        ->call('save')
        ->assertDispatched('modal-close', name: 'supplier-form');

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openCreate')
        ->set('form_name', 'Oleo')
        ->set('form_kind', 'ingredient')
        ->set('form_unit', 'ml')
        ->call('save')
        ->assertDispatched('modal-close', name: 'item-form');

    $item = StockItem::where('name', 'Oleo')->firstOrFail();

    Livewire::actingAs($w['admin'])
        ->test(Settings::class)
        ->call('openCreateRule')
        ->set('rule_stock_item_id', $item->id)
        ->set('rule_quantity', '1')
        ->call('saveRule')
        ->assertDispatched('modal-close', name: 'rule-form');

    Livewire::actingAs($w['admin'])
        ->test(Count::class)
        ->call('openCreate')
        ->call('createCount')
        ->assertDispatched('modal-close', name: 'new-count')
        ->assertSet('countOpen', true);

    Livewire::actingAs($w['admin'])
        ->test(Recipe::class, ['product' => $w['product']])
        ->call('openCreate')
        ->set('form_stock_item_id', $item->id)
        ->set('form_quantity', '50')
        ->call('saveLine')
        ->assertDispatched('modal-close', name: 'line-form');
});

test('produtos exibem link direto para ficha tecnica quando estoque geral esta ativo', function () {
    $w = stockNavWorld(stockEnabled: true);

    $this->actingAs($w['admin'])
        ->get(route('admin.products.index'))
        ->assertOk()
        ->assertSee(route('admin.products.recipe', $w['product']), false);

    $this->actingAs($w['admin'])
        ->get(route('admin.products.edit', $w['product']))
        ->assertOk()
        ->assertSee(route('admin.products.recipe', $w['product']), false);
});
