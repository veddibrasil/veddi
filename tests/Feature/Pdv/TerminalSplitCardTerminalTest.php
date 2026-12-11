<?php

use App\Events\NewOrderPlaced;
use App\Jobs\ProcessCardTerminalEvent;
use App\Livewire\Admin\Pdv\CardChargeReconciliation;
use App\Livewire\Admin\Pdv\Terminal;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Helpers de PDV com maquininha em tests/Pest.php. Total do carrinho: R$ 8,00.

function splitSale(array $first, array $second)
{
    $component = Livewire::test(Terminal::class)
        ->call('addProduct', test()->ctx['product']->id)
        ->call('proceedToPayment')
        ->set('isSplitPayment', true)
        ->set('confirmEachSplitCharge', false);

    foreach ([$first, $second] as $index => $part) {
        foreach ($part as $field => $value) {
            $component->set("splitPayments.{$index}.{$field}", $value);
        }
    }

    return $component;
}

function splitWebhook(Payment $payment, string $type = 'pagamento.aprovado', ?int $cents = null): void
{
    $event = pdvWebhookEvent($type, [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => $cents ?? (int) round((float) $payment->amount * 100),
        'formaPagamento' => 'credito',
        'autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'NSU-'.$payment->id],
        'resultadoSmartPOS' => ['mensagemOperador' => $type === 'pagamento.aprovado' ? 'APROVADA' : 'CARTAO RECUSADO'],
    ], 'evt_'.$type.'_'.$payment->id);

    ProcessCardTerminalEvent::dispatchSync($event->id);
}

function lastCharge(): Payment
{
    return Payment::query()->where('payment_gateway', 'connecttef')->latest('id')->firstOrFail();
}

beforeEach(function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $this->ctx = pdvIntegratedSetup();
    $this->actingAs($this->ctx['admin']);
});

test('divisão aguarda escolha da próxima pessoa e preserva recebimento ao recarregar', function () {
    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $this->ctx['product']->id)
        ->call('proceedToPayment')
        ->set('isSplitPayment', true)
        ->assertSet('confirmEachSplitCharge', true)
        ->set('splitPayments.0.method', 'credit_card')
        ->set('splitPayments.0.amount', '3')
        ->assertSee('Cobrar R$ 3,00 na maquininha')
        ->call('processOrder')
        ->assertHasNoErrors();

    splitWebhook(lastCharge());
    $component->call('checkTerminalPayment')->assertSet('step', 'payment');
    Http::assertSentCount(1);
    expect(lastCharge()->status)->toBe('paid');

    $restored = Livewire::test(Terminal::class)
        ->assertSet('step', 'payment')
        ->assertSet('confirmEachSplitCharge', true)
        ->set('splitPayments.1.method', 'pix')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'awaiting_terminal');

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request['formaPagamento'] === 'pix' && $request['valorCentavos'] === 500);
    $payment = lastCharge();
    $event = pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 500,
        'formaPagamento' => 'pix',
    ], 'evt_split_next_pix');
    ProcessCardTerminalEvent::dispatchSync($event->id);
    $restored->call('checkTerminalPayment')->assertHasNoErrors()->assertSet('step', 'catalog');
    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('paid')
        ->and(Payment::where('status', 'paid')->sum('amount'))->toEqual(8);
});

test('aprovação da primeira pessoa não registra dinheiro da próxima sem nova confirmação', function () {
    $component = splitSale(['method' => 'credit_card', 'amount' => '3'], ['method' => 'cash'])
        ->set('confirmEachSplitCharge', true)
        ->call('processOrder')->assertHasNoErrors();
    splitWebhook(lastCharge());
    $component->call('checkTerminalPayment')->assertSet('step', 'payment');

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('awaiting_payment')
        ->and(Payment::where('payment_gateway', 'cash')->count())->toBe(0)
        ->and(Payment::where('status', 'paid')->sum('amount'))->toEqual(3);

    $component->call('processOrder')->assertHasNoErrors()->assertSet('step', 'catalog');
    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('paid')
        ->and(Payment::where('status', 'paid')->sum('amount'))->toEqual(8);
    Http::assertSentCount(1);
});

test('split dinheiro + cartão: um toque cobra o cartão e a aprovação grava o dinheiro e fecha a venda', function () {
    Event::fake([NewOrderPlaced::class]);

    $component = splitSale(['method' => 'cash', 'amount' => '3', 'cash_received' => '5'], ['method' => 'credit_card'])
        ->assertSet('splitPayments.1.amount', '5.00') // o valor do outro pagamento se completa sozinho
        ->assertSee('Cobrar R$ 5,00 na maquininha')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'awaiting_terminal')
        ->assertSee('Receba também')
        ->assertSee('troco R$ 2,00');

    Http::assertSent(fn ($request) => $request['valorCentavos'] === 500);
    expect(Payment::query()->count())->toBe(1);

    splitWebhook(lastCharge());
    $order = Order::withoutGlobalScopes()->firstOrFail();
    expect($order->status)->toBe('awaiting_payment');
    Event::assertNotDispatched(NewOrderPlaced::class);

    $component->call('checkTerminalPayment')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog')
        ->assertSet('cart', [])
        ->assertSet('changeAmount', 2.0);

    $order->refresh();
    expect($order->status)->toBe('paid');
    expect($order->payment_method)->toBe('split');
    expect((float) $order->cash_change)->toBe(2.0);
    expect($order->payments()->where('status', 'paid')->pluck('amount', 'payment_gateway')->map(fn ($v) => (float) $v)->all())
        ->toBe(['connecttef' => 5.0, 'cash' => 3.0]);
    Event::assertDispatched(NewOrderPlaced::class, 1);
    Http::assertSentCount(1);
});

test('split em dois cartões: o segundo vai sozinho para a máquina depois do primeiro aprovado', function () {
    $component = splitSale(['method' => 'credit_card', 'amount' => '3'], ['method' => 'credit_card'])
        ->assertSee('Cobrar R$ 8,00 em 2 cartões')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal')
        ->assertSee('Depois, na maquininha');

    Http::assertSentCount(1);
    splitWebhook(lastCharge());
    expect(Order::withoutGlobalScopes()->firstOrFail()->status)->toBe('awaiting_payment');

    $component->call('checkTerminalPayment')->assertSet('step', 'awaiting_terminal');
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request['valorCentavos'] === 500);

    splitWebhook(lastCharge());

    $order = Order::withoutGlobalScopes()->firstOrFail();
    expect($order->status)->toBe('paid');
    // A segunda parte não é "cobrança em dobro": nada vai para revisão.
    expect($order->payments()->pluck('terminal_status')->all())->toBe(['approved', 'approved']);

    $component->call('checkTerminalPayment')->assertSet('step', 'catalog')->assertSet('cart', []);
    expect(Order::withoutGlobalScopes()->count())->toBe(1);
});

test('cartão recusado no split: tenta de novo no mesmo pedido ou troca a parte para dinheiro', function () {
    $component = splitSale(['method' => 'pix', 'pix_channel' => 'manual', 'amount' => '3'], ['method' => 'credit_card', 'amount' => '5'])
        ->call('processOrder');

    splitWebhook(lastCharge(), 'pagamento.recusado');

    $component->call('checkTerminalPayment')
        ->assertSet('step', 'payment')
        ->assertSee('Recusado: CARTAO RECUSADO')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    expect(Order::withoutGlobalScopes()->count())->toBe(1);
    splitWebhook(lastCharge(), 'pagamento.recusado');

    // Parte vira "só registrar": o pedido aguardando é cancelado e a venda refeita sem a máquina.
    $component->call('checkTerminalPayment')
        ->set('splitPayments.1.channel', 'manual')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    expect(Order::withoutGlobalScopes()->orderBy('id')->pluck('status')->all())->toBe(['cancelled', 'paid']);
    Http::assertSentCount(2);
});

test('com parte aprovada a venda não pode ser descartada, voltar ao catálogo nem mudar de total', function () {
    $component = splitSale(['method' => 'credit_card', 'amount' => '5'], ['method' => 'credit_card'])
        ->call('processOrder');

    splitWebhook(lastCharge());
    $component->call('checkTerminalPayment'); // 2º cartão segue sozinho
    splitWebhook(lastCharge(), 'pagamento.recusado');

    $component->call('checkTerminalPayment')
        ->assertSet('step', 'payment')
        ->assertSee('Aprovado na maquininha')
        ->call('backToCatalog')->assertSet('step', 'payment')->assertHasErrors(['order'])
        ->call('clearCart')->assertSet('step', 'payment')
        ->set('isSplitPayment', false)->assertSet('isSplitPayment', true)
        ->call('removeSplitPart', 0)->assertCount('splitPayments', 2)
        // Valor da parte aprovada vem do banco, não da tela.
        ->set('splitPayments.0.amount', '1')->set('splitPayments.1.amount', '7')
        ->call('processOrder')->assertHasErrors(['order'])
        ->set('splitPayments.1.amount', '3')
        ->call('addProduct', $this->ctx['product']->id)
        ->call('processOrder')->assertHasErrors(['order']);

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('awaiting_payment');
    expect(Payment::query()->where('status', 'paid')->count())->toBe(1);
});

test('recarregar o PDV com parte aprovada retoma a venda de onde parou', function () {
    splitSale(['method' => 'cash', 'amount' => '3'], ['method' => 'credit_card'])
        ->call('processOrder');

    // A tela fechou antes de saber da aprovação.
    splitWebhook(lastCharge());

    Livewire::test(Terminal::class)
        ->assertSet('step', 'payment')
        ->assertSet('isSplitPayment', true)
        ->assertCount('cart', 1)
        ->assertSee('Aprovado na maquininha')
        ->assertSee('Concluir venda')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('paid');
    expect(Payment::query()->where('status', 'paid')->count())->toBe(2);
});

test('valor aprovado diferente no split não fecha sozinho: o caixa completa o saldo certo', function () {
    $component = splitSale(['method' => 'cash', 'amount' => '3'], ['method' => 'credit_card', 'amount' => '5'])
        ->call('processOrder');

    splitWebhook(lastCharge(), 'pagamento.aprovado', 400);

    $component->call('checkTerminalPayment')
        ->assertSet('step', 'payment')
        ->assertHasErrors(['order'])
        ->assertSet('splitPayments.1.amount', '4.00')
        ->set('splitPayments.0.amount', '4')
        ->call('processOrder')->assertHasNoErrors()->assertSet('step', 'catalog');

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('paid');
    expect((float) Payment::query()->where('status', 'paid')->sum('amount'))->toBe(8.0);
});

test('venda dividida abandonada aparece na conciliação e o gerente registra o restante', function () {
    splitSale(['method' => 'cash', 'amount' => '3'], ['method' => 'credit_card', 'amount' => '5'])
        ->call('processOrder');

    splitWebhook(lastCharge());
    $order = Order::withoutGlobalScopes()->sole();

    // Enquanto o caixa ainda está recebendo, não aparece para o gerente.
    Livewire::test(CardChargeReconciliation::class)->assertDontSee('Pagamento dividido incompleto');
    $this->travel(11)->minutes();

    Livewire::test(CardChargeReconciliation::class)
        ->call('receiveRemainder', $order->id)
        ->assertSee('Pagamento dividido incompleto')
        ->call('receiveRemainder', $order->id)->assertHasErrors(["split-{$order->id}"])
        ->set("remainderMethods.{$order->id}", 'pix')
        ->call('receiveRemainder', $order->id)->assertHasNoErrors()
        ->assertDontSee('Pagamento dividido incompleto');

    expect($order->refresh()->status)->toBe('paid');
    expect((float) $order->payments()->where('payment_gateway', 'pix_manual')->sole()->amount)->toBe(3.0);
});

test('abre dividido ao meio, o que for digitado completa os outros e adicionar reparte de novo', function () {
    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $this->ctx['product']->id)
        ->call('proceedToPayment')
        ->set('isSplitPayment', true)
        ->assertSet('splitPayments.0.amount', '4.00')
        ->assertSet('splitPayments.1.amount', '4.00')
        ->set('splitPayments.0.amount', '3')
        ->assertSet('splitPayments.1.amount', '5.00')
        ->call('splitEqually', 3);

    expect(array_column($component->get('splitPayments'), 'amount'))->toBe(['2.67', '2.67', '2.66']);

    $component->set('splitPayments.0.amount', '2');
    expect(array_column($component->get('splitPayments'), 'amount'))->toBe(['2', '3.00', '3.00']);

    $component->call('removeSplitPart', 2)
        ->assertSet('splitPayments.1.amount', '6.00')
        ->set('splitPayments.1.amount', '1')
        ->assertSet('splitPayments.0.amount', '7.00') // com duas partes, a outra sempre completa
        ->call('addSplitPart')
        ->assertSet('splitPayments.0.amount', '3.50')
        ->assertSet('splitPayments.2.amount', '3.50');
});

test('maquininha usada em totem também aparece no PDV da mesma filial', function () {
    \App\Models\Kiosk::withoutGlobalScopes()->create([
        'company_id' => $this->ctx['company']->id,
        'branch_id' => $this->ctx['branch']->id,
        'payment_terminal_id' => $this->ctx['terminal']->id,
        'name' => 'Totem',
        'status' => 'active',
    ]);

    $component = splitSale(['method' => 'cash', 'amount' => '3'], ['method' => 'credit_card', 'amount' => '5']);

    // Terminal continua visível no PDV; cobrança simultânea é barrada (TerminalBusyLockTest).
    expect($component->instance()->integratedTerminals)->toHaveCount(1);
});

test('pedido estornado em outra tela não é refeito nem cobrado de novo sozinho', function () {
    $component = splitSale(['method' => 'cash', 'amount' => '3'], ['method' => 'credit_card', 'amount' => '5'])
        ->call('processOrder');

    splitWebhook(lastCharge(), 'pagamento.aprovado', 400);
    $component->call('checkTerminalPayment');
    Order::withoutGlobalScopes()->sole()->update(['status' => 'refunded']);

    $component->call('processOrder')->assertHasErrors(['order'])->assertSet('step', 'payment');

    expect(Order::withoutGlobalScopes()->count())->toBe(1);
    Http::assertSentCount(1);
});

test('pedido com parte paga não é cancelado nem muda de status por Pedidos', function () {
    $component = splitSale(['method' => 'cash', 'amount' => '3'], ['method' => 'credit_card', 'amount' => '5'])
        ->call('processOrder');

    splitWebhook(lastCharge());
    $order = Order::withoutGlobalScopes()->sole();

    expect(fn () => app(\App\Services\Order\OrderService::class)->cancelOrderAsAdmin($order, $this->ctx['admin']->id, 'desistiu'))
        ->toThrow(RuntimeException::class, 'parte já paga');

    Livewire::test(\App\Livewire\Admin\Orders\Show::class, ['order' => $order])
        ->call('updateStatus', 'paid')
        ->assertHasErrors(['orderAcceptance']);

    expect($order->refresh()->status)->toBe('awaiting_payment');
});

test('aprovação que chega depois de dada como não paga ocupa a parte e não é cobrada de novo', function () {
    $component = splitSale(['method' => 'cash', 'amount' => '3'], ['method' => 'credit_card', 'amount' => '5'])
        ->call('processOrder');
    $first = lastCharge();

    $component->call('cancelTerminalCharge')->call('forceTerminalCancel')->call('confirmTerminalChargeNotPaid');
    splitWebhook($first);

    $component->call('processOrder')->assertHasNoErrors()->assertSet('step', 'catalog');

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('paid');
    Http::assertSentCount(2); // cobrança + pedido de remoção da fila: nenhuma cobrança nova
});

test('estorno de um dos dois cartões não fecha o pedido como estornado', function () {
    $component = splitSale(['method' => 'credit_card', 'amount' => '3'], ['method' => 'credit_card', 'amount' => '5'])
        ->call('processOrder');
    splitWebhook(lastCharge());
    $component->call('checkTerminalPayment');
    splitWebhook(lastCharge());

    $order = Order::withoutGlobalScopes()->sole();
    [$one, $two] = $order->payments()->orderBy('id')->get()->all();
    $refunds = app(\App\Contracts\RefundServiceInterface::class);
    $make = fn (Payment $payment) => \App\Models\PaymentRefund::create([
        'company_id' => $order->company_id, 'order_id' => $order->id, 'payment_id' => $payment->id,
        'gateway' => 'connecttef', 'amount' => $payment->amount, 'status' => 'in_progress',
        'requested_by_type' => 'admin', 'requested_at' => now(),
    ]);

    $refunds->markSucceeded($make($one), []);
    expect($order->refresh()->status)->toBe('paid');

    $refunds->markSucceeded($make($two), []);
    expect($order->refresh()->status)->toBe('refunded');
});

test('aprovação depois de o caixa pedir cancelamento não envia o próximo cartão sozinho', function () {
    $component = splitSale(['method' => 'credit_card', 'amount' => '3'], ['method' => 'credit_card'])
        ->call('processOrder')
        ->call('cancelTerminalCharge');

    splitWebhook(Payment::query()->where('payment_gateway', 'connecttef')->sole());

    $component->call('checkTerminalPayment')->assertSet('step', 'payment')->assertHasErrors(['order']);

    expect(Payment::query()->count())->toBe(1);
    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('awaiting_payment');
});

test('estorno na maquininha de venda dividida não manda o dinheiro ao gateway', function () {
    \Illuminate\Support\Facades\Queue::fake([\App\Jobs\ProcessRefund::class]);

    $component = splitSale(['method' => 'cash', 'amount' => '3'], ['method' => 'credit_card'])->call('processOrder');
    splitWebhook(lastCharge());
    $component->call('checkTerminalPayment');
    $order = Order::withoutGlobalScopes()->sole();

    Livewire::test(\App\Livewire\Admin\Orders\Show::class, ['order' => $order])
        ->call('openManualRefundModal')
        ->set('manualRefundType', 'gateway')
        ->call('manualRefund')
        ->assertSee('Devolva também R$ 3,00');

    expect(\App\Models\PaymentRefund::withoutGlobalScopes()->pluck('gateway')->all())->toBe(['connecttef']);

    // Confirmado na máquina, sobra o dinheiro: o diálogo só oferece o reembolso offline.
    app(\App\Contracts\RefundServiceInterface::class)->markSucceeded(\App\Models\PaymentRefund::withoutGlobalScopes()->sole(), []);

    Livewire::test(\App\Livewire\Admin\Orders\Show::class, ['order' => $order->fresh()])
        ->call('openManualRefundModal')
        ->assertSet('manualRefundType', 'offline')
        ->assertDontSee('Na maquininha Envia')
        ->assertDontSee('Via gateway');
});
