<?php

use App\Jobs\SyncOrderSuppliesJob;
use App\Livewire\Admin\Products\Recipe;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\RecipeLine;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Supply\StockEntryService;
use App\Services\Supply\SupplyStockService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function auditWorld(string $slug = 'audit'): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);

    $company = Company::create([
        'name' => "Empresa {$slug}",
        'slug' => $slug.'-'.uniqid(),
        'order_prefix' => 'AUD',
        'active' => true,
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'active' => true,
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Lanches',
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'X-Burger',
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

    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Cliente',
        'phone' => '41999990001',
    ]);

    $cheese = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Queijo',
        'kind' => 'ingredient',
        'unit' => 'g',
        'active' => true,
    ]);

    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'stock_item_id' => $cheese->id,
        'quantity' => 1000,
        'avg_cost' => 0.05,
    ]);

    return compact('company', 'branch', 'category', 'product', 'customer', 'cheese');
}

it('despacha SyncOrderSuppliesJob em deductQuantity mesmo quando produto não tem track_stock', function () {
    Queue::fake();
    $w = auditWorld();

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'customer_id' => $w['customer']->id,
        'subtotal' => 30,
        'total' => 30,
        'status' => 'pending',
        'payment_method' => 'cash',
        'order_type' => 'pdv',
        'is_open_tab' => true,
    ]);

    app(StockService::class)->deductQuantity($order, $w['product']->id, 1);

    Queue::assertPushed(SyncOrderSuppliesJob::class, fn ($job) => $job->orderId === $order->id);
});

it('soma receita do produto com adicional multiplicado por qty e aplica override específico do produto', function () {
    $w = auditWorld();

    // Produto base usa 50g de queijo
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => $w['product']->id,
        'product_option_id' => null,
        'stock_item_id' => $w['cheese']->id,
        'quantity' => 50,
        'context' => 'always',
    ]);

    $group = ProductOptionGroup::create([
        'company_id' => $w['company']->id,
        'name' => 'Adicionais',
        'min_qty' => 0,
        'total_qty' => 5,
    ]);
    $extraCheese = ProductOption::create([
        'product_option_group_id' => $group->id,
        'name' => 'Queijo extra',
        'additional_price' => 4,
    ]);

    // Regra geral da opção = 20g; regra específica neste produto = 30g (deve sobrescrever a geral)
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => null,
        'product_option_id' => $extraCheese->id,
        'stock_item_id' => $w['cheese']->id,
        'quantity' => 20,
        'context' => 'always',
    ]);
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => $w['product']->id,
        'product_option_id' => $extraCheese->id,
        'stock_item_id' => $w['cheese']->id,
        'quantity' => 30,
        'context' => 'always',
    ]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'customer_id' => $w['customer']->id,
        'subtotal' => 38,
        'total' => 38,
        'status' => 'paid',
        'payment_method' => 'pix',
        'order_type' => 'delivery',
    ]);

    $item = OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $w['product']->id,
        'product_name' => 'X-Burger',
        'quantity' => 2,
        'unit_price' => 38,
        'subtotal' => 76,
        'options' => [
            $group->id => [
                'id' => $group->id,
                'selections' => [
                    $extraCheese->id => ['id' => $extraCheese->id, 'qty' => 2],
                ],
            ],
        ],
    ]);

    $service = app(SupplyStockService::class);
    $service->sync($order);

    // Por unidade: 50g (produto) + 30g * 2 (opção) = 110g. Em 2 unidades = 220g → 1000 - 220 = 780g
    $saldo = (float) BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)
        ->where('stock_item_id', $w['cheese']->id)
        ->value('quantity');
    expect($saldo)->toBe(780.0);

    // Alterar qty da opção de 2 para 1 deve atualizar a signature e devolver 60g (2 * 30g) → 840g
    $item->update([
        'options' => [
            $group->id => [
                'id' => $group->id,
                'selections' => [
                    $extraCheese->id => ['id' => $extraCheese->id, 'qty' => 1],
                ],
            ],
        ],
    ]);

    $service->sync($order->fresh());

    $saldoAfter = (float) BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)
        ->where('stock_item_id', $w['cheese']->id)
        ->value('quantity');
    expect($saldoAfter)->toBe(840.0);
});

it('retomar pausa manual não reativa produto bloqueado por falta de insumo', function () {
    $w = auditWorld();
    $user = User::factory()->create();

    $stockService = app(StockService::class);
    $stockService->pause($w['branch'], $w['product'], $user);
    $stockService->blockBySupply($w['branch']->id, $w['product']->id);

    // Retoma pausa manual enquanto supply_blocked_at ainda está ativo
    $stockService->resume($w['branch'], $w['product'], $user);

    $pivot = DB::table('branch_product')
        ->where('branch_id', $w['branch']->id)
        ->where('product_id', $w['product']->id)
        ->first();

    expect($pivot->paused_at)->toBeNull()
        ->and($pivot->supply_blocked_at)->not->toBeNull()
        ->and((bool) $pivot->available)->toBeFalse();
});

it('impede coexistência de ficha técnica com track_stock e isola insumos entre empresas na tela Recipe', function () {
    $this->seed(PermissionSeeder::class);
    $w = auditWorld('a');
    $other = auditWorld('b');

    $admin = User::factory()->create();
    $admin->companies()->attach($w['company'], ['role' => 'company_admin']);

    // Produto com ficha não pode ligar track_stock
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => $w['product']->id,
        'stock_item_id' => $w['cheese']->id,
        'quantity' => 50,
        'context' => 'always',
    ]);

    expect(fn () => app(StockService::class)->toggleTracking($w['branch'], $w['product'], true))
        ->toThrow(RuntimeException::class);

    // Produto com track_stock = true não aceita nova linha na tela Recipe
    RecipeLine::withoutGlobalScopes()->where('product_id', $w['product']->id)->delete();
    DB::table('branch_product')
        ->where('branch_id', $w['branch']->id)
        ->where('product_id', $w['product']->id)
        ->update(['track_stock' => true]);

    app()->instance('current.company', $w['company']);
    $this->actingAs($admin);

    Livewire::test(Recipe::class, ['product' => $w['product']])
        ->set('form_stock_item_id', $w['cheese']->id)
        ->set('form_quantity', '50')
        ->call('saveLine')
        ->assertHasErrors('form_stock_item_id');

    // Desativa track_stock e tenta salvar insumo de OUTRA empresa → 403
    DB::table('branch_product')
        ->where('branch_id', $w['branch']->id)
        ->where('product_id', $w['product']->id)
        ->update(['track_stock' => false]);

    Livewire::test(Recipe::class, ['product' => $w['product']])
        ->set('form_stock_item_id', $other['cheese']->id)
        ->set('form_quantity', '50')
        ->call('saveLine')
        ->assertForbidden();
});

it('cancelamento define supply_kept_on_cancel conforme status anterior (§6.6) e respeita escolha explícita', function () {
    $w = auditWorld();
    $admin = User::factory()->create();

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => $w['product']->id,
        'stock_item_id' => $w['cheese']->id,
        'quantity' => 100,
        'context' => 'always',
    ]);

    // 1. Pedido em preparing cancelado sem decisão explícita → mantém insumos (supply_kept_on_cancel = true)
    $preparing = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'customer_id' => $w['customer']->id,
        'subtotal' => 30,
        'total' => 30,
        'status' => 'preparing',
        'payment_method' => 'cash',
        'order_type' => 'delivery',
    ]);
    OrderItem::create([
        'order_id' => $preparing->id,
        'product_id' => $w['product']->id,
        'product_name' => 'X-Burger',
        'quantity' => 1,
        'unit_price' => 30,
        'subtotal' => 30,
    ]);

    app(SupplyStockService::class)->sync($preparing);
    app(OrderService::class)->cancelOrderAsAdmin($preparing, $admin->id, 'Cliente desistiu');

    $preparing->refresh();
    expect($preparing->supply_kept_on_cancel)->toBeTrue();
    app(SupplyStockService::class)->sync($preparing);

    $saldo1 = (float) BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)
        ->where('stock_item_id', $w['cheese']->id)
        ->value('quantity');
    expect($saldo1)->toBe(900.0); // 100g mantidos como perda

    // 2. Pedido em pending cancelado → devolve insumos (supply_kept_on_cancel = false)
    $pending = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'customer_id' => $w['customer']->id,
        'subtotal' => 30,
        'total' => 30,
        'status' => 'pending',
        'payment_method' => 'cash',
        'order_type' => 'delivery',
    ]);
    OrderItem::create([
        'order_id' => $pending->id,
        'product_id' => $w['product']->id,
        'product_name' => 'X-Burger',
        'quantity' => 1,
        'unit_price' => 30,
        'subtotal' => 30,
    ]);

    app(SupplyStockService::class)->sync($pending);
    app(OrderService::class)->cancelOrderAsAdmin($pending, $admin->id, 'Cancelado antes do preparo');

    $pending->refresh();
    expect($pending->supply_kept_on_cancel)->toBeFalse();
    app(SupplyStockService::class)->sync($pending);

    $saldo2 = (float) BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branch']->id)
        ->where('stock_item_id', $w['cheese']->id)
        ->value('quantity');
    expect($saldo2)->toBe(900.0); // devolvido integralmente
});

it('estorno de entrada de produto sem track_stock não cria StockMovement órfão', function () {
    $w = auditWorld();

    $entry = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'status' => 'posted',
        'entry_date' => today(),
    ]);
    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'product_id' => $w['product']->id,
        'quantity' => 5,
        'purchase_unit_factor' => 1,
        'unit_cost' => 10,
    ]);

    app(StockEntryService::class)->reverse($entry);

    expect($entry->fresh()->status)->toBe('reversed')
        ->and(StockMovement::withoutGlobalScopes()->where('product_id', $w['product']->id)->count())->toBe(0);
});
