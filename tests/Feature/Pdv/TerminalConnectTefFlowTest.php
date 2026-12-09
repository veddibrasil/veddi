<?php

use App\Jobs\ProcessCardTerminalEvent;
use App\Livewire\Admin\Pdv\Terminal;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('venda no cartão com maquininha integrada aguarda o resultado e não fecha antes da aprovação', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'awaiting_terminal');

    $order = Order::withoutGlobalScopes()->firstOrFail();
    expect($order->status)->toBe('awaiting_payment');

    $payment = Payment::where('order_id', $order->id)->firstOrFail();
    expect($payment->payment_gateway)->toBe('connecttef');
    expect($payment->status)->toBe('pending');
    expect($payment->terminal_status)->toBe('sent');
    expect($payment->installments)->toBe(1);
    expect($payment->payment_terminal_id)->toBe($ctx['terminal']->id);

    Http::assertSent(fn ($request) => $request['referencia'] === $payment->terminal_charge_id
        && $request['valorCentavos'] === 800
        && $request['parcelas'] === 1
        && ! isset($request['parcelamento'])
        && $request['smartposId'] === 'SP-1'
        && $request['documentoCliente'] === PDV_CT_DOC
        && $request['modoExecucao'] === 'imediato');
});

test('aprovação pelo webhook fecha a venda, grava a conciliação e limpa o carrinho na tela', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    $payment = Payment::query()->firstOrFail();

    $event = pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800,
        'formaPagamento' => 'credito',
        'parcelas' => 1,
        'bandeiraCartao' => 'VISA CREDITO',
        'autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'NSU-9'],
        'resultadoSmartPOS' => ['mensagemOperador' => 'APROVADA'],
    ], 'evt_pdv_ok');

    ProcessCardTerminalEvent::dispatchSync($event->id);

    $component
        ->call('checkTerminalPayment')
        ->assertSet('step', 'catalog')
        ->assertSet('cart', []);

    $order = Order::withoutGlobalScopes()->firstOrFail();
    expect($order->status)->toBe('paid');
    expect($payment->refresh()->status)->toBe('paid');
    expect($payment->acquirer_transaction_id)->toBe('NSU-9');
    expect($payment->card_brand)->toBe('visa');
});

test('recusa na maquininha volta ao checkout com a mensagem e mantém o pedido aguardando', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    $payment = Payment::query()->firstOrFail();

    $event = pdvWebhookEvent('pagamento.recusado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'resultadoSmartPOS' => ['mensagemOperador' => 'CARTAO RECUSADO'],
    ], 'evt_pdv_no');

    ProcessCardTerminalEvent::dispatchSync($event->id);

    $component
        ->call('checkTerminalPayment')
        ->assertSet('step', 'payment')
        ->assertHasErrors(['order']);

    expect(Order::withoutGlobalScopes()->firstOrFail()->status)->toBe('awaiting_payment');
    expect($payment->refresh()->status)->toBe('failed');
});

test('falha de envio à maquininha oferece registro manual do mesmo pedido sem cobrar de novo', function () {
    Http::fake(['*/v1/payments' => Http::response(['erro' => ['codigo' => 'ERRO_INTERNO', 'mensagem' => 'falha']], 500)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertHasErrors(['order'])
        ->assertSet('step', 'payment');

    $payment = Payment::query()->firstOrFail();
    expect($payment->terminal_status)->toBe('send_failed');

    // Duas tentativas (a segunda é a repetição da mesma referência), não mais que isso.
    Http::assertSentCount(2);

    $component
        ->call('registerTerminalChargeManually')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog')
        ->assertSet('cart', []);

    $order = Order::withoutGlobalScopes()->firstOrFail();
    expect($order->status)->toBe('paid');
    expect(Payment::where('order_id', $order->id)->where('status', 'paid')->where('payment_gateway', 'card_machine')->count())->toBe(1);
    expect(Payment::where('order_id', $order->id)->where('status', 'failed')->count())->toBe(1);
});

test('registro manual é recusado enquanto a maquininha ainda não respondeu', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    // Forçar o fallback manual não é permitido com cobrança em aberto na máquina.
    $component->call('registerTerminalChargeManually')->assertHasErrors(['order']);

    expect(Order::withoutGlobalScopes()->firstOrFail()->status)->toBe('awaiting_payment');
});

test('sem maquininha integrada vinculada a venda no cartão segue no registro manual', function () {
    $ctx = pdvContext();
    $this->actingAs($ctx['admin']);

    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    expect(Order::withoutGlobalScopes()->firstOrFail()->status)->toBe('paid');
    expect(Payment::query()->firstOrFail()->payment_gateway)->toBe('card_machine');
});

test('no modo completo a maquininha integrada não pede NSU, que ela mesma devolve', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup(['pdv_card_details_mode' => 'full']);
    $this->actingAs($ctx['admin']);

    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'awaiting_terminal');
});

/** Venda integrada até a tela de espera; devolve o componente e a cobrança aberta. */
function pdvStartIntegratedSale(array $ctx): array
{
    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    return [$component, Payment::query()->latest('id')->firstOrFail()];
}

function pdvDecline(Payment $payment, string $id): void
{
    $event = pdvWebhookEvent('pagamento.recusado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'resultadoSmartPOS' => ['mensagemOperador' => 'NEGADA'],
    ], $id);

    ProcessCardTerminalEvent::dispatchSync($event->id);
}

test('recusa e troca para dinheiro: cancela o pedido aguardando e fecha a venda nova sem cobrar a máquina', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [$component, $payment] = pdvStartIntegratedSale($ctx);
    pdvDecline($payment, 'evt_troca');

    $component->call('checkTerminalPayment')->assertSet('step', 'payment')
        ->set('paymentMethod', 'cash')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog')
        ->assertSet('terminalOrderId', null);

    // Uma cobrança só: a troca de forma nunca reenvia para a maquininha.
    Http::assertSentCount(1);

    $orders = Order::withoutGlobalScopes()->orderBy('id')->get();
    expect($orders)->toHaveCount(2);
    expect($orders[0]->status)->toBe('cancelled');
    expect($orders[0]->cancellation_reason)->toContain('maquininha');
    expect($orders[1]->status)->toBe('paid');
    expect($orders[1]->payment_method)->toBe('cash');
});

test('recusa e nova tentativa com o mesmo carrinho cobra de novo no mesmo pedido com referência nova', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [$component, $first] = pdvStartIntegratedSale($ctx);
    pdvDecline($first, 'evt_retry');

    $component->call('checkTerminalPayment')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'awaiting_terminal');

    $payments = Payment::query()->orderBy('id')->get();
    expect($payments)->toHaveCount(2);
    expect($payments[1]->order_id)->toBe($first->order_id);
    expect($payments[1]->terminal_charge_id)->not->toBe($first->terminal_charge_id);
    expect(Order::withoutGlobalScopes()->count())->toBe(1);
});

test('recusa e carrinho alterado refaz a venda num pedido novo', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [$component, $first] = pdvStartIntegratedSale($ctx);
    pdvDecline($first, 'evt_carrinho');

    $component->call('checkTerminalPayment')
        ->call('addProduct', $ctx['product']->id)
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    $orders = Order::withoutGlobalScopes()->orderBy('id')->get();
    expect($orders[0]->status)->toBe('cancelled');
    expect((float) $orders[1]->total)->toBe(16.0);
    expect(Payment::query()->latest('id')->first()->order_id)->toBe($orders[1]->id);
});

test('cancelar cobrança pede a remoção da fila e só cancela depois da conferência do operador', function () {
    Http::fake([
        '*/v1/payments' => Http::response(pdvAcceptedResponse(), 202),
        '*/v1/queue-removals' => Http::response(['status' => 'remocao_solicitada'], 202),
    ]);
    $ctx = pdvIntegratedSetup();
    $ctx['terminal']->update(['acquirer_name' => 'STONE']);
    $this->actingAs($ctx['admin']);

    [$component, $payment] = pdvStartIntegratedSale($ctx);

    $component->call('cancelTerminalCharge')
        ->assertSet('terminalCancelRequested', true)
        ->assertSet('step', 'awaiting_terminal');

    expect($payment->refresh()->terminal_status)->toBe('cancel_requested');
    expect($payment->status)->toBe('pending');
    expect($payment->terminal_message)->toBe(Payment::TERMINAL_REMOVAL_REQUESTED);
    $component->assertSee('Cancele também na maquininha')->assertDontSee(Payment::TERMINAL_REMOVAL_FAILED);
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/queue-removals')
        && $request['referenciaOperacao'] === $payment->terminal_charge_id
        && $request['referencia'] !== $payment->terminal_charge_id);

    $component->call('confirmTerminalChargeNotPaid')
        ->assertSet('step', 'payment')
        ->assertSet('terminalCancelRequested', false);

    expect($payment->refresh()->status)->toBe('failed');
    expect($payment->terminal_status)->toBe('cancelled');
    // Carrinho intacto: o operador escolhe outra forma ou tenta de novo.
    expect(Order::withoutGlobalScopes()->first()->status)->toBe('awaiting_payment');
});

test('cancelamento não vale se a máquina já aprovou a cobrança', function () {
    Http::fake([
        '*/v1/payments' => Http::response(pdvAcceptedResponse(), 202),
        '*/v1/queue-removals' => Http::response(['status' => 'falha_remocao'], 202),
    ]);
    $ctx = pdvIntegratedSetup();
    $ctx['terminal']->update(['acquirer_name' => 'STONE']);
    $this->actingAs($ctx['admin']);

    [$component, $payment] = pdvStartIntegratedSale($ctx);
    $component->call('cancelTerminalCharge')->assertSee(Payment::TERMINAL_REMOVAL_FAILED);

    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800,
        'formaPagamento' => 'credito',
        'autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'NSU-1'],
    ], 'evt_corrida')->id);

    $component->call('confirmTerminalChargeNotPaid')->assertSet('step', 'catalog');

    expect($payment->refresh()->status)->toBe('paid');
    expect(Order::withoutGlobalScopes()->first()->status)->toBe('paid');
});

test('credenciadora que não aborta pela remoção: o caixa cancela na máquina e o aviso dela encerra a cobrança', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $ctx['terminal']->update(['acquirer_name' => 'MERCADOPAGO']);
    $this->actingAs($ctx['admin']);

    [$component, $payment] = pdvStartIntegratedSale($ctx);

    $component->call('cancelTerminalCharge')
        ->assertSet('terminalCancelRequested', true)
        ->assertSee('Cancele na maquininha')
        ->assertDontSee('Cliente não pagou: cancelar');

    expect($payment->refresh()->terminal_status)->toBe('sent');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/queue-removals'));

    pdvDecline($payment, 'evt_cancelado_na_maquina');
    $component->call('checkTerminalPayment')
        ->assertSet('step', 'payment')
        ->assertSet('terminalCancelRequested', false);

    expect($payment->refresh()->status)->toBe('failed');
});

test('máquina que não avisa: "não respondeu" pede a remoção e abre a conferência do caixa', function () {
    Http::fake([
        '*/v1/payments' => Http::response(pdvAcceptedResponse(), 202),
        '*/v1/queue-removals' => Http::response(['status' => 'remocao_solicitada'], 202),
    ]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [$component, $payment] = pdvStartIntegratedSale($ctx);

    // Sem o caixa ter pedido o cancelamento, não faz nada.
    $component->call('forceTerminalCancel');
    expect($payment->refresh()->terminal_status)->toBe('sent');

    $component->call('cancelTerminalCharge')
        ->call('forceTerminalCancel')
        ->assertSee('Cliente não pagou: cancelar');

    expect($payment->refresh()->terminal_status)->toBe('cancel_requested');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/queue-removals'));
});

test('aprovação que chega depois de o caixa pedir o cancelamento conclui a venda e avisa', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [$component, $payment] = pdvStartIntegratedSale($ctx);
    $component->call('cancelTerminalCharge');

    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800,
        'formaPagamento' => 'credito',
        'autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'NSU-1'],
    ], 'evt_aprovou_antes')->id);

    $component->call('checkTerminalPayment')
        ->assertDispatched('pdv-toast', fn (string $event, array $params) => str_contains($params['message'] ?? '', 'aprovou antes do cancelamento'));

    expect(Order::withoutGlobalScopes()->first()->status)->toBe('paid');
});

test('sem retorno a cobrança vai para a conciliação e a tela libera a próxima venda', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [$component, $payment] = pdvStartIntegratedSale($ctx);

    // Antes dos 3 minutos não sai da tela de espera.
    $component->call('leaveTerminalChargeForReview')->assertSet('step', 'awaiting_terminal');
    expect($payment->refresh()->terminal_status)->toBe('sent');

    $payment->update(['terminal_requested_at' => now()->subMinutes(4)]);

    $component->call('leaveTerminalChargeForReview')
        ->assertSet('step', 'catalog')
        ->assertSet('cart', [])
        ->assertSet('terminalOrderId', null);

    expect($payment->refresh()->terminal_status)->toBe('needs_review');
    expect($payment->status)->toBe('pending');
    expect(Order::withoutGlobalScopes()->first()->status)->toBe('awaiting_payment');
});

test('aprovação que chega depois de o pedido ser refeito fica paga, em revisão, sem reabrir o pedido', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [$component, $payment] = pdvStartIntegratedSale($ctx);
    pdvDecline($payment, 'evt_rec');
    $component->call('checkTerminalPayment')->set('paymentMethod', 'cash')->call('processOrder');

    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800,
        'formaPagamento' => 'credito',
    ], 'evt_tarde')->id);

    expect($payment->refresh()->status)->toBe('paid');
    expect($payment->terminal_status)->toBe('needs_review');
    expect(Order::withoutGlobalScopes()->find($payment->order_id)->status)->toBe('cancelled');
});

test('com a NFC-e automática ligada e a nota desmarcada, a venda integrada não emite sozinha ao aprovar', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup(['fiscal_notes_enabled' => true]);
    $this->actingAs($ctx['admin']);

    $config = (new \App\Models\CompanyFiscalConfig)->forceFill(['enabled' => true, 'auto_issue_enabled' => true, 'auto_issue_paused_at' => null]);
    $this->mock(\App\Services\Fiscal\FiscalConfigResolver::class, fn ($mock) => $mock->shouldReceive('forBranch')->andReturn($config));

    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('issueFiscalNote', false)
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'awaiting_terminal');

    expect(Order::withoutGlobalScopes()->first()->fiscal_auto_skip)->toBeTrue();
});

/** Envio recusado pelo ConnectTEF: volta ao checkout com o pedido aguardando. */
function pdvFailedSend(array $ctx): \Livewire\Features\SupportTesting\Testable
{
    return Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertSet('step', 'payment')
        ->assertHasErrors(['order']);
}

function pdvRefusedSendResponse(): array
{
    return ['*/v1/payments' => Http::response(['erro' => ['codigo' => 'SMARTPOS_NAO_ENCONTRADO', 'mensagem' => 'x']], 404)];
}

test('descartar a venda depois de uma falha de envio cancela o pedido aguardando', function (string $action) {
    Http::fake(pdvRefusedSendResponse());
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    pdvFailedSend($ctx)
        ->call($action)
        ->assertSet('cart', [])
        ->assertSet('terminalOrderId', null);

    $order = Order::withoutGlobalScopes()->firstOrFail();
    expect($order->status)->toBe('cancelled');
    expect($order->cancellation_reason)->toContain('descartada');
})->with(['clearCart', 'resetTerminal']);

test('reabrir o PDV depois de uma falha de envio cancela o pedido que ficou sem carrinho', function () {
    Http::fake(pdvRefusedSendResponse());
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    pdvFailedSend($ctx);
    expect(Order::withoutGlobalScopes()->firstOrFail()->status)->toBe('awaiting_payment');

    Livewire::test(Terminal::class);

    expect(Order::withoutGlobalScopes()->firstOrFail()->status)->toBe('cancelled');
});

test('reabrir o PDV com cobrança ainda aberta na máquina não cancela o pedido', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [, $payment] = pdvStartIntegratedSale($ctx);

    Livewire::test(Terminal::class);

    expect(Order::withoutGlobalScopes()->firstOrFail()->status)->toBe('awaiting_payment');
    expect($payment->refresh()->status)->toBe('pending');
});

test('limpar o carrinho com cobrança aberta mantém o pedido e volta para a espera', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [$component] = pdvStartIntegratedSale($ctx);

    $component->call('clearCart')
        ->assertHasErrors(['order'])
        ->assertSet('step', 'awaiting_terminal');

    expect($component->get('cart'))->not->toBe([]);
    expect(Order::withoutGlobalScopes()->firstOrFail()->status)->toBe('awaiting_payment');
});

test('recusa mostra o motivo e a nova tentativa junto da forma de pagamento', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    [$component, $payment] = pdvStartIntegratedSale($ctx);
    pdvDecline($payment, 'evt_aviso');

    $component->call('checkTerminalPayment')
        ->assertSee('Pagamento recusado na maquininha: NEGADA')
        ->assertSee('Tentar na maquininha')
        // Registro manual do mesmo pedido só quando a cobrança nem chegou à máquina.
        ->assertDontSeeHtml('wire:click="registerTerminalChargeManually"')
        ->call('clearCart')
        ->assertDontSee('Pagamento recusado na maquininha');
});

test('cancelar no PDV uma venda paga na maquininha pede o estorno e só encerra na confirmação', function () {
    Http::fake([
        '*/v1/payments' => Http::response(pdvAcceptedResponse(), 202),
        '*/v1/refunds' => Http::response(['status' => 'processando'], 202),
    ]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder');

    $payment = Payment::query()->firstOrFail();
    $event = pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 800,
        'formaPagamento' => 'credito',
        'autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'NSU-9'],
    ], 'evt_pdv_cancel');
    ProcessCardTerminalEvent::dispatchSync($event->id);
    $component->call('checkTerminalPayment');

    $order = Order::withoutGlobalScopes()->firstOrFail();

    $component
        ->call('openCancelOrderModal', $order->id)
        ->set('cancelReasonCode', 'customer_gave_up')
        ->call('cancelPdvOrder', $order->id)
        ->assertHasNoErrors()
        ->assertSet('cancelModalOrderId', null);

    expect($order->refresh()->status)->toBe('paid')
        ->and($payment->refresh()->status)->toBe('paid');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/refunds') && $request['valorCentavos'] === 800);
});
