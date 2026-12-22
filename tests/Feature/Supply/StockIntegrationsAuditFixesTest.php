<?php

use App\Jobs\PauseProductsBySupplyJob;
use App\Jobs\ProcessFocusReceivedNfeJob;
use App\Jobs\ProcessVindiWebhook;
use App\Livewire\Admin\Orders\Show as OrderShow;
use App\Livewire\Admin\Stock\Index as StockProductsIndex;
use App\Livewire\Admin\Stock\Items as StockItemsIndex;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\CompanyNotification;
use App\Models\Customer;
use App\Models\ManagerAlert;
use App\Models\ManagerAlertPreference;
use App\Models\MenuImportJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\Role;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Catalog\MenuRecipeImportApplierService;
use App\Services\Company\BranchModuleService;
use App\Services\Company\UserPermissionService;
use App\Services\Finance\ChannelProfitabilityService;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\FinanceSetupService;
use App\Services\Finance\StockEntryFinanceService;
use App\Services\Food99\Food99OrderStatusSync;
use App\Services\Keeta\KeetaOrderStatusSync;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Refund\RefundService;
use App\Services\Sales\SalesNotifier;
use App\Services\Supply\StockCostReport;
use App\Support\Auth\PostLoginDestination;
use App\Support\Modules\ModuleAccess;
use App\Support\Stock\StockNavigation;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function integrationAuditWorld(bool $withSecondBranchWithoutStock = false): array
{
    config([
        'stock.enabled' => true,
        'stock.company_ids' => [],
        'finance.enabled' => true,
        'finance.company_ids' => [],
        'manager.enabled' => true,
    ]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Audit Co '.uniqid(),
        'slug' => 'audit-co-'.uniqid(),
        'order_prefix' => 'AUD',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
        'finance_module_enabled' => true,
    ]);
    app()->instance('current.company', $company);

    // Primeira filial herda stock_module_enabled = true.
    $branchA = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial A (com estoque)',
        'address' => 'Rua A, 1',
        'city' => 'Curitiba',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $branchB = null;
    if ($withSecondBranchWithoutStock) {
        \Tests\TestCase::$mirrorCompanyModules = false;
        $branchB = Branch::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'Filial B (sem estoque)',
            'address' => 'Rua B, 2',
            'city' => 'Curitiba',
            'active' => true,
            'opens_at' => '00:00:00',
            'closes_at' => '23:59:59',
        ]);
        app(ModuleAccess::class)->flush();
        expect(app(ModuleAccess::class)->has($branchA->id, 'stock'))->toBeTrue()
            ->and(app(ModuleAccess::class)->has($branchB->id, 'stock'))->toBeFalse();
    }

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Geral',
        'active' => true,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Refrigerante Lata',
        'price' => 10.00,
        'active' => true,
        'available_in_pdv' => true,
        'available_in_delivery' => true,
    ]);

    DB::table('branch_product')->insert([
        'branch_id' => $branchA->id,
        'product_id' => $product->id,
        'available' => true,
        'track_stock' => true,
        'quantity' => 20,
        'min_quantity' => 2,
    ]);

    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Cliente Teste',
        'phone' => '41999990001',
    ]);

    return compact('company', 'branchA', 'branchB', 'admin', 'category', 'product', 'customer');
}

// ─── 1. OrderService::mergeOpenTabs ──────────────────────────────────────────

test('mergeOpenTabs transfere stock_movements da comanda origem para destino e cancelamento restaura tudo', function () {
    Queue::fake();
    $w = integrationAuditWorld();
    $service = app(OrderService::class);
    $stock = app(StockService::class);

    $source = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'order_number' => 'AUD-101',
        'order_type' => 'pdv',
        'channel' => 'chat',
        'status' => 'pending',
        'is_open_tab' => true,
        'table_label' => 'Mesa 1',
        'subtotal' => 30,
        'total' => 30,
    ]);
    OrderItem::create([
        'order_id' => $source->id,
        'product_id' => $w['product']->id,
        'product_name' => $w['product']->name,
        'unit_price' => 10,
        'quantity' => 3,
        'subtotal' => 30,
    ]);
    DB::transaction(fn () => $stock->deductForOrder($source->load('items')));

    $target = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'order_number' => 'AUD-102',
        'order_type' => 'pdv',
        'channel' => 'chat',
        'status' => 'pending',
        'is_open_tab' => true,
        'table_label' => 'Mesa 2',
        'subtotal' => 20,
        'total' => 20,
    ]);
    OrderItem::create([
        'order_id' => $target->id,
        'product_id' => $w['product']->id,
        'product_name' => $w['product']->name,
        'unit_price' => 10,
        'quantity' => 2,
        'subtotal' => 20,
    ]);
    DB::transaction(fn () => $stock->deductForOrder($target->load('items')));

    // Estoque inicial 20 - 3 (source) - 2 (target) = 15
    expect((int) DB::table('branch_product')->where('branch_id', $w['branchA']->id)->where('product_id', $w['product']->id)->value('quantity'))->toBe(15);

    $service->mergeOpenTabs($source, $target);

    expect(StockMovement::withoutGlobalScopes()->where('order_id', $source->id)->count())->toBe(0)
        ->and(StockMovement::withoutGlobalScopes()->where('order_id', $target->id)->sum('quantity'))->toBe(-5);

    // Cancelando target após fusão deve devolver os 5 (3 da source + 2 da target) -> volta a 20
    $service->cancelOrderAsAdmin($target->fresh(), $w['admin']->id, 'Desistiu da mesa');

    expect((int) DB::table('branch_product')->where('branch_id', $w['branchA']->id)->where('product_id', $w['product']->id)->value('quantity'))->toBe(20);
});

// ─── 2. Orders\Show::manualRefund (ConnectTEF awaitsTerminal) ────────────────

test('manualRefund em pedido ConnectTEF persiste escolha de supply_kept_on_cancel antes da confirmação do terminal', function () {
    $w = integrationAuditWorld();

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Carne',
        'kind' => 'ingredient',
        'unit' => 'g',
        'active' => true,
    ]);
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => $w['product']->id,
        'stock_item_id' => $item->id,
        'quantity' => 100,
        'context' => 'always',
    ]);
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item->id,
        'quantity' => 1000,
        'avg_cost' => 0.05,
    ]);

    DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['product']->id)
        ->update(['track_stock' => false]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'order_number' => 'AUD-TEF-1',
        'order_type' => 'pdv',
        'channel' => 'chat',
        'status' => 'preparing',
        'subtotal' => 20,
        'total' => 20,
    ]);
    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $w['product']->id,
        'product_name' => $w['product']->name,
        'unit_price' => 10,
        'quantity' => 2,
        'subtotal' => 20,
    ]);
    DB::transaction(fn () => app(StockService::class)->deductForOrder($order->load('items')));

    // 2 * 100g = 200g baixados -> saldo 800g
    expect((float) BranchStockItem::withoutGlobalScopes()->where('stock_item_id', $item->id)->value('quantity'))->toBe(800.0);

    $payment = Payment::create([
        'order_id' => $order->id,
        'payment_gateway' => 'connecttef',
        'amount' => 20.00,
        'status' => 'paid',
        'paid_at' => now(),
        'terminal_status' => 'paid',
        'payment_token' => hash('sha256', uniqid()),
    ]);

    $this->actingAs($w['admin']);

    Livewire::test(OrderShow::class, ['order' => $order])
        ->call('openManualRefundModal')
        ->assertSet('manualRefundAsksProduction', true)
        ->set('manualRefundType', 'gateway')
        ->set('manualRefundProductionKept', false)
        ->call('manualRefund');

    // Ainda aguardando a maquininha, mas escolha já gravada no pedido!
    $order->refresh();
    expect($order->status)->toBe('preparing')
        ->and($order->supply_kept_on_cancel)->toBeFalse();

    $refund = $order->refunds()->sole();
    app(RefundService::class)->markSucceeded($refund, ['external_status' => 'OK']);

    // Como o operador escolheu "não foi produzido" (false), insumos voltam para 1000g!
    expect($order->fresh()->status)->toBe('refunded')
        ->and($order->fresh()->supply_kept_on_cancel)->toBeFalse()
        ->and((float) BranchStockItem::withoutGlobalScopes()->where('stock_item_id', $item->id)->value('quantity'))->toBe(1000.0);
});

// ─── 3. FinanceReportService, StockEntryFinanceService, ChannelProfitabilityService ─

test('multi-filial com estoque parcial usa CMV por compras na filial sem estoque e consumo na filial com estoque', function () {
    $w = integrationAuditWorld(withSecondBranchWithoutStock: true);
    $company = $w['company'];
    $branchA = $w['branchA'];
    $branchB = $w['branchB'];

    $setup = app(FinanceSetupService::class);
    $setup->ensure($company);
    $ledger = app(FinanceLedger::class);
    $report = app(FinanceReportService::class);

    // Filial B (sem módulo stock): compra de R$ 250,00 em cogs.purchases
    $ledger->createEntry($company, [
        'direction' => 'out',
        'description' => 'Compra Filial B',
        'amount' => 25000,
        'competence_date' => '2026-12-10',
        'due_date' => '2026-12-10',
        'category_id' => $setup->categoryId($company->id, 'cogs.purchases'),
        'branch_id' => $branchB->id,
    ]);

    // Filial A (com módulo stock): compra de R$ 500,00 em cogs.purchases (fica fora) + consumo de R$ 120,00
    $ledger->createEntry($company, [
        'direction' => 'out',
        'description' => 'Compra Filial A',
        'amount' => 50000,
        'competence_date' => '2026-12-10',
        'due_date' => '2026-12-10',
        'category_id' => $setup->categoryId($company->id, 'cogs.purchases'),
        'branch_id' => $branchA->id,
    ]);

    $this->mock(StockCostReport::class, function ($mock) use ($branchA) {
        $mock->shouldReceive('build')
            ->withArgs(fn ($coId, $bId) => (int) $bId === $branchA->id)
            ->andReturn([
                'consumption' => [['cost' => 120.00]],
                'losses' => [],
                'margins' => collect(),
                'resaleCost' => null,
            ]);
    });

    $from = Carbon::parse('2026-12-01');
    $to = Carbon::parse('2026-12-31');

    // Filial B isolada -> modo purchases, CMV = R$ 250,00 (não R$ 0,00!)
    $dreB = $report->dre($company, $from, $to, FinanceReportService::BASIS_ACCRUAL, $branchB->id);
    expect($dreB['cmv_mode'])->toBe('purchases')
        ->and(collect($dreB['sections'])->firstWhere('key', 'cogs')['total'])->toBe(25000);

    // Filial A isolada -> modo consumption, CMV = R$ 120,00
    $dreA = $report->dre($company, $from, $to, FinanceReportService::BASIS_ACCRUAL, $branchA->id);
    expect($dreA['cmv_mode'])->toBe('consumption')
        ->and(collect($dreA['sections'])->firstWhere('key', 'cogs')['total'])->toBe(12000);

    // Consolidado -> consumo da Filial A (12000) + compras da Filial B (25000) = 37000
    $dreAll = $report->dre($company, $from, $to);
    expect($dreAll['cmv_mode'])->toBe('consumption')
        ->and(collect($dreAll['sections'])->firstWhere('key', 'cogs')['total'])->toBe(37000);

    // StockEntryFinanceService: entrada na Filial A -> off.stock_purchases; na Filial B -> cogs.purchases
    $entryA = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchA->id,
        'entry_date' => '2026-12-10', 'total' => '100.00', 'status' => 'posted', 'source' => 'manual',
    ]);
    $entryB = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchB->id,
        'entry_date' => '2026-12-10', 'total' => '100.00', 'status' => 'posted', 'source' => 'manual',
    ]);

    $seFinance = app(StockEntryFinanceService::class);
    $finA = $seFinance->generate($entryA)[0];
    $finB = $seFinance->generate($entryB)[0];

    expect($finA->category->system_key)->toBe('off.stock_purchases')
        ->and($finB->category->system_key)->toBe('cogs.purchases');

    // ChannelProfitabilityService: Filial A cmv_enabled = true; Filial B cmv_enabled = false
    $channelSvc = app(ChannelProfitabilityService::class);
    expect($channelSvc->build($company, $from, $to, $branchA->id)['cmv_enabled'])->toBeTrue()
        ->and($channelSvc->build($company, $from, $to, $branchB->id)['cmv_enabled'])->toBeFalse();
});

test('FinanceReportService marca cmv_incomplete e soma custos conhecidos de revenda quando resaleCost é null', function () {
    $w = integrationAuditWorld();
    $company = $w['company'];
    app(FinanceSetupService::class)->ensure($company);

    $this->mock(StockCostReport::class, function ($mock) {
        $mock->shouldReceive('build')->andReturn([
            'consumption' => [['cost' => 50.00]],
            'losses' => [],
            'margins' => collect([
                1 => ['name' => 'Agua', 'resale_quantity' => 5, 'resale_cost' => 12.50, 'revenue' => 25.00],
                2 => ['name' => 'Suco', 'resale_quantity' => 2, 'resale_cost' => null, 'revenue' => 16.00],
            ]),
            'resaleCost' => null,
        ]);
    });

    $dre = app(FinanceReportService::class)->dre(
        $company,
        Carbon::parse('2026-12-01'),
        Carbon::parse('2026-12-31'),
        FinanceReportService::BASIS_ACCRUAL,
        $w['branchA']->id,
    );

    expect($dre['cmv_incomplete'])->toBeTrue()
        ->and(collect($dre['sections'])->firstWhere('key', 'cogs')['total'])->toBe(6250) // 50.00 + 12.50
        ->and(implode(' ', $dre['notes']))->toContain('sem custo cadastrado');
});

test('FinanceReportService evita dupla contagem de cogs.packaging quando embalagens já são baixadas no Estoque Geral', function () {
    $w = integrationAuditWorld();
    $company = $w['company'];
    $branch = $w['branchA'];

    $setup = app(FinanceSetupService::class);
    $setup->ensure($company);

    app(FinanceLedger::class)->createEntry($company, [
        'direction' => 'out',
        'description' => 'Compra Caixas Delivery',
        'amount' => 4000,
        'competence_date' => '2026-12-10',
        'due_date' => '2026-12-10',
        'category_id' => $setup->categoryId($company->id, 'cogs.packaging'),
        'branch_id' => $branch->id,
    ]);

    $pkg = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Caixa Delivery',
        'kind' => 'packaging',
        'unit' => 'un',
        'active' => true,
    ]);

    StockItemMovement::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'stock_item_id' => $pkg->id,
        'type' => StockItemMovement::TYPE_SALE,
        'quantity' => -10,
        'quantity_after' => 90,
        'unit_cost' => 1.50,
        'created_at' => '2026-12-12 12:00:00',
    ]);

    $dre = app(FinanceReportService::class)->dre(
        $company,
        Carbon::parse('2026-12-01'),
        Carbon::parse('2026-12-31'),
        FinanceReportService::BASIS_ACCRUAL,
        $branch->id,
    );

    // Só o consumo de embalagem (10 * R$ 1,50 = 1500), sem somar os 4000 da compra em cogs.packaging!
    expect(collect($dre['sections'])->firstWhere('key', 'cogs')['total'])->toBe(1500);
});

// ─── 4. ProcessVindiWebhook, Food99OrderStatusSync, KeetaOrderStatusSync ─────

test('chargeback Vindi e cancelamentos 99Food e Keeta passam Order para shouldKeepOnCancel', function () {
    Queue::fake();
    $w = integrationAuditWorld();

    // 1) Vindi chargeback em pedido pago já enviado à produção (production_sent_at != null)
    $vindiOrder = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'order_number' => 'AUD-VINDI-1',
        'order_type' => 'delivery',
        'channel' => 'chat',
        'status' => 'paid',
        'production_sent_at' => now()->subMinutes(5),
        'subtotal' => 20,
        'total' => 20,
    ]);
    Payment::create([
        'order_id' => $vindiOrder->id,
        'payment_gateway' => 'vindi',
        'vindi_transaction_token' => 'sim_vindi_cb_1',
        'amount' => 20.00,
        'status' => 'paid',
        'paid_at' => now(),
        'payment_token' => hash('sha256', uniqid()),
    ]);

    (new ProcessVindiWebhook('sim_vindi_cb_1', 'Em Contestação', ['transaction' => ['status_name' => 'Em Contestação']]))->handle();
    expect($vindiOrder->fresh()->supply_kept_on_cancel)->toBeTrue();

    // 2) 99Food cancelamento em pedido paid com production_sent_at != null
    $food99Order = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'order_number' => 'AUD-99-1',
        'order_type' => 'delivery',
        'channel' => '99food',
        'status' => 'paid',
        'production_sent_at' => now()->subMinutes(5),
        'subtotal' => 20,
        'total' => 20,
    ]);
    app(Food99OrderStatusSync::class)->cancel($food99Order, ['origin' => 'user', 'code' => 901, 'reason' => 'Cancelado']);
    expect($food99Order->fresh()->supply_kept_on_cancel)->toBeTrue();

    // 3) Keeta cancelamento em pedido paid com production_sent_at != null
    $keetaOrder = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'order_number' => 'AUD-KEETA-1',
        'order_type' => 'delivery',
        'channel' => 'keeta',
        'status' => 'paid',
        'production_sent_at' => now()->subMinutes(5),
        'subtotal' => 20,
        'total' => 20,
    ]);
    app(KeetaOrderStatusSync::class)->cancel($keetaOrder, ['origin' => 'user', 'code' => 'C01', 'reason' => 'Cancelado']);
    expect($keetaOrder->fresh()->supply_kept_on_cancel)->toBeTrue();
});

// ─── 5. PauseProductsBySupplyJob ─────────────────────────────────────────────

test('PauseProductsBySupplyJob ignora filial sem módulo, desbloqueia produto de insumo inativo/excluído e ignora produto soft-deleted', function () {
    Queue::fake();
    $w = integrationAuditWorld(withSecondBranchWithoutStock: true);
    $company = $w['company'];
    $branchA = $w['branchA'];
    $branchB = $w['branchB'];
    $product = $w['product'];

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Queijo',
        'kind' => 'ingredient',
        'unit' => 'g',
        'active' => true,
    ]);
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $item->id,
        'quantity' => 50,
        'context' => 'always',
    ]);

    // 5a) Filial B sem módulo stock: mesmo com insumo zerado, job sai cedo e não bloqueia
    DB::table('branch_product')->insert([
        'branch_id' => $branchB->id,
        'product_id' => $product->id,
        'available' => true,
        'track_stock' => false,
        'quantity' => 0,
        'min_quantity' => 0,
    ]);
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branchB->id,
        'stock_item_id' => $item->id,
        'quantity' => 0,
        'pause_products_when_empty' => true,
    ]);

    (new PauseProductsBySupplyJob($branchB->id, $company->id))->handle(app(StockService::class));

    $pivotB = DB::table('branch_product')->where('branch_id', $branchB->id)->where('product_id', $product->id)->first();
    expect($pivotB->supply_blocked_at)->toBeNull()
        ->and((bool) $pivotB->available)->toBeTrue();

    // 5b) Filial A com insumo zerado: bloqueia produto; ao desativar insumo (active = false), desbloqueia!
    DB::table('branch_product')->where('branch_id', $branchA->id)->where('product_id', $product->id)->update(['track_stock' => false]);
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'stock_item_id' => $item->id,
        'quantity' => 0,
        'pause_products_when_empty' => true,
    ]);

    (new PauseProductsBySupplyJob($branchA->id, $company->id))->handle(app(StockService::class));
    expect(DB::table('branch_product')->where('branch_id', $branchA->id)->where('product_id', $product->id)->value('supply_blocked_at'))->not->toBeNull();

    $item->update(['active' => false]);
    (new PauseProductsBySupplyJob($branchA->id, $company->id))->handle(app(StockService::class));

    $pivotA = DB::table('branch_product')->where('branch_id', $branchA->id)->where('product_id', $product->id)->first();
    expect($pivotA->supply_blocked_at)->toBeNull()
        ->and((bool) $pivotA->available)->toBeTrue();

    // 5c) Produto soft-deleted não é bloqueado pelo job
    $item->update(['active' => true]);
    $deletedProduct = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $w['category']->id,
        'name' => 'Produto Removido',
        'price' => 15.00,
        'active' => true,
    ]);
    DB::table('branch_product')->insert([
        'branch_id' => $branchA->id,
        'product_id' => $deletedProduct->id,
        'available' => true,
        'track_stock' => false,
        'quantity' => 0,
        'min_quantity' => 0,
    ]);
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $deletedProduct->id,
        'stock_item_id' => $item->id,
        'quantity' => 50,
        'context' => 'always',
    ]);
    $deletedProduct->delete();

    (new PauseProductsBySupplyJob($branchA->id, $company->id))->handle(app(StockService::class));

    expect(DB::table('branch_product')->where('branch_id', $branchA->id)->where('product_id', $deletedProduct->id)->value('supply_blocked_at'))->toBeNull();

    // 5d) Com módulo desabilitado na empresa, job em voo não bloqueia nada
    app(BranchModuleService::class)->disable($branchA, 'stock');
    DB::table('branch_product')->where('branch_id', $branchA->id)->where('product_id', $product->id)->update(['supply_blocked_at' => null, 'available' => true]);

    (new PauseProductsBySupplyJob($branchA->id, $company->id))->handle(app(StockService::class));

    expect(DB::table('branch_product')->where('branch_id', $branchA->id)->where('product_id', $product->id)->value('supply_blocked_at'))->toBeNull();
});

// ─── 6. MenuRecipeImportApplierService ───────────────────────────────────────

test('MenuRecipeImportApplierService dispara PauseProductsBySupplyJob apenas para filiais com módulo stock', function () {
    Queue::fake();
    $w = integrationAuditWorld(withSecondBranchWithoutStock: true);
    $company = $w['company'];
    $branchA = $w['branchA'];
    $branchB = $w['branchB'];
    $product = $w['product'];

    DB::table('branch_product')->where('branch_id', $branchA->id)->where('product_id', $product->id)->update(['track_stock' => false]);
    DB::table('branch_product')->insert([
        'branch_id' => $branchB->id,
        'product_id' => $product->id,
        'available' => true,
        'track_stock' => false,
        'quantity' => 0,
        'min_quantity' => 0,
    ]);

    $job = MenuImportJob::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'user_id' => $w['admin']->id,
        'source_type' => 'image',
        'source_ref' => 'menu.jpg',
        'status' => MenuImportJob::STATUS_APPLIED,
        'recipe_status' => MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW,
        'imported_product_ids' => [$product->id],
    ]);

    $this->actingAs($w['admin']);

    app(MenuRecipeImportApplierService::class)->apply($company, $job, [[
        'selected' => true,
        'product_id' => $product->id,
        'lines' => [[
            'name' => 'Farinha Especial',
            'kind' => 'ingredient',
            'unit' => 'g',
            'quantity' => 100,
            'context' => 'always',
        ]],
    ]]);

    Queue::assertPushed(PauseProductsBySupplyJob::class, fn ($j) => $j->branchId === $branchA->id && $j->companyId === $company->id);
    Queue::assertNotPushed(PauseProductsBySupplyJob::class, fn ($j) => $j->branchId === $branchB->id);
});

// ─── 7. StockEntrypointController, StockNavigation, PostLoginDestination ─────

test('usuário só com stock.view abre Itens em admin.stock.index e Revenda em admin.stock.products sem duplicar abas', function () {
    $w = integrationAuditWorld();
    $company = $w['company'];

    $role = Role::create(['name' => 'Só Revenda', 'slug' => 'so-revenda', 'company_id' => $company->id]);
    $role->permissions()->sync(Permission::whereIn('name', ['stock.view'])->pluck('id'));

    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => 'so-revenda', 'branch_id' => $w['branchA']->id]);
    UserPermissionService::assignRolePermissions($user, $company, 'so-revenda');

    $tabs = StockNavigation::tabs($user, $company);
    expect(array_keys($tabs))->toBe(['items', 'products'])
        ->and($tabs['items']['route'])->toBe('admin.stock.index')
        ->and($tabs['products']['route'])->toBe('admin.stock.products');

    // admin.stock.index deve renderizar Items (e não StockProductsIndex)
    $this->actingAs($user)->get(route('admin.stock.index'))
        ->assertOk()
        ->assertSeeLivewire(StockItemsIndex::class);

    // admin.stock.products deve renderizar Revenda (StockProductsIndex)
    $this->actingAs($user)->get(route('admin.stock.products'))
        ->assertOk()
        ->assertSeeLivewire(StockProductsIndex::class);
});

test('PostLoginDestination permite admin.stock.index como intended só para quem tem acesso e bloqueia endpoints de PDF', function () {
    $w = integrationAuditWorld();
    $company = $w['company'];
    $branch = $w['branchA'];

    $makeUser = function (string $roleSlug) use ($company, $branch): User {
        $u = User::factory()->create();
        $u->companies()->attach($company->id, ['role' => $roleSlug, 'branch_id' => $roleSlug === 'company_admin' ? null : $branch->id]);
        UserPermissionService::assignRolePermissions($u, $company, $roleSlug);

        return $u;
    };

    Role::create(['name' => 'Vazio', 'slug' => 'vazio', 'company_id' => $company->id]);
    $stockOnlyRole = Role::create(['name' => 'Estoq', 'slug' => 'estoq', 'company_id' => $company->id]);
    $stockOnlyRole->permissions()->sync(Permission::whereIn('name', ['stock.view'])->pluck('id'));

    $request = Request::create(route('login'), 'POST');
    $stockUrl = route('admin.stock.index');
    $pdfUrl = route('admin.orders.report.pdf');

    expect(PostLoginDestination::canReach($w['admin'], $request, $stockUrl))->toBeTrue()
        ->and(PostLoginDestination::canReach($makeUser('branch_manager'), $request, $stockUrl))->toBeTrue()
        ->and(PostLoginDestination::canReach($makeUser('estoq'), $request, $stockUrl))->toBeTrue()
        ->and(PostLoginDestination::canReach($makeUser('cozinha'), $request, $stockUrl))->toBeFalse()
        ->and(PostLoginDestination::canReach($makeUser('caixa'), $request, $stockUrl))->toBeFalse()
        ->and(PostLoginDestination::canReach($makeUser('vazio'), $request, $stockUrl))->toBeFalse()
        ->and(PostLoginDestination::canReach($w['admin'], $request, $pdfUrl))->toBeFalse();
});

// ─── 8. FocusReceivedNfeWebhookController ────────────────────────────────────

test('FocusReceivedNfeWebhookController prefere config com received_nfe_enabled=true quando há duas para o mesmo CNPJ', function () {
    Queue::fake();
    config(['fiscal.focus_nfe.webhook_token' => 'shared-focus-token']);
    $w = integrationAuditWorld(withSecondBranchWithoutStock: true);

    $cnpj = '11222333000181';
    $disabledCfg = CompanyFiscalConfig::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'issuer_cnpj' => $cnpj,
        'environment' => 'homologacao',
        'webhook_token' => 'shared-focus-token',
        'received_nfe_enabled' => false,
    ]);
    $enabledCfg = CompanyFiscalConfig::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchB']->id,
        'issuer_cnpj' => $cnpj,
        'environment' => 'homologacao',
        'webhook_token' => 'shared-focus-token',
        'received_nfe_enabled' => true,
    ]);

    $key = str_repeat('9', 44);
    $this->postJson(route('webhook.fiscal.received'), [
        'cnpj_destinatario' => '11.222.333/0001-81',
        'chave_nfe' => $key,
        'nfe_completa' => true,
    ], ['x-focus-nfe-token' => 'shared-focus-token'])->assertOk()->assertJson(['status' => 'ok']);

    Queue::assertPushed(ProcessFocusReceivedNfeJob::class, fn ($job) => $job->fiscalConfigId === $enabledCfg->id);
    expect($disabledCfg->id)->not->toBe($enabledCfg->id);
});

// ─── 9. StockInitialize ──────────────────────────────────────────────────────

test('stock:initialize zera quantidades negativas em branch_product preservando saldos positivos', function () {
    $w = integrationAuditWorld();
    $otherProduct = Product::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_category_id' => $w['category']->id,
        'name' => 'Água',
        'price' => 5.00,
        'active' => true,
    ]);

    DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['product']->id)
        ->update(['quantity' => -7]);

    DB::table('branch_product')->insert([
        'branch_id' => $w['branchA']->id,
        'product_id' => $otherProduct->id,
        'available' => true,
        'track_stock' => true,
        'quantity' => 12,
        'min_quantity' => 2,
    ]);

    $this->artisan('stock:initialize')->assertSuccessful();

    expect((int) DB::table('branch_product')->where('branch_id', $w['branchA']->id)->where('product_id', $w['product']->id)->value('quantity'))->toBe(0)
        ->and((int) DB::table('branch_product')->where('branch_id', $w['branchA']->id)->where('product_id', $otherProduct->id)->value('quantity'))->toBe(12);
});

// ─── 10. SalesNotifier & ManagerAlerts ───────────────────────────────────────

test('SalesNotifier::stockLow e manager:alerts filtram alertas de insumos só para filiais com módulo stock', function () {
    Queue::fake();
    $w = integrationAuditWorld(withSecondBranchWithoutStock: true);
    $company = $w['company'];
    $branchA = $w['branchA'];
    $branchB = $w['branchB'];

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Bacon',
        'kind' => 'ingredient',
        'unit' => 'g',
        'active' => true,
    ]);

    // Apenas Filial B (sem módulo stock) está abaixo do mínimo e negativa há 5 dias
    $pivotB = BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branchB->id,
        'stock_item_id' => $item->id,
        'quantity' => -500,
        'min_quantity' => 200,
    ]);
    DB::table('branch_stock_item')->where('id', $pivotB->id)->update(['updated_at' => now()->subDays(5)]);

    // SalesNotifier não deve alertar nada para Filial B
    expect(app(SalesNotifier::class)->stockLow($company))->toBe(0)
        ->and(CompanyNotification::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(0);

    // ManagerAlerts também não deve alertar estoque crítico só porque Filial B está baixa
    ManagerAlertPreference::create([
        'company_id' => $company->id,
        'user_id' => $w['admin']->id,
        'critical_stock_enabled' => true,
    ]);
    $this->artisan('manager:alerts')->assertSuccessful();
    expect(ManagerAlert::withoutGlobalScopes()->where('company_id', $company->id)->where('alert_key', 'like', 'stock-%')->count())->toBe(0);

    // Agora Filial A (COM módulo stock) fica abaixo do mínimo -> ambos alertam!
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'stock_item_id' => $item->id,
        'quantity' => 50,
        'min_quantity' => 200,
    ]);

    expect(app(SalesNotifier::class)->stockLow($company->fresh()))->toBe(1)
        ->and(CompanyNotification::withoutGlobalScopes()->where('company_id', $company->id)->where('type', 'stock_low')->count())->toBe(1);

    $this->artisan('manager:alerts')->assertSuccessful();
    expect(ManagerAlert::withoutGlobalScopes()->where('company_id', $company->id)->where('alert_key', 'like', 'stock-%')->count())->toBe(1);
});
