<?php

use App\Contracts\CnpjLookupInterface;
use App\Livewire\Admin\Products\Form as ProductForm;
use App\Livewire\Admin\Products\Recipe;
use App\Livewire\Admin\Stock\Count;
use App\Livewire\Admin\Stock\Coverage;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\Losses;
use App\Livewire\Admin\Stock\Settings;
use App\Livewire\Admin\Stock\ShoppingList;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockCount;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Support\Stock\StockNavigation;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function uxFlowWorld(): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'UX Flow '.uniqid(),
        'slug' => 'ux-flow-'.uniqid(),
        'order_prefix' => 'UXF',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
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
        'name' => 'Bebidas',
        'active' => true,
        'sort_order' => 1,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Refrigerante Lata',
        'price' => 7.00,
        'active' => true,
        'sort_order' => 1,
    ])->fresh();

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    return compact('company', 'branch', 'category', 'product', 'admin');
}

test('StockNavigation ordena abas no ciclo cadastro -> operacao -> auditoria -> ajustes', function () {
    $w = uxFlowWorld();

    $tabs = StockNavigation::tabs($w['admin'], $w['company']);
    expect(array_keys($tabs))->toBe([
        'items',
        'products',
        'suppliers',
        'entries',
        'shopping',
        'quotes',
        'counts',
        'losses',
        'movements',
        'coverage',
        'cost-reports',
        'settings',
    ]);

    expect($tabs['products']['label'])->toBe('Revenda')
        ->and($tabs['coverage']['label'])->toBe('Fichas pendentes');
});

test('Entries cria fornecedor rapido com busca CNPJ e cria insumo rapido sem perder rascunho', function () {
    $w = uxFlowWorld();
    app()->instance('current.company', $w['company']);

    app()->bind(CnpjLookupInterface::class, fn () => new class implements CnpjLookupInterface
    {
        public function find(string $cnpj): ?array
        {
            return ['name' => 'Atacadao Alimentos LTDA'];
        }
    });

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->call('openQuickSupplierModal')
        ->set('quickSupplierDocument', '11.222.333/0001-81')
        ->call('lookupQuickSupplierCnpj')
        ->assertSet('quickSupplierName', 'Atacadao Alimentos LTDA')
        ->set('quickSupplierPhone', '11999990000')
        ->call('saveQuickSupplier')
        ->assertSet('showQuickSupplierModal', false)
        ->call('openQuickItemModal', 'Mussarela')
        ->set('quickModalItemKind', 'ingredient')
        ->set('quickModalItemUnit', 'g')
        ->call('saveQuickItem')
        ->assertSet('showQuickItemModal', false)
        ->assertSet('lines.0.item_label', 'Mussarela');

    $supplier = Supplier::where('company_id', $w['company']->id)->where('name', 'Atacadao Alimentos LTDA')->first();
    expect($supplier)->not->toBeNull()
        ->and($supplier->phone)->toBe('11999990000');

    $item = StockItem::where('company_id', $w['company']->id)->where('name', 'Mussarela')->first();
    expect($item)->not->toBeNull()
        ->and($item->default_supplier_id)->toBe($supplier->id);
});

test('Entries cria insumo rapido a partir de linha NF-e sem vinculo e ja vincula a linha', function () {
    $w = uxFlowWorld();
    app()->instance('current.company', $w['company']);

    $entry = StockEntry::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'entry_date' => now()->toDateString(),
        'status' => 'draft',
        'source' => 'xml',
        'total' => 50,
    ]);

    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'supplier_code' => 'FORN-99',
        'supplier_name' => 'Bacon Defumado 1kg',
        'supplier_ean' => '7891111222233',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1,
        'quantity' => 2,
        'unit_cost' => 25,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openEdit', $entry->id)
        ->call('openQuickItemModal', '', 0)
        ->assertSet('quickModalItemName', 'Bacon Defumado 1kg')
        ->assertSet('quickModalItemBarcode', '7891111222233')
        ->call('saveQuickItem')
        ->assertSet('showQuickItemModal', false)
        ->assertSet('lines.0.item_label', 'Bacon Defumado 1kg');

    $item = StockItem::where('company_id', $w['company']->id)->where('barcode', '7891111222233')->first();
    expect($item)->not->toBeNull();
});

test('Items cria fornecedor rapido inline sem fechar modal de item e filtra por ?supplier=', function () {
    $w = uxFlowWorld();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openCreate')
        ->call('toggleInlineSupplierForm')
        ->assertSet('showInlineSupplierForm', true)
        ->set('quickSupplierName', 'Distribuidora Sul')
        ->set('quickSupplierPhone', '41988887777')
        ->call('saveInlineSupplier')
        ->assertSet('showInlineSupplierForm', false)
        ->set('form_name', 'Acucar Cristal')
        ->set('form_kind', 'ingredient')
        ->set('form_unit', 'g')
        ->call('save');

    $supplier = Supplier::where('company_id', $w['company']->id)->where('name', 'Distribuidora Sul')->firstOrFail();
    $item = StockItem::where('company_id', $w['company']->id)->where('name', 'Acucar Cristal')->firstOrFail();
    expect($item->default_supplier_id)->toBe($supplier->id);

    StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Item Sem Fornecedor',
        'kind' => 'ingredient',
        'unit' => 'un',
        'active' => true,
    ]);

    $this->actingAs($w['admin'])
        ->get(route('admin.stock.index', ['supplier' => $supplier->id]))
        ->assertOk()
        ->assertSee('Acucar Cristal')
        ->assertDontSee('Item Sem Fornecedor');
});

test('Losses, Recipe, Settings e Coverage permitem criar insumo rapido sem sair da tela', function () {
    $w = uxFlowWorld();
    app()->instance('current.company', $w['company']);

    // Losses
    Livewire::actingAs($w['admin'])
        ->test(Losses::class)
        ->call('openForm')
        ->call('openQuickItemModal', '7890001112223')
        ->set('quickItemName', 'Tomate Italiano')
        ->set('quickItemUnit', 'g')
        ->call('saveQuickItem')
        ->assertSet('showQuickItemModal', false);

    $tomate = StockItem::where('company_id', $w['company']->id)->where('name', 'Tomate Italiano')->firstOrFail();
    expect($tomate->barcode)->toBe('7890001112223');

    // Recipe
    Livewire::actingAs($w['admin'])
        ->test(Recipe::class, ['product' => $w['product']])
        ->call('openQuickItemModal')
        ->set('quickItemName', 'Xarope Guarana')
        ->set('quickItemUnit', 'ml')
        ->call('saveQuickItem')
        ->assertSet('showQuickItemModal', false);

    $xarope = StockItem::where('company_id', $w['company']->id)->where('name', 'Xarope Guarana')->firstOrFail();
    expect($xarope->unit)->toBe('ml');

    // Settings (regra de embalagem)
    Livewire::actingAs($w['admin'])
        ->test(Settings::class)
        ->call('openCreateRule')
        ->call('toggleInlineItemForm')
        ->set('quickItemName', 'Sacola Kraft M')
        ->call('saveInlineItem')
        ->assertSet('showInlineItemForm', false)
        ->call('saveRule');

    expect(StockItem::where('company_id', $w['company']->id)->where('name', 'Sacola Kraft M')->exists())->toBeTrue();

    // Coverage (item avulso)
    Livewire::actingAs($w['admin'])
        ->test(Coverage::class)
        ->call('openLinkModal', 'ifood', 'Molho Especial')
        ->call('toggleInlineItemForm')
        ->assertSet('quickItemName', 'Molho Especial')
        ->call('saveInlineItem')
        ->assertSet('showInlineItemForm', false)
        ->call('saveLink');

    expect(StockItem::where('company_id', $w['company']->id)->where('name', 'Molho Especial')->exists())->toBeTrue();
});

test('ShoppingList adiciona WhatsApp de fornecedor sem sair da tela e links cruzados funcionam', function () {
    $w = uxFlowWorld();
    app()->instance('current.company', $w['company']);

    $supplier = Supplier::create([
        'company_id' => $w['company']->id,
        'name' => 'Fornecedor Sem Zap',
        'phone' => null,
    ]);

    $item = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Oleo Soja',
        'kind' => 'ingredient',
        'unit' => 'ml',
        'default_supplier_id' => $supplier->id,
        'active' => true,
    ]);

    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'stock_item_id' => $item->id,
        'quantity' => 100,
        'min_quantity' => 500,
        'par_quantity' => 1000,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(ShoppingList::class)
        ->call('openSupplierPhoneModal', $supplier->id)
        ->set('phoneInput', '(41) 99999-1234')
        ->call('saveSupplierPhone')
        ->assertSet('showPhoneModal', false);

    expect($supplier->fresh()->phone)->toBe('(41) 99999-1234');

    // Cross-link Suppliers -> Entries (?supplier=ID&new=1)
    $this->actingAs($w['admin'])
        ->get(route('admin.stock.entries', ['supplier' => $supplier->id, 'new' => 1]))
        ->assertOk()
        ->assertSee('Nova entrada');

    // Cross-link Movements -> Count (?open=ID)
    $count = StockCount::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'status' => 'open',
        'blind' => false,
    ]);

    $this->actingAs($w['admin'])
        ->get(route('admin.stock.counts', ['open' => $count->id]))
        ->assertOk()
        ->assertSee("Contagem #{$count->id}");
});

test('Products Form salva barcode e views do leitor exibem dialog nativo, ajuda inline e guia em Ajustes', function () {
    $w = uxFlowWorld();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(ProductForm::class, ['product' => $w['product']])
        ->set('barcode', ' 7894900011517 ')
        ->call('save');

    expect($w['product']->fresh()->barcode)->toBe('7894900011517');

    // Entries monta barra do leitor e camera como <dialog> mesmo antes de abrir formulario
    $entriesHtml = $this->actingAs($w['admin'])
        ->get(route('admin.stock.entries'))
        ->assertOk()
        ->getContent();

    expect($entriesHtml)
        ->toContain('Bipe um produto para abrir nova entrada automaticamente')
        ->toContain('Leitor de código de barras')
        ->toContain('<dialog')
        ->toContain('x-ref="dialog"');

    // Ajustes exibe guia do leitor e campo de teste rapido
    $this->actingAs($w['admin'])
        ->get(route('admin.stock.settings'))
        ->assertOk()
        ->assertSee('Leitor de código de barras')
        ->assertSee('Testar leitor agora');

    // Relatorios de custo exibe stock-nav
    $this->actingAs($w['admin'])
        ->get(route('admin.stock.cost-reports'))
        ->assertOk()
        ->assertSee('aria-label="Seções do estoque"', false);
});
