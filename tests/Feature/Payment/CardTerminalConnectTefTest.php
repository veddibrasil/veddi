<?php

use App\Events\OrderStatusUpdated;
use App\Exceptions\ConnectTefException;
use App\Exceptions\PdvPaymentException;
use App\Jobs\ProcessCardTerminalEvent;
use App\Jobs\ProvisionCardTerminalCustomer;
use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\CardTerminalEvent;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Services\Payment\Terminal\CardTerminalLinkService;
use App\Services\Payment\Terminal\ConnectTefClient;
use App\Services\Payment\Terminal\ConnectTefGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const CTF_TOKEN = 'token-webhook-teste';
const CTF_DOC = '12345678000199';

function ctfCompany(array $attributes = []): Company
{
    return Company::create(array_merge([
        'name' => 'Empresa Maquininha',
        'slug' => 'ct-'.uniqid(),
        'order_prefix' => 'CT',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'essencial',
        'owner_cpf_cnpj' => CTF_DOC,
        'pdv_module_enabled' => true,
    ], $attributes))->fresh();
}

function ctfCustomer(Company $company): CardTerminalCustomer
{
    return CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'provider' => 'connecttef',
        'document' => CTF_DOC,
        'request_identifier' => "veddi-company-{$company->id}",
        'activation_code' => 'ATIVA123',
        'active' => true,
    ]);
}

/** Pedido aguardando pagamento com uma cobrança pendente na maquininha. */
function ctfPendingCharge(Company $company, float $amount = 100.0): array
{
    $branch = Branch::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id], ['name' => 'Matriz', 'active' => true]);
    $customer = Customer::withoutGlobalScopes()->firstOrCreate(['company_id' => $company->id], ['name' => 'Cliente', 'phone' => '11999999999']);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'subtotal' => $amount,
        'total' => $amount,
        'status' => 'awaiting_payment',
        'payment_method' => 'credit_card',
        'order_type' => 'pdv',
        'fee' => 0,
    ]);

    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'card_terminal_customer_id' => ctfCustomer($company)->id,
        'name' => 'Balcão',
        'mode' => 'connecttef',
        'status' => 'active',
        'external_terminal_id' => 'SP-001',
        'identification_reference' => (string) Str::uuid(),
    ]);

    $payment = Payment::create([
        'order_id' => $order->id,
        'payment_gateway' => 'connecttef',
        'amount' => $amount,
        'status' => 'pending',
        'payment_token' => Str::random(20),
        'integration_type' => 'integrated',
        'payment_terminal_id' => $terminal->id,
        'terminal_charge_id' => (string) Str::uuid(),
        'terminal_status' => 'sent',
        'terminal_requested_at' => now(),
    ]);

    return [$order, $payment, $terminal];
}

function ctfEventPayload(string $tipo, array $dados, string $id = 'evt_1'): array
{
    return ['id' => $id, 'tipo' => $tipo, 'criadoEm' => now()->toIso8601String(), 'dados' => $dados];
}

function ctfPostWebhook($test, array $payload, ?string $token = CTF_TOKEN, ?string $eventId = null)
{
    $headers = ['X-ConnectTEF-Event-Id' => $eventId ?? $payload['id'], 'X-ConnectTEF-Event-Type' => $payload['tipo']];

    if ($token !== null) {
        $headers['Authorization'] = "Bearer {$token}";
    }

    return $test->postJson('/webhooks/connecttef', $payload, $headers);
}

function ctfApprovedDados(string $reference, int $cents = 10000, array $overrides = []): array
{
    return array_merge([
        'referencia' => $reference,
        'documentoCliente' => CTF_DOC,
        'status' => 'aprovado',
        'valorCentavos' => $cents,
        'formaPagamento' => 'credito',
        'parcelas' => 3,
        'smartposId' => 'SP-001',
        'bandeiraCartao' => 'MASTERCARD CREDITO',
        'autorizacao' => ['codigo' => 'AUT998', 'numeroTransacao' => 'NSU-555', 'dadosFinalizacao' => 'F1', 'tipoPagamento' => 'CREDITO', 'dataTransacao' => '28112026', 'horaTransacao' => '101010'],
        'resultadoSmartPOS' => ['executado' => true, 'codigoStatus' => '00', 'mensagemOperador' => 'APROVADA'],
    ], $overrides);
}

beforeEach(fn () => config(['connecttef.webhook_token' => CTF_TOKEN]));

// ─── Webhook ──────────────────────────────────────────────────────────────────

test('webhook recusa token ausente, errado ou sem token configurado', function () {
    $payload = ctfEventPayload('pagamento.aprovado', ctfApprovedDados('ref-1'));

    ctfPostWebhook($this, $payload, null)->assertStatus(401);
    ctfPostWebhook($this, $payload, 'token-errado')->assertStatus(401);

    config(['connecttef.webhook_token' => null]);
    ctfPostWebhook($this, $payload, CTF_TOKEN)->assertStatus(401);

    expect(CardTerminalEvent::count())->toBe(0);
});

test('webhook com envelope inconsistente recusa sem persistir', function () {
    $payload = ctfEventPayload('pagamento.aprovado', ctfApprovedDados('ref-1'), 'evt_A');

    ctfPostWebhook($this, $payload, CTF_TOKEN, 'evt_B')->assertStatus(400);

    expect(CardTerminalEvent::count())->toBe(0);
});

test('webhook válido persiste o evento, enfileira na fila crítica e responde 200', function () {
    Queue::fake();
    $payload = ctfEventPayload('pagamento.aprovado', ctfApprovedDados('ref-1'), 'evt_ok');

    ctfPostWebhook($this, $payload)->assertOk();

    expect(CardTerminalEvent::where('event_id', 'evt_ok')->count())->toBe(1);
    Queue::assertPushedOn('critical', ProcessCardTerminalEvent::class);
});

test('reentrega do mesmo evento não duplica nem enfileira de novo', function () {
    Queue::fake();
    $payload = ctfEventPayload('pagamento.aprovado', ctfApprovedDados('ref-1'), 'evt_dup');

    ctfPostWebhook($this, $payload)->assertOk();
    ctfPostWebhook($this, $payload)->assertOk()->assertJson(['duplicate' => true]);

    expect(CardTerminalEvent::where('event_id', 'evt_dup')->count())->toBe(1);
    Queue::assertPushed(ProcessCardTerminalEvent::class, 1);
});

// ─── Identificação (QR) ───────────────────────────────────────────────────────

test('smartpos.identificado ativa a maquininha com o smartposId e a credenciadora conhecida', function () {
    $company = ctfCompany();
    ctfCustomer($company);
    $reference = (string) Str::uuid();
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'card_terminal_customer_id' => CardTerminalCustomer::withoutGlobalScopes()->where('company_id', $company->id)->value('id'),
        'name' => 'Caixa 1',
        'mode' => 'connecttef',
        'status' => 'pending_identification',
        'identification_reference' => $reference,
    ]);

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_id', 'type' => 'smartpos.identificado', 'payload' => ctfEventPayload('smartpos.identificado', [
        'referencia' => $reference,
        'documentoCliente' => CTF_DOC,
        'smartposId' => 'SP-777',
        'numeroSerieTerminal' => 'SERIE-1',
        'adquirente' => 'REDE',
    ]), 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    $terminal->refresh();
    expect($terminal->status)->toBe('active');
    expect($terminal->external_terminal_id)->toBe('SP-777');
    expect($terminal->serial_number)->toBe('SERIE-1');
    expect($terminal->acquirer_cnpj)->toBe('01425787000104');
    expect($event->refresh()->processed_at)->not->toBeNull();
});

test('identificação com documento de outra empresa é recusada e a maquininha continua pendente', function () {
    $company = ctfCompany();
    ctfCustomer($company);
    $reference = (string) Str::uuid();
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'card_terminal_customer_id' => CardTerminalCustomer::withoutGlobalScopes()->where('company_id', $company->id)->value('id'),
        'name' => 'Caixa 1',
        'mode' => 'connecttef',
        'status' => 'pending_identification',
        'identification_reference' => $reference,
    ]);

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_x', 'type' => 'smartpos.identificado', 'payload' => ctfEventPayload('smartpos.identificado', [
        'referencia' => $reference,
        'documentoCliente' => '99999999000199',
        'smartposId' => 'SP-666',
    ]), 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    expect($terminal->refresh()->status)->toBe('pending_identification');
    expect($event->refresh()->error)->toContain('Documento do cliente não confere');
});

// ─── Pagamento ────────────────────────────────────────────────────────────────

test('pagamento aprovado grava conciliação, marca pago e fecha o pedido', function () {
    Event::fake([OrderStatusUpdated::class]);
    $company = ctfCompany();
    [$order, $payment] = ctfPendingCharge($company, 100.0);

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_ap', 'type' => 'pagamento.aprovado', 'payload' => ctfEventPayload('pagamento.aprovado', ctfApprovedDados($payment->terminal_charge_id)), 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    $payment->refresh();
    expect($payment->status)->toBe('paid');
    expect($payment->card_type)->toBe('credit');
    expect($payment->installments)->toBe(3);
    expect($payment->card_brand)->toBe('mastercard');
    expect($payment->acquirer_transaction_id)->toBe('NSU-555');
    expect($payment->card_auth_code)->toBe('AUT998');
    expect($payment->integration_type)->toBe('integrated');
    expect($payment->terminal_status)->toBe('approved');

    expect($order->refresh()->status)->toBe('paid');
    Event::assertDispatched(OrderStatusUpdated::class);
});

test('pagamento aprovado repetido não altera nada', function () {
    Event::fake([OrderStatusUpdated::class]);
    $company = ctfCompany();
    [$order, $payment] = ctfPendingCharge($company, 100.0);
    $dados = ctfApprovedDados($payment->terminal_charge_id);

    $first = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_r1', 'type' => 'pagamento.aprovado', 'payload' => ctfEventPayload('pagamento.aprovado', $dados, 'evt_r1'), 'received_at' => now()]);
    $second = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_r2', 'type' => 'pagamento.aprovado', 'payload' => ctfEventPayload('pagamento.aprovado', $dados, 'evt_r2'), 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($first->id);
    ProcessCardTerminalEvent::dispatchSync($second->id);

    expect(Payment::where('terminal_charge_id', $payment->terminal_charge_id)->where('status', 'paid')->count())->toBe(1);
    Event::assertDispatchedTimes(OrderStatusUpdated::class, 1);
});

test('divergência de valor aprovado grava o valor real cobrado', function () {
    Event::fake([OrderStatusUpdated::class]);
    $company = ctfCompany();
    [, $payment] = ctfPendingCharge($company, 100.0);

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_div', 'type' => 'pagamento.aprovado', 'payload' => ctfEventPayload('pagamento.aprovado', ctfApprovedDados($payment->terminal_charge_id, 9500)), 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    expect((float) $payment->refresh()->amount)->toBe(95.0);
    expect($payment->status)->toBe('paid');
});

test('pagamento aprovado depois de cancelamento entra como needs_review', function () {
    Event::fake([OrderStatusUpdated::class]);
    $company = ctfCompany();
    [, $payment] = ctfPendingCharge($company, 100.0);
    $payment->update(['terminal_status' => 'cancel_requested']);

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_cc', 'type' => 'pagamento.aprovado', 'payload' => ctfEventPayload('pagamento.aprovado', ctfApprovedDados($payment->terminal_charge_id)), 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    expect($payment->refresh()->status)->toBe('paid');
    expect($payment->terminal_status)->toBe('needs_review');
});

test('pagamento recusado marca a cobrança como falha e mantém o pedido aguardando', function () {
    $company = ctfCompany();
    [$order, $payment] = ctfPendingCharge($company, 100.0);

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_rec', 'type' => 'pagamento.recusado', 'payload' => ctfEventPayload('pagamento.recusado', [
        'referencia' => $payment->terminal_charge_id,
        'documentoCliente' => CTF_DOC,
        'resultadoSmartPOS' => ['mensagemOperador' => 'CARTAO RECUSADO'],
    ]), 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    $payment->refresh();
    expect($payment->status)->toBe('failed');
    expect($payment->terminal_status)->toBe('declined');
    expect($payment->terminal_message)->toBe('CARTAO RECUSADO');
    expect($order->refresh()->status)->toBe('awaiting_payment');
});

test('pagamento de outra empresa é recusado e não altera a cobrança', function () {
    $company = ctfCompany();
    [, $payment] = ctfPendingCharge($company, 100.0);

    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_out', 'type' => 'pagamento.aprovado', 'payload' => ctfEventPayload('pagamento.aprovado', ctfApprovedDados($payment->terminal_charge_id, 10000, ['documentoCliente' => '99999999000199'])), 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    expect($payment->refresh()->status)->toBe('pending');
    expect($event->refresh()->error)->toContain('não confere com a empresa');
});

test('evento de estorno fica pendente sem ser marcado como processado', function () {
    $event = CardTerminalEvent::create(['provider' => 'connecttef', 'event_id' => 'evt_est', 'type' => 'estorno.aprovado', 'payload' => ctfEventPayload('estorno.aprovado', ['referencia' => 'x']), 'received_at' => now()]);

    ProcessCardTerminalEvent::dispatchSync($event->id);

    expect($event->refresh()->processed_at)->toBeNull();
    expect($event->error)->toContain('Estorno');
});

// ─── Vínculo gratuito ─────────────────────────────────────────────────────────

test('abrir vários vínculos não exige licenças', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR', 'referencia' => 'x', 'expiresAt' => 1], 201)]);
    $company = ctfCompany();
    ctfCustomer($company);
    $service = app(CardTerminalLinkService::class);

    $service->startLinking($company, 'Caixa 1');

    $service->startLinking($company, 'Caixa 2');

    expect(PaymentTerminal::withoutGlobalScopes()->where('company_id', $company->id)->licensed()->count())->toBe(2);
});

test('vínculo provisiona cliente sem assinatura própria da maquininha', function () {
    $company = ctfCompany();
    $this->mock(\App\Contracts\CardTerminalGatewayInterface::class, function ($mock) {
        $mock->shouldReceive('createCustomer')->once()->andReturn(['activation_code' => 'ATIVA123', 'repeated' => false, 'active' => true]);
        $mock->shouldReceive('requestIdentificationQr')->once()->andReturn(['qr_code' => 'QR', 'expires_at' => null]);
    });

    $result = app(CardTerminalLinkService::class)->startLinking($company, 'Caixa 1');

    expect($result['qr_code'])->toBe('QR')
        ->and($result['terminal']->status)->toBe(PaymentTerminal::STATUS_PENDING)
        ->and(CardTerminalCustomer::withoutGlobalScopes()->where('company_id', $company->id)->first()->activation_code)->toBe('ATIVA123');
});

test('vínculo exige PDV ativo mesmo quando chamado fora da tela', function () {
    $company = ctfCompany(['pdv_module_enabled' => false]);
    $this->mock(\App\Contracts\CardTerminalGatewayInterface::class)->shouldNotReceive('createCustomer', 'requestIdentificationQr');

    expect(fn () => app(CardTerminalLinkService::class)->startLinking($company, 'Caixa 1'))
        ->toThrow(PdvPaymentException::class, 'Ative o módulo PDV');
    expect(PaymentTerminal::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(0);
});

test('falha ao gerar o QR encerra o terminal pendente', function () {
    Http::fake(['*/qrcode' => Http::response(['erro' => ['codigo' => 'SMARTPOS_INDISPONIVEL']], 404)]);
    $company = ctfCompany();
    ctfCustomer($company);

    expect(fn () => app(CardTerminalLinkService::class)->startLinking($company, 'Caixa 1'))
        ->toThrow(PdvPaymentException::class);

    expect(PaymentTerminal::withoutGlobalScopes()->where('company_id', $company->id)->value('status'))->toBe('inactive');
});

// ─── Cliente HTTP e gateway ───────────────────────────────────────────────────

test('cliente envia a chave no header e mapeia erro.codigo do ConnectTEF', function () {
    Http::fake(['*/v1/payments' => Http::response(['erro' => ['codigo' => 'REFERENCIA_DUPLICADA', 'mensagem' => 'Referência já usada']], 409)]);

    $client = new ConnectTefClient('https://api.connecttef.test', 'KEY-SECRETA', 5);

    try {
        $client->post('/v1/payments', ['referencia' => 'x']);
        $this->fail('esperava exceção');
    } catch (ConnectTefException $e) {
        expect($e->codigo)->toBe('REFERENCIA_DUPLICADA');
        expect($e->httpStatus)->toBe(409);
        expect($e->retryable)->toBeFalse();
        expect($e->getMessage())->not->toContain('KEY-SECRETA');
    }

    Http::assertSent(fn ($request) => $request->hasHeader('x-api-key', 'KEY-SECRETA'));
});

test('erro 5xx do ConnectTEF é marcado como retentável', function () {
    Http::fake(['*/qrcode' => Http::response(['erro' => ['codigo' => 'ERRO_INTERNO']], 500)]);

    $gateway = new ConnectTefGateway(new ConnectTefClient('https://api.connecttef.test', 'k', 5));

    try {
        $gateway->requestIdentificationQr(CTF_DOC, 'ref');
        $this->fail('esperava exceção');
    } catch (ConnectTefException $e) {
        expect($e->retryable)->toBeTrue();
    }
});

// ─── Provisionamento ──────────────────────────────────────────────────────────

test('provisionamento cadastra o cliente uma vez e guarda o código cifrado', function () {
    $company = ctfCompany(['card_terminal_provisioned_at' => null]);
    $this->mock(\App\Contracts\CardTerminalGatewayInterface::class, function ($mock) {
        $mock->shouldReceive('createCustomer')->once()->andReturn(['activation_code' => 'CODIGO-SECRETO', 'repeated' => false, 'active' => true]);
    });

    ProvisionCardTerminalCustomer::dispatchSync($company->id);
    ProvisionCardTerminalCustomer::dispatchSync($company->id);

    $customer = CardTerminalCustomer::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
    expect($customer->activation_code)->toBe('CODIGO-SECRETO');

    $raw = \Illuminate\Support\Facades\DB::table('card_terminal_customers')->where('id', $customer->id)->value('activation_code');
    expect($raw)->not->toBe('CODIGO-SECRETO');
    expect($company->refresh()->card_terminal_provisioned_at)->not->toBeNull();
});
