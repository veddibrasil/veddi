<?php

use App\Contracts\CardTerminalGatewayInterface;
use App\Livewire\Admin\Orders\Index as OrdersIndex;
use App\Models\Kiosk;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Services\Order\OrderService;
use App\Services\Payment\Terminal\CardTerminalPaymentResolver;
use App\Services\Payment\Terminal\CardTerminalRefundResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Fakes\FakeCardTerminalGateway;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Kiosk/helpers.php';

beforeEach(function () {
    $this->gateway = new FakeCardTerminalGateway;
    app()->instance(CardTerminalGatewayInterface::class, $this->gateway);
    Http::fake(['*/v1/refunds' => Http::response(['status' => 'processando'], 202)]);
});

/** A maquininha recusa a remoção: é o único caso em que o totem fica preso. */
function cancelFlowRefuseRemoval(): void
{
    app(CardTerminalGatewayInterface::class)->queueRemovalResponse = ['status' => 'falha_remocao'];
}

/** Totem esperando o cartão, com PIN de atendente configurado. */
function cancelFlowWaiting(): array
{
    $ctx = kioskWithCard();
    $ctx['kiosk']->forceFill(['admin_pin_hash' => Hash::make('2468')])->save();
    $ctx['kiosk'] = $ctx['kiosk']->fresh();

    $ctx['screen'] = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'card', 'credit')->assertSet('step', 'card_wait');

    return $ctx;
}

function cancelFlowApprove(array $ctx, Payment $payment): void
{
    app(CardTerminalPaymentResolver::class)->approved([
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => $ctx['document'],
        'valorCentavos' => 2500,
        'formaPagamento' => 'credito',
        'autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'N1', 'dadosFinalizacao' => 'D1', 'tipoPagamento' => 'credito', 'dataTransacao' => '03122026', 'horaTransacao' => '101010'],
    ]);
}

/** Pedido pago na maquininha. */
function cancelFlowPaid(): array
{
    $ctx = cancelFlowWaiting();
    cancelFlowApprove($ctx, Payment::query()->sole());

    return $ctx + ['order' => Order::withoutGlobalScopes()->sole()];
}

function cancelFlowRefundResult(array $ctx, string $result): void
{
    $refund = PaymentRefund::withoutGlobalScopes()->latest('id')->firstOrFail();

    app(CardTerminalRefundResolver::class)->{$result}([
        'referencia' => $refund->external_refund_id,
        'documentoCliente' => $ctx['document'],
        'resultadoSmartPOS' => ['mensagemOperador' => 'Impressão cancelada pelo usuário'],
    ]);
}

// ── Totem ──────────────────────────────────────────────────────────────────

test('aprovação que chega depois do prazo tira o totem do aviso e mostra a senha', function () {
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen']->call('cardNoReply')->assertSet('step', 'no_reply')->assertSeeHtml('wire:poll.3s="poll"');

    $screen->call('poll')->assertSet('step', 'no_reply');
    cancelFlowApprove($ctx, Payment::query()->sole());

    $screen->call('poll')->assertSet('step', 'done');
});

test('recusa que chega depois do prazo oferece outra forma de pagamento', function () {
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen']->call('cardNoReply');

    app(CardTerminalPaymentResolver::class)->declined([
        'referencia' => Payment::query()->sole()->terminal_charge_id,
        'documentoCliente' => $ctx['document'],
    ]);

    $screen->call('poll')->assertSet('step', 'failed');
});

test('atendente com PIN libera o totem quando a máquina não avisa o cancelamento', function () {
    cancelFlowRefuseRemoval();
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen']->call('cancelPayment')->assertSet('step', 'card_cancel')->assertSee('Sou atendente');

    $screen->set('pin', '2468')->call('releaseCancelledCharge')->assertSet('step', 'attract');

    $payment = Payment::query()->sole();
    expect($payment->status)->toBe('failed')
        ->and($payment->terminal_status)->toBe('cancelled')
        ->and(Order::withoutGlobalScopes()->sole()->status)->toBe('cancelled');
});

test('PIN errado não libera o totem e o limite de tentativas vale aqui também', function () {
    cancelFlowRefuseRemoval();
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen']->call('cancelPayment');

    $screen->set('pin', '0000')->call('releaseCancelledCharge')
        ->assertSet('step', 'card_cancel')->assertSet('error', 'PIN incorreto.');

    foreach (range(2, (int) config('kiosk.pin.max_attempts', 5)) as $attempt) {
        $screen->set('pin', '0000')->call('releaseCancelledCharge');
    }

    $screen->set('pin', '2468')->call('releaseCancelledCharge')->assertSet('step', 'card_cancel');

    expect(Kiosk::withoutGlobalScopes()->find($ctx['kiosk']->id)->pin_locked_until)->not->toBeNull()
        ->and(Payment::query()->sole()->status)->toBe('pending');
});

test('se a máquina aprovou enquanto o atendente digitava, nada é cancelado', function () {
    cancelFlowRefuseRemoval();
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen']->call('cancelPayment');
    cancelFlowApprove($ctx, Payment::query()->sole());

    $screen->set('pin', '2468')->call('releaseCancelledCharge')->assertSet('step', 'done');

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('paid');
});

test('liberação pelo atendente só existe na espera do cancelamento', function () {
    $ctx = cancelFlowWaiting();

    $ctx['screen']->set('pin', '2468')->call('releaseCancelledCharge')->assertForbidden();
});

// ── Cancelar pelo painel ───────────────────────────────────────────────────

test('cancelar pedido com cobrança em aberto na Mercado Pago não manda remoção e espera a máquina', function () {
    $ctx = cancelFlowWaiting();
    $ctx['terminal']->update(['acquirer_name' => 'MERCADOPAGO']);
    $order = Order::withoutGlobalScopes()->sole();

    expect(fn () => app(OrderService::class)->cancelOrderAsAdmin($order, null, 'cliente desistiu'))
        ->toThrow(RuntimeException::class, 'cobrança em aberto');

    expect($this->gateway->queueRemovals)->toBe(0)
        ->and($order->refresh()->status)->toBe('awaiting_payment')
        ->and(Payment::query()->sole()->terminal_status)->toBe('sent');
});

test('cancelar pedido com cobrança em aberto pede a remoção na máquina e não cancela', function () {
    $ctx = cancelFlowWaiting();
    $ctx['terminal']->update(['acquirer_name' => 'PAGSEGURO']);
    $order = Order::withoutGlobalScopes()->sole();

    expect(fn () => app(OrderService::class)->cancelOrderAsAdmin($order, null, 'cliente desistiu'))
        ->toThrow(RuntimeException::class, 'cobrança em aberto');

    expect($this->gateway->queueRemovals)->toBe(1)
        ->and($order->refresh()->status)->toBe('awaiting_payment')
        ->and(Payment::query()->sole()->terminal_status)->toBe('cancel_requested');

    // Segunda tentativa não repete a remoção.
    expect(fn () => app(OrderService::class)->cancelOrderAsAdmin($order, null, 'cliente desistiu'))->toThrow(RuntimeException::class);
    expect($this->gateway->queueRemovals)->toBe(1);
});

test('cancelar pedido pago só encerra quando a máquina confirma o estorno', function () {
    $ctx = cancelFlowPaid();
    $order = $ctx['order'];

    expect(app(OrderService::class)->cancelOrderAsAdmin($order, null, 'cliente desistiu'))->toBeFalse()
        ->and($order->refresh()->status)->toBe('paid')
        ->and(PaymentRefund::withoutGlobalScopes()->sole()->status)->toBe('in_progress')
        ->and($order->statusHistories()->where('reason', 'cliente desistiu')->exists())->toBeTrue();

    expect(fn () => app(OrderService::class)->cancelOrderAsAdmin($order, null, 'de novo'))
        ->toThrow(RuntimeException::class, 'Já há um estorno');

    cancelFlowRefundResult($ctx, 'approved');

    expect($order->refresh()->status)->toBe('refunded')
        ->and(Payment::query()->sole()->status)->toBe('refunded');
});

test('estorno não confirmado mantém o pedido pago e não é reenviado sozinho', function () {
    $ctx = cancelFlowPaid();
    $order = $ctx['order'];
    app(OrderService::class)->cancelOrderAsAdmin($order, null, 'cliente desistiu');

    cancelFlowRefundResult($ctx, 'failed');

    expect($order->refresh()->status)->toBe('paid')
        ->and(Payment::query()->sole()->status)->toBe('paid');

    expect(fn () => app(OrderService::class)->cancelOrderAsAdmin($order, null, 'cliente desistiu'))
        ->toThrow(RuntimeException::class, 'não foi confirmado');
    expect(PaymentRefund::withoutGlobalScopes()->count())->toBe(1);
});

test('kanban avisa que o estorno foi enviado e a página do pedido mostra a espera e a falha', function () {
    $ctx = cancelFlowPaid();
    $order = $ctx['order'];
    $admin = User::factory()->create(['is_super_admin' => true]);
    app()->instance('current.company', $ctx['company']);
    $this->actingAs($admin);

    Livewire::test(OrdersIndex::class)
        ->call('openCancelModal', $order->id)
        ->set('cancelReason', 'cliente desistiu')
        ->call('confirmCancel')
        ->assertSee('enviado à maquininha');

    expect($order->refresh()->status)->toBe('paid');

    Livewire::test(\App\Livewire\Admin\Orders\Show::class, ['order' => $order])
        ->assertSee('Estorno aguardando a maquininha')
        ->assertSee('Não repita o estorno');

    cancelFlowRefundResult($ctx, 'failed');

    Livewire::test(\App\Livewire\Admin\Orders\Show::class, ['order' => $order->fresh()])
        ->assertSee('não confirmado')
        ->assertSee('Iniciar Reembolso');
});

test('Pix na maquininha cancelado sem retorno: o atendente libera o totem com o PIN', function () {
    cancelFlowRefuseRemoval();
    $ctx = kioskWithCard();
    $ctx['kiosk']->forceFill(['admin_pin_hash' => Hash::make('2468')])->save();
    $ctx['kiosk'] = $ctx['kiosk']->fresh();

    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'pix')->assertSet('step', 'card_wait')
        ->call('cancelPayment')->assertSet('step', 'card_cancel')->assertSee('Já cancelou?')
        ->set('pin', '2468')->call('releaseCancelledCharge')->assertSet('step', 'attract');

    expect(Payment::query()->sole()->terminal_status)->toBe('cancelled')
        ->and(Order::withoutGlobalScopes()->sole()->status)->toBe('cancelled');
});

test('totem sem PIN não oferece botão sem saída: manda para a conciliação, que libera a tela', function () {
    cancelFlowRefuseRemoval();
    $ctx = cancelFlowWaiting();
    $ctx['kiosk']->forceFill(['admin_pin_hash' => null])->save();

    $screen = $ctx['screen']->call('cancelPayment')
        ->assertDontSee('Sou atendente')
        ->assertSee('Conciliar maquininha');

    app(\App\Services\Payment\Terminal\CardChargeReconciler::class)
        ->discard(Payment::query()->sole(), User::factory()->create()->id);

    $screen->call('poll')->assertSet('step', 'attract');
});

test('remoção aceita: o cliente troca de forma no mesmo pedido e a nova cobrança vai para a maquininha', function () {
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen']->call('cancelPayment')
        ->assertSet('step', 'failed')
        ->assertSee('Pagamento cancelado')
        ->assertSee('Aperte cancelar na maquininha')
        ->assertDontSee('Sou atendente')
        ->call('payPixInstead')
        ->assertSet('step', 'card_wait')->assertSet('paidVia', 'pix');

    // Trocas feitas pelo cliente não gastam o limite de 3 tentativas.
    foreach (['debit', 'credit', 'debit'] as $type) {
        $screen->call('cancelPayment')->assertSet('step', 'failed')
            ->call('retryCard', $type)->assertSet('step', 'card_wait');
    }

    expect(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and(array_column($this->gateway->payments, 'formaPagamento'))->toBe(['credito', 'pix', 'debito', 'credito', 'debito'])
        ->and($this->gateway->queueRemovals)->toBe(4)
        ->and(Order::withoutGlobalScopes()->sole()->payment_method)->toBe('card');
});

test('aprovação da forma nova conclui o pedido mesmo com a cancelada ainda sem retorno', function () {
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen']->call('cancelPayment')->call('retryCard', 'credit');

    cancelFlowApprove($ctx, Payment::query()->latest('id')->first());
    $screen->call('poll')->assertSet('step', 'done');

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('paid');
});

test('depois de cancelar, pagar no caixa abre um pedido limpo e a cobrança antiga fica na conciliação', function () {
    $ctx = cancelFlowWaiting();
    $ctx['screen']->call('cancelPayment')->call('switchToCounter')->assertSet('step', 'counter_done');

    $counter = Order::withoutGlobalScopes()->latest('id')->first();
    expect(Order::withoutGlobalScopes()->count())->toBe(2)
        ->and($counter->payment_on_delivery)->toBeTruthy()
        ->and($counter->payments()->count())->toBe(0)
        ->and(Payment::query()->sole()->status)->toBe('pending');
});

test('aprovação tardia de cobrança liberada conclui o pedido, marca revisão e avisa o administrador', function () {
    $ctx = cancelFlowWaiting();
    $ctx['screen']->call('cancelPayment')->call('cancelPayment')->assertSet('step', 'attract');
    // O job de cobrança parada troca o estado antes de a aprovação chegar.
    Payment::query()->update(['terminal_status' => 'needs_review']);

    cancelFlowApprove($ctx, Payment::query()->sole());

    expect(Payment::query()->sole()->terminal_status)->toBe('needs_review')
        ->and(Order::withoutGlobalScopes()->sole()->status)->toBe('paid')
        ->and(\App\Models\CompanyNotification::withoutGlobalScopes()->where('type', 'card_paid_after_cancel')->count())->toBe(1);
});

test('webhook da cobrança antiga paga o pedido, pede a remoção da nova e avisa se a nova também for aprovada', function () {
    $ctx = cancelFlowWaiting();
    $ctx['screen']->call('cancelPayment')->call('retryCard', 'credit');
    [$old, $new] = Payment::query()->orderBy('id')->get()->all();
    $this->gateway->queueRemovals = 0;

    $approve = function (Payment $payment, string $event) use ($ctx) {
        $stored = \App\Models\CardTerminalEvent::query()->create([
            'provider' => 'connecttef', 'event_id' => $event, 'type' => 'pagamento.aprovado', 'received_at' => now(),
            'payload' => ['dados' => ['referencia' => $payment->terminal_charge_id, 'documentoCliente' => $ctx['document'], 'valorCentavos' => 2500, 'formaPagamento' => 'credito']],
        ]);
        app()->call([new \App\Jobs\ProcessCardTerminalEvent($stored->id), 'handle']);
    };

    $approve($old, 'evt-old');
    expect($this->gateway->queueRemovals)->toBe(1)
        ->and($new->refresh()->terminal_message)->toBe(Payment::TERMINAL_REMOVAL_REQUESTED);

    $approve($new, 'evt-new');
    expect(\App\Models\CompanyNotification::withoutGlobalScopes()->where('title', 'Dois pagamentos no mesmo pedido do totem')->count())->toBe(1);
});

test('conciliação manual da cobrança nova libera o pedido mesmo com a cancelada pendente', function () {
    $ctx = cancelFlowWaiting();
    $ctx['screen']->call('cancelPayment')->call('retryCard', 'credit');

    app(\App\Services\Payment\Terminal\CardChargeReconciler::class)
        ->reconcile(Payment::query()->latest('id')->first(), User::factory()->create()->id, '123456', null, 'credit');

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('paid');
});

/** A máquina avisa o resultado, como no webhook pagamento.recusado. */
function cancelFlowDeclined(array $ctx, string $message): void
{
    app(CardTerminalPaymentResolver::class)->declined([
        'referencia' => Payment::query()->latest('id')->value('terminal_charge_id'),
        'documentoCliente' => $ctx['document'],
        'resultadoSmartPOS' => ['mensagemOperador' => $message],
    ]);
}

test('a espera ensina a cancelar na maquininha, sem botão de cancelar em destaque', function () {
    cancelFlowWaiting()['screen']
        ->assertSee('cancelar na maquininha')
        ->assertSee('A maquininha não respondeu')
        ->assertDontSee('Cancelar pagamento');
});

test('cancelado na máquina: troca no mesmo pedido, sem remoção e sem gastar tentativas', function () {
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen'];

    foreach (['debit', 'pix', 'credit', 'debit'] as $next) {
        cancelFlowDeclined($ctx, 'OPERAÇÃO CANCELADA');
        $screen->call('poll')->assertSet('step', 'failed')->assertSee('Pagamento cancelado')->assertSee('Escolha como quer pagar.');
        $next === 'pix' ? $screen->call('payPixInstead') : $screen->call('retryCard', $next);
        $screen->assertSet('step', 'card_wait');
    }

    expect(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and($this->gateway->queueRemovals)->toBe(0)
        ->and($this->gateway->payments)->toHaveCount(5);
});

test('terminal ocupado pede para cancelar nela; recusa comum continua limitada a três', function () {
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen'];

    cancelFlowDeclined($ctx, 'Terminal ocupado, tente novamente mais tarde');
    $screen->call('poll')->assertSee('Aperte cancelar nela e tente de novo.')->call('retryCard', 'credit');

    foreach (range(1, 3) as $attempt) {
        cancelFlowDeclined($ctx, 'Saldo insuficiente');
        $screen->call('poll')->assertSet('step', 'failed')->assertSee('Pagamento não aprovado')->call('retryCard', 'credit');
    }

    $screen->assertSet('step', 'failed')->assertSet('error', 'Limite de tentativas na maquininha. Pague no caixa ou chame um atendente.');
    expect($this->gateway->payments)->toHaveCount(4);
});

test('há um teto de cobranças por pedido mesmo cancelando sempre', function () {
    config(['kiosk.card.max_charges' => 2]);
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen'];

    foreach (range(1, 2) as $attempt) {
        cancelFlowDeclined($ctx, 'OPERAÇÃO CANCELADA');
        $screen->call('poll')->call('retryCard', 'credit');
    }

    expect($this->gateway->payments)->toHaveCount(2);
});

test('prazo estourado: pede a remoção, o totem libera e a aprovação atrasada ainda conclui', function () {
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen']->call('cardNoReply')->assertSet('step', 'no_reply');

    expect($this->gateway->queueRemovals)->toBe(1)
        ->and(app(\App\Services\Kiosk\KioskOrderService::class)->hasOpenCharge($ctx['kiosk']))->toBeFalse();

    cancelFlowApprove($ctx, Payment::query()->sole());
    $screen->call('poll')->assertSet('step', 'done');
});

test('prazo estourado com remoção recusada: vai para a conciliação e segue bloqueando', function () {
    cancelFlowRefuseRemoval();
    $ctx = cancelFlowWaiting();
    $ctx['screen']->call('cardNoReply')->assertSet('step', 'no_reply');

    expect(Payment::query()->sole()->terminal_status)->toBe('needs_review')
        ->and(app(\App\Services\Kiosk\KioskOrderService::class)->hasOpenCharge($ctx['kiosk']))->toBeTrue();
});

test('o totem lê sempre a cobrança mais nova do pedido, não a primeira', function () {
    $ctx = cancelFlowWaiting();
    cancelFlowDeclined($ctx, 'OPERAÇÃO CANCELADA');
    $screen = $ctx['screen']->call('poll')->call('retryCard', 'debit')->assertSet('step', 'card_wait');

    // Nova cobrança ainda sem resposta: a recusa antiga não pode tirar o cliente da espera.
    $screen->call('poll')->assertSet('step', 'card_wait');

    cancelFlowDeclined($ctx, 'Saldo insuficiente');
    $screen->call('poll')->assertSet('step', 'failed')->assertSet('error', 'Saldo insuficiente')->assertSet('cancelledByCustomer', false);
});
