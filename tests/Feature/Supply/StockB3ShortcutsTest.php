<?php

use App\Contracts\CnpjLookupInterface;
use App\Livewire\Admin\Products\Recipe;
use App\Livewire\Admin\Stock\Count;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\Losses;
use App\Livewire\Admin\Stock\ShoppingList;
use App\Livewire\Admin\Stock\Suppliers;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\StockCount;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Supply\StockEntryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function b3World(): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'B3 Co '.uniqid(),
        'slug' => 'b3-co-'.uniqid(),
        'order_prefix' => 'B3C',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);

    $branchA = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial A',
        'active' => true,
    ]);

    $branchB = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial B',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $supplier = Supplier::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Atacadão Central',
        'document' => '11222333000181',
    ]);

    $farinha = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Farinha Especial',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'saco 5kg',
        'purchase_unit_factor' => 5000,
        'default_supplier_id' => $supplier->id,
        'active' => true,
    ]);

    $queijo = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Queijo Muçarela',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'default_supplier_id' => $supplier->id,
        'active' => true,
    ]);

    $cat = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Pizzas',
        'active' => true,
    ]);

    $pizza1 = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $cat->id,
        'name' => 'Pizza Muçarela',
        'price' => 45.00,
        'active' => true,
    ]);

    $pizza2 = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $cat->id,
        'name' => 'Pizza Calabresa',
        'price' => 48.00,
        'active' => true,
    ]);

    $bebida = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $cat->id,
        'name' => 'Refrigerante Lata',
        'price' => 7.00,
        'active' => true,
    ]);

    DB::table('branch_product')->insert([
        'branch_id' => $branchA->id,
        'product_id' => $bebida->id,
        'available' => true,
        'track_stock' => true,
        'quantity' => 5,
        'min_quantity' => 10,
    ]);

    return compact('company', 'branchA', 'branchB', 'admin', 'supplier', 'farinha', 'queijo', 'pizza1', 'pizza2', 'bebida');
}

test('ShoppingList gera rascunho de entrada em 1 clique com ultimo custo e redireciona para edicao', function () {
    $w = b3World();
    app()->instance('current.company', $w['company']);

    // Cria entrada lançada anterior para registrar último custo (R$ 32,50 por saco 5kg)
    $prev = StockEntry::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'supplier_id' => $w['supplier']->id,
        'entry_date' => now()->subDays(5)->toDateString(),
        'status' => 'draft',
        'source' => 'manual',
    ]);
    $prev->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $w['farinha']->id,
        'purchase_unit_name' => 'saco 5kg',
        'purchase_unit_factor' => 5000,
        'quantity' => 2,
        'unit_cost' => 32.50,
    ]);
    app(StockEntryService::class)->post($prev);

    // Ajusta mínimo/ideal para Farinha aparecer em Comprar (saldo 10000, min 15000, par 25000 -> precisa 15000g = 3 sacos)
    BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branchA']->id)
        ->where('stock_item_id', $w['farinha']->id)
        ->update(['min_quantity' => 15000, 'par_quantity' => 25000]);

    Livewire::actingAs($w['admin'])
        ->test(ShoppingList::class)
        ->set('branchFilter', $w['branchA']->id)
        ->call('createDraftEntry', $w['supplier']->id, false)
        ->assertRedirect();

    $draft = StockEntry::withoutGlobalScopes()
        ->where('company_id', $w['company']->id)
        ->where('status', 'draft')
        ->firstOrFail();

    expect($draft->supplier_id)->toBe($w['supplier']->id)
        ->and($draft->lines()->count())->toBe(1)
        ->and((float) $draft->lines->first()->quantity)->toBe(3.0)
        ->and((float) $draft->lines->first()->unit_cost)->toBe(32.5);
});

test('Entries preenche ultimo custo, carrega ultima compra do fornecedor e duplica entrada lancada', function () {
    $w = b3World();
    app()->instance('current.company', $w['company']);

    $posted = StockEntry::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'supplier_id' => $w['supplier']->id,
        'entry_date' => now()->subDays(3)->toDateString(),
        'status' => 'draft',
        'source' => 'manual',
    ]);
    $posted->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $w['queijo']->id,
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'quantity' => 4,
        'unit_cost' => 44.90,
    ]);
    app(StockEntryService::class)->post($posted);

    // Último custo pré-preenchido em addLine
    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->set('form_branch_id', (string) $w['branchA']->id)
        ->call('addLine', $w['queijo']->id)
        ->assertSet('lines.0.unit_cost', '44.9')
        ->assertSet('lines.0.last_unit_cost', 44.9);

    // Carregar itens da última compra do fornecedor
    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->set('form_supplier_id', (string) $w['supplier']->id)
        ->call('loadLastFromSupplier')
        ->assertSet('lines.0.stock_item_id', $w['queijo']->id)
        ->assertSet('lines.0.qty', '4');

    // Duplicar entrada lançada cria novo rascunho e abre para edição
    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('duplicate', $posted->id)
        ->assertSet('showForm', true)
        ->assertSet('lines.0.stock_item_id', $w['queijo']->id);

    expect(StockEntry::withoutGlobalScopes()->where('status', 'draft')->count())->toBe(1);
});

test('Items chips de preset e Salvar e criar outro preservam contexto', function () {
    $w = b3World();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openCreate')
        ->set('form_kind', 'packaging')
        ->set('form_unit', 'un')
        ->call('applyPurchasePreset', 'pacote 50', '50')
        ->set('form_supplier_id', $w['supplier']->id)
        ->set('form_name', 'Sacola Kraft M')
        ->call('saveAndCreateAnother')
        ->assertSet('form_name', '')
        ->assertSet('form_kind', 'packaging')
        ->assertSet('form_unit', 'un')
        ->assertSet('form_purchase_unit_name', 'pacote 50')
        ->assertSet('form_purchase_unit_factor', '50')
        ->assertSet('form_supplier_id', $w['supplier']->id);

    expect(StockItem::withoutGlobalScopes()->where('name', 'Sacola Kraft M')->exists())->toBeTrue();
});

test('Losses lancar e adicionar outra preserva filial e motivo', function () {
    $w = b3World();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Losses::class)
        ->call('openForm')
        ->set('form_branch_id', (string) $w['branchA']->id)
        ->set('form_stock_item_id', $w['farinha']->id)
        ->set('form_quantity', '200')
        ->set('form_reason', 'Vencido')
        ->call('saveAndAddAnother')
        ->assertSet('showForm', true)
        ->assertSet('form_branch_id', (string) $w['branchA']->id)
        ->assertSet('form_reason', 'Vencido')
        ->assertSet('form_stock_item_id', null)
        ->assertSet('form_quantity', '');

    expect(StockItemMovement::withoutGlobalScopes()->where('type', StockItemMovement::TYPE_LOSS)->count())->toBe(1);
});

test('Count autosave no blur, ajuste por unidade de compra e confirmar esperado respeitam modo cego', function () {
    $w = b3World();
    app()->instance('current.company', $w['company']);

    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['farinha']->id,
        'quantity' => 10000,
    ]);

    $component = Livewire::actingAs($w['admin'])
        ->test(Count::class)
        ->set('new_branch_id', (string) $w['branchA']->id)
        ->set('new_blind', false)
        ->call('createCount');

    $count = StockCount::withoutGlobalScopes()->where('company_id', $w['company']->id)->firstOrFail();
    $lineFarinha = $count->lines()->where('stock_item_id', $w['farinha']->id)->firstOrFail();
    $lineQueijo = $count->lines()->where('stock_item_id', $w['queijo']->id)->firstOrFail();

    // Autosave via set em counted.{id}
    $component->set("counted.{$lineQueijo->id}", '500');
    expect((float) $lineQueijo->fresh()->counted)->toBe(500.0);

    // +1 caixa (5000g) em Farinha via adjustLineBy
    $component->call('adjustLineBy', $lineFarinha->id, 5000);
    expect((float) $lineFarinha->fresh()->counted)->toBe(5000.0);

    // Confirmar igual ao esperado (10000g) em contagem não-cega
    $component->call('confirmExpected', $lineFarinha->id);
    expect((float) $lineFarinha->fresh()->counted)->toBe(10000.0);

    // Em contagem cega, confirmExpected é ignorado
    $blindComponent = Livewire::actingAs($w['admin'])
        ->test(Count::class)
        ->set('new_branch_id', (string) $w['branchA']->id)
        ->set('new_blind', true)
        ->call('createCount');

    $blindCount = StockCount::withoutGlobalScopes()->where('blind', true)->firstOrFail();
    $blindLine = $blindCount->lines()->where('stock_item_id', $w['farinha']->id)->firstOrFail();
    $blindComponent->call('confirmExpected', $blindLine->id);
    expect($blindLine->fresh()->counted)->toBeNull();
});

test('Recipe adicao rapida inline, custo multi-filial e copia em lote pulam produto com track_stock', function () {
    $w = b3World();
    app()->instance('current.company', $w['company']);

    // Custo diferente por filial: Filial A = 0.04/g, Filial B = 0.06/g
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['queijo']->id,
        'quantity' => 1000,
        'avg_cost' => 0.04,
    ]);
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchB']->id,
        'stock_item_id' => $w['queijo']->id,
        'quantity' => 1000,
        'avg_cost' => 0.06,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Recipe::class, ['product' => $w['pizza1']])
        ->set('quick_stock_item_id', $w['queijo']->id)
        ->set('quick_quantity', '200')
        ->call('quickAddLine')
        ->assertHasNoErrors()
        ->assertDispatched('recipe-quick-added')
        ->set('costBranchId', $w['branchA']->id)
        ->assertSee('R$ 8,00')
        ->set('costBranchId', $w['branchB']->id)
        ->assertSee('R$ 12,00')
        ->set('batchTargetProductIds', [$w['pizza2']->id, $w['bebida']->id])
        ->call('applyBatchCopy')
        ->assertDispatched('modal-close', name: 'batch-copy-recipe');

    // Pizza Calabresa recebeu a linha; Bebida com track_stock foi ignorada
    expect(RecipeLine::withoutGlobalScopes()->where('product_id', $w['pizza2']->id)->count())->toBe(1)
        ->and(RecipeLine::withoutGlobalScopes()->where('product_id', $w['bebida']->id)->count())->toBe(0);
});

test('Suppliers busca dados cadastrais via CnpjLookupInterface', function () {
    $w = b3World();
    app()->instance('current.company', $w['company']);

    $mock = Mockery::mock(CnpjLookupInterface::class);
    $mock->shouldReceive('find')
        ->once()
        ->with('12345678000195')
        ->andReturn([
            'name' => 'Distribuidora Paulista LTDA',
            'email' => 'compras@paulista.com.br',
            'street' => 'Av. Paulista',
            'number' => '1000',
            'complement' => null,
            'neighborhood' => 'Bela Vista',
            'city' => 'São Paulo',
            'state' => 'SP',
            'zip' => '01310100',
            'status' => 'ATIVA',
        ]);
    app()->instance(CnpjLookupInterface::class, $mock);

    Livewire::actingAs($w['admin'])
        ->test(Suppliers::class)
        ->call('openCreate')
        ->set('form_document', '12.345.678/0001-95')
        ->call('lookupCnpj')
        ->assertSet('form_name', 'Distribuidora Paulista LTDA')
        ->assertSet('form_email', 'compras@paulista.com.br');
});
