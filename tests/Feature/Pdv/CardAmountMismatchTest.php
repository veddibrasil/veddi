<?php

use App\Events\NewOrderPlaced;
use App\Jobs\ExpireKioskOrdersJob;
use App\Jobs\ProcessCardTerminalEvent;
use App\Livewire\Admin\Orders\Index as OrdersIndex;
use App\Livewire\Admin\Orders\Show;
use App\Livewire\Admin\Pdv\CardChargeReconciliation;
use App\Livewire\Admin\Pdv\Terminal;
use App\Models\CardTerminalCustomer;
use App\Models\CardTerminalEvent;
use App\Models\CompanyNotification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentTerminal;
use App\Models\PdvAuditLog;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Kiosk\KioskOrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const MISMATCH_DOC = '12345678000199';

beforeEach(function () {
    config(['connecttef.api_key' => 'chave', 'connecttef.base_url' => 'https://api.connecttef.test']);
    Http::fake(['*/v1/payments' => Http::response(['referencia' => 'ack', 'status' => 'processando'], 202)]);
});

/** PDV (produto de R$ 8,00) com maquininha integrada, já com o gerente logado. */
function mismatchContext($test): array
{
    $ctx = pdvContext();
    $ctx['company']->update(['owner_cpf_cnpj' => MISMATCH_DOC]);
    $customer = CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'provider' => 'connecttef', 'document' => MISMATCH_DOC,
        'request_identifier' => 'veddi-mismatch', 'active' => true,
    ]);
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'card_terminal_customer_id' => $customer->id, 'name' => 'Balcão',
        'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'SP-1',
        'identification_reference' => (string) Str::uuid(),
    ]);
    $test->actingAs($ctx['admin']);

    return $ctx + ['terminal' => $terminal];
}

/** @return array{0: Testable, 1: Order, 2: Payment} */
function mismatchSale(): array
{
    $screen = Livewire::test(Terminal::class)
        ->call('addProduct', \App\Models\Product::where('company_id', app('current.company')->id)->value('id'))
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    $payment = Payment::query()->latest('id')->firstOrFail();

    return [$screen, Order::withoutGlobalScopes()->findOrFail($payment->order_id), $payment];
}

function mismatchApprove(Payment $payment, int $cents): void
{
    $id = 'evt_'.uniqid();
    $event = CardTerminalEvent::create([
        'provider' => 'connecttef', 'event_id' => $id, 'type' => 'pagamento.aprovado', 'received_at' => now(),
        'payload' => ['id' => $id, 'tipo' => 'pagamento.aprovado', 'dados' => [
            'referencia' => $payment->terminal_charge_id, 'documentoCliente' => MISMATCH_DOC, 'valorCentavos' => $cents,
            'formaPagamento' => 'credito', 'parcelas' => 1, 'autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'NSU-1'],
        ]],
    ]);

    ProcessCardTerminalEvent::dispatchSync($event->id);
}

test('valor menor ou maior que o cobrado segura o pedido, grava o real e avisa o gerente', function (int $cents) {
    Event::fake([NewOrderPlaced::class]);
    mismatchContext($this);
    [, $order, $payment] = mismatchSale();

    mismatchApprove($payment, $cents);
    mismatchApprove($payment, $cents); // reentrega não duplica aviso

    $payment->refresh();
    expect($order->fresh()->status)->toBe('awaiting_payment')
        ->and($order->fresh()->heldByTerminalAmount())->toBeTrue()
        ->and($order->fresh()->fiscal_auto_skip)->toBeTrue()
        ->and($payment->status)->toBe('paid')
        ->and((float) $payment->amount)->toBe((float) ($cents / 100))
        ->and($payment->terminal_status)->toBe(Payment::TERMINAL_AMOUNT_MISMATCH)
        ->and($payment->terminal_message)->toContain('Cobrado R$ 8,00')
        ->and(CompanyNotification::where('type', 'card_amount_mismatch')->count())->toBe(1);
    Event::assertNotDispatched(NewOrderPlaced::class);
})->with(['menor' => [80], 'maior' => [8000]]);

test('valor igual ao cobrado segue como antes: pedido pago e na produção', function () {
    Event::fake([NewOrderPlaced::class]);
    mismatchContext($this);
    [, $order, $payment] = mismatchSale();

    mismatchApprove($payment, 800);

    expect($order->fresh()->status)->toBe('paid')->and($order->fresh()->heldByTerminalAmount())->toBeFalse();
    Event::assertDispatched(NewOrderPlaced::class);
});

test('PDV na tela de espera: não dá a venda por concluída e libera o caixa com aviso', function () {
    mismatchContext($this);
    [$screen, $order, $payment] = mismatchSale();
    mismatchApprove($payment, 80);

    $screen->call('checkTerminalPayment')
        ->assertDispatched('pdv-toast')
        ->assertSet('cart', [])
        ->assertSet('step', 'catalog')
        ->assertSet('lastOrderId', null);

    expect($order->fresh()->status)->toBe('awaiting_payment')
        ->and(PdvAuditLog::withoutGlobalScopes()->where('action', 'order_paid_terminal')->count())->toBe(0);
});

test('PDV: confirmar de novo, limpar o carrinho ou reabrir a tela não recobra nem cancela o pedido segurado', function (string $action) {
    mismatchContext($this);
    [$screen, $order, $payment] = mismatchSale();
    mismatchApprove($payment, 80);
    $screen->set('step', 'payment');

    match ($action) {
        'confirmar' => $screen->call('processOrder'),
        'limpar' => $screen->call('clearCart'),
        'reabrir' => Livewire::test(Terminal::class),
    };

    expect($order->fresh()->status)->toBe('awaiting_payment')
        ->and(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and(Payment::count())->toBe(1);
    Http::assertSentCount(1);
})->with(['confirmar', 'limpar', 'reabrir']);

test('pedidos: status não avança enquanto o pedido está segurado (página e kanban)', function () {
    mismatchContext($this);
    [, $order, $payment] = mismatchSale();
    mismatchApprove($payment, 80);

    Livewire::test(Show::class, ['order' => $order->fresh()])
        ->call('updateStatus', 'preparing')
        ->assertHasErrors('status');
    Livewire::test(OrdersIndex::class)
        ->call('updateOrderStatus', $order->id, 'paid')
        ->assertHasErrors('orderAcceptance');

    expect($order->fresh()->status)->toBe('awaiting_payment');
});

test('gerente libera: pedido pago, vai à produção uma vez e fica na auditoria', function () {
    Event::fake([NewOrderPlaced::class]);
    mismatchContext($this);
    [, $order, $payment] = mismatchSale();
    mismatchApprove($payment, 80);

    $screen = Livewire::test(CardChargeReconciliation::class)
        ->assertSee('Valor aprovado diferente do cobrado')
        ->assertSee('Cobrado R$ 8,00, aprovado R$ 0,80')
        ->assertSee('Liberar pedido')
        ->call('releaseHeld', $payment->id)
        ->assertHasNoErrors()
        ->assertDontSee('Valor aprovado diferente do cobrado');

    $screen->call('releaseHeld', $payment->id)->assertHasErrors("held-{$payment->id}");

    expect($order->fresh()->status)->toBe('paid')
        ->and($payment->fresh()->terminal_status)->toBe('reviewed')
        ->and((float) $payment->fresh()->amount)->toBe(0.8)
        ->and(PdvAuditLog::withoutGlobalScopes()->where('action', 'card_amount_mismatch_released')->count())->toBe(1);
    Event::assertDispatchedTimes(NewOrderPlaced::class, 1);
});

test('gerente cancela depois de devolver: pedido estornado, estoque volta e nada é chamado na máquina', function () {
    Event::fake([NewOrderPlaced::class]);
    $ctx = mismatchContext($this);
    \Illuminate\Support\Facades\DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['track_stock' => true, 'quantity' => 5]);
    $stock = fn () => (int) \Illuminate\Support\Facades\DB::table('branch_product')->where('product_id', $ctx['product']->id)->value('quantity');
    [, $order, $payment] = mismatchSale();
    mismatchApprove($payment, 80);
    expect($stock())->toBe(4);

    Livewire::test(CardChargeReconciliation::class)->call('cancelHeld', $payment->id)->assertHasNoErrors();

    $refund = PaymentRefund::withoutGlobalScopes()->sole();
    expect($order->fresh()->status)->toBe('refunded')
        ->and($payment->fresh()->status)->toBe('refunded')
        ->and($refund->gateway)->toBe('offline')
        ->and((float) $refund->amount)->toBe(0.8)
        ->and($stock())->toBe(5);
    Event::assertNotDispatched(NewOrderPlaced::class);
    Http::assertSentCount(1);
});

test('com estorno aguardando a maquininha, liberar e cancelar são recusados', function () {
    mismatchContext($this);
    [, $order, $payment] = mismatchSale();
    mismatchApprove($payment, 80);
    PaymentRefund::create([
        'company_id' => $order->company_id, 'order_id' => $order->id, 'payment_id' => $payment->id,
        'gateway' => 'connecttef', 'amount' => 0.8, 'status' => 'in_progress', 'requested_at' => now(), 'requested_by_type' => 'admin',
    ]);

    Livewire::test(CardChargeReconciliation::class)
        ->call('releaseHeld', $payment->id)->assertHasErrors("held-{$payment->id}")
        ->call('cancelHeld', $payment->id)->assertHasErrors("held-{$payment->id}");

    expect($order->fresh()->status)->toBe('awaiting_payment');
});

test('pedido segurado cancelado por outro caminho continua na lista até o gerente marcar como resolvido', function () {
    mismatchContext($this);
    [, $order, $payment] = mismatchSale();
    mismatchApprove($payment, 80);
    $order->update(['status' => 'cancelled']);

    Livewire::test(CardChargeReconciliation::class)
        ->assertSee('devolva o valor')
        ->assertDontSee('Liberar pedido')
        ->call('markReviewed', $payment->id)
        ->assertDontSee('Valor aprovado diferente do cobrado');

    expect($payment->fresh()->terminal_status)->toBe('reviewed');
});

test('outra empresa não vê nem resolve o pedido segurado', function () {
    mismatchContext($this);
    [, $order, $payment] = mismatchSale();
    mismatchApprove($payment, 80);

    $other = mismatchContextOther($this);

    Livewire::test(CardChargeReconciliation::class)->assertDontSee($order->order_number);
    expect(fn () => Livewire::test(CardChargeReconciliation::class)->call('releaseHeld', $payment->id))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect($order->fresh()->status)->toBe('awaiting_payment')->and($other['company']->id)->not->toBe($order->company_id);
});

function mismatchContextOther($test): array
{
    $other = pdvContext();
    $test->actingAs($other['admin']);

    return $other;
}

test('totem: tela manda procurar atendente, não expira nem recobra, e liberar solta a cozinha uma vez', function () {
    Event::fake([NewOrderPlaced::class]);
    require_once __DIR__.'/../Kiosk/helpers.php';
    $gateway = new \Tests\Fakes\FakeCardTerminalGateway;
    app()->instance(\App\Contracts\CardTerminalGatewayInterface::class, $gateway);
    $ctx = kioskWithCard();

    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'debit');
    $payment = Payment::query()->sole();
    $order = Order::withoutGlobalScopes()->sole();

    $id = 'evt_kiosk';
    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => $id, 'type' => 'pagamento.aprovado', 'received_at' => now(), 'payload' => ['id' => $id, 'tipo' => 'pagamento.aprovado', 'dados' => [
        'referencia' => $payment->terminal_charge_id, 'documentoCliente' => $ctx['document'], 'valorCentavos' => 250, 'formaPagamento' => 'debito',
    ]]]);
    ProcessCardTerminalEvent::dispatchSync($event->id);

    expect(app(KioskOrderStatus::class)->for($order->fresh())['state'])->toBe(KioskOrderStatus::REVIEW);
    $screen->call('poll')->assertSet('step', 'no_reply')->assertSee('Procure um atendente');

    $this->travel(30)->minutes();
    app()->call([new ExpireKioskOrdersJob, 'handle']);
    expect($order->fresh()->status)->toBe('awaiting_payment')->and($order->fresh()->kiosk_released_at)->toBeNull();
    expect(fn () => app(KioskOrderService::class)->retryCard($order->fresh(), 'debit'))
        ->toThrow(\App\Exceptions\KioskOrderException::class);
    Event::assertNotDispatched(NewOrderPlaced::class);

    app(\App\Services\Payment\Terminal\CardChargeReconciler::class)->releaseHeld($payment->fresh(), \App\Models\User::factory()->create()->id);

    expect($order->fresh()->status)->toBe('paid')->and($order->fresh()->kiosk_released_at)->not->toBeNull();
    Event::assertDispatchedTimes(NewOrderPlaced::class, 1);
});
