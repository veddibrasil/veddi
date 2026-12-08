<?php

use App\Jobs\PauseProductsBySupplyJob;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\ShoppingList;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function b0World(bool $stockEnabled = true): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'B0 Co '.uniqid(),
        'slug' => 'b0-co-'.uniqid(),
        'order_prefix' => 'B0C',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => $stockEnabled,
        'stock_module_enabled_at' => $stockEnabled ? now()->subDay() : null,
    ]);

    $branchA = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'active' => true,
    ]);

    $branchB = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Sul',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Bebidas',
        'active' => true,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Coca-Cola Lata 350ml',
        'price' => 6.00,
        'active' => true,
    ]);

    DB::table('branch_product')->insert([
        'branch_id' => $branchA->id,
        'product_id' => $product->id,
        'available' => true,
        'track_stock' => true,
        'quantity' => 10,
        'min_quantity' => 5,
    ]);

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Farinha de Trigo',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'active' => true,
    ]);

    return compact('company', 'branchA', 'branchB', 'admin', 'product', 'item');
}

test('Items configura min_quantity, par_quantity, location e pause_products_when_empty por filial', function () {
    Queue::fake();
    $w = b0World();
    app()->instance('current.company', $w['company']);

    // Validação: par_quantity < min_quantity deve falhar
    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openBranchConfig', $w['item']->id)
        ->set("branchConfigs.{$w['branchA']->id}.min_quantity", '5000')
        ->set("branchConfigs.{$w['branchA']->id}.par_quantity", '2000')
        ->call('saveBranchConfig')
        ->assertHasErrors(["branchConfigs.{$w['branchA']->id}.par_quantity"]);

    // Salvar configuração válida
    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openBranchConfig', $w['item']->id)
        ->set("branchConfigs.{$w['branchA']->id}.min_quantity", '1000')
        ->set("branchConfigs.{$w['branchA']->id}.par_quantity", '5000')
        ->set("branchConfigs.{$w['branchA']->id}.location", 'Estoque seco')
        ->set("branchConfigs.{$w['branchA']->id}.pause_products_when_empty", true)
        ->call('saveBranchConfig')
        ->assertHasNoErrors()
        ->assertDispatched('modal-close', name: 'branch-config');

    $pivot = BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branchA']->id)
        ->where('stock_item_id', $w['item']->id)
        ->firstOrFail();

    expect((float) $pivot->min_quantity)->toBe(1000.0)
        ->and((float) $pivot->par_quantity)->toBe(5000.0)
        ->and($pivot->location)->toBe('Estoque seco')
        ->and((bool) $pivot->pause_products_when_empty)->toBeTrue();

    Queue::assertPushed(PauseProductsBySupplyJob::class);

    // Item configurado com saldo 0 e min 1000 aparece na aba Comprar
    $shopping = new ShoppingList;
    $flat = $shopping->supplyItems()->flatten(1);
    expect($flat->pluck('item_id')->all())->toContain($w['item']->id);
});

test('Items filtrado por filial não oculta itens ativos sem movimento prévio na filial', function () {
    $w = b0World();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->set('branchFilter', $w['branchB']->id)
        ->assertSee('Farinha de Trigo')
        ->assertSee('0 g');
});

test('empresa sem Estoque Geral abre o Estoque de produtos em /admin/stock e empresa com modulo ve abas Itens e Produtos', function () {
    $wOff = b0World(stockEnabled: false);
    $this->actingAs($wOff['admin'])
        ->get(route('admin.stock.index'))
        ->assertOk()
        ->assertSee('Saldo dos produtos vendidos prontos')
        ->assertSee('Coca-Cola Lata 350ml');

    $wOn = b0World(stockEnabled: true);
    $this->actingAs($wOn['admin'])
        ->get(route('admin.stock.index'))
        ->assertOk()
        ->assertSee('Insumos e embalagens, com saldo')
        ->assertSee(route('admin.stock.products'), false);

    $this->actingAs($wOn['admin'])
        ->get(route('admin.stock.products'))
        ->assertOk()
        ->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(self)')
        ->assertSee('Saldo dos produtos vendidos prontos')
        ->assertSee('Coca-Cola Lata 350ml');

    // Em /admin/* a câmera fica liberada para que a navegação SPA via wire:navigate
    // (Dashboard → Estoque) preserve camera=(self) sem exigir F5.
    $this->actingAs($wOn['admin'])
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(self)');

    // Rotas públicas fora do /admin mantêm camera=().
    $this->get(route('docs'))
        ->assertOk()
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(self)');
});

test('Entries permite adicionar e vincular produto de revenda e salvar+lancar em 1 clique', function () {
    $w = b0World();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openXmlImport')
        ->assertSet('xmlBranchId', (string) $w['branchB']->id) // Filial Sul vem antes de Matriz alfabeticamente
        ->call('closeXmlImport')
        ->call('openCreate')
        ->set('form_branch_id', (string) $w['branchA']->id)
        ->call('addProductLine', $w['product']->id)
        ->set('lines.0.qty', '12')
        ->set('lines.0.unit_cost', '3.50')
        ->call('saveAndPost')
        ->assertHasNoErrors();

    $entry = StockEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->firstOrFail();
    expect($entry->status)->toBe('posted');

    // Estoque do produto na Matriz subiu de 10 para 22
    $qty = (int) DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['product']->id)
        ->value('quantity');
    expect($qty)->toBe(22);
});
