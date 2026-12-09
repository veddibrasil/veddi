<?php

use App\Jobs\PauseProductsBySupplyJob;
use App\Jobs\SyncOrderSuppliesJob;
use App\Livewire\Admin\Products\Recipe;
use App\Livewire\Admin\Stock\CostReports;
use App\Livewire\Admin\Stock\Count;
use App\Livewire\Admin\Stock\Coverage;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\Losses;
use App\Livewire\Admin\Stock\Movements;
use App\Livewire\Admin\Stock\Settings;
use App\Livewire\Admin\Stock\ShoppingList;
use App\Livewire\Admin\Stock\Suppliers;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSupplyRule;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\StockCount;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Models\StockItemSupplier;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Sales\SalesNotifier;
use App\Services\Supply\StockEntryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function flowWorld(string $slug = 'flow'): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => "Empresa {$slug}",
        'slug' => $slug.'-'.uniqid(),
        'order_prefix' => 'FLW',
        'active' => true,
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'cnpj' => '11222333000181',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company, ['role' => 'company_admin']);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Lanches',
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Burger Fluxo',
        'price' => 30.00,
    ]);

    DB::table('branch_product')->insert([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'available' => true,
        'track_stock' => false,
        'quantity' => 0,
        'min_quantity' => 0,
    ]);

    $itemA = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Carne',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'active' => true,
    ]);

    $itemB = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Pão',
        'kind' => 'ingredient',
        'unit' => 'un',
        'purchase_unit_name' => 'pacote',
        'purchase_unit_factor' => 10,
        'active' => true,
    ]);

    return compact('company', 'branch', 'admin', 'product', 'itemA', 'itemB');
}

it('renderiza todas as telas do módulo de estoque geral sem erro de Blade/Flux', function () {
    $w = flowWorld();
    app()->instance('current.company', $w['company']);
    $this->actingAs($w['admin']);

    Livewire::test(Settings::class)->assertOk();
    Livewire::test(Suppliers::class)->assertOk();
    Livewire::test(Items::class)->assertOk();
    Livewire::test(Recipe::class, ['product' => $w['product']])->assertOk();
    Livewire::test(Coverage::class)->assertOk();
    Livewire::test(Entries::class)->assertOk();
    Livewire::test(Losses::class)->assertOk();
    Livewire::test(Movements::class)->assertOk();
    Livewire::test(ShoppingList::class)->assertOk();
    Livewire::test(CostReports::class)->assertOk();

    // Contagem com 2 itens ativos (sem pivot prévio): garante que o loop em count.blade.php não sobrescreve $counted
    Livewire::test(Count::class)
        ->set('new_branch_id', (string) $w['branch']->id)
        ->call('createCount')
        ->assertSet('countOpen', true)
        ->assertSee('Carne')
        ->assertSee('Pão');
});

it('contagem inicial inclui itens sem pivot, captura expected no momento do saveLine (§6.8) e grava unit_cost nulo', function () {
    $w = flowWorld();
    $other = flowWorld('other');
    app()->instance('current.company', $w['company']);
    $this->actingAs($w['admin']);

    // ItemA começa com 100g; ItemB não tem pivot ainda
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'stock_item_id' => $w['itemA']->id,
        'quantity' => 100,
        'avg_cost' => null,
    ]);

    $component = Livewire::test(Count::class)
        ->set('new_branch_id', (string) $w['branch']->id)
        ->call('createCount');

    $count = StockCount::withoutGlobalScopes()->where('company_id', $w['company']->id)->firstOrFail();
    $lineA = $count->lines()->where('stock_item_id', $w['itemA']->id)->firstOrFail();
    $lineB = $count->lines()->where('stock_item_id', $w['itemB']->id)->firstOrFail();

    // Venda acontece ANTES de o operador contar itemA (saldo cai de 100 para 80)
    BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)
        ->where('stock_item_id', $w['itemA']->id)
        ->update(['quantity' => 80]);

    // Operador conta 75g de itemA (esperado vivo = 80 → diff = -5) e 12 un de itemB (esperado = 0 → diff = +12)
    $component
        ->set("counted.{$lineA->id}", '75')
        ->call('saveLine', $lineA->id)
        ->set("counted.{$lineB->id}", '12')
        ->call('saveLine', $lineB->id);

    expect((float) $lineA->fresh()->expected)->toBe(80.0);

    // Outra venda acontece DEPOIS de contar itemA e ANTES de fechar (saldo cai de 80 para 70)
    BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)
        ->where('stock_item_id', $w['itemA']->id)
        ->update(['quantity' => 70]);

    $component->call('closeCount');

    // Saldo final de itemA = 70 + (-5) = 65g (venda no meio não virou diferença falsa!)
    $qtyA = (float) BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)->where('stock_item_id', $w['itemA']->id)->value('quantity');
    $qtyB = (float) BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)->where('stock_item_id', $w['itemB']->id)->value('quantity');

    expect($qtyA)->toBe(65.0)
        ->and($qtyB)->toBe(12.0);

    // unit_cost nulo quando não havia custo médio (nunca 0)
    $movA = StockItemMovement::withoutGlobalScopes()
        ->where('stock_count_id', $count->id)->where('stock_item_id', $w['itemA']->id)->firstOrFail();
    expect($movA->unit_cost)->toBeNull();

    // Cross-tenant openCount bloqueado com 404
    $otherCount = StockCount::withoutGlobalScopes()->create([
        'company_id' => $other['company']->id,
        'branch_id' => $other['branch']->id,
        'status' => 'open',
    ]);
    Livewire::test(Count::class)->call('openCount', $otherCount->id)->assertNotFound();
});

it('perda estornada não pode ser estornada duas vezes e grava unit_cost nulo sem custo médio', function () {
    Queue::fake();
    $w = flowWorld();
    app()->instance('current.company', $w['company']);
    $this->actingAs($w['admin']);

    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'stock_item_id' => $w['itemA']->id,
        'quantity' => 100,
        'avg_cost' => null,
    ]);

    $component = Livewire::test(Losses::class)
        ->set('form_branch_id', (string) $w['branch']->id)
        ->set('form_stock_item_id', $w['itemA']->id)
        ->set('form_quantity', '20')
        ->set('form_reason', 'Vencido')
        ->call('saveLoss');

    Queue::assertPushed(PauseProductsBySupplyJob::class);

    $loss = StockItemMovement::withoutGlobalScopes()
        ->where('company_id', $w['company']->id)
        ->where('type', StockItemMovement::TYPE_LOSS)
        ->firstOrFail();

    expect($loss->unit_cost)->toBeNull();

    // Estornar duas vezes só devolve uma vez (saldo volta a 100, nunca 120)
    $component->call('reverseLoss', $loss->id);
    $component->call('reverseLoss', $loss->id);

    $qty = (float) BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)->where('stock_item_id', $w['itemA']->id)->value('quantity');
    expect($qty)->toBe(100.0)
        ->and(StockItemMovement::withoutGlobalScopes()->where('type', StockItemMovement::TYPE_LOSS_REVERSAL)->count())->toBe(1);
});

it('PauseProductsBySupplyJob mantém produto bloqueado quando apenas um dos insumos zerados é reposto', function () {
    $w = flowWorld();

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'product_id' => $w['product']->id,
        'stock_item_id' => $w['itemA']->id, 'quantity' => 100, 'context' => 'always',
    ]);
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'product_id' => $w['product']->id,
        'stock_item_id' => $w['itemB']->id, 'quantity' => 1, 'context' => 'always',
    ]);

    // Item A zerado (0), Item B disponível (50) — ambos com pause_products_when_empty = true
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id,
        'stock_item_id' => $w['itemA']->id, 'quantity' => 0, 'pause_products_when_empty' => true,
    ]);
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id,
        'stock_item_id' => $w['itemB']->id, 'quantity' => 50, 'pause_products_when_empty' => true,
    ]);

    (new PauseProductsBySupplyJob($w['branch']->id, $w['company']->id))->handle(app(\App\Services\Order\StockService::class));

    $pivot = DB::table('branch_product')
        ->where('branch_id', $w['branch']->id)
        ->where('product_id', $w['product']->id)
        ->first();

    expect($pivot->supply_blocked_at)->not->toBeNull()
        ->and((bool) $pivot->available)->toBeFalse();
});

it('Entries bloqueia post com linha sem vínculo, salva vínculo StockItemSupplier e StockEntryService evita duplo post/reverse', function () {
    $w = flowWorld();
    app()->instance('current.company', $w['company']);
    $this->actingAs($w['admin']);

    $supplier = Supplier::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Distribuidora',
        'document' => '99888777000166',
    ]);

    $entry = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'supplier_id' => $supplier->id,
        'entry_date' => today(),
        'status' => 'draft',
        'source' => 'xml',
    ]);
    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => null,
        'product_id' => null,
        'supplier_code' => 'COD-99',
        'supplier_name' => 'Carne Especial',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'quantity' => 5,
        'unit_cost' => 30,
    ]);

    // Não deixa lançar com linha sem vínculo
    Livewire::test(Entries::class)->call('post', $entry->id);
    expect($entry->fresh()->status)->toBe('draft');

    // Editar, vincular ao itemA e salvar → grava StockItemSupplier
    Livewire::test(Entries::class)
        ->call('openEdit', $entry->id)
        ->set('lines.0.stock_item_id', $w['itemA']->id)
        ->call('saveDraft');

    expect(StockItemSupplier::withoutGlobalScopes()
        ->where('supplier_id', $supplier->id)
        ->where('supplier_code', 'COD-99')
        ->where('stock_item_id', $w['itemA']->id)
        ->exists())->toBeTrue();

    // Duplo post / duplo reverse no service é idempotente
    $service = app(StockEntryService::class);
    $service->post($entry->fresh());
    $service->post($entry->fresh());

    $qty = (float) BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)->where('stock_item_id', $w['itemA']->id)->value('quantity');
    expect($qty)->toBe(5000.0);

    $service->reverse($entry->fresh());
    $service->reverse($entry->fresh());

    $qtyAfter = (float) BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)->where('stock_item_id', $w['itemA']->id)->value('quantity');
    expect($qtyAfter)->toBe(0.0);
});

it('SalesNotifier alerta saldo negativo sem mínimo, ignora arquivados, e ShoppingList converte unidade de compra', function () {
    $w = flowWorld();
    app()->instance('current.company', $w['company']);
    $this->actingAs($w['admin']);

    // Item A negativo há 5 dias SEM min_quantity configurado
    $pivotA = BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'stock_item_id' => $w['itemA']->id,
        'quantity' => -2000,
        'min_quantity' => null,
        'par_quantity' => null,
    ]);
    DB::table('branch_stock_item')->where('id', $pivotA->id)->update(['updated_at' => now()->subDays(5)]);

    // Item B arquivado com saldo negativo não pode aparecer em alertas nem em ShoppingList
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'stock_item_id' => $w['itemB']->id,
        'quantity' => -5,
        'min_quantity' => 10,
    ]);
    $w['itemB']->delete();

    $notified = app(SalesNotifier::class)->stockLow($w['company']);
    expect($notified)->toBe(1)
        ->and(CompanyNotification::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('type', 'stock_negative')->count())->toBe(1);

    // ShoppingList converte 2000g / fator 1000 = 2 kg e ignora item arquivado
    $list = new ShoppingList;
    $groups = $list->supplyItems();
    $flat = $groups->flatten(1);
    expect($flat)->toHaveCount(1)
        ->and($flat->first()->item_id)->toBe($w['itemA']->id)
        ->and($flat->first()->needed_purchase)->toBe(2.0);

    // Normalização wa.me sem duplicar 55
    expect(ShoppingList::whatsappNumber('(41) 99999-1234'))->toBe('5541999991234')
        ->and(ShoppingList::whatsappNumber('+55 41 99999-1234'))->toBe('5541999991234');
});

it('Items remove receitas/regras ao arquivar e stock:reconcile-orders inclui comanda pending com itens', function () {
    Queue::fake();
    $w = flowWorld();
    app()->instance('current.company', $w['company']);
    $this->actingAs($w['admin']);

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'product_id' => $w['product']->id,
        'stock_item_id' => $w['itemA']->id, 'quantity' => 100, 'context' => 'always',
    ]);
    OrderSupplyRule::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'stock_item_id' => $w['itemA']->id,
        'quantity' => 1, 'context' => 'to_go',
    ]);

    Livewire::test(Items::class)->call('archive', $w['itemA']->id);

    expect(RecipeLine::withoutGlobalScopes()->where('stock_item_id', $w['itemA']->id)->exists())->toBeFalse()
        ->and(OrderSupplyRule::withoutGlobalScopes()->where('stock_item_id', $w['itemA']->id)->exists())->toBeFalse();

    // Comanda aberta (pending com item) deve ser enfileirada na reconciliação horária
    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'name' => 'Mesa 1', 'phone' => '41999990002',
    ]);
    $tab = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'customer_id' => $customer->id,
        'subtotal' => 30,
        'total' => 30,
        'status' => 'pending',
        'payment_method' => 'cash',
        'order_type' => 'pdv',
        'is_open_tab' => true,
    ]);
    OrderItem::create([
        'order_id' => $tab->id,
        'product_id' => $w['product']->id,
        'product_name' => $w['product']->name,
        'quantity' => 1,
        'unit_price' => 30,
        'subtotal' => 30,
    ]);

    $this->artisan('stock:reconcile-orders')->assertSuccessful();

    Queue::assertPushed(SyncOrderSuppliesJob::class, fn ($job) => $job->orderId === $tab->id);
});
