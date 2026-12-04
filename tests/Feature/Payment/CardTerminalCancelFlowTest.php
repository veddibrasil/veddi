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
    $ctx = cancelFlowWaiting();
    $screen = $ctx['screen']->call('cancelPayment')->assertSet('step', 'card_cancel')->assertSee('Sou atendente');

    $screen->set('pin', '2468')->call('releaseCancelledCharge')->assertSet('step', 'attract');

    $payment = Payment::query()->sole();
    expect($payment->status)->toBe('failed')
        ->and($payment->terminal_status)->toBe('cancelled')
        ->and(Order::withoutGlobalScopes()->sole()->status)->toBe('cancelled');
});

test('PIN errado não libera o totem e o limite de tentativas vale aqui também', function () {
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

test('cancelar pedido com cobrança em aberto pede a remoção na máquina e não cancela', function () {
    cancelFlowWaiting();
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
