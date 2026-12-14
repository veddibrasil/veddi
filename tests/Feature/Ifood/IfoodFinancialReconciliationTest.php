<?php

use App\Contracts\IfoodGatewayContract;
use App\Models\CompanyWalletEntry;
use App\Models\FinanceEntry;
use App\Models\FinanceMarketplaceSettlement;
use App\Models\Order;
use App\Services\Ifood\IfoodFinancialReconciliationService;
use App\Services\Payment\PaymentOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function enableFinanceForIfood(array $ctx): void
{
    config()->set('finance.enabled', true);
    config()->set('finance.company_ids', []);
    $ctx['company']->forceFill([
        'finance_module_enabled' => true,
        'finance_settings' => ['marketplaces' => ['ifood' => ['commission_pct' => 12, 'payout_weekday' => 3]]],
    ])->save();
}

function makeSettledIfoodOrder(array $ctx, float $fee = 2.00): Order
{
    return Order::create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'customer_id' => \App\Models\Customer::withoutGlobalScopes()->create([
            'company_id' => $ctx['company']->id,
            'name' => 'Cliente',
            'phone' => '11977776666',
        ])->id,
        'subtotal' => 50.00,
        'total' => 50.00,
        'discount' => 0,
        'fee' => $fee,
        'net_value' => 50.00 - $fee,
        'status' => 'preparing',
        'payment_method' => 'ifood',
        'order_type' => 'delivery',
        'channel' => 'ifood',
        'external_order_id' => 'ifood-order-settle-1',
    ]);
}

test('processIfoodPayments nunca dispara chamada HTTP de cobrança', function () {
    $ctx = ifoodContext('pay1');
    $order = makeSettledIfoodOrder($ctx);

    Http::fake();

    app(PaymentOrchestrator::class)->processIfoodPayments($order, 50.00, 0.0);

    Http::assertNothingSent();
});

test('R5: reconcile corrige a comissão do recebível no razão novo e não grava na carteira legada', function () {
    $ctx = ifoodContext('rec1');
    enableFinanceForIfood($ctx);
    $order = makeSettledIfoodOrder($ctx, fee: 2.00);

    $daily = FinanceEntry::withoutGlobalScopes()->where('company_id', $ctx['company']->id)->where('source_type', 'daily_receivable')->sole();
    expect((float) $daily->expected_fee)->toBe(6.0); // 12% de 50,00

    $gateway = Mockery::mock(IfoodGatewayContract::class);
    $gateway->shouldReceive('getSettlements')->once()->andReturn([
        ['id' => 'settle-001', 'orderId' => $order->external_order_id, 'type' => 'ORDER', 'netAmount' => 41.00],
    ]);

    (new IfoodFinancialReconciliationService($gateway))->reconcile($ctx['integration'], now()->subDay(), now());

    $settlement = FinanceMarketplaceSettlement::withoutGlobalScopes()->where('ref', 'settle-001')->sole();
    expect($settlement->status)->toBe('adjusted')
        ->and((float) $settlement->commission)->toBe(9.0)
        ->and((float) $daily->fresh()->expected_fee)->toBe(9.0)
        ->and(CompanyWalletEntry::count())->toBe(0);
});

test('R5: reconcile é idempotente — mesmo settlement processado duas vezes não duplica nada', function () {
    $ctx = ifoodContext('rec2');
    enableFinanceForIfood($ctx);
    $order = makeSettledIfoodOrder($ctx);

    $gateway = Mockery::mock(IfoodGatewayContract::class);
    $gateway->shouldReceive('getSettlements')->twice()->andReturn([
        ['id' => 'settle-002', 'orderId' => $order->external_order_id, 'type' => 'ORDER', 'netAmount' => 41.00],
    ]);

    $service = new IfoodFinancialReconciliationService($gateway);
    $service->reconcile($ctx['integration'], now()->subDay(), now());
    $service->reconcile($ctx['integration'], now()->subDay(), now());

    expect(FinanceMarketplaceSettlement::withoutGlobalScopes()->where('ref', 'settle-002')->count())->toBe(1)
        ->and((float) FinanceEntry::withoutGlobalScopes()->where('source_type', 'daily_receivable')->sole()->expected_fee)->toBe(9.0);
});

test('R5: settlement de cancelamento não vira linha de repasse', function () {
    $ctx = ifoodContext('rec3');
    enableFinanceForIfood($ctx);
    $order = makeSettledIfoodOrder($ctx);

    $gateway = Mockery::mock(IfoodGatewayContract::class);
    $gateway->shouldReceive('getSettlements')->once()->andReturn([
        ['id' => 'settle-003', 'orderId' => $order->external_order_id, 'type' => 'CANCELLATION', 'netAmount' => -44.50],
    ]);

    (new IfoodFinancialReconciliationService($gateway))->reconcile($ctx['integration'], now()->subDay(), now());

    expect(FinanceMarketplaceSettlement::withoutGlobalScopes()->count())->toBe(0)
        ->and(CompanyWalletEntry::count())->toBe(0);
});

test('R5: empresa sem o módulo financeiro não grava nada', function () {
    $ctx = ifoodContext('rec5');
    $order = makeSettledIfoodOrder($ctx);

    $gateway = Mockery::mock(IfoodGatewayContract::class);
    $gateway->shouldNotReceive('getSettlements');

    (new IfoodFinancialReconciliationService($gateway))->reconcile($ctx['integration'], now()->subDay(), now());

    expect(FinanceMarketplaceSettlement::withoutGlobalScopes()->count())->toBe(0)
        ->and(CompanyWalletEntry::count())->toBe(0);
});

test('reconcile ignora settlement de pedido não encontrado sem lançar exceção', function () {
    $ctx = ifoodContext('rec4');
    enableFinanceForIfood($ctx);

    $gateway = Mockery::mock(IfoodGatewayContract::class);
    $gateway->shouldReceive('getSettlements')->once()->andReturn([
        ['id' => 'settle-004', 'orderId' => 'ifood-order-inexistente', 'type' => 'ORDER', 'netAmount' => 10.00],
    ]);

    (new IfoodFinancialReconciliationService($gateway))->reconcile($ctx['integration'], now()->subDay(), now());

    expect(FinanceMarketplaceSettlement::withoutGlobalScopes()->count())->toBe(0)
        ->and(CompanyWalletEntry::count())->toBe(0);
});
