<?php

use App\Events\NewOrderPlaced;
use App\Exceptions\KioskOrderException;
use App\Jobs\ProcessCardTerminalEvent;
use App\Models\CardTerminalEvent;
use App\Models\Kiosk;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Kiosk\KioskPaidHandler;
use App\Services\Kiosk\PickupCodeGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Fakes\FakeCardTerminalGateway;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->gateway = new FakeCardTerminalGateway;
    app()->instance(\App\Contracts\CardTerminalGatewayInterface::class, $this->gateway);
    kioskPlainPrint();
});

// ─── Senha ────────────────────────────────────────────────────────────────────

test('senha é sequencial por filial e dia, sem repetir, e passa de 999 sem reiniciar', function () {
    $a = kioskFixture('a');
    $b = kioskFixture('b');
    $generator = app(PickupCodeGenerator::class);

    expect($generator->next($a['branch']->id)['code'])->toBe(1)
        ->and($generator->next($a['branch']->id)['code'])->toBe(2)
        ->and($generator->next($b['branch']->id)['code'])->toBe(1);

    DB::table('pickup_code_sequences')->where('branch_id', $a['branch']->id)->update(['last' => 999]);

    expect($generator->next($a['branch']->id)['code'])->toBe(1000)
        ->and(PickupCodeGenerator::format(7))->toBe('007');
});

test('senha reinicia no dia seguinte (dia local)', function () {
    $a = kioskFixture('a');
    $generator = app(PickupCodeGenerator::class);
    $generator->next($a['branch']->id);
    $generator->next($a['branch']->id);

    $this->travel(1)->day();

    expect($generator->next($a['branch']->id)['code'])->toBe(1);
});

// ─── Pagar no caixa ───────────────────────────────────────────────────────────

test('pagar no caixa: pedido aguardando, com senha, sem cozinha até o operador receber', function () {
    Event::fake([NewOrderPlaced::class]);
    $ctx = kioskWithCard();

    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx, 2), 'counter', consumption: 'here', buyer: ['name' => 'Maria']);
    $order = $result['order'];

    expect($order->status)->toBe('awaiting_payment')
        ->and($order->payment_on_delivery)->toBeTrue()
        ->and($order->channel)->toBe('totem')
        ->and($order->kiosk_id)->toBe($ctx['kiosk']->id)
        ->and($order->pickup_code)->toBe(1)
        ->and($order->consumption)->toBe('here')
        ->and($order->customer->name)->toBe('Maria')
        ->and((float) $order->total)->toBe(50.0)
        ->and($order->needsPdvPaymentConfirmation())->toBeTrue();

    Event::assertNotDispatched(NewOrderPlaced::class);
});

test('KioskPaidHandler libera a cozinha uma única vez e nunca antes de pago', function () {
    Event::fake([NewOrderPlaced::class]);
    $ctx = kioskWithCard();
    $order = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter')['order'];
    $handler = app(KioskPaidHandler::class);

    expect($handler->handle($order))->toBeFalse(); // ainda awaiting_payment
    Event::assertNotDispatched(NewOrderPlaced::class);

    $order->update(['status' => 'paid']);

    expect($handler->handle($order->fresh()))->toBeTrue()
        ->and($handler->handle($order->fresh()))->toBeFalse() // idempotente
        ->and($order->fresh()->kiosk_released_at)->not->toBeNull();

    Event::assertDispatchedTimes(NewOrderPlaced::class, 1);
    Event::assertDispatched(NewOrderPlaced::class, fn ($e) => $e->printOnArrival === true);
});

test('limite de pedidos abertos no caixa por totem', function () {
    $ctx = kioskWithCard();
    $ctx['kiosk']->update(['max_open_counter_orders' => 2]);
    $service = app(KioskOrderService::class);

    $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter');
    $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter');

    expect(fn () => $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter'))
        ->toThrow(KioskOrderException::class, 'Muitos pedidos');
});

test('pico: dezenas de pedidos em aberto não travam o totem, nem no caixa nem no cartão', function () {
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);

    expect($ctx['kiosk']->fresh()->max_open_counter_orders)->toBe(0);

    foreach (range(1, 30) as $i) {
        $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter');
    }

    // Cartões em sequência, com os 30 do caixa ainda em aberto: cada aprovado libera o seguinte.
    foreach (range(1, 10) as $i) {
        $result = $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'card', 'credit');
        $result['payment']->update(['status' => 'paid', 'terminal_status' => 'approved']);
        $result['order']->update(['status' => 'paid']);
    }

    // Cobrança sem retorno segura só a maquininha: o caixa continua vendendo.
    $stuck = $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'card', 'credit');
    $service->markCardNoResponse($stuck['order']);

    expect(fn () => $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'card', 'debit'))
        ->toThrow(KioskOrderException::class, 'cobrança aberta')
        ->and($service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter')['order']->status)->toBe('awaiting_payment')
        ->and($service->openCounterOrders($ctx['kiosk']))->toBe(31);
});

// ─── Regras de venda ──────────────────────────────────────────────────────────

test('fechado, carrinho vazio, forma desligada e limite de valor são recusados sem criar pedido', function () {
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);

    expect(fn () => $service->place($ctx['kiosk'], [], 'counter'))->toThrow(KioskOrderException::class, 'vazio');

    $ctx['kiosk']->update(['payment_methods' => ['counter']]);
    expect(fn () => $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'pix', buyer: ['cpf' => '52998224725']))
        ->toThrow(KioskOrderException::class, 'indisponível');

    $ctx['kiosk']->update(['max_order_total' => 40]);
    expect(fn () => $service->place($ctx['kiosk']->fresh(), kioskCart($ctx, 2), 'counter'))
        ->toThrow(KioskOrderException::class, 'limite');

    $ctx['branch']->update(['opens_at' => '03:00:00', 'closes_at' => '03:01:00']);
    $this->travelTo(now()->setTime(12, 0));
    expect(fn () => $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter'))->toThrow(KioskOrderException::class, 'fechados');

    expect(Order::withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('pickup_code_sequences')->sum('last'))->toBe(0); // rollback devolve a senha
});

test('totem desativado não vende', function () {
    $ctx = kioskWithCard();
    $ctx['kiosk']->update(['status' => Kiosk::STATUS_DISABLED]);

    expect(fn () => app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter'))
        ->toThrow(KioskOrderException::class, 'indisponível');
});

test('estoque baixa na criação do pedido do totem', function () {
    $ctx = kioskWithCard();
    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['track_stock' => 1, 'quantity' => 3]);

    app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx, 2), 'counter');

    expect((int) DB::table('branch_product')->where('product_id', $ctx['product']->id)->value('quantity'))->toBe(1);

    expect(fn () => app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx, 2), 'counter'))
        ->toThrow(\App\Exceptions\InsufficientStockException::class);
});

// ─── Cartão ───────────────────────────────────────────────────────────────────

test('cartão: pedido awaiting_payment, cobrança com forma fixa 1x e origin totem, sem cozinha', function () {
    Event::fake([NewOrderPlaced::class]);
    $ctx = kioskWithCard();

    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');

    $payload = $this->gateway->payments[0];
    expect($result['order']->status)->toBe('awaiting_payment')
        ->and($result['payment']->origin)->toBe('totem')
        ->and($result['payment']->payment_terminal_id)->toBe($ctx['terminal']->id)
        ->and($payload['formaPagamento'])->toBe('credito')
        ->and($payload['parcelas'])->toBe(1)
        ->and($payload)->not->toHaveKey('parcelamento')
        ->and($payload['valorCentavos'])->toBe(2500)
        ->and($payload['smartposId'])->toBe('SP-x');

    Event::assertNotDispatched(NewOrderPlaced::class);
});

test('cartão: uma cobrança aberta por totem; segunda é recusada e o pedido não nasce', function () {
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);

    $service->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'debit');

    expect(fn () => $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'card', cardType: 'debit'))
        ->toThrow(KioskOrderException::class, 'cobrança aberta')
        ->and(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and($this->gateway->payments)->toHaveCount(1);
});

test('cartão: maquininha indisponível vira mensagem amigável e o pedido segue para outra forma', function () {
    $ctx = kioskWithCard();
    $this->gateway->failWith = 'SMARTPOS_INDISPONIVEL';

    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');

    expect($result['payment']->status)->toBe('failed')
        ->and($result['order']->status)->toBe('awaiting_payment');

    // Cobrança falha não bloqueia a próxima tentativa, e o pedido pode virar "pagar no caixa".
    $this->gateway->failWith = null;
    $retry = app(KioskOrderService::class)->retryCard($result['order'], 'debit');
    expect($retry->terminal_status)->toBe('sent');
});

test('cartão: limite de tentativas por pedido e saída para o caixa', function () {
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);
    $order = $service->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit')['order'];

    foreach ([1, 2] as $i) {
        Payment::where('order_id', $order->id)->where('status', 'pending')->update(['status' => 'failed', 'terminal_status' => 'declined']);
        $service->retryCard($order->fresh(), 'credit');
    }
    Payment::where('order_id', $order->id)->where('status', 'pending')->update(['status' => 'failed', 'terminal_status' => 'declined']);

    expect(fn () => $service->retryCard($order->fresh(), 'credit'))->toThrow(KioskOrderException::class, 'tentativas');

    $switched = $service->switchToCounter($order->fresh());
    expect($switched->payment_on_delivery)->toBeTrue()->and($switched->needsPdvPaymentConfirmation())->toBeTrue();
});

test('cartão: com cobrança em andamento não vira caixa nem recebe nova cobrança', function () {
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);
    $order = $service->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit')['order'];

    expect(fn () => $service->switchToCounter($order->fresh()))->toThrow(KioskOrderException::class, 'cobrança em andamento')
        ->and(fn () => $service->retryCard($order->fresh(), 'debit'))->toThrow(KioskOrderException::class, 'cobrança aberta');
});

test('cartão: desistência pede remoção da fila e deixa a cobrança em cancel_requested (nunca "não pagou")', function () {
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);
    $order = $service->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit')['order'];

    $service->requestCardCancel($order->fresh());

    $payment = Payment::where('order_id', $order->id)->first();
    expect($payment->terminal_status)->toBe('cancel_requested')
        ->and($payment->status)->toBe('pending')
        ->and($order->fresh()->status)->toBe('awaiting_payment')
        ->and($this->gateway->queueRemovals)->toBe(1);

    // Remoção aceita: o totem vende de novo. O pedido antigo segue preso à cobrança (nada de caixa nem recobrança).
    expect($service->hasOpenCharge($ctx['kiosk']->fresh()))->toBeFalse()
        ->and($service->hasOpenChargeFor($order->fresh()))->toBeTrue()
        ->and(fn () => $service->switchToCounter($order->fresh()))->toThrow(KioskOrderException::class, 'cobrança em andamento');
});

test('cartão: remoção recusada continua bloqueando nova venda na maquininha', function () {
    $this->gateway->queueRemovalResponse = ['status' => 'falha_remocao'];
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);
    $order = $service->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit')['order'];

    $service->requestCardCancel($order->fresh());

    expect(fn () => $service->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'card', cardType: 'credit'))
        ->toThrow(KioskOrderException::class, 'cobrança aberta');
});

test('cartão: sem resposta vai para a conciliação', function () {
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);
    $order = $service->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit')['order'];

    $service->markCardNoResponse($order->fresh());

    expect(Payment::where('order_id', $order->id)->value('terminal_status'))->toBe('needs_review');
});

test('cartão aprovado pelo webhook paga o pedido e libera a cozinha uma única vez', function () {
    Event::fake([NewOrderPlaced::class, \App\Events\OrderStatusUpdated::class]);
    $ctx = kioskWithCard();
    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');
    $reference = $result['payment']->terminal_charge_id;

    $dados = ['referencia' => $reference, 'documentoCliente' => $ctx['document'], 'status' => 'aprovado', 'valorCentavos' => 2500,
        'formaPagamento' => 'credito', 'parcelas' => 1, 'smartposId' => 'SP-x'];

    foreach ([1, 2] as $i) {
        $event = CardTerminalEvent::create([
            'provider' => 'connecttef', 'event_id' => 'evt_'.$i, 'type' => 'pagamento.aprovado', 'reference' => $reference,
            'payload' => ['dados' => $dados], 'received_at' => now(),
        ]);
        (new ProcessCardTerminalEvent($event->id))->handle(
            app(\App\Services\Payment\Terminal\CardTerminalLinkService::class),
            app(\App\Services\Payment\Terminal\CardTerminalPaymentResolver::class),
            app(\App\Services\Payment\Terminal\CardTerminalRefundResolver::class),
        );
    }

    expect($result['order']->fresh()->status)->toBe('paid')
        ->and($result['order']->fresh()->kiosk_released_at)->not->toBeNull();
    Event::assertDispatchedTimes(NewOrderPlaced::class, 1);
});

// ─── Pix ──────────────────────────────────────────────────────────────────────

test('pix exige CPF válido e gera a cobrança; sem CPF o pedido não nasce', function () {
    $ctx = kioskWithoutTerminal(kioskWithCard());
    $service = app(KioskOrderService::class);

    expect(fn () => $service->place($ctx['kiosk'], kioskCart($ctx), 'pix'))->toThrow(KioskOrderException::class, 'CPF')
        ->and(fn () => $service->place($ctx['kiosk'], kioskCart($ctx), 'pix', buyer: ['cpf' => '111.111.111-11']))->toThrow(KioskOrderException::class, 'Confira o CPF')
        ->and(Order::withoutGlobalScopes()->count())->toBe(0);

    $result = $service->place($ctx['kiosk'], kioskCart($ctx), 'pix', buyer: ['cpf' => '529.982.247-25']);

    expect($result['pix']['status'])->toBe('pending')
        ->and($result['pix']['copy_paste'])->not->toBeEmpty()
        ->and($result['order']->customer->tax_id)->toBe('52998224725')
        ->and($result['order']->fiscal_recipient['document'])->toBe('52998224725')
        ->and(Payment::where('order_id', $result['order']->id)->value('payment_gateway'))->toBe('vindi');
});

// ─── Expiração ────────────────────────────────────────────────────────────────

test('expiração: caixa cancela em 20 min e devolve o estoque; antes disso não mexe', function () {
    $ctx = kioskWithCard();
    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['track_stock' => 1, 'quantity' => 5]);
    $order = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx, 2), 'counter')['order'];
    expect((int) DB::table('branch_product')->where('product_id', $ctx['product']->id)->value('quantity'))->toBe(3);

    $this->travel(15)->minutes();
    (new \App\Jobs\ExpireKioskOrdersJob)->handle(app(\App\Services\Order\OrderService::class));
    expect($order->fresh()->status)->toBe('awaiting_payment');

    $this->travel(6)->minutes();
    (new \App\Jobs\ExpireKioskOrdersJob)->handle(app(\App\Services\Order\OrderService::class));

    expect($order->fresh()->status)->toBe('cancelled')
        ->and((int) DB::table('branch_product')->where('product_id', $ctx['product']->id)->value('quantity'))->toBe(5);
});

test('expiração: cobrança de cartão aberta nunca é cancelada; recusada cancela', function () {
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);
    $order = $service->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit')['order'];

    $this->travel(30)->minutes();
    (new \App\Jobs\ExpireKioskOrdersJob)->handle(app(\App\Services\Order\OrderService::class));
    expect($order->fresh()->status)->toBe('awaiting_payment'); // cobrança "sent": dinheiro pode entrar

    Payment::where('order_id', $order->id)->update(['status' => 'failed', 'terminal_status' => 'declined']);
    (new \App\Jobs\ExpireKioskOrdersJob)->handle(app(\App\Services\Order\OrderService::class));
    expect($order->fresh()->status)->toBe('cancelled');
});

test('expiração: pedido pago ou de outro canal nunca é tocado', function () {
    $ctx = kioskWithCard();
    $paid = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter')['order'];
    $paid->update(['status' => 'paid']);

    $this->travel(2)->hours();
    (new \App\Jobs\ExpireKioskOrdersJob)->handle(app(\App\Services\Order\OrderService::class));

    expect($paid->fresh()->status)->toBe('paid');
});

// ─── Defesa fiscal do resolver ────────────────────────────────────────────────

function kioskApprove($test, array $ctx, array $overrides, string $eventId): void
{
    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');
    $dados = array_merge(['referencia' => $result['payment']->terminal_charge_id, 'documentoCliente' => $ctx['document'], 'status' => 'aprovado',
        'valorCentavos' => 2500, 'formaPagamento' => 'credito', 'parcelas' => 1, 'smartposId' => 'SP-x'], $overrides);
    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => $eventId, 'type' => 'pagamento.aprovado', 'reference' => $dados['referencia'],
        'payload' => ['dados' => $dados], 'received_at' => now()]);
    (new ProcessCardTerminalEvent($event->id))->handle(
        app(\App\Services\Payment\Terminal\CardTerminalLinkService::class),
        app(\App\Services\Payment\Terminal\CardTerminalPaymentResolver::class),
        app(\App\Services\Payment\Terminal\CardTerminalRefundResolver::class),
    );
    $test->order = $result['order']->fresh();
    $test->payment = $result['payment']->fresh();
}

test('cartão normal aprovado não trava a nota automática', function () {
    $ctx = kioskWithCard();
    kioskApprove($this, $ctx, [], 'ok1');

    expect($this->order->status)->toBe('paid')->and($this->order->fiscal_auto_skip)->toBeFalse()->and($this->payment->terminal_status)->toBe('approved');
});

test('Pix/voucher vindo da máquina e parcelas no totem: pedido paga, vai para revisão e trava a nota automática', function () {
    $ctx = kioskWithCard();
    kioskApprove($this, $ctx, ['formaPagamento' => 'pix'], 'pix1');
    expect($this->order->status)->toBe('paid')->and($this->order->fiscal_auto_skip)->toBeTrue()->and($this->payment->terminal_status)->toBe('needs_review');

    $ctx2 = kioskWithCard('y');
    kioskApprove($this, $ctx2, ['parcelas' => 3], 'parc1');
    expect($this->order->status)->toBe('paid')->and($this->order->fiscal_auto_skip)->toBeTrue()->and($this->payment->terminal_status)->toBe('needs_review');
});

// ─── Impressão da senha (smartpos) ────────────────────────────────────────────

test('senha vai para a Smart POS: pagar no caixa imprime já na escolha, pago imprime uma vez só, em ASCII sem dados do cliente', function () {
    \Illuminate\Support\Facades\Queue::fake([\App\Jobs\PrintKioskTicketJob::class]);
    \Illuminate\Support\Facades\Event::fake([NewOrderPlaced::class]);
    $ctx = kioskWithCard();
    $ctx['kiosk']->update(['printer_mode' => 'smartpos']);
    $order = app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter', buyer: ['name' => 'Maria Secreta', 'cpf' => '52998224725'])['order'];

    // Cupom "pague no caixa" sai na hora, antes do pagamento (a tela de senha some em 20 s).
    \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\PrintKioskTicketJob::class, 1);

    (new \App\Jobs\PrintKioskTicketJob($order->id))->handle($this->gateway, new \App\Services\Kiosk\KioskTicketText);

    $text = base64_decode($this->gateway->prints[0]['conteudo']['base64']);
    expect($this->gateway->prints[0]['referencia'])->toStartWith('kt-'.$order->id.'-')
        ->and($this->gateway->prints[0]['smartposId'])->toBe('SP-x')
        ->and($text)->toContain('SENHA')->toContain('001')->toContain('PAGUE NO CAIXA')->toContain('Burger x')
        ->and($text)->not->toContain('Maria')->not->toContain('52998224725')
        ->and(mb_check_encoding($text, 'ASCII'))->toBeTrue()
        ->and($order->fresh()->kiosk_ticket_status)->toBe('sent');

    // Cupom já a caminho (mesmo antes de o job rodar) ou já impresso: pagar no caixa não imprime outro.
    $order->update(['status' => 'paid']);
    app(KioskPaidHandler::class)->handle($order->fresh());
    app(KioskPaidHandler::class)->handle($order->fresh());
    \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\PrintKioskTicketJob::class, 1);
});

test('cupom do caixa: pagar antes de o job rodar não imprime em dobro, e "sent" não apaga o retorno da maquininha', function () {
    \Illuminate\Support\Facades\Queue::fake([\App\Jobs\PrintKioskTicketJob::class]);
    \Illuminate\Support\Facades\Event::fake([NewOrderPlaced::class]);
    $ctx = kioskWithCard();
    $ctx['kiosk']->update(['printer_mode' => 'smartpos']);
    $order = app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter')['order'];

    expect($order->fresh()->kiosk_ticket_status)->toBe('queued');

    // O caixa recebe antes de o job rodar: não enfileira um segundo cupom.
    $order->update(['status' => 'paid']);
    app(KioskPaidHandler::class)->handle($order->fresh());
    \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\PrintKioskTicketJob::class, 1);

    // O retorno da maquininha chegou primeiro ("printed"): o job que termina depois não o sobrescreve com "sent".
    $order->update(['kiosk_ticket_status' => 'printed', 'kiosk_released_at' => now()]);
    (new \App\Jobs\PrintKioskTicketJob($order->id))->handle($this->gateway, new \App\Services\Kiosk\KioskTicketText);
    expect($order->fresh()->kiosk_ticket_status)->toBe('printed');
});

test('senha impressa: pedido pago (cartão/Pix) imprime uma vez com "retire no balcão"; sem smartpos nada imprime', function () {
    \Illuminate\Support\Facades\Queue::fake([\App\Jobs\PrintKioskTicketJob::class]);
    \Illuminate\Support\Facades\Event::fake([NewOrderPlaced::class]);
    $ctx = kioskWithCard();

    // Sem smartpos: nem na escolha do caixa, nem depois de pago.
    $none = app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter')['order'];
    $none->update(['status' => 'paid']);
    app(KioskPaidHandler::class)->handle($none->fresh());
    \Illuminate\Support\Facades\Queue::assertNothingPushed();

    $ctx['kiosk']->update(['printer_mode' => 'smartpos']);
    $order = app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'pix', buyer: ['cpf' => '52998224725'])['order'];
    \Illuminate\Support\Facades\Queue::assertNothingPushed(); // Pix só imprime depois de pago

    $order->update(['status' => 'paid']);
    app(KioskPaidHandler::class)->handle($order->fresh());
    app(KioskPaidHandler::class)->handle($order->fresh());
    \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\PrintKioskTicketJob::class, 1);

    (new \App\Jobs\PrintKioskTicketJob($order->id))->handle($this->gateway, new \App\Services\Kiosk\KioskTicketText);
    $text = base64_decode($this->gateway->prints[0]['conteudo']['base64']);
    expect($text)->toContain('RETIRE NO BALCAO')->not->toContain('PAGUE NO CAIXA');
});

test('maquininha recebe PNG da largura da bobina, não texto (o Smart POS decodifica como imagem)', function () {
    $ctx = kioskWithCard();
    $order = app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter')['order'];
    $ctx['kiosk']->update(['printer_mode' => 'smartpos']);
    app()->forgetInstance(\App\Services\Kiosk\KioskTicketImage::class);

    (new \App\Jobs\PrintKioskTicketJob($order->id))->handle($this->gateway, new \App\Services\Kiosk\KioskTicketText);

    $png = base64_decode($this->gateway->prints[0]['conteudo']['base64']);
    $info = getimagesizefromstring($png);
    expect(substr($png, 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and($info[0])->toBe(384)->and($info[1])->toBeGreaterThan(250)
        ->and(strlen($png))->toBeLessThan(40_000);

    // Tem tinta e não é um borrão preto.
    $image = imagecreatefromstring($png);
    $dark = 0;
    for ($y = 0; $y < $info[1]; $y += 2) {
        for ($x = 0; $x < $info[0]; $x += 2) {
            $dark += imagecolorsforindex($image, imagecolorat($image, $x, $y))['red'] < 128 ? 1 : 0;
        }
    }
    $ratio = $dark / (($info[0] / 2) * ($info[1] / 2));
    expect($ratio)->toBeGreaterThan(0.03)->toBeLessThan(0.4);
});

test('falha de impressão só marca o pedido; webhook de impressão atualiza o status sem tocar o financeiro', function () {
    $ctx = kioskWithCard();
    $ctx['kiosk']->update(['printer_mode' => 'smartpos']);
    $order = app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'counter')['order'];
    $order->update(['status' => 'paid', 'kiosk_released_at' => now()]);

    $this->gateway->failWith = 'SMARTPOS_INDISPONIVEL';
    (new \App\Jobs\PrintKioskTicketJob($order->id))->handle($this->gateway, new \App\Services\Kiosk\KioskTicketText);
    expect($order->fresh()->kiosk_ticket_status)->toBe('failed')->and($order->fresh()->status)->toBe('paid');

    $reference = $order->fresh()->kiosk_ticket_ref;
    expect($reference)->toStartWith('kt-'.$order->id.'-');

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'imp1', 'type' => 'impressao.concluida', 'reference' => $reference,
        'payload' => ['dados' => ['referencia' => $reference]], 'received_at' => now()]);
    (new ProcessCardTerminalEvent($event->id))->handle(
        app(\App\Services\Payment\Terminal\CardTerminalLinkService::class),
        app(\App\Services\Payment\Terminal\CardTerminalPaymentResolver::class),
        app(\App\Services\Payment\Terminal\CardTerminalRefundResolver::class),
    );

    expect($order->fresh()->kiosk_ticket_status)->toBe('printed')->and($event->fresh()->processed_at)->not->toBeNull();
});

// ─── R1: envio sem confirmação não vira "falha" ───────────────────────────────

test('R1: timeout/5xx nas duas tentativas deixa a cobrança em revisão (não "falha"), bloqueia nova cobrança e nunca cancela o pedido', function () {
    $ctx = kioskWithCard();
    $this->gateway->failWith = 'CONEXAO';
    $this->gateway->failRetryable = true;

    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');
    $payment = $result['payment']->fresh();

    expect($this->gateway->paymentAttempts)->toBe(2)                       // a mesma referência, uma repetição
        ->and($payment->status)->toBe('pending')
        ->and($payment->terminal_status)->toBe('needs_review')
        ->and($payment->terminal_message)->toContain('Confira na máquina');

    // A tela vai para "procure um atendente", nunca para "falhou, tente de novo".
    expect(app(\App\Services\Kiosk\KioskOrderStatus::class)->for($result['order']->fresh())['state'])->toBe(\App\Services\Kiosk\KioskOrderStatus::REVIEW);

    // Nenhuma nova cobrança no totem (ninguém paga duas vezes) e o pedido segue vivo mesmo depois do prazo do job.
    expect(fn () => app(KioskOrderService::class)->retryCard($result['order']->fresh(), 'debit'))->toThrow(KioskOrderException::class);
    expect(fn () => app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'debit'))->toThrow(KioskOrderException::class, 'cobrança aberta');
    $this->travel(30)->minutes();
    (new \App\Jobs\ExpireKioskOrdersJob)->handle(app(\App\Services\Order\OrderService::class));
    expect($result['order']->fresh()->status)->toBe('awaiting_payment');
});

test('R1: se a aprovação da primeira cobrança chegar depois, o pedido paga uma vez e libera a cozinha uma vez', function () {
    Event::fake([NewOrderPlaced::class]);
    $ctx = kioskWithCard();
    $this->gateway->failWith = 'CONEXAO';
    $this->gateway->failRetryable = true;

    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');
    $dados = ['referencia' => $result['payment']->terminal_charge_id, 'documentoCliente' => $ctx['document'], 'status' => 'aprovado',
        'valorCentavos' => 2500, 'formaPagamento' => 'credito', 'parcelas' => 1, 'smartposId' => 'SP-x'];
    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'late1', 'type' => 'pagamento.aprovado', 'reference' => $dados['referencia'],
        'payload' => ['dados' => $dados], 'received_at' => now()]);
    (new ProcessCardTerminalEvent($event->id))->handle(
        app(\App\Services\Payment\Terminal\CardTerminalLinkService::class),
        app(\App\Services\Payment\Terminal\CardTerminalPaymentResolver::class),
        app(\App\Services\Payment\Terminal\CardTerminalRefundResolver::class),
    );

    expect($result['order']->fresh()->status)->toBe('paid')
        ->and($result['payment']->fresh()->terminal_status)->toBe('approved');
    Event::assertDispatchedTimes(NewOrderPlaced::class, 1);
});

test('R1: recusa definitiva de envio (SMARTPOS_INDISPONIVEL) continua sendo falha e libera nova tentativa', function () {
    $ctx = kioskWithCard();
    $this->gateway->failWith = 'SMARTPOS_INDISPONIVEL';

    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');

    expect($result['payment']->fresh()->terminal_status)->toBe('send_failed')
        ->and($result['payment']->fresh()->status)->toBe('failed')
        ->and($this->gateway->paymentAttempts)->toBe(1);
});

test('R1: aprovação tardia sobre envio dado como falho, ou com o pedido já pago por outra cobrança, vai para revisão', function () {
    $ctx = kioskWithCard();
    $service = app(KioskOrderService::class);
    $resolver = app(\App\Services\Payment\Terminal\CardTerminalPaymentResolver::class);

    // Envio dado como falho (definitivo) e a máquina aprova mesmo assim: o dinheiro entrou, revisão.
    $this->gateway->failWith = 'SMARTPOS_INDISPONIVEL';
    $first = $service->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');
    $this->gateway->failWith = null;

    $resolver->approved(['referencia' => $first['payment']->terminal_charge_id, 'documentoCliente' => $ctx['document'], 'valorCentavos' => 2500,
        'formaPagamento' => 'credito', 'parcelas' => 1]);
    expect($first['payment']->fresh()->status)->toBe('paid')->and($first['payment']->fresh()->terminal_status)->toBe('needs_review');

    // Segunda cobrança do mesmo pedido aprovada depois de o pedido já estar pago: cobrança em dobro, revisão.
    $second = Payment::create(['order_id' => $first['order']->id, 'payment_gateway' => 'connecttef', 'amount' => 25, 'pix_fee' => 0, 'status' => 'pending',
        'payment_token' => 'dup', 'integration_type' => 'integrated', 'payment_terminal_id' => $ctx['terminal']->id,
        'terminal_charge_id' => 'dup-ref', 'terminal_status' => 'sent', 'terminal_requested_at' => now(), 'origin' => 'totem']);
    $resolver->approved(['referencia' => 'dup-ref', 'documentoCliente' => $ctx['document'], 'valorCentavos' => 2500, 'formaPagamento' => 'credito', 'parcelas' => 1]);
    expect($second->fresh()->status)->toBe('paid')->and($second->fresh()->terminal_status)->toBe('needs_review');
});

// ─── R2: a máquina só é acionada depois do commit ─────────────────────────────

test('R2: o envio à maquininha acontece fora de transação e com pedido e cobrança já gravados', function () {
    $ctx = kioskWithCard();
    $baseline = DB::transactionLevel();
    $seen = [];
    $this->gateway->beforeSend = function (array $payload) use (&$seen) {
        $seen[] = [
            'payment' => Payment::where('terminal_charge_id', $payload['referencia'])->first()?->terminal_status,
            'order' => Order::withoutGlobalScopes()->where('kiosk_id', Payment::where('terminal_charge_id', $payload['referencia'])->first()?->order?->kiosk_id)->exists(),
        ];
    };

    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');

    expect($this->gateway->transactionLevels)->toBe([$baseline])      // nenhuma transação do totem aberta no envio
        ->and($seen)->toBe([['payment' => 'sending', 'order' => true]])  // a cobrança e o pedido já estavam gravados
        ->and($result['payment']->fresh()->terminal_status)->toBe('sent');

    // Nova tentativa no mesmo pedido: mesma regra.
    $result['payment']->update(['status' => 'failed', 'terminal_status' => 'declined']);
    app(KioskOrderService::class)->retryCard($result['order']->fresh(), 'debit');
    expect($this->gateway->transactionLevels)->toBe([$baseline, $baseline]);
});

test('R2: erro inesperado depois do commit não perde o pedido nem a cobrança, e não deixa cobrar de novo no escuro', function () {
    $ctx = kioskWithCard();
    $this->gateway->crashOnSend = true;

    $result = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'credit');

    // O pedido e a cobrança existem (a máquina pode ter recebido): ficam em "sending", sem erro para o cliente.
    expect($result['order']->fresh()->status)->toBe('awaiting_payment')
        ->and($result['payment']->fresh()->terminal_status)->toBe('sending');

    expect(fn () => app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'card', cardType: 'debit'))
        ->toThrow(KioskOrderException::class, 'cobrança aberta');

    // O pedido não é cancelado pelo job de expiração e, passado o prazo, o job de cobrança parada manda para revisão.
    $this->travel(15)->minutes();
    (new \App\Jobs\ExpireKioskOrdersJob)->handle(app(\App\Services\Order\OrderService::class));
    expect($result['order']->fresh()->status)->toBe('awaiting_payment');

    \App\Jobs\FlagStaleCardTerminalPaymentsJob::dispatchSync();
    expect($result['payment']->fresh()->terminal_status)->toBe('needs_review')
        ->and(app(\App\Services\Kiosk\KioskOrderStatus::class)->for($result['order']->fresh())['state'])->toBe(\App\Services\Kiosk\KioskOrderStatus::REVIEW);
});

test('R2: máquina indisponível antes de gravar a cobrança desfaz o pedido inteiro (nada fica órfão)', function () {
    $ctx = kioskWithCard();
    $ctx['terminal']->update(['status' => 'inactive']);

    expect(fn () => app(KioskOrderService::class)->place($ctx['kiosk']->fresh(), kioskCart($ctx), 'card', cardType: 'credit'))->toThrow(KioskOrderException::class);
    expect(Order::withoutGlobalScopes()->count())->toBe(0)->and(Payment::count())->toBe(0)->and($this->gateway->paymentAttempts)->toBe(0);
});

// ─── R4: retorno da impressão não cruza empresas ──────────────────────────────

function kioskPrintEvent(string $eventId, string $type, array $dados): void
{
    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => $eventId, 'type' => $type, 'reference' => $dados['referencia'] ?? null,
        'payload' => ['dados' => $dados], 'received_at' => now()]);
    (new ProcessCardTerminalEvent($event->id))->handle(
        app(\App\Services\Payment\Terminal\CardTerminalLinkService::class),
        app(\App\Services\Payment\Terminal\CardTerminalPaymentResolver::class),
        app(\App\Services\Payment\Terminal\CardTerminalRefundResolver::class),
    );
}

test('R4: evento de impressão só atualiza o pedido da referência exata; id solto, referência desconhecida ou documento de outra empresa são ignorados', function () {
    $a = kioskWithCard('a');
    $b = kioskWithCard('b');
    foreach ([$a, $b] as $ctx) {
        $ctx['kiosk']->update(['printer_mode' => 'smartpos']);
    }
    app()->instance('current.company', $a['company']);
    $orderA = app(KioskOrderService::class)->place($a['kiosk']->fresh(), kioskCart($a), 'counter')['order'];
    app()->instance('current.company', $b['company']);
    $orderB = app(KioskOrderService::class)->place($b['kiosk']->fresh(), kioskCart($b), 'counter')['order'];
    foreach ([$orderA, $orderB] as $order) {
        (new \App\Jobs\PrintKioskTicketJob($order->id))->handle($this->gateway, new \App\Services\Kiosk\KioskTicketText);
    }
    $refA = $orderA->fresh()->kiosk_ticket_ref;
    $refB = $orderB->fresh()->kiosk_ticket_ref;
    expect($refA)->not->toBe($refB)->and($orderB->fresh()->kiosk_ticket_status)->toBe('sent');

    // Evento da empresa A com o id do pedido da B no texto (sem o UUID guardado): não toca nada.
    kioskPrintEvent('r4a', 'impressao.concluida', ['referencia' => 'kt-'.$orderB->id.'-x', 'documentoCliente' => $a['document']]);
    // Referência com UUID que ninguém gerou: não toca nada.
    kioskPrintEvent('r4b', 'impressao.concluida', ['referencia' => 'kt-'.$orderB->id.'-'.\Illuminate\Support\Str::uuid()]);
    expect($orderB->fresh()->kiosk_ticket_status)->toBe('sent')->and($orderA->fresh()->kiosk_ticket_status)->toBe('sent');

    // Referência certa da B com o documento da A: recusado (empresa não confere).
    kioskPrintEvent('r4c', 'impressao.concluida', ['referencia' => $refB, 'documentoCliente' => $a['document']]);
    expect($orderB->fresh()->kiosk_ticket_status)->toBe('sent');

    // Referência certa e documento certo: atualiza só o pedido da B.
    kioskPrintEvent('r4d', 'impressao.concluida', ['referencia' => $refB, 'documentoCliente' => $b['document']]);
    expect($orderB->fresh()->kiosk_ticket_status)->toBe('printed')->and($orderA->fresh()->kiosk_ticket_status)->toBe('sent');

    // Payload sem documento (impressao.falhou não é documentado): a referência exata basta.
    kioskPrintEvent('r4e', 'impressao.falhou', ['referencia' => $refA]);
    expect($orderA->fresh()->kiosk_ticket_status)->toBe('failed');

    // Pedido que não é do totem nunca é atualizado, mesmo com uma referência igual.
    $orderB->update(['channel' => 'chat']);
    kioskPrintEvent('r4f', 'impressao.falhou', ['referencia' => $refB, 'documentoCliente' => $b['document']]);
    expect($orderB->fresh()->kiosk_ticket_status)->toBe('printed');
});
