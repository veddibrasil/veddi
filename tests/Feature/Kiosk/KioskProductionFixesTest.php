<?php

use App\Jobs\ExpireKioskOrdersJob;
use App\Jobs\ProcessCardTerminalEvent;
use App\Models\CardTerminalCustomer;
use App\Models\CardTerminalEvent;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Refund\ConnectTefRefundGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeCardTerminalGateway;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->gateway = new FakeCardTerminalGateway;
    app()->instance(\App\Contracts\CardTerminalGatewayInterface::class, $this->gateway);
});

function kioskCardOrder(array $ctx): array
{
    $order = app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'card', 'credit')['order'];

    return [$order, Payment::where('order_id', $order->id)->sole()];
}

function terminalEvent(string $type, array $dados): CardTerminalEvent
{
    return CardTerminalEvent::create([
        'provider' => 'connecttef', 'event_id' => 'evt_'.uniqid(), 'type' => $type, 'received_at' => now(),
        'payload' => ['id' => 'x', 'tipo' => $type, 'dados' => $dados],
    ]);
}

test('empresa com dois clientes ConnectTEF (CNPJ trocado): aprovação da maquininha nova fecha o pedido', function () {
    $ctx = kioskWithCard();
    $new = CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'provider' => 'connecttef', 'document' => '99888777000166',
        'request_identifier' => 'veddi-novo', 'active' => true,
    ]);
    $ctx['terminal']->update(['card_terminal_customer_id' => $new->id]);
    [$order, $payment] = kioskCardOrder($ctx);
    $dados = ['referencia' => $payment->terminal_charge_id, 'valorCentavos' => 2500, 'formaPagamento' => 'credito', 'parcelas' => 1];

    // O documento antigo (primeiro cadastro) não vale para a maquininha nova.
    ProcessCardTerminalEvent::dispatchSync(terminalEvent('pagamento.aprovado', $dados + ['documentoCliente' => $ctx['document']])->id);
    expect($order->fresh()->status)->toBe('awaiting_payment');

    ProcessCardTerminalEvent::dispatchSync(terminalEvent('pagamento.aprovado', $dados + ['documentoCliente' => '99888777000166'])->id);
    expect($order->fresh()->status)->toBe('paid');
});

test('estorno sem resposta do ConnectTEF fica em andamento com a referência, nunca como falho', function () {
    config(['connecttef.api_key' => 'k', 'connecttef.base_url' => 'https://ctf.test']);
    $ctx = kioskWithCard();
    [, $payment] = kioskCardOrder($ctx);
    $payment->update(['status' => 'paid', 'terminal_authorization' => ['numeroTransacao' => '1', 'codigo' => '2']]);
    app()->forgetInstance(\App\Contracts\CardTerminalGatewayInterface::class);
    Http::fake(['*' => Http::response([], 503)]);

    $result = app(ConnectTefRefundGateway::class)->requestRefund($payment->fresh(), 25.0);

    expect($result['status'])->toBe('in_progress')->and($result['external_refund_id'])->not->toBeEmpty();
});

test('webhook de estorno que chega antes da referência volta para a fila', function () {
    $event = terminalEvent('estorno.aprovado', ['referencia' => 'ainda-nao-gravada']);
    $job = (new ProcessCardTerminalEvent($event->id))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $job->assertReleased();
    expect($event->fresh()->processed_at)->toBeNull();
});

test('cobranças em revisão acumuladas não impedem o cancelamento dos pedidos mais novos', function () {
    $ctx = kioskWithCard();
    [$stuck, $payment] = kioskCardOrder($ctx);
    $payment->update(['terminal_status' => 'needs_review']);
    // Cem pedidos presos em revisão ocupavam o limite do job.
    foreach (range(1, 100) as $i) {
        $copy = $stuck->replicate(['order_number'])->fill(['pickup_code' => 500 + $i]);
        $copy->save();
        $payment->replicate()->fill(['order_id' => $copy->id, 'terminal_charge_id' => "ref-{$i}", 'payment_token' => "tk-{$i}"])->save();
    }
    $abandoned = app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter')['order'];
    $this->travel(30)->minutes();

    app()->call([new ExpireKioskOrdersJob, 'handle']);

    expect($abandoned->fresh()->status)->toBe('cancelled')
        ->and(Order::withoutGlobalScopes()->where('status', 'awaiting_payment')->count())->toBe(101);
});

test('cliente vai embora depois do cartão recusado: a inatividade libera o pedido', function () {
    $ctx = kioskWithCard();
    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'debit');
    $order = Order::withoutGlobalScopes()->sole();
    Payment::where('order_id', $order->id)->update(['status' => 'failed', 'terminal_status' => 'declined']);

    $screen->call('poll')->assertSet('step', 'failed')->call('idleReset')->assertSet('step', 'attract');

    expect($order->fresh()->status)->toBe('cancelled');
});

test('inatividade nunca cancela pedido com cobrança ainda aberta na maquininha', function () {
    $ctx = kioskWithCard();
    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'debit');

    $screen->call('idleReset')->assertSet('step', 'attract');

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('awaiting_payment');
});
