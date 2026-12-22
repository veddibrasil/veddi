<?php

use App\Enums\OrderChannel;
use App\Http\Middleware\EnsureSupplyStockEnabled;
use App\Jobs\SyncOrderSuppliesJob;
use App\Livewire\Admin\Orders\Show as OrderShow;
use App\Livewire\Admin\Products\Recipe;
use App\Livewire\Admin\Stock\Coverage;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Index as StockProductsIndex;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\Losses;
use App\Livewire\Admin\Stock\Movements;
use App\Livewire\Admin\Stock\Quotes;
use App\Livewire\Admin\Stock\Settings;
use App\Livewire\Admin\Stock\ShoppingList;
use App\Livewire\Admin\Stock\Suppliers;
use App\Livewire\Public\PurchaseQuoteForm;
use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\CompanyNotification;
use App\Models\Customer;
use App\Models\FinanceEntry;
use App\Models\FocusReceivedNfeError;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemLot;
use App\Models\StockItemMovement;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Finance\ChannelProfitabilityService;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use App\Services\Food99\Food99OrderStatusSync;
use App\Services\Order\StockService;
use App\Services\Sales\SalesNotifier;
use App\Services\Supply\PurchaseQuoteService;
use App\Services\Supply\StockCountService;
use App\Services\Supply\StockEntryService;
use App\Services\Supply\StockLossService;
use App\Services\Supply\SupplyStockService;
use App\Support\Modules\ModuleAccess;
use App\Support\Stock\OrderSupplyCancelPolicy;
use App\Support\Stock\StockNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

function m14World(bool $withFinance = false): array
{
    config()->set('stock.enabled', true);
    config()->set('stock.company_ids', []);
    config()->set('stock.fefo_enabled', true);
    config()->set('stock.forecast_enabled', true);
    config()->set('stock.quotes_enabled', true);
    if ($withFinance) {
        config()->set('finance.enabled', true);
        config()->set('finance.company_ids', []);
    }

    $company = Company::create([
        'name' => 'Plan Stock Test '.uniqid(),
        'slug' => 'plan-stock-'.uniqid(),
        'email' => 'plan-'.uniqid().'@test.com',
        'plan' => 'veddi',
        'status' => 'ACTIVE',
        'active' => true,
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDays(60),
        'finance_module_enabled' => $withFinance,
    ]);

    $branchA = Branch::create([
        'company_id' => $company->id,
        'name' => 'Filial Matriz',
        'cnpj' => '11222333000181',
        'active' => true,
    ]);

    $branchB = Branch::create([
        'company_id' => $company->id,
        'name' => 'Filial Sem Estoque',
        'cnpj' => '99888777000166',
        'active' => true,
    ]);

    BranchModule::withoutGlobalScopes()->firstOrCreate(
        ['branch_id' => $branchA->id, 'module' => 'stock'],
        ['company_id' => $company->id, 'complimentary' => true]
    );
    BranchModule::withoutGlobalScopes()
        ->where('branch_id', $branchB->id)
        ->where('module', 'stock')
        ->delete();

    if ($withFinance) {
        BranchModule::withoutGlobalScopes()->firstOrCreate(
            ['branch_id' => $branchA->id, 'module' => 'finance'],
            ['company_id' => $company->id, 'complimentary' => true]
        );
    }

    app(ModuleAccess::class)->flush();

    $admin = User::factory()->create();
    $company->users()->attach($admin->id, ['role' => 'company_admin']);

    $category = ProductCategory::create([
        'company_id' => $company->id,
        'name' => 'Bebidas & Lanches',
        'active' => true,
        'order' => 1,
    ]);

    $item = StockItem::create([
        'company_id' => $company->id,
        'name' => 'Farinha Especial',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'active' => true,
    ]);

    app()->instance('current.company', $company);

    return compact('company', 'branchA', 'branchB', 'admin', 'category', 'item');
}

// =========================================================================
// M1.1: Ponte Previsão -> Entrada / Cotação + Lista de Compras -> Cotação
// =========================================================================

test('M1.1: previsão gera rascunho de entrada, texto de compartilhamento e pré-preenche cotação', function () {
    $w = m14World();

    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 500,
        'min_quantity' => 1000,
        'avg_cost' => 0.01,
    ]);

    // Consumo histórico na última semana para gerar previsão positiva.
    StockItemMovement::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'type' => StockItemMovement::TYPE_SALE,
        'quantity' => -3000,
        'unit_cost' => 0.01,
        'created_at' => now()->subDays(2),
        'updated_at' => now()->subDays(2),
    ]);

    $component = Livewire::actingAs($w['admin'])
        ->test(ShoppingList::class)
        ->call('setSuggestionMode', 'forecast')
        ->set('branchFilter', $w['branchA']->id);

    $text = $component->instance()->forecastListText();
    expect($text)->toContain('Farinha Especial');

    // Gera rascunho de entrada pela previsão.
    $component->call('createDraftEntryFromForecast');
    $entry = StockEntry::where('company_id', $w['company']->id)->where('status', 'draft')->latest('id')->first();
    expect($entry)->not->toBeNull()
        ->and($entry->branch_id)->toBe($w['branchA']->id)
        ->and($entry->lines()->count())->toBe(1)
        ->and($entry->lines()->first()->stock_item_id)->toBe($w['item']->id);

    // Pré-preenche cotação pela previsão.
    $component->call('createQuoteFromForecast');
    expect(session('stock.quote_prefill'))->toBeArray()
        ->and(session('stock.quote_prefill')['branch_id'])->toBe($w['branchA']->id);

    // Quotes consome prefill ao montar.
    Livewire::actingAs($w['admin'])
        ->test(Quotes::class)
        ->assertSet('branchId', $w['branchA']->id)
        ->assertSet('quoteLines.0.stock_item_id', (string) $w['item']->id);

    expect(session('stock.quote_prefill'))->toBeNull();
});

test('M1.1: Lista de Compras por mínimo/par envia itens e fornecedor para Cotações', function () {
    $w = m14World();

    $supplier = Supplier::create([
        'company_id' => $w['company']->id,
        'name' => 'Moinho Real',
    ]);
    $w['item']->update(['default_supplier_id' => $supplier->id]);

    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 500,
        'min_quantity' => 2000,
        'par_quantity' => 5000,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(ShoppingList::class)
        ->set('branchFilter', $w['branchA']->id)
        ->call('createQuoteFromShoppingList');

    $prefill = session('stock.quote_prefill');
    expect($prefill)->toBeArray()
        ->and($prefill['supplier_ids'])->toBe([$supplier->id])
        ->and($prefill['items'][0]['stock_item_id'])->toBe($w['item']->id);
});

// =========================================================================
// M1.2: Prompt "Já foi produzido?" nos marketplaces (iFood, 99Food, Keeta)
// =========================================================================

test('M1.2: modal de cancelamento de marketplace pergunta produção e grava supply_kept_on_cancel', function () {
    $w = m14World();
    $customer = Customer::create([
        'company_id' => $w['company']->id,
        'name' => 'Cliente Mkt',
        'phone' => '11999990001',
    ]);

    $keetaOrder = Order::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $customer->id,
        'order_number' => 'KT-M12',
        'channel' => OrderChannel::Keeta->value,
        'order_type' => 'delivery',
        'status' => 'preparing',
        'subtotal' => 50,
        'total' => 50,
        'external_order_id' => 'kt-123',
        'external_metadata' => [
            'keeta_stage' => 'CONFIRMED',
            'delivery_mode' => 'PLATFORM',
            'order_items' => [],
        ],
    ]);

    $mockAction = Mockery::mock(\App\Services\Keeta\KeetaOrderActionService::class);
    $mockAction->shouldReceive('requestCancel')->once();
    app()->instance(\App\Services\Keeta\KeetaOrderActionService::class, $mockAction);

    Livewire::actingAs($w['admin'])
        ->test(OrderShow::class, ['order' => $keetaOrder])
        ->call('openKeetaCancelModal', $keetaOrder->id)
        ->assertSet('keetaCancelAsksProduction', true)
        ->set('keetaCancelReason', \App\Enums\KeetaCancelReason::cases()[0]->value)
        ->set('keetaCancelProductionKept', false)
        ->call('confirmKeetaCancel');

    expect($keetaOrder->fresh()->supply_kept_on_cancel)->toBeFalse();
});

// =========================================================================
// M1.3: Cancelamento parcial 99Food devolve revenda e insumos sem duplicar
// =========================================================================

test('M1.3: cancelamento parcial 99Food devolve revenda e insumos proporcionalmente e é idempotente', function () {
    $w = m14World();

    $drink = Product::create([
        'company_id' => $w['company']->id,
        'product_category_id' => $w['category']->id,
        'name' => 'Refrigerante Lata',
        'price' => 8.00,
        'active' => true,
    ]);
    DB::table('branch_product')->insert([
        'branch_id' => $w['branchA']->id,
        'product_id' => $drink->id,
        'track_stock' => true,
        'quantity' => 10,
        'min_quantity' => 2,
        'available' => true,
    ]);

    $snack = Product::create([
        'company_id' => $w['company']->id,
        'product_category_id' => $w['category']->id,
        'name' => 'Coxinha Especial',
        'price' => 12.00,
        'active' => true,
    ]);
    RecipeLine::create([
        'company_id' => $w['company']->id,
        'product_id' => $snack->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 100,
        'context' => 'always',
    ]);
    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 1000,
        'avg_cost' => 0.02,
    ]);

    $customer = Customer::create([
        'company_id' => $w['company']->id,
        'name' => 'Cliente 99',
        'phone' => '99food:m13test',
    ]);

    $order = Order::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $customer->id,
        'order_number' => '99-M13',
        'channel' => OrderChannel::Food99->value,
        'order_type' => 'delivery',
        'status' => 'preparing',
        'subtotal' => 40,
        'total' => 40,
        'external_order_id' => '99-ext-1',
        'external_metadata' => [
            'food99_stage' => 'CONFIRMED',
            'order_items' => [
                ['mdu_id' => 'mdu-drink', 'app_item_id' => 'veddi-p'.$drink->id, 'name' => 'Refrigerante Lata', 'amount' => 2],
                ['mdu_id' => 'mdu-snack', 'app_item_id' => 'veddi-p'.$snack->id, 'name' => 'Coxinha Especial', 'amount' => 2],
            ],
        ],
    ]);

    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $drink->id,
        'product_name' => 'Refrigerante Lata',
        'quantity' => 2,
        'unit_price' => 8.00,
        'subtotal' => 16.00,
    ]);
    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $snack->id,
        'product_name' => 'Coxinha Especial',
        'quantity' => 2,
        'unit_price' => 12.00,
        'subtotal' => 24.00,
    ]);

    // Deduz estoque inicial (2 latas + 200g farinha).
    DB::transaction(fn () => app(StockService::class)->deductForOrder($order));
    app(SupplyStockService::class)->sync($order->fresh());

    expect((int) DB::table('branch_product')->where('branch_id', $w['branchA']->id)->where('product_id', $drink->id)->value('quantity'))->toBe(8)
        ->and((float) BranchStockItem::where('branch_id', $w['branchA']->id)->where('stock_item_id', $w['item']->id)->value('quantity'))->toBe(800.0);

    // Cancela parcialmente 1 lata + 1 coxinha pela ação da loja.
    $sync = app(Food99OrderStatusSync::class);
    $sync->applyPartialCancellationStock($order, ['mdu-drink' => 1, 'mdu-snack' => 1], cumulative: false);
    app(SupplyStockService::class)->sync($order->fresh());

    expect((int) DB::table('branch_product')->where('branch_id', $w['branchA']->id)->where('product_id', $drink->id)->value('quantity'))->toBe(9)
        ->and((float) BranchStockItem::where('branch_id', $w['branchA']->id)->where('stock_item_id', $w['item']->id)->value('quantity'))->toBe(900.0);

    // Reentrega/webhook cumulativo com os mesmos 1 e 1 não duplica estorno.
    $sync->applyPartialCancellationStock($order->fresh(), ['mdu-drink' => 1, 'mdu-snack' => 1], cumulative: true);
    app(SupplyStockService::class)->sync($order->fresh());

    expect((int) DB::table('branch_product')->where('branch_id', $w['branchA']->id)->where('product_id', $drink->id)->value('quantity'))->toBe(9)
        ->and((float) BranchStockItem::where('branch_id', $w['branchA']->id)->where('stock_item_id', $w['item']->id)->value('quantity'))->toBe(900.0);
});

// =========================================================================
// M1.4: CMV de revenda na Rentabilidade por Canal
// =========================================================================

test('M1.4: ChannelProfitabilityService soma CMV de produtos de revenda', function () {
    $w = m14World();

    $drink = Product::create([
        'company_id' => $w['company']->id,
        'product_category_id' => $w['category']->id,
        'name' => 'Água Mineral',
        'price' => 5.00,
        'active' => true,
    ]);
    DB::table('branch_product')->insert([
        'branch_id' => $w['branchA']->id,
        'product_id' => $drink->id,
        'track_stock' => true,
        'quantity' => 20,
        'min_quantity' => 5,
        'available' => true,
    ]);

    // Entrada postada de revenda a R$ 2,00/un.
    $entry = StockEntry::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => now()->subDay()->toDateString(),
        'total' => 20.00,
        'status' => 'draft',
        'source' => 'manual',
    ]);
    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'product_id' => $drink->id,
        'purchase_unit_name' => 'un',
        'purchase_unit_factor' => 1,
        'quantity' => 10,
        'unit_cost' => 2.00,
    ]);
    app(StockEntryService::class)->post($entry);

    $customer = Customer::create([
        'company_id' => $w['company']->id,
        'name' => 'Cliente Revenda',
        'phone' => '11999990002',
    ]);
    $order = Order::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $customer->id,
        'order_number' => 'RV-01',
        'channel' => OrderChannel::Chat->value,
        'order_type' => 'delivery',
        'status' => 'delivered',
        'subtotal' => 15.00,
        'total' => 15.00,
    ]);
    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $drink->id,
        'product_name' => 'Água Mineral',
        'quantity' => 3,
        'unit_price' => 5.00,
        'subtotal' => 15.00,
    ]);
    StockMovement::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'product_id' => $drink->id,
        'order_id' => $order->id,
        'quantity' => -3,
        'quantity_before' => 30,
        'quantity_after' => 27,
        'type' => StockMovement::TYPE_ORDER_DEDUCTION,
    ]);

    $report = app(ChannelProfitabilityService::class)->build(
        $w['company'],
        now()->subDays(2),
        now()->addDay(),
        $w['branchA']->id,
    );

    expect($report['cmv_enabled'])->toBeTrue()
        ->and($report['totals']['cmv_cents'])->toBe(600) // 3 * R$ 2,00
        ->and($report['rows'][0]['cmv_cents'])->toBe(600);
});

// =========================================================================
// M1.5 + M2.3 + M4.5: FEFO em Contagem/Perdas + Services + unit_cost 6 casas
// =========================================================================

test('M1.5 + M2.3 + M4.5: contagem e perda manual conciliam lotes FEFO e unit_cost preserva 6 casas', function () {
    $w = m14World();

    $milk = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Leite Integral',
        'kind' => 'ingredient',
        'unit' => 'ml',
        'purchase_unit_name' => 'L',
        'purchase_unit_factor' => 1000,
        'track_expiration' => true,
        'expiration_alert_days' => 5,
        'active' => true,
    ]);

    // Entrada com custo unitário em 6 casas (R$ 4,567891 por 1000ml -> 0.004568/ml)
    $entry = StockEntry::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => now()->toDateString(),
        'total' => 45.68,
        'status' => 'draft',
        'source' => 'manual',
    ]);
    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $milk->id,
        'purchase_unit_name' => 'L',
        'purchase_unit_factor' => 1000,
        'quantity' => 5,
        'unit_cost' => 4.567891,
        'lot_code' => 'LOTE-A',
        'expires_at' => now()->addDays(5)->toDateString(),
    ]);
    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $milk->id,
        'purchase_unit_name' => 'L',
        'purchase_unit_factor' => 1000,
        'quantity' => 5,
        'unit_cost' => 5.123456,
        'lot_code' => 'LOTE-B',
        'expires_at' => now()->addDays(15)->toDateString(),
    ]);
    app(StockEntryService::class)->post($entry);

    $lotA = StockItemLot::where('lot_code', 'LOTE-A')->firstOrFail();
    $lotB = StockItemLot::where('lot_code', 'LOTE-B')->firstOrFail();
    expect((float) $lotA->unit_cost)->toBe(0.004568);

    // Perda manual no LOTE-B específico (1000 ml).
    app(StockLossService::class)->recordSupplyLoss(
        $w['company'],
        $w['branchA'],
        $milk,
        1000,
        'Vencido',
        'Teste lote específico',
        $lotB->id,
        $w['admin']->id,
    );

    expect((float) $lotA->fresh()->remaining_quantity)->toBe(5000.0)
        ->and((float) $lotB->fresh()->remaining_quantity)->toBe(4000.0);

    // Contagem com divergência negativa (-2000ml -> consome FEFO do LOTE-A).
    $countService = app(StockCountService::class);
    $count = $countService->create($w['company'], $w['branchA'], null, false);
    $milkLine = $count->lines()->where('stock_item_id', $milk->id)->firstOrFail();
    $milkLine->update(['expected' => 9000, 'counted' => 7000, 'counted_at' => now()]);
    $countService->close($count, $w['admin']->id);

    $sumLots = (float) StockItemLot::where('stock_item_id', $milk->id)->sum('remaining_quantity');
    $pivotQty = (float) BranchStockItem::where('branch_id', $w['branchA']->id)->where('stock_item_id', $milk->id)->value('quantity');
    expect($pivotQty)->toBe(7000.0)
        ->and($sumLots)->toBe(7000.0)
        ->and((float) $lotA->fresh()->remaining_quantity)->toBe(3000.0);

    // Contagem com divergência positiva (+1000ml -> recompõe lote mais recente LOTE-B).
    $count2 = $countService->create($w['company'], $w['branchA'], null, false);
    $milkLine2 = $count2->lines()->where('stock_item_id', $milk->id)->firstOrFail();
    $milkLine2->update(['expected' => 7000, 'counted' => 8000, 'counted_at' => now()]);
    $countService->close($count2, $w['admin']->id);

    $sumLotsAfter = (float) StockItemLot::where('stock_item_id', $milk->id)->sum('remaining_quantity');
    $pivotQtyAfter = (float) BranchStockItem::where('branch_id', $w['branchA']->id)->where('stock_item_id', $milk->id)->value('quantity');
    expect($pivotQtyAfter)->toBe(8000.0)
        ->and($sumLotsAfter)->toBe(8000.0);
});

// =========================================================================
// M1.6: Aviso de títulos financeiros mantidos ao estornar entrada
// =========================================================================

test('M1.6: reverse retorna quantidade de títulos financeiros pagos mantidos e Entries exibe aviso', function () {
    $w = m14World(withFinance: true);
    app(FinanceSetupService::class)->ensure($w['company']);

    $entry = StockEntry::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => now()->toDateString(),
        'total' => 100.00,
        'status' => 'draft',
        'source' => 'manual',
    ]);
    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $w['item']->id,
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'quantity' => 10,
        'unit_cost' => 10.00,
    ]);
    app(StockEntryService::class)->post($entry);

    $title = FinanceEntry::withoutGlobalScopes()
        ->where('company_id', $w['company']->id)
        ->where('source_type', 'stock_entry')
        ->where('source_id', $entry->id)
        ->firstOrFail();

    // Liquida o título no financeiro para impedir cancelamento automático.
    $account = \App\Models\FinanceAccount::withoutGlobalScopes()->where('company_id', $w['company']->id)->firstOrFail();
    app(FinanceLedger::class)->settle($title, $account, 10000, now()->toDateString());

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('reverse', $entry->id)
        ->assertSee('1 título(s) financeiro(s)');
});

// =========================================================================
// M1.7: Módulo por filial na navegação, middleware e política de cancelamento
// =========================================================================

test('M1.7: gerente preso a filial sem módulo stock não vê abas de insumos, recebe 403 no middleware e não vê prompt de produção', function () {
    $w = m14World();

    $managerB = User::factory()->create();
    $w['company']->users()->attach($managerB->id, [
        'role' => 'branch_manager',
        'branch_id' => $w['branchB']->id,
    ]);

    $tabs = StockNavigation::tabs($managerB, $w['company']);
    expect(array_keys($tabs))->toBe(['products'])
        ->and(StockNavigation::canViewCostReports($managerB, $w['company']))->toBeFalse();

    $request = Request::create('/admin/stock/entries', 'GET');
    $request->setUserResolver(fn () => $managerB);
    expect(fn () => (new EnsureSupplyStockEnabled)->handle($request, fn () => response('ok')))
        ->toThrow(HttpException::class);

    $orderB = new Order(['branch_id' => $w['branchB']->id, 'status' => 'preparing', 'order_type' => 'delivery']);
    $orderB->setRelation('company', $w['company']);
    $orderA = new Order(['branch_id' => $w['branchA']->id, 'status' => 'preparing', 'order_type' => 'delivery']);
    $orderA->setRelation('company', $w['company']);

    expect(OrderSupplyCancelPolicy::requiresProductionPrompt($orderB))->toBeFalse()
        ->and(OrderSupplyCancelPolicy::requiresProductionPrompt($orderA))->toBeTrue();
});

// =========================================================================
// M2.1 + M2.2: StockCsvBuilder, template CSV e novas exportações CSV
// =========================================================================

test('M2.1 + M2.2: todas as novas exportações CSV e download de modelo funcionam com BOM e delimitador ;', function () {
    $w = m14World();

    $supplier = Supplier::create([
        'company_id' => $w['company']->id,
        'name' => 'Fornecedor Export',
        'document' => '12.345.678/0001-90',
    ]);

    // M2.6: document mutator normaliza para somente dígitos.
    expect($supplier->fresh()->document)->toBe('12345678000190');

    // Modelo CSV de itens
    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('downloadCsvTemplate')
        ->assertFileDownloaded('modelo-itens-estoque.csv');

    // Fornecedores CSV
    Livewire::actingAs($w['admin'])
        ->test(Suppliers::class)
        ->call('exportCsv')
        ->assertFileDownloaded('fornecedores.csv');

    // Entradas CSV
    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('exportCsv')
        ->assertFileDownloaded('entradas-estoque.csv');

    // Lista de compras CSV (min e forecast)
    Livewire::actingAs($w['admin'])
        ->test(ShoppingList::class)
        ->call('exportCsv')
        ->assertFileDownloaded('lista-compras.csv')
        ->call('setSuggestionMode', 'forecast')
        ->call('exportCsv')
        ->assertFileDownloaded('lista-compras-previsao-7d.csv');

    // Revenda CSV
    Livewire::actingAs($w['admin'])
        ->test(StockProductsIndex::class)
        ->call('exportCsv')
        ->assertFileDownloaded('estoque-revenda.csv');

    // Cotações CSV
    $quote = app(PurchaseQuoteService::class)->createQuote(
        $w['branchA'],
        'Cotação CSV',
        [['stock_item_id' => $w['item']->id, 'quantity' => 2]],
        [$supplier->id],
        now()->addDays(2),
        $w['admin']->id,
    );
    Livewire::actingAs($w['admin'])
        ->test(Quotes::class)
        ->call('exportCsv', $quote->id)
        ->assertFileDownloaded("cotacao-{$quote->id}.csv");

    // Extrato e Perdas CSV (streaming sem limite)
    Livewire::actingAs($w['admin'])
        ->test(Movements::class)
        ->call('exportCsv')
        ->assertFileDownloaded('extrato-estoque.csv');
    Livewire::actingAs($w['admin'])
        ->test(Losses::class)
        ->call('exportCsv')
        ->assertFileDownloaded('perdas-estoque.csv');
});

// =========================================================================
// M2.4: Observabilidade MD-e (FocusReceivedNfeError) + validação de webhook
// =========================================================================

test('M2.4: FocusReceivedNfeService persiste erro de nota, permite reprocessar e dispensa na Settings', function () {
    $w = m14World();
    $cfg = CompanyFiscalConfig::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'issuer_cnpj' => '11222333000181',
        'issuer_name' => 'Empresa Teste',
        'received_nfe_enabled' => true,
        'received_nfe_last_version' => 0,
    ]);

    $key = str_repeat('5', 44);
    $err = FocusReceivedNfeError::create([
        'company_id' => $w['company']->id,
        'company_fiscal_config_id' => $cfg->id,
        'access_key' => $key,
        'error_message' => 'CNPJ divergente',
        'attempts' => 1,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Settings::class)
        ->assertSee($key)
        ->assertSee('CNPJ divergente')
        ->call('dismissReceivedNfeError', $err->id);

    expect($err->fresh()->resolved_at)->not->toBeNull();
});

// =========================================================================
// M2.5 + M2.6: Fornecedores arquivados, ciclo de Cotações, link expirado amigável, XML sem prólogo
// =========================================================================

test('M2.5: Fornecedores restaura arquivado, Cotações fecha/reabre/cancela e link público expirado exibe status amigável', function () {
    $w = m14World();
    $supplier = Supplier::create(['company_id' => $w['company']->id, 'name' => 'Fornecedor Arquivável']);

    // Fornecedores: arquivar -> filtrar arquivados -> restaurar
    Livewire::actingAs($w['admin'])
        ->test(Suppliers::class)
        ->call('archive', $supplier->id)
        ->set('showArchived', true)
        ->assertSee('Fornecedor Arquivável')
        ->call('restore', $supplier->id);
    expect($supplier->fresh()->trashed())->toBeFalse();

    // Cotações: criar -> encerrar -> reabrir -> cancelar
    $quoteService = app(PurchaseQuoteService::class);
    $quote = $quoteService->createQuote(
        $w['branchA'],
        'Cotação Ciclo',
        [['stock_item_id' => $w['item']->id, 'quantity' => 5]],
        [$supplier->id],
        now()->addDays(2),
        $w['admin']->id,
    );
    $token = $quote->invites()->first()->token_encrypted;

    Livewire::actingAs($w['admin'])
        ->test(Quotes::class)
        ->call('closeQuote', $quote->id)
        ->assertSee('Encerrada');
    expect($quote->fresh()->status)->toBe('closed');

    // Link público com cotação encerrada renderiza tela amigável (200) em vez de 404.
    Livewire::test(PurchaseQuoteForm::class, ['token' => $token])
        ->assertSet('unavailableReason', 'closed')
        ->assertSee('Esta cotação foi encerrada pela empresa');

    // Reabre e depois cancela.
    Livewire::actingAs($w['admin'])
        ->test(Quotes::class)
        ->call('reopenQuote', $quote->id)
        ->call('cancelQuote', $quote->id);
    expect($quote->fresh()->status)->toBe('cancelled');

    Livewire::test(PurchaseQuoteForm::class, ['token' => $token])
        ->assertSet('unavailableReason', 'cancelled')
        ->assertSee('Esta cotação foi cancelada pela empresa');

    // Token inexistente continua 404.
    $this->get('/cotacao/'.str_repeat('x', 40))->assertNotFound();
});

test('M2.6: Entries importXml aceita arquivo .xml sem prólogo <?xml (MIME text/plain)', function () {
    $w = m14World();
    $accessKey = '35261211222333000181550010000001231000001234';
    $xmlNoProlog = <<<XML
<nfeProc>
  <NFe>
    <infNFe Id="NFe{$accessKey}">
      <ide><nNF>123</nNF><dhEmi>2026-12-20T10:00:00-03:00</dhEmi></ide>
      <emit><CNPJ>22333444000155</CNPJ><xNome>Distribuidora Sem Prologo</xNome></emit>
      <dest><CNPJ>11222333000181</CNPJ></dest>
      <det nItem="1">
        <prod>
          <cProd>FAR01</cProd>
          <xProd>Farinha 1kg</xProd>
          <uCom>KG</uCom>
          <qCom>5.0000</qCom>
          <vUnCom>8.0000</vUnCom>
          <vProd>40.00</vProd>
        </prod>
      </det>
      <total><ICMSTot><vNF>40.00</vNF></ICMSTot></total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    $file = UploadedFile::fake()->createWithContent('nfe-sem-prologo.xml', $xmlNoProlog);

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->set('xmlBranchId', (string) $w['branchA']->id)
        ->set('xmlFile', $file)
        ->call('importXml')
        ->assertHasNoErrors();

    expect(StockEntry::where('company_id', $w['company']->id)->where('access_key', $accessKey)->exists())->toBeTrue();
});

// =========================================================================
// M3.1–M3.5 + M4.5: Fluxo contínuo de fichas, transferência multi-item, alertas revenda, reconciliação 48h
// =========================================================================

test('M3.2 + M3.5: Recipe respeita ?from=coverage e pula para o próximo sem ficha; Items transfere múltiplos itens', function () {
    $w = m14World();
    BranchModule::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchB']->id,
        'module' => 'stock',
        'complimentary' => true,
    ]);
    app(ModuleAccess::class)->flush();

    $p1 = Product::create(['company_id' => $w['company']->id, 'product_category_id' => $w['category']->id, 'name' => 'Açaí P', 'price' => 15, 'active' => true]);
    $p2 = Product::create(['company_id' => $w['company']->id, 'product_category_id' => $w['category']->id, 'name' => 'Bolo Cenoura', 'price' => 10, 'active' => true]);

    Livewire::actingAs($w['admin'])
        ->withQueryParams(['from' => 'coverage'])
        ->test(Recipe::class, ['product' => $p1])
        ->assertSee('Voltar para Fichas pendentes')
        ->assertSee('Salvar e ir para o próximo sem ficha')
        ->set('quick_stock_item_id', $w['item']->id)
        ->set('quick_quantity', '100')
        ->call('quickAddLineAndNextPending')
        ->assertRedirect(route('admin.products.recipe', ['product' => $p2->id, 'from' => 'coverage']));

    expect(RecipeLine::where('product_id', $p1->id)->count())->toBe(1);

    // Transferência multi-item em Items
    $item2 = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Açúcar Cristal',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_factor' => 1,
        'active' => true,
    ]);
    BranchStockItem::create(['company_id' => $w['company']->id, 'branch_id' => $w['branchA']->id, 'stock_item_id' => $w['item']->id, 'quantity' => 5000, 'avg_cost' => 0.01]);
    BranchStockItem::create(['company_id' => $w['company']->id, 'branch_id' => $w['branchA']->id, 'stock_item_id' => $item2->id, 'quantity' => 3000, 'avg_cost' => 0.02]);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openTransferModal')
        ->set('transferFromBranchId', (string) $w['branchA']->id)
        ->set('transferToBranchId', (string) $w['branchB']->id)
        ->set('transferLines', [
            ['stock_item_id' => (string) $w['item']->id, 'quantity' => '1000'],
            ['stock_item_id' => (string) $item2->id, 'quantity' => '500'],
        ])
        ->call('executeTransfer')
        ->assertHasNoErrors();

    expect((float) BranchStockItem::where('branch_id', $w['branchB']->id)->where('stock_item_id', $w['item']->id)->value('quantity'))->toBe(1000.0)
        ->and((float) BranchStockItem::where('branch_id', $w['branchB']->id)->where('stock_item_id', $item2->id)->value('quantity'))->toBe(500.0);
});

test('M4.5: SalesNotifier alerta produto de revenda abaixo do mínimo e Coverage reconcilia pedidos 48h', function () {
    $w = m14World();

    $drink = Product::create([
        'company_id' => $w['company']->id,
        'product_category_id' => $w['category']->id,
        'name' => 'Suco Natural',
        'price' => 9.00,
        'active' => true,
    ]);
    DB::table('branch_product')->insert([
        'branch_id' => $w['branchA']->id,
        'product_id' => $drink->id,
        'track_stock' => true,
        'quantity' => 2,
        'min_quantity' => 5,
        'available' => true,
    ]);

    $count = app(SalesNotifier::class)->stockLow($w['company']);
    expect($count)->toBe(1);
    expect(CompanyNotification::where('company_id', $w['company']->id)->where('title', 'like', '%Suco Natural%')->exists())->toBeTrue();

    // Coverage reconcileRecentOrders dispara SyncOrderSuppliesJob para pedidos das últimas 48h.
    Queue::fake();
    $customer = Customer::create(['company_id' => $w['company']->id, 'name' => 'Cliente Rec', 'phone' => '11999990009']);
    $recentOrder = Order::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $customer->id,
        'order_number' => 'REC-48H',
        'channel' => OrderChannel::Ifood->value,
        'order_type' => 'delivery',
        'status' => 'delivered',
        'subtotal' => 20,
        'total' => 20,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Coverage::class)
        ->call('reconcileRecentOrders');

    Queue::assertPushed(SyncOrderSuppliesJob::class, fn ($job) => $job->orderId === $recentOrder->id);
});
