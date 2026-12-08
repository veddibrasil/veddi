<?php

use App\Contracts\CardTerminalGatewayInterface;
use App\Enums\OrderCancellationReason;
use App\Jobs\FlagStaleCardTerminalPaymentsJob;
use App\Livewire\Admin\Pdv\CardChargeReconciliation;
use App\Livewire\Admin\Pdv\Terminal;
use App\Livewire\Admin\Settings\CardTerminalSettings;
use App\Models\CompanyNotification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Kiosk\KioskOrderStatus;
use App\Services\Order\OrderService;
use App\Services\Payment\Terminal\CardChargeReconciler;
use App\Services\Payment\Terminal\CardTerminalPaymentResolver;
use App\Services\Payment\Terminal\CardTerminalRefundResolver;
use App\Services\Pdv\CashClosingReportService;
use App\Support\CardTerminal\PendingReconciliationCount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Fakes\FakeCardTerminalGateway;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Kiosk/helpers.php';

beforeEach(function () {
    $this->gateway = new FakeCardTerminalGateway;
    app()->instance(CardTerminalGatewayInterface::class, $this->gateway);
});

// ── P0-1 · Totem double-tap ─────────────────────────────────────────────────

test('P0-1: toque duplo em pagar ou tentar novamente no totem é idempotente e não lança 403', function () {
    $ctx = kioskWithCard();

    $screen = kioskScreen($ctx)
        ->call('start')
        ->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)
        ->call('checkout')
        ->call('toIdentify')
        ->call('skipIdentity')
        ->call('pay', 'card', 'credit')
        ->assertSet('step', 'card_wait')
        // Segundo toque rápido no botão enquanto já está aguardando a maquininha.
        ->call('pay', 'card', 'credit')
        ->assertStatus(200)
        ->assertSet('step', 'card_wait');

    expect(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1);

    // Recusa e toque duplo em retryCard: também idempotente, sem 403.
    $payment = Payment::query()->sole();
    app(CardTerminalPaymentResolver::class)->declined([
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => $ctx['document'],
        'resultadoSmartPOS' => ['mensagemOperador' => '51 - SALDO INSUFICIENTE'],
    ]);

    $screen->call('poll')
        ->assertSet('step', 'failed')
        ->call('retryCard', 'debit')
        ->assertSet('step', 'card_wait')
        ->call('retryCard', 'debit')
        ->assertStatus(200)
        ->assertSet('step', 'card_wait');

    expect(Payment::query()->count())->toBe(2);
});

// ── P0-2 · Totem PIN após 30 minutos ────────────────────────────────────────

test('P0-2: atendente com PIN consegue liberar cobrança travada no totem mesmo após 30 minutos', function () {
    $this->gateway->queueRemovalResponse = ['status' => 'falha_remocao'];
    $ctx = kioskWithCard();
    $ctx['kiosk']->forceFill(['admin_pin_hash' => Hash::make('2468')])->save();
    $ctx['kiosk'] = $ctx['kiosk']->fresh();

    $screen = kioskScreen($ctx)
        ->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'credit')
        ->call('cancelPayment')
        ->assertSet('step', 'card_cancel');

    $this->travel(45)->minutes();

    $screen->set('pin', '2468')
        ->call('releaseCancelledCharge')
        ->assertSet('step', 'attract');

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('cancelled')
        ->and(Payment::query()->sole()->status)->toBe('failed')
        ->and(app(KioskOrderService::class)->hasOpenCharge($ctx['kiosk']->fresh()))->toBeFalse();
});

// ── P1-3 · Totem liberação por PIN em no_reply e payment bloqueado ──────────

test('P1-3: atendente com PIN libera cobrança travada pela tela no_reply e pela tela payment mantendo o carrinho do novo cliente', function () {
    $this->gateway->queueRemovalResponse = ['status' => 'falha_remocao'];
    $ctx = kioskWithCard();
    $ctx['kiosk']->forceFill(['admin_pin_hash' => Hash::make('2468')])->save();
    $ctx['kiosk'] = $ctx['kiosk']->fresh();

    // Fluxo 1: libera direto na tela no_reply.
    $screen = kioskScreen($ctx)
        ->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'credit')
        ->call('cardNoReply')
        ->assertSet('step', 'no_reply')
        ->assertSee('Sou atendente')
        ->set('pin', '2468')
        ->call('releaseCancelledCharge')
        ->assertSet('step', 'attract');

    expect(app(KioskOrderService::class)->hasOpenCharge($ctx['kiosk']->fresh()))->toBeFalse();

    // Fluxo 2: cobrança travada do cliente anterior, tela volta ao início, novo cliente chega em payment.
    $screen->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'credit')
        ->call('cardNoReply')
        ->call('restart')
        ->assertSet('step', 'attract');

    $screen->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->assertSet('step', 'payment')
        ->assertSee('cobrança anterior pendente')
        ->assertSee('Sou atendente')
        ->set('pin', '2468')
        ->call('releaseCancelledCharge')
        ->assertSet('step', 'payment')
        ->assertSee('Maquininha liberada');

    expect(app(KioskOrderService::class)->hasOpenCharge($ctx['kiosk']->fresh()))->toBeFalse()
        ->and($screen->get('cart'))->not->toBeEmpty();
});

// ── P0-3 · Cancelamento com maquininha preserva insumos, motivo e autor ─────

test('P0-3: cancelamento de pedido pago na maquininha preserva escolha de insumos e grava motivo/autor ao confirmar estorno', function () {
    $ctx = kioskWithCard();
    $screen = kioskScreen($ctx)
        ->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'credit');

    $payment = Payment::query()->sole();
    $order = Order::withoutGlobalScopes()->sole();

    app(CardTerminalPaymentResolver::class)->approved([
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => $ctx['document'],
        'valorCentavos' => 2500,
        'formaPagamento' => 'credito',
        'autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'N1', 'dadosFinalizacao' => 'D1', 'tipoPagamento' => 'credito', 'dataTransacao' => '08122026', 'horaTransacao' => '101010'],
    ]);

    $admin = \App\Models\User::factory()->create(['is_super_admin' => true]);

    expect(app(OrderService::class)->cancelOrderAsAdmin($order->fresh(), $admin->id, 'Cliente desistiu antes do preparo', supplyKeptOnCancel: false))
        ->toBeFalse();

    expect($order->fresh()->supply_kept_on_cancel)->toBeFalse()
        ->and($this->gateway->refunds)->toHaveCount(1);

    $refund = PaymentRefund::withoutGlobalScopes()->sole();
    app(CardTerminalRefundResolver::class)->approved([
        'referencia' => $refund->external_refund_id,
        'documentoCliente' => $ctx['document'],
        'status' => 'estornado',
    ]);

    $order->refresh();
    expect($order->status)->toBe('refunded')
        ->and($order->supply_kept_on_cancel)->toBeFalse()
        ->and($order->cancellation_reason)->toBe('Cliente desistiu antes do preparo')
        ->and($order->cancelled_by)->toBe($admin->id)
        ->and($order->cancelled_at)->not->toBeNull();
});

// ── P0-4 & P0-5 & P1-1 & P1-4 · PDV sessão, modal cancelar, timeout e caixa ─

test('P0-4, P0-5 e P1-4: PDV distingue status na sessão, avisa estorno real no modal e alerta no fechamento de caixa', function () {
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    // 1. Venda pendente na maquininha deixada para conciliação.
    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    $pendingOrder = Order::withoutGlobalScopes()->firstOrFail();
    $pendingPayment = Payment::where('order_id', $pendingOrder->id)->firstOrFail();
    $pendingPayment->update(['terminal_requested_at' => now()->subMinutes(5)]);

    $component->call('leaveTerminalChargeForReview')
        ->assertSet('step', 'catalog');

    // Pedidos da sessão NÃO pode mostrar badge verde "Pago" para pedido aguardando maquininha.
    $component->set('showSessionHistory', true)
        ->assertSee('Ag. maquininha')
        ->assertDontSeeHtml('>Pago</span>');

    // Fechamento de caixa avisa da pendência e relatório não infla faturamento com awaiting_payment.
    $component->call('proceedToCloseCash')
        ->assertSee('pendente neste turno');

    $session = \App\Models\PdvCashSession::withoutGlobalScopes()->latest()->firstOrFail();
    $report = app(CashClosingReportService::class)->build($session);
    expect($report['revenue'])->toBe(0.0)
        ->and($report['orders_count'])->toBe(0)
        ->and($report['pending_terminal_count'])->toBe(1);

    // 2. Venda paga na maquininha: modal de cancelamento informa que enviará estorno real.
    $component->call('cancelCloseCash')
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    $paidPayment = Payment::latest('id')->firstOrFail();
    $paidOrder = $paidPayment->order;

    app(CardTerminalPaymentResolver::class)->approved([
        'referencia' => $paidPayment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800,
        'formaPagamento' => 'credito',
        'autorizacao' => ['codigo' => 'A2', 'numeroTransacao' => 'N2', 'dadosFinalizacao' => 'D2', 'tipoPagamento' => 'credito', 'dataTransacao' => '08122026', 'horaTransacao' => '102010'],
    ]);

    $component->call('checkTerminalPayment')
        ->assertSet('step', 'catalog')
        ->call('openCancelOrderModal', $paidOrder->id)
        ->assertSet('cancelModalTerminalMode', 'paid')
        ->assertSee('Enviar estorno à maquininha')
        ->assertDontSee('sem reembolso automático')
        ->set('cancelReasonCode', OrderCancellationReason::cases()[0]->value)
        ->call('cancelPdvOrder', $paidOrder->id);

    // Após enviar estorno, histórico da sessão exibe "Estorno na maquininha".
    $component->set('showSessionHistory', true)
        ->assertSee('Estorno na maquininha')
        ->assertSee('Acompanhar estorno');
});

test('P1-1: timeout/5xx no envio do PDV não afirma "Nada foi cobrado" e orienta conferir a maquininha', function () {
    $this->gateway->failWith = 'CONEXAO';
    $this->gateway->failRetryable = true;

    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'payment')
        ->assertSee('Confira a tela da maquininha')
        ->assertDontSee('Nada foi cobrado.');
});

// ── P1-2 & P1-5 · Alertas no sino, badge conciliação e valorFormatado R$ ────

test('P1-2 e P1-5: job stale e aprovação tardia no PDV geram notificação; R$ em valorFormatado funciona; conciliação manual não vira falso positivo', function () {
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder');

    $payment = Payment::query()->sole();
    $payment->update(['terminal_requested_at' => now()->subMinutes(15)]);

    expect(PendingReconciliationCount::for($ctx['company'], $ctx['admin']))->toBe(1);

    // Job de cobrança parada gera notificação no sino.
    (new FlagStaleCardTerminalPaymentsJob)->handle();

    expect(CompanyNotification::where('company_id', $ctx['company']->id)->where('type', 'card_needs_review')->exists())->toBeTrue();

    // Conciliação manual não aparece como falso positivo em approvedAfterCancel se o pedido for cancelado depois.
    app(CardChargeReconciler::class)->reconcile($payment->fresh(), $ctx['admin']->id, 'NSU-999', 'AUTH-1', 'credit');
    $payment->order->update(['status' => 'cancelled']);

    expect(Livewire::test(CardChargeReconciliation::class)->get('approvedAfterCancel'))->toHaveCount(0)
        ->and(PendingReconciliationCount::for($ctx['company'], $ctx['admin']))->toBe(0);

    // Nova cobrança cancelada no PDV com aprovação tardia + valorFormatado com prefixo "R$ ".
    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->call('cancelTerminalCharge')
        ->call('confirmTerminalChargeNotPaid');

    $latePayment = Payment::latest('id')->firstOrFail();

    app(CardTerminalPaymentResolver::class)->approved([
        'referencia' => $latePayment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorFormatado' => 'R$ 8,00',
        'formaPagamento' => 'credito',
    ]);

    expect((float) $latePayment->fresh()->amount)->toBe(8.0)
        ->and($latePayment->fresh()->terminal_status)->toBe('needs_review')
        ->and(CompanyNotification::where('company_id', $ctx['company']->id)->where('type', 'card_paid_after_cancel')->exists())->toBeTrue();
});

// ── P2-1 & P2-3 & P2-5 · RECEBIDA_POS, recusas amigáveis e saúde ────────────

test('P2-1: webhook RECEBIDA_POS atualiza cobrança pendente no PDV e no Totem sem concluir financeiramente', function () {
    config()->set('connecttef.webhook_token', 'segredo-teste');
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal')
        ->assertSee('2. Aguardando máquina');

    $payment = Payment::query()->sole();

    // Documento errado é ignorado.
    $this->withToken('segredo-teste')
        ->postJson('/webhooks/connecttef', [
            'statusOperacao' => 'RECEBIDA_POS',
            'identificacao' => $payment->terminal_charge_id,
            'cnpj' => '00000000000100',
        ])->assertOk();

    expect($payment->fresh()->terminal_status)->toBe('sent');

    // Documento correto marca RECEBIDA_POS e atualiza a UI do PDV.
    $this->withToken('segredo-teste')
        ->postJson('/webhooks/connecttef', [
            'statusOperacao' => 'RECEBIDA_POS',
            'identificacao' => $payment->terminal_charge_id,
            'cnpj' => PDV_CT_DOC,
        ])->assertOk();

    expect($payment->fresh()->terminal_status)->toBe(Payment::TERMINAL_RECEIVED)
        ->and($payment->fresh()->status)->toBe('pending');

    $component->call('checkTerminalPayment')
        ->assertSet('step', 'awaiting_terminal')
        ->assertSee('2. Na maquininha');
});

test('P2-3: KioskOrderStatus traduz códigos técnicos da credenciadora para linguagem clara ao cliente', function () {
    $ctx = kioskWithCard();
    kioskScreen($ctx)
        ->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'credit');

    $order = Order::withoutGlobalScopes()->sole();
    $payment = Payment::query()->sole();

    $payment->update(['status' => 'failed', 'terminal_status' => 'declined', 'terminal_message' => '51 - SALDO INSUFICIENTE']);
    expect(app(KioskOrderStatus::class)->for($order)['message'])->toBe('Saldo insuficiente. Tente outro cartão ou forma de pagamento.');

    $payment->update(['terminal_message' => 'ERRO COMUNICACAO HOST']);
    expect(app(KioskOrderStatus::class)->for($order)['message'])->toBe('Sem comunicação com a operadora do cartão. Tente novamente.');

    $payment->update(['terminal_message' => 'Saldo insuficiente']);
    expect(app(KioskOrderStatus::class)->for($order)['message'])->toBe('Saldo insuficiente');
});

test('P2-5: CardTerminalSettings mostra saúde da maquininha e envia cupom de teste de impressão', function () {
    $ctx = pdvIntegratedSetup();
    $ctx['admin']->companies()->syncWithoutDetaching([$ctx['company']->id => ['role' => 'company_admin']]);
    $this->actingAs($ctx['admin']);

    $ctx['terminal']->update([
        'branch_id' => $ctx['branch']->id,
        'last_operation_at' => now()->subHour(),
    ]);

    $customer = \App\Models\Customer::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Cliente Teste',
        'phone' => '11999990000',
    ]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'customer_id' => $customer->id,
        'subtotal' => 10,
        'total' => 10,
        'fee' => 0,
        'net_value' => 10,
        'status' => 'awaiting_payment',
        'payment_method' => 'credit_card',
        'order_type' => 'pdv',
    ]);

    Payment::create([
        'order_id' => $order->id,
        'payment_gateway' => 'connecttef',
        'payment_terminal_id' => $ctx['terminal']->id,
        'amount' => 10,
        'pix_fee' => 0,
        'status' => 'failed',
        'terminal_status' => 'send_failed',
        'payment_token' => hash('sha256', 'fail-test'),
    ]);

    Livewire::test(CardTerminalSettings::class, ['branch' => $ctx['branch']])
        ->assertSee('Última operação:')
        ->assertSee('1 falha de envio nas últimas 24h')
        ->call('testPrint', $ctx['terminal']->id)
        ->assertHasNoErrors('testPrint')
        ->assertSee('Teste enviado para');

    expect($this->gateway->prints)->toHaveCount(1)
        ->and($this->gateway->prints[0]['smartposId'])->toBe('SP-1');
});
