<?php

use App\Livewire\Admin\Stock\CostReports;
use App\Livewire\Admin\Stock\Count;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Index as StockIndex;
use App\Livewire\Admin\Stock\Losses;
use App\Livewire\Admin\Stock\Movements;
use App\Livewire\Admin\Stock\ShoppingList;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\Role;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Company\SetupProgress;
use App\Services\Company\UserPermissionService;
use App\Services\SuperAdmin\CompanyCommercialInsights;
use App\Services\Supply\StockCostReport;
use App\Services\Supply\StockTransferService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function phase4World(): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Phase4 Co '.uniqid(),
        'slug' => 'p4-co-'.uniqid(),
        'order_prefix' => 'P4C',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDays(5),
    ]);

    $branchA = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'active' => true,
    ]);

    $branchB = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Norte',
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

    $resaleProduct = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Água Mineral 500ml',
        'price' => 5.00,
        'active' => true,
    ]);

    DB::table('branch_product')->insert([
        'branch_id' => $branchA->id,
        'product_id' => $resaleProduct->id,
        'available' => true,
        'track_stock' => true,
        'quantity' => 10,
        'min_quantity' => 3,
    ]);

    $supplier = Supplier::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Atacadão Teste',
        'phone' => '11999998888',
    ]);

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Queijo Mussarela',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'default_supplier_id' => $supplier->id,
        'active' => true,
    ]);

    return compact('company', 'branchA', 'branchB', 'admin', 'resaleProduct', 'supplier', 'item');
}

test('StockTransferService transfere atomicamente entre filiais, recalcula custo médio e impacta CMV', function () {
    $w = phase4World();

    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 2000,
        'avg_cost' => 0.04, // R$ 40/kg
    ]);

    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchB']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 1000,
        'avg_cost' => 0.06, // R$ 60/kg
    ]);

    // Contagem de abertura na filial A (2000g @ 0.04 = R$ 80)
    $openCount = StockCount::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'status' => 'closed',
        'closed_at' => now()->subHours(2),
    ]);
    StockItemMovement::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'stock_count_id' => $openCount->id,
        'type' => StockItemMovement::TYPE_COUNT,
        'quantity' => 0,
        'quantity_after' => 2000,
        'unit_cost' => 0.04,
        'created_at' => now()->subHours(2),
    ]);

    $ref = app(StockTransferService::class)->transfer(
        $w['company']->id,
        $w['branchA']->id,
        $w['branchB']->id,
        [['stock_item_id' => $w['item']->id, 'quantity' => 1000]],
        $w['admin']->id,
        'Reposição filial norte',
    );

    expect($ref)->toStartWith('TRF-');

    $pivotA = BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branchA']->id)
        ->where('stock_item_id', $w['item']->id)
        ->first();
    $pivotB = BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branchB']->id)
        ->where('stock_item_id', $w['item']->id)
        ->first();

    // Origem: 2000 - 1000 = 1000, avg_cost mantido em 0.04
    expect((float) $pivotA->quantity)->toBe(1000.0)
        ->and((float) $pivotA->avg_cost)->toBe(0.04);

    // Destino: 1000 @ 0.06 + 1000 @ 0.04 = 2000 @ 0.05
    expect((float) $pivotB->quantity)->toBe(2000.0)
        ->and(round((float) $pivotB->avg_cost, 4))->toBe(0.05);

    // Contagem de fechamento na filial A (1000g @ 0.04 = R$ 40)
    $closeCount = StockCount::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'status' => 'closed',
        'closed_at' => now(),
    ]);
    StockItemMovement::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'stock_count_id' => $closeCount->id,
        'type' => StockItemMovement::TYPE_COUNT,
        'quantity' => 0,
        'quantity_after' => 1000,
        'unit_cost' => 0.04,
        'created_at' => now()->addSecond(),
    ]);

    // CMV real na filial A: abertura (80) + transferência saída (-40) - fechamento (40) = 0,00 (sem perda fantasma!)
    $report = app(StockCostReport::class)->build(
        $w['company']->id,
        $w['branchA']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    $row = $report['comparison']->first();
    expect($row)->not->toBeNull()
        ->and(round((float) $row['real'], 2))->toBe(0.0);
});

test('ShoppingList cria rascunhos separados por filial e respeita quantidade 0 para pular item', function () {
    $w = phase4World();
    app()->instance('current.company', $w['company']);

    // Item abaixo do mínimo nas duas filiais
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 500,
        'min_quantity' => 1000,
        'par_quantity' => 3000,
    ]);
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchB']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 200,
        'min_quantity' => 1000,
        'par_quantity' => 2000,
    ]);

    // Produto de revenda com min_quantity = 0 e saldo 0 NÃO deve aparecer como "Precisa: 0 un"
    DB::table('branch_product')->where('branch_id', $w['branchA']->id)->update([
        'quantity' => 0,
        'min_quantity' => 0,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(ShoppingList::class)
        ->assertDontSee($w['resaleProduct']->name)
        ->call('createDraftEntry', $w['supplier']->id);

    $drafts = StockEntry::withoutGlobalScopes()
        ->where('company_id', $w['company']->id)
        ->where('status', 'draft')
        ->get();

    expect($drafts)->toHaveCount(2)
        ->and($drafts->pluck('branch_id')->sort()->values()->all())
        ->toBe([$w['branchA']->id, $w['branchB']->id]);
});

test('Entries e Count abrem visualização read-only de registros lançados/fechados', function () {
    $w = phase4World();
    app()->instance('current.company', $w['company']);

    $entry = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'supplier_id' => $w['supplier']->id,
        'entry_date' => now()->toDateString(),
        'reference_number' => 'NF-9988',
        'status' => 'posted',
        'total' => 80.00,
        'created_by' => $w['admin']->id,
    ]);
    StockEntryLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'stock_entry_id' => $entry->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 2,
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'unit_cost' => 40.00,
        'total_cost' => 80.00,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openView', $entry->id)
        ->assertSet('showViewModal', true)
        ->assertSee('NF-9988')
        ->assertSee('Queijo Mussarela');

    $count = StockCount::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'status' => 'closed',
        'closed_at' => now(),
    ]);
    StockCountLine::create([
        'stock_count_id' => $count->id,
        'stock_item_id' => $w['item']->id,
        'expected' => 1000,
        'counted' => 950,
        'counted_at' => now(),
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Count::class)
        ->call('openView', $count->id)
        ->assertSet('showViewModal', true)
        ->assertSee('Queijo Mussarela')
        ->assertSee('950 g');
});

test('perda de produto de revenda em Losses debita branch_product e aparece no histórico em Stock/Index', function () {
    $w = phase4World();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Losses::class)
        ->call('openForm')
        ->set('form_target_type', 'resale')
        ->set('form_branch_id', (string) $w['branchA']->id)
        ->set('form_product_id', $w['resaleProduct']->id)
        ->set('form_quantity', '2')
        ->set('form_reason', 'Quebrado / derramado')
        ->set('form_notes', 'Garrafa caiu no estoque')
        ->call('saveLoss')
        ->assertHasNoErrors();

    $qty = DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['resaleProduct']->id)
        ->value('quantity');

    expect((int) $qty)->toBe(8);

    Livewire::actingAs($w['admin'])
        ->test(StockIndex::class)
        ->call('openHistoryModal', $w['resaleProduct']->id, $w['branchA']->id)
        ->assertSet('showHistoryModal', true)
        ->assertSee('Perda (Quebrado / derramado)');
});

test('exportações CSV em Movements, Losses e CostReports geram download sem erros', function () {
    $w = phase4World();
    app()->instance('current.company', $w['company']);

    StockItemMovement::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'type' => StockItemMovement::TYPE_LOSS,
        'quantity' => -100,
        'quantity_after' => -100,
        'unit_cost' => 0.04,
        'reason' => '=Vencido',
        'user_id' => $w['admin']->id,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Movements::class)
        ->call('exportCsv')
        ->assertFileDownloaded('extrato-estoque.csv');

    Livewire::actingAs($w['admin'])
        ->test(Losses::class)
        ->call('exportCsv')
        ->assertFileDownloaded('perdas-estoque.csv');

    Livewire::actingAs($w['admin'])
        ->test(CostReports::class)
        ->call('exportCsv')
        ->assertFileDownloaded();
});

test('papel customizado só com permissão de estoque recebe home route de estoque e SetupProgress inclui passo estoque', function () {
    $w = phase4World();

    $role = Role::create([
        'company_id' => $w['company']->id,
        'name' => 'Estoquista',
        'slug' => 'estoquista',
        'is_system' => false,
    ]);

    $perm = Permission::where('name', 'supplies.view')->firstOrFail();
    $role->permissions()->sync([$perm->id]);

    $user = User::factory()->create();
    $user->companies()->attach($w['company']->id, ['role' => $role->slug]);
    UserPermissionService::assignRolePermissions($user, $w['company'], $role->slug);

    app()->instance('current.company', $w['company']);
    expect($user->homeRouteName())->toBe('admin.stock.index');

    $steps = app(SetupProgress::class)->steps($w['company']);
    expect(array_keys($steps))->toContain('estoque');
});

test('CompanyCommercialInsights retorna métricas de adoção do Estoque Geral', function () {
    $w = phase4World();

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => $w['resaleProduct']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 50,
        'context' => 'always',
    ]);

    $insights = app(CompanyCommercialInsights::class)->forCompany($w['company']);

    expect($insights['usage']['stock_items'])->toBe(1)
        ->and($insights['usage']['stock_recipe_products'])->toBe(1)
        ->and($insights['usage']['stock_entries'])->toBe(0)
        ->and($insights['usage']['stock_counts'])->toBe(0);
});
