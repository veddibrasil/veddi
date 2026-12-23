<?php

use App\Contracts\CardTerminalGatewayInterface;
use App\Contracts\DeliveryProviderInterface;
use App\Contracts\MenuImportAiProviderInterface;
use App\Contracts\OpenFinanceProviderInterface;
use App\DTOs\CardPaymentDetails;
use App\Jobs\ExtractMenuWithAiJob;
use App\Models\BankOpenFinanceConnection;
use App\Models\BankTransaction;
use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\CompanyHealthSnapshot;
use App\Models\CompanyModuleTrial;
use App\Models\CompanyNotification;
use App\Models\Customer;
use App\Models\ExternalDelivery;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\MenuImportJob;
use App\Models\Order;
use App\Models\PaymentTerminal;
use App\Models\PlatformAnnouncement;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\RestaurantTable;
use App\Models\ServiceChargePayoutRule;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemLot;
use App\Models\StockItemMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Catalog\MenuImportApplierService;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\ModuleTrialService;
use App\Services\Delivery\ExternalDeliveryService;
use App\Services\Finance\Bank\OpenFinanceSyncService;
use App\Services\Finance\FinanceSetupService;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use App\Services\Pdv\ServiceChargeDistributionService;
use App\Services\Platform\AnnouncementService;
use App\Services\Reservations\ReservationService;
use App\Services\SuperAdmin\CompanyHealthScorer;
use App\Services\Supply\ConsumptionForecastService;
use App\Services\Supply\NfeXmlParser;
use App\Services\Supply\PurchaseQuoteService;
use App\Services\Supply\StockEntryService;
use App\Services\Supply\StockLotService;
use App\Services\Supply\SupplyStockService;
use App\Services\Team\ShiftDemandForecastService;
use App\Services\Team\ShiftScheduleService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function w4World(): array
{
    config([
        'stock.enabled' => true,
        'stock.company_ids' => [],
        'finance.enabled' => true,
        'finance.company_ids' => [],
        'delivery.enabled' => true,
        'delivery.external_enabled' => true,
    ]);

    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Onda4 '.uniqid(),
        'slug' => 'onda4-'.uniqid(),
        'order_prefix' => 'W4',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'veddi',
        'pdv_module_enabled' => true,
        'waiter_module_enabled' => true,
        'stock_module_enabled' => true,
        'finance_module_enabled' => true,
        'delivery_module_enabled' => true,
        'public_store_enabled' => true,
    ]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'address' => 'Av. Principal, 100',
        'city' => 'Curitiba',
        'state' => 'PR',
        'phone' => '41999990000',
        'active' => true,
        'opens_at' => '09:00:00',
        'closes_at' => '23:00:00',
    ]);

    foreach (['pdv', 'waiter', 'stock', 'finance', 'delivery'] as $mod) {
        BranchModule::withoutGlobalScopes()->firstOrCreate(
            ['branch_id' => $branch->id, 'module' => $mod],
            ['company_id' => $company->id, 'complimentary' => true, 'enabled_at' => now()]
        );
    }

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return compact('company', 'branch', 'admin');
}

// ---------------------------------------------------------------------------
// M-Plat-1: Saúde do cliente e risco de churn
// ---------------------------------------------------------------------------
test('M-Plat-1 calcula score e risco de churn com sinais objetivos', function () {
    ['company' => $company] = w4World();
    $company->update(['overdue_since' => now()->subDays(7)]);

    $snapshot = app(CompanyHealthScorer::class)->scoreCompany($company);

    expect($snapshot->score)->toBeLessThan(60)
        ->and($snapshot->risk_level)->toBeIn([CompanyHealthSnapshot::RISK_AT_RISK, CompanyHealthSnapshot::RISK_CHURNING])
        ->and($snapshot->overdue_days)->toBeGreaterThanOrEqual(6)
        ->and(collect($snapshot->signals)->pluck('code')->all())->toContain('overdue', 'inactive_orders');

    $superAdmin = User::factory()->create(['is_super_admin' => true]);
    $this->actingAs($superAdmin)->get(route('superadmin.health.index'))->assertOk()->assertSee($company->name);
});

// ---------------------------------------------------------------------------
// M-Plat-2: Teste grátis por módulo (14 dias) + D5 expiração sem cobrança
// ---------------------------------------------------------------------------
test('M-Plat-2 ativa trial de 14 dias sem cobrar, bloqueia repetição e expira sem cobrança em D0', function () {
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'TrialCo',
        'slug' => 'trialco-'.uniqid(),
        'order_prefix' => 'TRL',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'veddi',
    ]);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial 1',
        'address' => 'Rua 1',
        'city' => 'SP',
        'active' => true,
    ]);

    $service = app(ModuleTrialService::class);
    $trial = $service->startTrial($company, $branch, 'finance');

    expect($trial->outcome)->toBe(CompanyModuleTrial::OUTCOME_ACTIVE)
        ->and(AddonModulePricing::billableCounts($company)['finance'])->toBe(0);

    // Anti-abuso: segundo trial do mesmo módulo na mesma empresa é bloqueado.
    expect(fn () => $service->startTrial($company, $branch, 'finance'))
        ->toThrow(InvalidArgumentException::class);

    // D-3: gera notificação ao admin.
    BranchModule::withoutGlobalScopes()
        ->where('branch_id', $branch->id)
        ->where('module', 'finance')
        ->update(['trial_ends_at' => now()->addDays(2)]);

    $statsD3 = $service->processDueTrials();
    expect($statsD3['notified'])->toBe(1)
        ->and(CompanyNotification::where('company_id', $company->id)->where('type', 'module_trial_expiring')->exists())->toBeTrue();

    // D0: expira automaticamente sem cobrar (D5).
    BranchModule::withoutGlobalScopes()
        ->where('branch_id', $branch->id)
        ->where('module', 'finance')
        ->update(['trial_ends_at' => now()->subMinute()]);

    $statsD0 = $service->processDueTrials();
    expect($statsD0['expired'])->toBe(1)
        ->and($statsD0['converted'])->toBe(0)
        ->and(BranchModule::withoutGlobalScopes()->where('branch_id', $branch->id)->where('module', 'finance')->exists())->toBeFalse()
        ->and($trial->fresh()->outcome)->toBe(CompanyModuleTrial::OUTCOME_EXPIRED);
});

// ---------------------------------------------------------------------------
// M-Plat-3: Central de novidades (segmentação, leitura e sanitização XSS)
// ---------------------------------------------------------------------------
test('M-Plat-3 filtra novidades por papel/módulo, marca leitura e sanitiza HTML perigoso', function () {
    ['company' => $company, 'admin' => $admin] = w4World();

    $a = PlatformAnnouncement::create([
        'title' => 'Nova função fiscal',
        'slug' => 'nova-funcao-'.uniqid(),
        'summary' => 'Resumo curto',
        'body_markdown' => "Texto **seguro** <script>alert('xss')</script> [link](javascript:alert(1))",
        'category' => 'fiscal',
        'target_roles' => ['company_admin'],
        'published_at' => now()->subHour(),
    ]);

    $service = app(AnnouncementService::class);
    expect($service->unreadCount($admin, $company))->toBe(1);

    $rendered = AnnouncementService::renderMarkdown($a->body_markdown);
    expect($rendered)->not->toContain('<script')
        ->and($rendered)->not->toContain('javascript:')
        ->and($rendered)->toContain('<strong>seguro</strong>');

    $service->markRead($a, $admin);
    expect($service->unreadCount($admin, $company))->toBe(0);

    $this->actingAs($admin)->get(route('admin.announcements.index'))->assertOk()->assertSee('Nova função fiscal');
});

// ---------------------------------------------------------------------------
// M-PDV-1: Mapa do salão
// ---------------------------------------------------------------------------
test('M-PDV-1 salva zona, capacidade, formato e posição das mesas por filial', function () {
    ['company' => $company, 'branch' => $branch] = w4World();

    $table = RestaurantTable::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'number' => 10,
        'active' => true,
        'zone' => 'Varanda',
        'capacity' => 6,
        'pos_x' => 120,
        'pos_y' => 80,
        'shape' => 'round',
    ]);

    expect($table->fresh())
        ->zone->toBe('Varanda')
        ->capacity->toBe(6)
        ->pos_x->toBe(120)
        ->pos_y->toBe(80)
        ->shape->toBe('round');
});

// ---------------------------------------------------------------------------
// M-PDV-2 + N7: Rateio de gorjeta em centavos exatos + check-in operacional + Financeiro
// ---------------------------------------------------------------------------
test('M-PDV-2 e N7 rateiam taxa de serviço sem perda de centavos e lançam no Financeiro de forma idempotente', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4World();

    $waiter1 = User::factory()->create(['name' => 'Garçom 1']);
    $waiter2 = User::factory()->create(['name' => 'Garçom 2']);
    $cook = User::factory()->create(['name' => 'Cozinheiro 1']);
    $waiter1->companies()->attach($company->id, ['role' => 'garcom', 'branch_id' => $branch->id]);
    $waiter2->companies()->attach($company->id, ['role' => 'garcom', 'branch_id' => $branch->id]);
    $cook->companies()->attach($company->id, ['role' => 'cozinha', 'branch_id' => $branch->id]);

    // N7: check-in operacional no turno + conflito de escala.
    $scheduleService = app(ShiftScheduleService::class);
    $scheduleService->schedule($branch, $waiter1, 'garcom', now()->toDateString(), '18:00', '23:00');
    expect(fn () => $scheduleService->schedule($branch, $waiter1, 'garcom', now()->toDateString(), '20:00', '23:30'))
        ->toThrow(ValidationException::class);

    $scheduleService->checkIn($branch, $waiter1, $admin->id);
    $scheduleService->checkIn($branch, $waiter2, $admin->id);
    $scheduleService->checkIn($branch, $cook, $admin->id);

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cli', 'phone' => '41999991111']);
    // R$ 10,00 de taxa de serviço dividida entre 3 participantes (1000 centavos → 334 + 333 + 333).
    Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'attendant_id' => $waiter1->id,
        'order_type' => 'pdv',
        'channel' => 'pdv',
        'status' => 'delivered',
        'payment_method' => 'cash',
        'subtotal' => 100,
        'service_fee' => 10.00,
        'delivery_fee' => 0,
        'discount' => 0,
        'total' => 110,
        'fee' => 0,
        'net_value' => 110,
        'notes' => '',
    ]);

    // Pedido cancelado deve ser excluído.
    Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'attendant_id' => $waiter1->id,
        'order_type' => 'pdv',
        'channel' => 'pdv',
        'status' => 'cancelled',
        'payment_method' => 'cash',
        'subtotal' => 50,
        'service_fee' => 5.00,
        'delivery_fee' => 0,
        'discount' => 0,
        'total' => 55,
        'fee' => 0,
        'net_value' => 55,
        'notes' => '',
    ]);

    $distService = app(ServiceChargeDistributionService::class);
    $rule = $distService->ruleFor($branch);
    $rule->update(['distribution_mode' => ServiceChargePayoutRule::MODE_EQUAL_SHIFT, 'house_retention_pct' => 0]);

    $settlement = $distService->createDraft($branch, now()->startOfDay(), now()->endOfDay());
    expect($settlement->total_collected_cents)->toBe(1000)
        ->and($settlement->lines->sum('amount_cents'))->toBe(1000)
        ->and($settlement->lines)->toHaveCount(3);

    $closed = $distService->closeSettlement($settlement, $admin, postToFinance: true);
    expect($closed->status)->toBe('closed')
        ->and(FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'service_charge_payout')->count())->toBe(3);

    // N7: mapa de calor de demanda funciona sem erro.
    $heatmap = app(ShiftDemandForecastService::class)->heatmapFor($branch);
    expect($heatmap['max'])->toBeGreaterThan(0);
});

// ---------------------------------------------------------------------------
// M-PDV-3: Pix por aproximação na maquininha (ConnectTEF)
// ---------------------------------------------------------------------------
test('M-PDV-3 envia pixPorAproximacao no payload do ConnectTEF somente quando habilitado', function () {
    ['company' => $company, 'branch' => $branch] = w4World();

    $captured = [];
    $fakeGateway = new class($captured) implements CardTerminalGatewayInterface
    {
        public function __construct(public array &$captured) {}

        public function createCustomer(string $document, string $requestIdentifier, string $name, ?string $email): array
        {
            return [];
        }

        public function requestIdentificationQr(string $document, string $reference): array
        {
            return [];
        }

        public function requestPayment(array $payload): array
        {
            $this->captured[] = $payload;

            return ['targets' => [['status' => 'enviado']]];
        }

        public function requestQueueRemoval(array $payload): array
        {
            return [];
        }

        public function requestPrint(array $payload): array
        {
            return [];
        }

        public function refund(array $payload): array
        {
            return [];
        }
    };

    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'POS 1',
        'mode' => PaymentTerminal::MODE_CONNECTTEF,
        'status' => PaymentTerminal::STATUS_ACTIVE,
        'external_terminal_id' => 'smartpos-123',
        'pix_nfc_enabled' => true,
    ]);

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'C', 'phone' => '41999992222']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 25, 'delivery_fee' => 0, 'discount' => 0, 'total' => 25, 'fee' => 0, 'net_value' => 25,
        'status' => 'pending', 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'pdv',
    ]);

    $svc = new CardTerminalPaymentService($fakeGateway);
    $svc->start($order, $terminal, new CardPaymentDetails(type: CardPaymentDetails::TYPE_PIX), 25.00);

    expect($captured[0]['formaPagamento'])->toBe('pix')
        ->and($captured[0]['opcoes']['pixPorAproximacao'] ?? false)->toBeTrue();

    // Desligado não envia a chave.
    $terminal->update(['pix_nfc_enabled' => false]);
    $order->payments()->update(['status' => 'failed', 'terminal_status' => 'cancelled']);
    $svc->start($order, $terminal, new CardPaymentDetails(type: CardPaymentDetails::TYPE_PIX), 25.00);

    expect(array_key_exists('pixPorAproximacao', $captured[1]['opcoes']))->toBeFalse();
});

// ---------------------------------------------------------------------------
// M-Est-1: Validade e lote com FEFO + XML <rastro> + estorno
// ---------------------------------------------------------------------------
test('M-Est-1 lê tag rastro do XML, consome lotes em ordem FEFO e devolve no cancelamento', function () {
    ['company' => $company, 'branch' => $branch] = w4World();

    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe35260112345678000199550010000001231000001234">
      <ide><nNF>123</nNF><dhEmi>2026-12-20T10:00:00-03:00</dhEmi></ide>
      <emit><CNPJ>12345678000199</CNPJ><xNome>Fornecedor Laticinios</xNome></emit>
      <dest><CNPJ>98765432000199</CNPJ></dest>
      <det nItem="1">
        <prod>
          <cProd>Q01</cProd><xProd>Queijo Mussarela</xProd><uCom>KG</uCom><qCom>5.000</qCom><vProd>150.00</vProd>
          <rastro><nLote>LOT-XML-01</nLote><dVal>2027-01-15</dVal></rastro>
        </prod>
        <imposto></imposto>
      </det>
      <total><ICMSTot><vNF>150.00</vNF></ICMSTot></total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    $parsed = app(NfeXmlParser::class)->parse($xml, $branch);
    expect($parsed['items'][0]['lot_code'])->toBe('LOT-XML-01')
        ->and($parsed['items'][0]['expires_at'])->toBe('2027-01-15');

    $item = StockItem::create([
        'company_id' => $company->id,
        'name' => 'Queijo Mussarela',
        'kind' => 'ingredient',
        'unit' => 'kg',
        'track_expiration' => true,
        'expiration_alert_days' => 7,
        'active' => true,
    ]);

    // Entrada 1 (vence mais tarde) e Entrada 2 (vence mais cedo -> FEFO consome primeiro).
    $entry1 = StockEntry::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'entry_date' => now()->toDateString(), 'total' => 100, 'status' => 'draft', 'source' => 'manual']);
    $entry1->lines()->create(['company_id' => $company->id, 'stock_item_id' => $item->id, 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1, 'quantity' => 5, 'unit_cost' => 20, 'lot_code' => 'L-TARDE', 'expires_at' => now()->addDays(20)->toDateString()]);
    app(StockEntryService::class)->post($entry1);

    $entry2 = StockEntry::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'entry_date' => now()->toDateString(), 'total' => 60, 'status' => 'draft', 'source' => 'manual']);
    $entry2->lines()->create(['company_id' => $company->id, 'stock_item_id' => $item->id, 'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1, 'quantity' => 3, 'unit_cost' => 20, 'lot_code' => 'L-CEDO', 'expires_at' => now()->addDays(5)->toDateString()]);
    app(StockEntryService::class)->post($entry2);

    $cat = ProductCategory::create(['company_id' => $company->id, 'name' => 'Pizzas', 'active' => true, 'sort_order' => 1]);
    $prod = Product::create(['company_id' => $company->id, 'product_category_id' => $cat->id, 'name' => 'Pizza', 'price' => 50, 'active' => true, 'sort_order' => 1]);
    RecipeLine::create(['company_id' => $company->id, 'product_id' => $prod->id, 'stock_item_id' => $item->id, 'quantity' => 4, 'context' => 'always']);

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'C', 'phone' => '41999993333']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 50, 'delivery_fee' => 0, 'discount' => 0, 'total' => 50, 'fee' => 0, 'net_value' => 50,
        'status' => 'paid', 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'delivery',
    ]);
    $order->items()->create(['product_id' => $prod->id, 'product_name' => 'Pizza', 'quantity' => 1, 'unit_price' => 50, 'subtotal' => 50]);

    app(SupplyStockService::class)->sync($order);

    $lotCedo = StockItemLot::where('lot_code', 'L-CEDO')->first();
    $lotTarde = StockItemLot::where('lot_code', 'L-TARDE')->first();
    expect((float) $lotCedo->remaining_quantity)->toBe(0.0)
        ->and($lotCedo->status)->toBe(StockItemLot::STATUS_DEPLETED)
        ->and((float) $lotTarde->remaining_quantity)->toBe(4.0);

    // Cancelamento devolve aos lotes originais.
    $order->update(['status' => 'cancelled', 'supply_kept_on_cancel' => false]);
    app(SupplyStockService::class)->sync($order);

    expect((float) $lotCedo->fresh()->remaining_quantity)->toBe(3.0)
        ->and((float) $lotTarde->fresh()->remaining_quantity)->toBe(5.0);

    // Alerta de lotes vencendo.
    $alertStats = app(StockLotService::class)->checkExpiringLots();
    expect($alertStats['alerted_companies'])->toBeGreaterThanOrEqual(1);
});

// ---------------------------------------------------------------------------
// M-Est-2: Cotação com fornecedores + link público + conversão em StockEntry
// ---------------------------------------------------------------------------
test('M-Est-2 gera cotação tokenizada, rejeita token inválido e converte vencedores em StockEntry', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4World();

    $item = StockItem::create(['company_id' => $company->id, 'name' => 'Farinha', 'kind' => 'ingredient', 'unit' => 'kg', 'active' => true]);
    $supA = Supplier::create(['company_id' => $company->id, 'name' => 'Fornecedor A']);
    $supB = Supplier::create(['company_id' => $company->id, 'name' => 'Fornecedor B']);

    $svc = app(PurchaseQuoteService::class);
    $quote = $svc->createQuote($branch, 'Compra semanal', [['stock_item_id' => $item->id, 'quantity' => 10]], [$supA->id, $supB->id], now()->addDays(2), $admin->id);

    $invA = $quote->invites->firstWhere('supplier_id', $supA->id);
    $invB = $quote->invites->firstWhere('supplier_id', $supB->id);
    $quoteItem = $quote->items->first();

    // Link público funciona e token falso retorna 404.
    $this->get($invA->publicUrl())->assertOk()->assertSee('Fornecedor A')->assertDontSee('Fornecedor B');
    $this->get('/cotacao/'.str_repeat('x', 40))->assertNotFound();

    $svc->submitResponse($invA, [$quoteItem->id => ['unit_price_cents' => 850, 'available' => true]], freightCents: 1000);
    $svc->submitResponse($invB, [$quoteItem->id => ['unit_price_cents' => 700, 'available' => true]], freightCents: 500);

    $cmp = $svc->compare($quote->fresh());
    expect($cmp['best_price_by_item'][$quoteItem->id]['invite_id'])->toBe($invB->id)
        ->and($cmp['best_invite_id'])->toBe($invB->id);

    $entries = $svc->convertToDraftEntries($quote->fresh());
    expect($entries)->toHaveCount(1)
        ->and($entries[0]->supplier_id)->toBe($supB->id)
        ->and((float) $entries[0]->total)->toBe(75.0)
        ->and($quote->fresh()->status)->toBe('converted');
});

// ---------------------------------------------------------------------------
// M-Est-3: Previsão de consumo por dia da semana (8 semanas)
// ---------------------------------------------------------------------------
test('M-Est-3 projeta consumo ponderado por dia da semana e converte para unidade de compra', function () {
    ['company' => $company, 'branch' => $branch] = w4World();

    $item = StockItem::create([
        'company_id' => $company->id, 'name' => 'Óleo', 'kind' => 'ingredient', 'unit' => 'l',
        'purchase_unit_name' => 'cx', 'purchase_unit_factor' => 10, 'active' => true,
    ]);
    BranchStockItem::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'stock_item_id' => $item->id, 'quantity' => 5, 'min_quantity' => 10]);

    $today = CarbonImmutable::parse('2026-12-21');
    // Duas segundas recentes (peso 2) consumindo 20 cada, e uma antiga (peso 1) consumindo 5.
    foreach ([['2026-12-14', -20], ['2026-12-07', -20], ['2026-11-09', -5]] as [$date, $qty]) {
        $m = StockItemMovement::create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'stock_item_id' => $item->id,
            'type' => StockItemMovement::TYPE_SALE, 'quantity' => $qty,
        ]);
        \Illuminate\Support\Facades\DB::table('stock_item_movements')
            ->where('id', $m->id)
            ->update(['created_at' => "{$date} 12:00:00", 'updated_at' => "{$date} 12:00:00"]);
    }

    $forecast = app(ConsumptionForecastService::class)->forecastForBranch($branch, horizonDays: 7, today: $today);
    $row = $forecast->firstWhere('stock_item_id', $item->id);

    // Média ponderada na segunda: (20*2 + 20*2 + 5*1) / (2+2+1) = 85 / 5 = 17.
    expect($row['projected_consumption'])->toBe(17.0)
        ->and($row['suggested_buy_base'])->toBe(22.0)
        ->and($row['suggested_buy_purchase'])->toBe(2.2);
});

// ---------------------------------------------------------------------------
// M-Card-3: Importar cardápio com IA (SSRF + revisão + aplicação transacional)
// ---------------------------------------------------------------------------
test('M-Card-3 bloqueia URL interna SSRF e aplica itens revisados com deduplicação de categoria', function () {
    ['company' => $company, 'admin' => $admin] = w4World();
    config(['external_api.webhooks.allow_private_hosts' => false]);

    // SSRF: endereço privado falha no job.
    $ssrfJob = MenuImportJob::create([
        'company_id' => $company->id, 'user_id' => $admin->id,
        'source_type' => 'url', 'source_ref' => 'http://127.0.0.1/admin',
        'status' => MenuImportJob::STATUS_QUEUED,
    ]);
    (new ExtractMenuWithAiJob($ssrfJob->id))->handle(app(MenuImportAiProviderInterface::class), app(\App\Services\ExternalApi\WebhookUrlGuard::class));
    expect($ssrfJob->fresh()->status)->toBe(MenuImportJob::STATUS_FAILED);

    // Extração com fake provider + sanitização + aplicação transacional.
    $fakeProvider = new class implements MenuImportAiProviderInterface
    {
        public function extract(string $sourceType, string $sourceRef, ?string $rawContent = null): array
        {
            return [
                'categories' => [[
                    'name' => 'Lanches',
                    'products' => [
                        ['name' => '<b>X-Burger</b>', 'description' => 'Pão e carne', 'price' => 28.90],
                        ['name' => 'Batata', 'description' => null, 'price' => 14.50],
                    ],
                ]],
            ];
        }
    };

    ProductCategory::create(['company_id' => $company->id, 'name' => 'lanches', 'active' => true, 'sort_order' => 1]);
    $job = MenuImportJob::create([
        'company_id' => $company->id, 'user_id' => $admin->id,
        'source_type' => 'image', 'source_ref' => 'menu-imports/fake.png',
        'status' => MenuImportJob::STATUS_QUEUED,
    ]);
    (new ExtractMenuWithAiJob($job->id))->handle($fakeProvider, app(\App\Services\ExternalApi\WebhookUrlGuard::class));
    expect($job->fresh()->status)->toBe(MenuImportJob::STATUS_READY_FOR_REVIEW)
        ->and($job->fresh()->extracted_payload['categories'][0]['products'][0]['name'])->toBe('X-Burger');

    $stats = app(MenuImportApplierService::class)->apply($company, $job->fresh(), [
        ['selected' => true, 'category' => 'Lanches', 'name' => 'X-Burger', 'price' => 28.90],
        ['selected' => false, 'category' => 'Lanches', 'name' => 'Batata', 'price' => 14.50],
    ]);

    expect($stats['categories_created'])->toBe(0)
        ->and($stats['products_created'])->toBe(1)
        ->and(Product::where('company_id', $company->id)->where('name', 'X-Burger')->exists())->toBeTrue()
        ->and(Product::where('company_id', $company->id)->where('name', 'Batata')->exists())->toBeFalse();
});

// ---------------------------------------------------------------------------
// M-Chat-6: Página pública "Loja" com SEO, JSON-LD válido e sitemap
// ---------------------------------------------------------------------------
test('M-Chat-6 renderiza página pública com JSON-LD Restaurant válido, sitemap e 404 para loja desativada', function () {
    ['company' => $company] = w4World();

    $cat = ProductCategory::create(['company_id' => $company->id, 'name' => 'Salgados', 'active' => true, 'sort_order' => 1]);
    Product::create(['company_id' => $company->id, 'product_category_id' => $cat->id, 'name' => 'Coxinha', 'price' => 8.50, 'active' => true, 'available_in_delivery' => true, 'sort_order' => 1]);
    Product::create(['company_id' => $company->id, 'product_category_id' => $cat->id, 'name' => 'Item Oculto', 'price' => 9.00, 'active' => false, 'available_in_delivery' => true, 'sort_order' => 2]);

    $resp = $this->get(route('public.store', ['company' => $company->slug]))->assertOk();
    $html = $resp->getContent();
    expect($html)->toContain('Coxinha')->not->toContain('Item Oculto');

    preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
    $jsonLd = json_decode($m[1] ?? '', true);
    expect($jsonLd)->toBeArray()
        ->and($jsonLd['@type'])->toBe('Restaurant')
        ->and($jsonLd['hasMenu']['hasMenuSection'][0]['hasMenuItem'][0]['name'])->toBe('Coxinha');

    $this->get(route('public.store.sitemap'))->assertOk()->assertSee($company->slug);

    $company->update(['public_store_enabled' => false]);
    $this->get(route('public.store', ['company' => $company->slug]))->assertNotFound();
});

// ---------------------------------------------------------------------------
// N6: Reservas, capacidade por faixa e alocação em mesa/comanda
// ---------------------------------------------------------------------------
test('N6 bloqueia overbooking na faixa horária e aloca reserva em mesa abrindo comanda', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4World();

    $svc = app(ReservationService::class);
    $svc->settingsFor($branch)->update([
        'reservations_enabled' => true,
        'waitlist_enabled' => true,
        'max_covers_per_slot' => 6,
        'max_party_size' => 6,
    ]);

    $slot = now()->addDay()->setTime(20, 0);
    $res1 = $svc->createReservation($branch, 'Ana', '41999990001', 4, $slot);
    expect($res1->status)->toBe('confirmed');

    // Mais 4 pessoas estoura o limite de 6 na faixa.
    expect(fn () => $svc->createReservation($branch, 'Bruno', '41999990002', 4, $slot))
        ->toThrow(ValidationException::class);

    // Senta numa mesa e abre comanda.
    $table = RestaurantTable::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'number' => 5, 'active' => true]);
    $seated = $svc->seatReservation($res1, $table, openTab: true, attendantId: $admin->id);
    expect($seated['reservation']->status)->toBe('seated')
        ->and($seated['tab'])->not->toBeNull()
        ->and($seated['tab']->is_open_tab)->toBeTrue();

    // Fila de espera funciona e página pública abre.
    $entry = $svc->joinWaitlist($branch, 'Carlos', '41999990003', 2);
    expect($entry->position)->toBe(1);
    $this->get(route('public.reservations', ['company' => $company->slug]))->assertOk();
});

// ---------------------------------------------------------------------------
// N3 Fase 2: Entrega terceirizada + webhook idempotente + Financeiro
// ---------------------------------------------------------------------------
test('N3 fase 2 cota, solicita entrega parceira, processa webhook idempotente e lança custo no Financeiro', function () {
    ['company' => $company, 'branch' => $branch] = w4World();

    $fakeProvider = new class implements DeliveryProviderInterface
    {
        public function name(): string
        {
            return 'ifood_envios';
        }

        public function quote(Order $order): array
        {
            return ['quote_id' => 'qt-1', 'fee_cents' => 1290, 'eta_pickup_minutes' => 8, 'eta_delivery_minutes' => 25, 'expires_at' => now()->addMinutes(5)->toIso8601String()];
        }

        public function requestDelivery(Order $order, string $quoteId): array
        {
            return ['external_id' => 'ext-999', 'status' => ExternalDelivery::STATUS_REQUESTED, 'fee_cents' => 1290, 'tracking_url' => 'https://track.example/999', 'raw' => []];
        }

        public function cancelDelivery(ExternalDelivery $delivery, string $reason): void {}

        public function parseWebhook(Request $request): array
        {
            return [
                'event_key' => (string) $request->input('event_id'),
                'external_id' => (string) $request->input('external_id'),
                'status' => (string) $request->input('status'),
                'driver_name' => 'Moto Parceiro',
                'driver_phone_masked' => '41****9999',
                'tracking_url' => 'https://track.example/999',
                'final_fee_cents' => 1290,
                'raw' => $request->all(),
            ];
        }
    };
    app()->instance(DeliveryProviderInterface::class, $fakeProvider);

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cli', 'phone' => '41999994444']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 60, 'delivery_fee' => 8, 'discount' => 0, 'total' => 68, 'fee' => 0, 'net_value' => 68,
        'status' => 'ready', 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'delivery',
    ]);

    $svc = app(ExternalDeliveryService::class);
    $quote = $svc->quote($order);
    $delivery = $svc->request($order, $quote['quote_id'], $quote['fee_cents']);

    expect($delivery->external_id)->toBe('ext-999')
        ->and($order->fresh()->status)->toBe('out_for_delivery');

    // Webhook de entrega concluída (2x para testar idempotência).
    $payload = ['event_id' => 'evt-del-1', 'external_id' => 'ext-999', 'status' => 'delivered'];
    $this->postJson('/webhooks/delivery/ifood_envios', $payload)->assertOk()->assertJson(['status' => 'processed']);
    $this->postJson('/webhooks/delivery/ifood_envios', $payload)->assertOk()->assertJson(['status' => 'duplicate']);

    expect($delivery->fresh()->status)->toBe(ExternalDelivery::STATUS_DELIVERED)
        ->and($order->fresh()->status)->toBe('delivered')
        ->and(FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'external_delivery')->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// M-Fin-2: Open Finance extrato automático idempotente + alerta de vencimento
// ---------------------------------------------------------------------------
test('Open Finance desligado ignora webhooks sem enfileirar sincronização', function () {
    Illuminate\Support\Facades\Queue::fake();

    expect(OpenFinanceSyncService::enabledFor(1))->toBeFalse();
    $this->postJson('/webhooks/open-finance/pluggy', ['event' => 'transactions/created'])
        ->assertOk()->assertJson(['status' => 'disabled']);
    Illuminate\Support\Facades\Queue::assertNothingPushed();
});

test('M-Fin-2 importa extrato Open Finance sem duplicar e notifica consentimento próximo do vencimento', function () {
    config(['finance.open_finance_enabled' => true]);
    ['company' => $company] = w4World();

    app(FinanceSetupService::class)->ensure($company);
    $account = FinanceAccount::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Banco Itaú',
        'type' => 'bank',
        'active' => true,
    ]);

    $fakeOpenFinance = new class implements OpenFinanceProviderInterface
    {
        public function name(): string
        {
            return 'pluggy';
        }

        public function createConnectToken(Company $company, FinanceAccount $account): array
        {
            return ['connect_token' => 'tok', 'expires_at' => null];
        }

        public function listAccounts(string $externalItemId): array
        {
            return [];
        }

        public function fetchTransactions(string $externalAccountId, \Carbon\CarbonInterface $from, \Carbon\CarbonInterface $to): array
        {
            return [
                ['external_id' => 'tx-of-1', 'posted_at' => now()->toDateString(), 'amount_cents' => 15000, 'memo' => 'PIX RECEBIDO', 'payee' => 'Cliente'],
                ['external_id' => 'tx-of-2', 'posted_at' => now()->toDateString(), 'amount_cents' => -4500, 'memo' => 'TARIFA BANCARIA', 'payee' => 'Banco'],
            ];
        }

        public function revokeConnection(string $externalItemId): void {}

        public function parseWebhook(Request $request): array
        {
            return ['event_type' => 'transactions/created', 'external_item_id' => 'item-1', 'external_account_id' => 'acc-1'];
        }
    };
    app()->instance(OpenFinanceProviderInterface::class, $fakeOpenFinance);

    $conn = BankOpenFinanceConnection::create([
        'company_id' => $company->id,
        'finance_account_id' => $account->id,
        'provider' => 'pluggy',
        'external_item_id' => 'item-1',
        'external_account_id' => 'acc-1',
        'consent_expires_at' => now()->addDays(10),
        'status' => BankOpenFinanceConnection::STATUS_ACTIVE,
    ]);

    $sync = app(OpenFinanceSyncService::class);
    $first = $sync->syncConnection($conn);
    $second = $sync->syncConnection($conn->fresh());

    expect($first['imported'])->toBe(2)
        ->and($second['imported'])->toBe(0)
        ->and(BankTransaction::withoutGlobalScopes()->where('account_id', $account->id)->count())->toBe(2);

    expect($sync->notifyExpiringConsents())->toBe(1)
        ->and($sync->notifyExpiringConsents())->toBe(0);
});

// ---------------------------------------------------------------------------
// Revisão UX/fluxo da Onda 4 (estoque, cardápio IA, Open Finance, trial)
// ---------------------------------------------------------------------------
test('cotação: fornecedor que não cobre todos os itens nunca vira o "menor total"', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4World();

    $a = StockItem::create(['company_id' => $company->id, 'name' => 'Carne', 'kind' => 'ingredient', 'unit' => 'kg', 'active' => true]);
    $b = StockItem::create(['company_id' => $company->id, 'name' => 'Queijo', 'kind' => 'ingredient', 'unit' => 'kg', 'active' => true]);
    $supA = Supplier::create(['company_id' => $company->id, 'name' => 'So Carne']);
    $supB = Supplier::create(['company_id' => $company->id, 'name' => 'Completo']);

    $svc = app(PurchaseQuoteService::class);
    $quote = $svc->createQuote($branch, 'Mix', [['stock_item_id' => $a->id, 'quantity' => 10], ['stock_item_id' => $b->id, 'quantity' => 4]], [$supA->id, $supB->id], now()->addDays(2), $admin->id);
    $invA = $quote->invites->firstWhere('supplier_id', $supA->id);
    $invB = $quote->invites->firstWhere('supplier_id', $supB->id);
    [$qa, $qb] = [$quote->items->firstWhere('stock_item_id', $a->id), $quote->items->firstWhere('stock_item_id', $b->id)];

    $svc->submitResponse($invA, [$qa->id => ['unit_price_cents' => 2000, 'available' => true], $qb->id => ['unit_price_cents' => 0, 'available' => false]]);
    $svc->submitResponse($invB, [$qa->id => ['unit_price_cents' => 2200, 'available' => true], $qb->id => ['unit_price_cents' => 4000, 'available' => true]]);

    $cmp = $svc->compare($quote->fresh());

    expect($cmp['totals_by_invite'][$invA->id])->toBeLessThan($cmp['totals_by_invite'][$invB->id])
        ->and($cmp['coverage_by_invite'][$invA->id])->toBe(1)
        ->and($cmp['coverage_by_invite'][$invB->id])->toBe(2)
        ->and($cmp['best_invite_id'])->toBe($invB->id)
        ->and(CompanyNotification::where('company_id', $company->id)->where('type', 'stock_quote_response')->count())->toBe(2);
});

test('cotação pública exige preço para item marcado como disponível', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4World();
    $item = StockItem::create(['company_id' => $company->id, 'name' => 'Farinha', 'kind' => 'ingredient', 'unit' => 'kg', 'active' => true]);
    $sup = Supplier::create(['company_id' => $company->id, 'name' => 'Fornecedor A']);
    $quote = app(PurchaseQuoteService::class)->createQuote($branch, 'Semanal', [['stock_item_id' => $item->id, 'quantity' => 5]], [$sup->id], now()->addDays(2), $admin->id);
    $invite = $quote->invites->first();
    $qi = $quote->items->first();

    Livewire\Livewire::test(App\Livewire\Public\PurchaseQuoteForm::class, ['token' => basename($invite->publicUrl())])
        ->set("available.{$qi->id}", true)
        ->set("prices.{$qi->id}", '')
        ->call('submit')
        ->assertHasErrors(["prices.{$qi->id}"]);

    expect($invite->fresh()->responded_at)->toBeNull();
});

test('importação de cardápio: aplicar duas vezes não duplica produtos e extração vazia vira erro claro', function () {
    ['company' => $company, 'admin' => $admin] = w4World();

    $job = MenuImportJob::create([
        'company_id' => $company->id, 'user_id' => $admin->id,
        'source_type' => 'text', 'source_ref' => 'menu-imports/x.txt',
        'status' => MenuImportJob::STATUS_READY_FOR_REVIEW,
        'extracted_payload' => ['categories' => []],
    ]);
    $rows = [['selected' => true, 'category' => 'Lanches', 'name' => 'X-Salada', 'price' => 20]];

    $applier = app(MenuImportApplierService::class);
    $applier->apply($company, $job->fresh(), $rows);
    expect(fn () => $applier->apply($company, $job->fresh(), $rows))->toThrow(ValidationException::class);
    expect(Product::where('company_id', $company->id)->where('name', 'X-Salada')->count())->toBe(1);

    $empty = new class implements MenuImportAiProviderInterface
    {
        public function extract(string $sourceType, string $sourceRef, ?string $rawContent = null): array
        {
            return ['categories' => []];
        }
    };
    $job2 = MenuImportJob::create([
        'company_id' => $company->id, 'user_id' => $admin->id,
        'source_type' => 'image', 'source_ref' => 'menu-imports/y.png', 'status' => MenuImportJob::STATUS_QUEUED,
    ]);
    (new ExtractMenuWithAiJob($job2->id))->handle($empty, app(App\Services\ExternalApi\WebhookUrlGuard::class));

    expect($job2->fresh()->status)->toBe(MenuImportJob::STATUS_FAILED)
        ->and($job2->fresh()->error_message)->toContain('Não encontramos itens');
});

test('importação de cardápio: redirect para endereço interno é recusado (SSRF)', function () {
    ['company' => $company, 'admin' => $admin] = w4World();
    config(['external_api.webhooks.allow_private_hosts' => false]);

    $guard = new class extends App\Services\ExternalApi\WebhookUrlGuard
    {
        protected function resolve(string $host): array
        {
            return $host === 'cardapio.example' ? ['93.184.216.34'] : ['10.0.0.5'];
        }
    };
    Illuminate\Support\Facades\Http::fake(['cardapio.example/*' => Illuminate\Support\Facades\Http::response('', 302, ['Location' => 'https://interno.example/admin'])]);

    $job = MenuImportJob::create([
        'company_id' => $company->id, 'user_id' => $admin->id,
        'source_type' => 'url', 'source_ref' => 'https://cardapio.example/menu', 'status' => MenuImportJob::STATUS_QUEUED,
    ]);
    (new ExtractMenuWithAiJob($job->id))->handle(app(MenuImportAiProviderInterface::class), $guard);

    expect($job->fresh()->status)->toBe(MenuImportJob::STATUS_FAILED)
        ->and($job->fresh()->error_message)->toContain('interno');
    Illuminate\Support\Facades\Http::assertNotSent(fn ($r) => str_contains($r->url(), 'interno.example'));
});

test('Open Finance: webhook sem identificador não dispara sync e falha do provedor marca a conexão com erro', function () {
    config(['finance.open_finance_enabled' => true]);
    ['company' => $company] = w4World();
    app(FinanceSetupService::class)->ensure($company);
    $account = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Banco', 'type' => 'bank', 'active' => true]);
    $conn = BankOpenFinanceConnection::create([
        'company_id' => $company->id, 'finance_account_id' => $account->id, 'provider' => 'pluggy',
        'external_item_id' => 'item-1', 'external_account_id' => 'acc-1', 'status' => BankOpenFinanceConnection::STATUS_ACTIVE,
    ]);

    Illuminate\Support\Facades\Queue::fake();
    $this->postJson('/webhooks/open-finance/pluggy', ['event' => 'transactions/created'])
        ->assertOk()->assertJson(['status' => 'ignored', 'matched' => 0]);
    Illuminate\Support\Facades\Queue::assertNothingPushed();

    $failing = new class implements OpenFinanceProviderInterface
    {
        public function name(): string
        {
            return 'pluggy';
        }

        public function createConnectToken(Company $company, FinanceAccount $account): array
        {
            return ['connect_token' => 't', 'expires_at' => null];
        }

        public function listAccounts(string $externalItemId): array
        {
            return [];
        }

        public function fetchTransactions(string $externalAccountId, Carbon\CarbonInterface $from, Carbon\CarbonInterface $to): array
        {
            throw new RuntimeException('HTTP 500');
        }

        public function revokeConnection(string $externalItemId): void {}

        public function parseWebhook(Request $request): array
        {
            return ['event_type' => 'x', 'external_item_id' => null, 'external_account_id' => null];
        }
    };
    app()->instance(OpenFinanceProviderInterface::class, $failing);

    $result = app(OpenFinanceSyncService::class)->syncConnection($conn);
    expect($result['status'])->toBe('error')
        ->and($conn->fresh()->status)->toBe(BankOpenFinanceConnection::STATUS_LOGIN_ERROR);
});

test('x-admin.alert aceita type como apelido de variant', function () {
    $html = Illuminate\Support\Facades\Blade::render('<x-admin.alert type="success">Feito</x-admin.alert>');

    expect($html)->toContain('Feito')->toContain('green-50');
});

test('FEFO: rascunho guarda lote e validade, e lançar sem eles é barrado para insumo rastreado', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4World();
    config(['stock.fefo_enabled' => true]);
    $item = StockItem::create([
        'company_id' => $company->id, 'name' => 'Queijo', 'kind' => 'ingredient', 'unit' => 'kg', 'active' => true,
        'track_expiration' => true, 'expiration_alert_days' => 7,
    ]);

    $component = Livewire\Livewire::actingAs($admin)->test(App\Livewire\Admin\Stock\Entries::class)
        ->call('openCreate')
        ->set('form_branch_id', (string) $branch->id)
        ->call('addLine', $item->id)
        ->set('lines.0.qty', '3')
        ->set('lines.0.unit_cost', '10');

    $component->call('saveAndPost')->assertHasErrors(['lines.0.lot_code', 'lines.0.expires_at']);

    $component->set('lines.0.lot_code', 'L-77')->set('lines.0.expires_at', now()->addDays(20)->toDateString())->call('saveDraft');

    $entry = StockEntry::withoutGlobalScopes()->where('company_id', $company->id)->latest('id')->first();
    $line = $entry->lines()->first();

    expect($line->lot_code)->toBe('L-77')
        ->and($line->expires_at?->toDateString())->toBe(now()->addDays(20)->toDateString());
});
