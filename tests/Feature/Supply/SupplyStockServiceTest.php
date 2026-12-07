<?php

use App\Enums\SupplyContext;
use App\Jobs\SyncOrderSuppliesJob;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSupplyLine;
use App\Models\OrderSupplyRule;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Services\Supply\SupplyStockService;
use App\Support\OrderSupplyContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

// ─── helpers ──────────────────────────────────────────────────────────────────

function supplyContext(): array
{
    $company = Company::create([
        'name' => 'Teste Estoque',
        'slug' => 'teste-estoque',
        'order_prefix' => 'TE',
        'active' => true,
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);

    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial A',
        'address' => 'Rua B, 2',
        'city' => 'SP',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Lanches',
        'active' => true,
        'sort_order' => 1,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'X-Burguer',
        'price' => 25.00,
        'active' => true,
        'sort_order' => 1,
    ]);

    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Cliente Teste',
        'phone' => '11999990001',
    ]);

    return compact('company', 'branch', 'product', 'customer');
}

function makeStockItem(Company $company, string $name = 'Pão', string $unit = 'un'): StockItem
{
    return StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => $name,
        'kind' => 'ingredient',
        'unit' => $unit,
        'active' => true,
    ]);
}

function makeBranchPivot(Branch $branch, StockItem $item, float $qty = 10.0): BranchStockItem
{
    return BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'stock_item_id' => $item->id,
        'quantity' => $qty,
        'avg_cost' => 1.50,
    ]);
}

function makeOrder(Company $company, Branch $branch, Customer $customer, array $attrs = []): Order
{
    $timestamps = array_intersect_key($attrs, array_flip(['created_at', 'updated_at']));
    $attrs = array_diff_key($attrs, $timestamps);

    $order = Order::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'order_number' => rand(1000, 9999),
        'status' => 'paid',
        'channel' => 'chat',
        'order_type' => 'delivery',
        'subtotal' => 25.00,
        'total' => 25.00,
    ], $attrs));

    if ($timestamps) {
        Order::withoutGlobalScopes()->where('id', $order->id)->update($timestamps);
        $order->refresh();
    }

    return $order;
}

function makeOrderItem(Order $order, Product $product, int $qty = 1): OrderItem
{
    return OrderItem::withoutGlobalScopes()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_name' => $product->name,
        'quantity' => $qty,
        'unit_price' => $product->price,
        'subtotal' => $product->price * $qty,
    ]);
}

// ─── testes ───────────────────────────────────────────────────────────────────

it('baixa o insumo da ficha técnica ao sincronizar pedido', function () {
    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'customer' => $customer] = $ctx;

    $item = makeStockItem($company);
    $pivot = makeBranchPivot($branch, $item, 10.0);

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $item->id,
        'quantity' => 2.0,
        'context' => 'always',
    ]);

    $order = makeOrder($company, $branch, $customer);
    makeOrderItem($order, $product, 1);

    app(SupplyStockService::class)->sync($order);

    $pivot->refresh();
    expect((float) $pivot->quantity)->toBe(8.0);

    $movement = StockItemMovement::withoutGlobalScopes()
        ->where('order_id', $order->id)
        ->where('type', StockItemMovement::TYPE_SALE)
        ->first();

    expect($movement)->not->toBeNull()
        ->and((float) $movement->quantity)->toBe(-2.0);
});

it('é idempotente: rodar sync duas vezes não muda o saldo', function () {
    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'customer' => $customer] = $ctx;

    $item = makeStockItem($company);
    $pivot = makeBranchPivot($branch, $item, 10.0);

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $item->id,
        'quantity' => 2.0,
        'context' => 'always',
    ]);

    $order = makeOrder($company, $branch, $customer);
    makeOrderItem($order, $product, 1);

    $service = app(SupplyStockService::class);
    $service->sync($order);
    $service->sync($order); // segunda vez

    $pivot->refresh();
    expect((float) $pivot->quantity)->toBe(8.0); // sem dobrar a baixa

    $count = StockItemMovement::withoutGlobalScopes()
        ->where('order_id', $order->id)
        ->where('type', StockItemMovement::TYPE_SALE)
        ->count();

    expect($count)->toBe(1);
});

it('devolve o insumo quando pedido é cancelado', function () {
    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'customer' => $customer] = $ctx;

    $item = makeStockItem($company);
    $pivot = makeBranchPivot($branch, $item, 10.0);

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $item->id,
        'quantity' => 2.0,
        'context' => 'always',
    ]);

    $order = makeOrder($company, $branch, $customer);
    makeOrderItem($order, $product, 1);

    $service = app(SupplyStockService::class);
    $service->sync($order); // baixa 2

    $pivot->refresh();
    expect((float) $pivot->quantity)->toBe(8.0);

    // Cancela o pedido
    $order->update(['status' => 'cancelled']);
    $service->sync($order->fresh()); // deve devolver

    $pivot->refresh();
    expect((float) $pivot->quantity)->toBe(10.0);
});

it('mantém o consumo quando supply_kept_on_cancel = true', function () {
    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'customer' => $customer] = $ctx;

    $item = makeStockItem($company);
    $pivot = makeBranchPivot($branch, $item, 10.0);

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $item->id,
        'quantity' => 2.0,
        'context' => 'always',
    ]);

    $order = makeOrder($company, $branch, $customer);
    makeOrderItem($order, $product, 1);

    $service = app(SupplyStockService::class);
    $service->sync($order);

    $pivot->refresh();
    expect((float) $pivot->quantity)->toBe(8.0);

    // Cancela com flag "já foi produzido"
    $order->update(['status' => 'cancelled', 'supply_kept_on_cancel' => true]);
    $service->sync($order->fresh());

    $pivot->refresh();
    expect((float) $pivot->quantity)->toBe(8.0); // sem devolução
});

it('não enfileira job quando estoque está desligado na empresa', function () {
    Queue::fake();

    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'customer' => $customer] = $ctx;

    // Desliga o módulo
    $company->update(['stock_module_enabled' => false]);
    app()->instance('current.company', $company->fresh());

    $item = makeStockItem($company);
    $pivot = makeBranchPivot($branch, $item, 10.0);

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $item->id,
        'quantity' => 2.0,
        'context' => 'always',
    ]);

    $order = makeOrder($company, $branch, $customer);
    makeOrderItem($order, $product, 1);

    app(SupplyStockService::class)->sync($order);

    // Estoque não mudou
    $pivot->refresh();
    expect((float) $pivot->quantity)->toBe(10.0);
});

it('não baixa insumo de pedido anterior à ativação do módulo', function () {
    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'customer' => $customer] = $ctx;

    // Ativação foi hoje mas o pedido é de ontem
    $company->update(['stock_module_enabled_at' => now()]);

    $item = makeStockItem($company);
    $pivot = makeBranchPivot($branch, $item, 10.0);

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $item->id,
        'quantity' => 2.0,
        'context' => 'always',
    ]);

    $order = makeOrder($company, $branch, $customer, ['created_at' => now()->subDay()]);
    makeOrderItem($order, $product, 1);

    app(SupplyStockService::class)->sync($order);

    $pivot->refresh();
    expect((float) $pivot->quantity)->toBe(10.0); // não baixou
});

it('isola dados entre empresas: sync da empresa A não afeta empresa B', function () {
    $ctxA = supplyContext();
    ['company' => $companyA, 'branch' => $branchA, 'product' => $productA, 'customer' => $customerA] = $ctxA;

    // Cria empresa B separada (precisa de slug único)
    $companyB = Company::create([
        'name' => 'Empresa B',
        'slug' => 'empresa-b-isolamento',
        'order_prefix' => 'EB',
        'active' => true,
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);

    $branchB = Branch::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'name' => 'Filial B',
        'address' => 'Rua C, 3',
        'city' => 'SP',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $itemA = makeStockItem($companyA, 'Pão A');
    $itemB = makeStockItem($companyB, 'Pão B');
    $pivotA = makeBranchPivot($branchA, $itemA, 10.0);
    $pivotB = makeBranchPivot($branchB, $itemB, 10.0);

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $companyA->id,
        'product_id' => $productA->id,
        'stock_item_id' => $itemA->id,
        'quantity' => 2.0,
        'context' => 'always',
    ]);

    $orderA = makeOrder($companyA, $branchA, $customerA);
    makeOrderItem($orderA, $productA, 1);

    // Sync da empresa A
    app(SupplyStockService::class)->sync($orderA);

    $pivotA->refresh();
    $pivotB->refresh();

    expect((float) $pivotA->quantity)->toBe(8.0); // A baixou
    expect((float) $pivotB->quantity)->toBe(10.0); // B intacto
});

it('aplica ficha de viagem (to_go) mas não de salão (dine_in) em pedido delivery', function () {
    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'customer' => $customer] = $ctx;

    $embalagem = makeStockItem($company, 'Embalagem', 'un');
    $copo = makeStockItem($company, 'Copo', 'un');

    makeBranchPivot($branch, $embalagem, 10.0);
    makeBranchPivot($branch, $copo, 10.0);

    // Embalagem: to_go; Copo: dine_in
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $embalagem->id,
        'quantity' => 1.0,
        'context' => 'to_go',
    ]);
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $copo->id,
        'quantity' => 1.0,
        'context' => 'dine_in',
    ]);

    $order = makeOrder($company, $branch, $customer, ['order_type' => 'delivery']);
    makeOrderItem($order, $product, 1);

    app(SupplyStockService::class)->sync($order);

    $embalagePivot = BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $branch->id)
        ->where('stock_item_id', $embalagem->id)
        ->first();

    $copoPivot = BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $branch->id)
        ->where('stock_item_id', $copo->id)
        ->first();

    expect((float) $embalagePivot->quantity)->toBe(9.0); // embalagem baixou
    expect((float) $copoPivot->quantity)->toBe(10.0); // copo não baixou
});

it('OrderSupplyContext retorna DineIn para comanda aberta', function () {
    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'customer' => $customer] = $ctx;

    $order = makeOrder($company, $branch, $customer, [
        'order_type' => 'pdv',
        'is_open_tab' => true,
        'table_label' => 'Mesa 5',
    ]);

    $context = OrderSupplyContext::for($order);

    expect($context)->toBe(SupplyContext::DineIn);
});

it('OrderSupplyContext retorna ToGo para pedido delivery do chat', function () {
    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'customer' => $customer] = $ctx;

    $order = makeOrder($company, $branch, $customer, [
        'channel' => 'chat',
        'order_type' => 'delivery',
    ]);

    expect(OrderSupplyContext::for($order))->toBe(SupplyContext::ToGo);
});

it('aplica regra de embalagem por pedido uma única vez', function () {
    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'customer' => $customer] = $ctx;

    $sacola = makeStockItem($company, 'Sacola', 'un');
    makeBranchPivot($branch, $sacola, 10.0);

    OrderSupplyRule::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => null,
        'stock_item_id' => $sacola->id,
        'quantity' => 1.0,
        'context' => 'to_go',
    ]);

    $order = makeOrder($company, $branch, $customer, ['order_type' => 'delivery']);
    makeOrderItem($order, $product, 1);

    $service = app(SupplyStockService::class);
    $service->sync($order);
    $service->sync($order->fresh()); // segunda vez não deve dobrar

    $pivot = BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $branch->id)
        ->where('stock_item_id', $sacola->id)
        ->first();

    expect((float) $pivot->quantity)->toBe(9.0);

    $lines = OrderSupplyLine::withoutGlobalScopes()
        ->where('order_id', $order->id)
        ->whereNull('order_item_id')
        ->count();

    expect($lines)->toBe(1);
});

it('SyncOrderSuppliesJob é enfileirado pelo StockService', function () {
    Queue::fake();

    $ctx = supplyContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'customer' => $customer] = $ctx;

    DB::table('branch_product')->insert([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'quantity' => 5,
        'available' => true,
        'track_stock' => true,
    ]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'order_number' => 9001,
        'status' => 'paid',
        'channel' => 'chat',
        'order_type' => 'delivery',
        'subtotal' => 25.00,
        'total' => 25.00,
    ]);

    $item = OrderItem::withoutGlobalScopes()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_name' => $product->name,
        'quantity' => 1,
        'unit_price' => 25.00,
        'subtotal' => 25.00,
    ]);

    $service = app(\App\Services\Order\StockService::class);
    $service->deductForOrder($order->load('items.product'));

    Queue::assertPushed(SyncOrderSuppliesJob::class, fn ($job) => $job->orderId === $order->id);
});
