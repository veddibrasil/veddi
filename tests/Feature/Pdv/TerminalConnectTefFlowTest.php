<?php

use App\Jobs\ProcessCardTerminalEvent;
use App\Livewire\Admin\Pdv\Terminal;
use App\Models\CardTerminalCustomer;
use App\Models\CardTerminalEvent;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const PDV_CT_DOC = '12345678000199';

/** PDV com maquininha integrada: módulo ligado, uma maquininha ativa no ConnectTEF. */
function pdvIntegratedSetup(array $companyAttributes = []): array
{
    $ctx = pdvContext();
    $company = $ctx['company'];
    $company->update(array_merge([
        'owner_cpf_cnpj' => PDV_CT_DOC,
        'card_terminal_module_enabled' => true,
        'card_terminal_licenses' => 1,
    ], $companyAttributes));

    $customer = CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'provider' => 'connecttef',
        'document' => PDV_CT_DOC,
        'request_identifier' => "veddi-company-{$company->id}",
        'active' => true,
    ]);

    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'card_terminal_customer_id' => $customer->id,
        'name' => 'Balcão',
        'mode' => 'connecttef',
        'status' => 'active',
        'external_terminal_id' => 'SP-1',
        'identification_reference' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    return $ctx + ['terminal' => $terminal];
}

function pdvAcceptedResponse(): array
{
    return ['referencia' => 'ack', 'status' => 'processando', 'mensagem' => 'ok', 'targets' => [['smartposId' => 'SP-1', 'status' => 'enviado']]];
}

function pdvWebhookEvent(string $tipo, array $dados, string $id): CardTerminalEvent
{
    return CardTerminalEvent::create([
        'provider' => 'connecttef',
        'event_id' => $id,
        'type' => $tipo,
        'payload' => ['id' => $id, 'tipo' => $tipo, 'dados' => $dados],
        'received_at' => now(),
    ]);
}

test('venda no cartão com maquininha integrada aguarda o resultado e não fecha antes da aprovação', function () {
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    $ctx = pdvIntegratedSetup();
    $this->actingAs($ctx['admin']);

    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->set('cardDetails.installments', 2)
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'awaiting_terminal');

    $order = Order::withoutGlobalScopes()->firstOrFail();
    expect($order->status)->toBe('awaiting_payment');

    $payment = Payment::where('order_id', $order->id)->firstOrFail();
    expect($payment->payment_gateway)->toBe('connecttef');
    expect($payment->status)->toBe('pending');
    expect($payment->terminal_status)->toBe('sent');
    expect($payment->installments)->toBe(2);
    expect($payment->payment_terminal_id)->toBe($ctx['terminal']->id);

    Http::assertSent(fn ($request) => $request['referencia'] === $payment->terminal_charge_id
        && $request['valorCentavos'] === 800
        && $request['parcelas'] === 2
        && $request['parcelamento'] === 'estabelecimento'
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
