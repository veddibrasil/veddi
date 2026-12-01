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
