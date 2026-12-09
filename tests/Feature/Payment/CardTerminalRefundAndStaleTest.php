<?php

use App\Contracts\RefundServiceInterface;
use App\Events\OrderStatusUpdated;
use App\Jobs\FlagStaleCardTerminalPaymentsJob;
use App\Jobs\ProcessCardTerminalEvent;
use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\CardTerminalEvent;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentTerminal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const REFUND_DOC = '12345678000199';

/** Venda paga pela maquininha integrada, com autorização guardada (base para estorno). */
function refundPaidSale(array $authorization = []): array
{
    $company = Company::create([
        'name' => 'Empresa Estorno', 'slug' => 'est-'.uniqid(), 'order_prefix' => 'EST', 'active' => true,
        'status' => 'ACTIVE', 'plan' => 'essencial', 'owner_cpf_cnpj' => REFUND_DOC,
        'pdv_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cliente', 'phone' => '11999999999']);
    $terminalCustomer = CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'provider' => 'connecttef', 'document' => REFUND_DOC,
        'request_identifier' => "veddi-company-{$company->id}", 'active' => true,
    ]);
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'card_terminal_customer_id' => $terminalCustomer->id, 'name' => 'Caixa',
        'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'SP-9',
        'identification_reference' => (string) Str::uuid(),
    ]);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
        'subtotal' => 50, 'total' => 50, 'status' => 'paid', 'payment_method' => 'credit_card',
        'order_type' => 'pdv', 'fee' => 0,
    ]);
    $payment = Payment::create([
        'order_id' => $order->id, 'payment_gateway' => 'connecttef', 'amount' => 50, 'status' => 'paid',
        'paid_at' => now(), 'payment_token' => Str::random(20), 'integration_type' => 'integrated',
        'payment_terminal_id' => $terminal->id, 'terminal_charge_id' => (string) Str::uuid(),
        'terminal_status' => 'approved', 'terminal_authorization' => $authorization ?: [
            'codigo' => 'AUT1', 'numeroTransacao' => 'NSU-ORIG', 'dadosFinalizacao' => 'DF',
            'tipoPagamento' => 'CREDITO', 'dataTransacao' => '28112026', 'horaTransacao' => '101010',
        ],
    ]);

    return compact('company', 'order', 'payment', 'terminal');
}

test('estorno da maquininha vai para /v1/refunds com a autorização original e fica em andamento', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack', 'status' => 'processando'], 202)]);
    $sale = refundPaidSale();

    app(RefundServiceInterface::class)->initiateRefund($sale['order'], $sale['payment'], 50.0, 'admin', null, 'cliente desistiu');

    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();
    expect($refund->gateway)->toBe('connecttef');
    expect($refund->status)->toBe('in_progress');
    expect($refund->external_refund_id)->not->toBeNull();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/v1/refunds')
        && $request['referencia'] === $refund->external_refund_id
        && $request['valorCentavos'] === 5000
        && $request['smartposId'] === 'SP-9'
        && $request['pagamentoOriginal']['numeroTransacao'] === 'NSU-ORIG'
        && $request['pagamentoOriginal']['dataTransacao'] === '28112026');
});

test('estorno sem autorização guardada falha antes de chamar o ConnectTEF', function () {
    Http::fake();
    $sale = refundPaidSale(['codigo' => 'AUT1']);

    app(RefundServiceInterface::class)->initiateRefund($sale['order'], $sale['payment'], 50.0, 'admin', null);

    expect(PaymentRefund::withoutGlobalScopes()->firstOrFail()->status)->toBe('failed');
    Http::assertNothingSent();
});

test('estorno.aprovado conclui o estorno e marca o pedido como estornado', function () {
    Event::fake([OrderStatusUpdated::class]);
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    app(RefundServiceInterface::class)->initiateRefund($sale['order'], $sale['payment'], 50.0, 'admin', null);
    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_est_ok', 'type' => 'estorno.aprovado', 'payload' => ['id' => 'evt_est_ok', 'tipo' => 'estorno.aprovado', 'dados' => [
        'referencia' => $refund->external_refund_id, 'documentoCliente' => REFUND_DOC, 'valorCentavos' => 5000, 'status' => 'estornado',
    ]], 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    expect($refund->refresh()->status)->toBe('succeeded');
    expect($sale['payment']->refresh()->status)->toBe('refunded');
    expect($sale['order']->refresh()->status)->toBe('refunded');
    expect($event->refresh()->processed_at)->not->toBeNull();
});

test('estorno.falhou mantém o pagamento original pago', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    app(RefundServiceInterface::class)->initiateRefund($sale['order'], $sale['payment'], 50.0, 'admin', null);
    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_est_no', 'type' => 'estorno.falhou', 'payload' => ['id' => 'evt_est_no', 'tipo' => 'estorno.falhou', 'dados' => [
        'referencia' => $refund->external_refund_id, 'documentoCliente' => REFUND_DOC, 'resultadoSmartPOS' => ['mensagemOperador' => 'SENHA INCORRETA'],
    ]], 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    expect($refund->refresh()->status)->toBe('failed');
    expect($sale['payment']->refresh()->status)->toBe('paid');
});

test('estorno de outra empresa é recusado', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    app(RefundServiceInterface::class)->initiateRefund($sale['order'], $sale['payment'], 50.0, 'admin', null);
    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_est_x', 'type' => 'estorno.aprovado', 'payload' => ['id' => 'evt_est_x', 'tipo' => 'estorno.aprovado', 'dados' => [
        'referencia' => $refund->external_refund_id, 'documentoCliente' => '99999999000199',
    ]], 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    expect($refund->refresh()->status)->toBe('in_progress');
    expect($event->refresh()->error)->toContain('Documento do estorno');
});

test('cobrança sem retorno há mais que o limite vira revisão, sem cancelar nem recobrar', function () {
    $sale = refundPaidSale();
    $stale = Payment::create([
        'order_id' => $sale['order']->id, 'payment_gateway' => 'connecttef', 'amount' => 10, 'status' => 'pending',
        'payment_token' => Str::random(20), 'terminal_charge_id' => (string) Str::uuid(), 'terminal_status' => 'sent',
        'terminal_requested_at' => now()->subMinutes(20),
    ]);
    $recent = Payment::create([
        'order_id' => $sale['order']->id, 'payment_gateway' => 'connecttef', 'amount' => 10, 'status' => 'pending',
        'payment_token' => Str::random(20), 'terminal_charge_id' => (string) Str::uuid(), 'terminal_status' => 'sent',
        'terminal_requested_at' => now()->subMinutes(2),
    ]);

    FlagStaleCardTerminalPaymentsJob::dispatchSync();

    expect($stale->refresh()->terminal_status)->toBe('needs_review');
    expect($stale->status)->toBe('pending');
    expect($recent->refresh()->terminal_status)->toBe('sent');
});

test('cobrança presa em "sending" (processo morto entre gravar e enviar) vira revisão em poucos minutos; recente e paga ficam como estão', function () {
    $sale = refundPaidSale();
    $make = fn (string $status, int $minutes, string $payStatus = 'pending') => Payment::create([
        'order_id' => $sale['order']->id, 'payment_gateway' => 'connecttef', 'amount' => 10, 'status' => $payStatus,
        'payment_token' => Str::random(20), 'terminal_charge_id' => (string) Str::uuid(), 'terminal_status' => $status,
        'terminal_requested_at' => now()->subMinutes($minutes),
    ]);

    $stuck = $make('sending', 3);
    $fresh = $make('sending', 1);                      // enviando agora: não mexe
    $sentRecent = $make('sent', 5);                    // a máquina ainda tem até 10 min
    $sentOld = $make('sent', 11);
    $alreadyPaid = $make('sending', 30, 'paid');       // pagamento concluído nunca é tocado

    FlagStaleCardTerminalPaymentsJob::dispatchSync();

    expect($stuck->refresh()->terminal_status)->toBe('needs_review')
        ->and($stuck->status)->toBe('pending')
        ->and($stuck->terminal_message)->toContain('Confira na máquina')
        ->and($fresh->refresh()->terminal_status)->toBe('sending')
        ->and($sentRecent->refresh()->terminal_status)->toBe('sent')
        ->and($sentOld->refresh()->terminal_status)->toBe('needs_review')
        ->and($sentOld->terminal_message)->toBeNull()
        ->and($alreadyPaid->refresh()->terminal_status)->toBe('sending');
});

/** Estorno pela tela do pedido, como o admin faz. */
function refundFromOrderScreen(array $sale): \Livewire\Features\SupportTesting\Testable
{
    $admin = \App\Models\User::factory()->create();
    $admin->companies()->attach($sale['company']->id, ['role' => 'company_admin']);
    app()->instance('current.company', $sale['company']);

    return \Livewire\Livewire::actingAs($admin)
        ->test(\App\Livewire\Admin\Orders\Show::class, ['order' => $sale['order']])
        ->set('manualRefundType', 'gateway')
        ->call('manualRefund');
}

function refundResultEvent(PaymentRefund $refund, string $tipo, string $id, string $document = REFUND_DOC): void
{
    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => $id, 'type' => $tipo, 'payload' => ['id' => $id, 'tipo' => $tipo, 'dados' => [
        'referencia' => $refund->external_refund_id, 'documentoCliente' => $document,
        'resultadoSmartPOS' => ['mensagemOperador' => 'Impressão cancelada pelo usuário'],
    ]], 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);
}

test('reembolso na maquininha só fecha o pedido quando ela confirma', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();

    $screen = refundFromOrderScreen($sale);

    expect($sale['order']->refresh()->status)->toBe('paid');
    $screen->assertSee('Estorno aguardando a maquininha')->assertDontSee('Iniciar Reembolso');

    refundResultEvent(PaymentRefund::withoutGlobalScopes()->firstOrFail(), 'estorno.aprovado', 'evt_conf');

    expect($sale['order']->refresh()->status)->toBe('refunded');
    expect($sale['payment']->refresh()->status)->toBe('refunded');
    expect($sale['order']->statusHistories()->where('to_status', 'refunded')->exists())->toBeTrue();
});

test('estorno que falha na maquininha mantém o pedido pago, avisa a empresa e permite tentar de novo', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    refundFromOrderScreen($sale);

    refundResultEvent(PaymentRefund::withoutGlobalScopes()->firstOrFail(), 'estorno.falhou', 'evt_falha');

    expect($sale['order']->refresh()->status)->toBe('paid');
    expect($sale['payment']->refresh()->status)->toBe('paid');
    expect(\App\Models\CompanyNotification::withoutGlobalScopes()->where('type', 'refund_failed')->count())->toBe(1);

    refundFromOrderScreen($sale);
    expect(PaymentRefund::withoutGlobalScopes()->count())->toBe(2);
});

test('retorno do estorno confere o documento da maquininha da venda, não o primeiro da empresa', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    // Outro cliente da mesma empresa, com documento que vem antes na ordenação.
    CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $sale['company']->id, 'provider' => 'connecttef', 'document' => '00000000000191',
        'request_identifier' => 'outro', 'active' => true,
    ]);
    app(RefundServiceInterface::class)->initiateRefund($sale['order'], $sale['payment'], 50.0, 'admin', null);
    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();

    refundResultEvent($refund, 'estorno.aprovado', 'evt_doc_errado', '00000000000191');
    expect($refund->refresh()->status)->toBe('in_progress');

    refundResultEvent($refund, 'estorno.aprovado', 'evt_doc_certo');
    expect($refund->refresh()->status)->toBe('succeeded');
});

/** Aviso cru do terminal, como chegou em produção (sem envelope nem id de evento). */
function terminalReceivedNotice($test, PaymentRefund $refund, string $document = REFUND_DOC)
{
    config(['connecttef.webhook_token' => 'tok-refund']);

    return $test->postJson('/webhooks/connecttef', [
        'header' => 'CNC', 'statusOperacao' => 'RECEBIDA_POS', 'executada' => false,
        'identificacao' => $refund->external_refund_id, 'hash' => $refund->external_refund_id, 'cnpj' => $document,
    ], ['Authorization' => 'Bearer tok-refund']);
}

test('aviso RECEBIDA_POS responde 200, mostra que a máquina recebeu e não conclui nada', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    refundFromOrderScreen($sale);
    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();

    terminalReceivedNotice($this, $refund, '99999999000199')->assertOk();
    expect($refund->refresh()->external_status)->toBeNull();

    terminalReceivedNotice($this, $refund)->assertOk();

    expect($refund->refresh()->external_status)->toBe(PaymentRefund::TERMINAL_RECEIVED);
    expect($refund->status)->toBe('in_progress');
    expect($sale['payment']->refresh()->status)->toBe('paid');
    expect(CardTerminalEvent::count())->toBe(0);

    \Livewire\Livewire::test(\App\Livewire\Admin\Orders\Show::class, ['order' => $sale['order']])
        ->assertSee('A maquininha recebeu o estorno');
});

test('dentro do prazo a tela consulta sozinha e não deixa marcar como não devolvido', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    $screen = refundFromOrderScreen($sale);
    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();

    $screen->assertSeeHtml('wire:poll.5s')->assertDontSee('Sem retorno da maquininha')
        ->call('resolveTerminalRefund', $refund->id, false);

    expect($refund->refresh()->status)->toBe('in_progress');
    expect($sale['order']->refresh()->status)->toBe('paid');
});

test('estornou direto na máquina: confirma na hora, sem esperar o prazo', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    $screen = refundFromOrderScreen($sale);
    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();

    $screen->assertSee('Já estornei na máquina')->call('resolveTerminalRefund', $refund->id, true);

    expect($refund->refresh()->status)->toBe('succeeded');
    expect($refund->external_status)->toBe(PaymentRefund::CONFIRMED_BY_OPERATOR);
    expect($sale['order']->refresh()->status)->toBe('refunded');
});

test('sem retorno no prazo a tela para de consultar; "devolvido" fecha o pedido e registra o operador', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    $screen = refundFromOrderScreen($sale);
    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();

    $this->travel(8)->minutes();

    $screen->call('$refresh')
        ->assertSee('Sem retorno da maquininha')
        ->assertDontSeeHtml('wire:poll.5s')
        ->assertDontSee('Iniciar Reembolso')
        ->call('resolveTerminalRefund', $refund->id, true);

    expect($refund->refresh()->status)->toBe('succeeded');
    expect($refund->external_status)->toBe(PaymentRefund::CONFIRMED_BY_OPERATOR);
    expect($sale['order']->refresh()->status)->toBe('refunded');
    expect($sale['order']->statusHistories()->where('to_status', 'refunded')->firstOrFail()->user_id)->toBe(auth()->id());

    // Falha informada depois não desfaz nada, mas avisa a empresa.
    refundResultEvent($refund, 'estorno.falhou', 'evt_tarde_falha');
    expect($refund->refresh()->status)->toBe('succeeded');
    expect(\App\Models\CompanyNotification::withoutGlobalScopes()->where('type', 'refund_failed')->count())->toBe(1);
});

test('"não devolvido" mantém o pedido pago, libera nova tentativa e uma aprovação atrasada ainda conclui', function () {
    Http::fake(['*/v1/refunds' => Http::response(['referencia' => 'ack'], 202)]);
    $sale = refundPaidSale();
    $screen = refundFromOrderScreen($sale);
    $refund = PaymentRefund::withoutGlobalScopes()->firstOrFail();

    $this->travel(8)->minutes();
    $screen->call('resolveTerminalRefund', $refund->id, false)->assertSee('Iniciar Reembolso');

    expect($refund->refresh()->status)->toBe('canceled');
    expect($sale['order']->refresh()->status)->toBe('paid');

    // Job atrasado do mesmo estorno não pode enviar de novo à máquina.
    \App\Jobs\ProcessRefund::dispatchSync($refund);
    Http::assertSentCount(1);

    refundResultEvent($refund, 'estorno.aprovado', 'evt_tarde_ok');
    expect($refund->refresh()->status)->toBe('succeeded');
    expect($sale['order']->refresh()->status)->toBe('refunded');
});
