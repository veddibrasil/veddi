<?php

use App\Jobs\ProcessCardTerminalEvent;
use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\CardTerminalEvent;
use App\Models\Company;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Support\CardTerminal\Acquirers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const COMPAT_DOC = '12345678000199';

/** Cobrança de R$ 50,00 em aberto numa maquininha vinculada. */
function compatCharge(array $payment = [], string $terminalStatus = 'active'): array
{
    $company = Company::create([
        'name' => 'Empresa Compat', 'slug' => 'compat-'.uniqid(), 'order_prefix' => 'CPT', 'active' => true,
        'status' => 'ACTIVE', 'plan' => 'essencial', 'owner_cpf_cnpj' => COMPAT_DOC, 'pdv_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);
    $customer = CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'provider' => 'connecttef', 'document' => COMPAT_DOC,
        'request_identifier' => "veddi-company-{$company->id}", 'active' => true,
    ]);
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'card_terminal_customer_id' => $customer->id, 'name' => 'Caixa',
        'mode' => 'connecttef', 'status' => $terminalStatus, 'external_terminal_id' => 'SP-1',
        'identification_reference' => (string) Str::uuid(),
    ]);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'subtotal' => 50, 'total' => 50,
        'status' => 'awaiting_payment', 'payment_method' => 'credit_card', 'order_type' => 'pdv', 'fee' => 0,
    ]);
    $charge = Payment::create($payment + [
        'order_id' => $order->id, 'payment_gateway' => 'connecttef', 'amount' => 50, 'status' => 'pending',
        'payment_token' => Str::random(20), 'integration_type' => 'integrated', 'payment_terminal_id' => $terminal->id,
        'terminal_charge_id' => (string) Str::uuid(), 'terminal_status' => 'sent', 'terminal_requested_at' => now(),
        'card_type' => 'credit', 'installments' => 1,
    ]);

    return compact('company', 'terminal', 'order') + ['payment' => $charge];
}

function compatEvent(string $type, array $dados): CardTerminalEvent
{
    $id = 'evt_'.Str::random(12);
    $event = CardTerminalEvent::create([
        'provider' => 'connecttef', 'event_id' => $id, 'type' => $type,
        'payload' => ['id' => $id, 'tipo' => $type, 'dados' => $dados], 'received_at' => now(),
    ]);
    ProcessCardTerminalEvent::dispatchSync($event->id);

    return $event->refresh();
}

function compatApproved(Payment $payment, array $overrides = [], array $without = []): array
{
    $dados = array_merge([
        'referencia' => $payment->terminal_charge_id, 'documentoCliente' => COMPAT_DOC, 'status' => 'aprovado',
        'valorCentavos' => 5000, 'valorFormatado' => '50.00', 'formaPagamento' => 'credito', 'parcelas' => 1,
        'bandeiraCartao' => 'VISA', 'smartposId' => 'SP-1',
        'autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'N1', 'dadosFinalizacao' => 'F1', 'tipoPagamento' => 'credito', 'dataTransacao' => '03122026', 'horaTransacao' => '100000'],
        'resultadoSmartPOS' => ['executado' => true, 'codigoStatus' => '0'],
    ], $overrides);

    return array_diff_key($dados, array_flip($without));
}

test('credenciadora é reconhecida em qualquer grafia e sai com o CNPJ', function (string $reported, string $cnpj) {
    $sale = compatCharge(terminalStatus: 'pending_identification');

    compatEvent('smartpos.identificado', [
        'referencia' => $sale['terminal']->identification_reference, 'documentoCliente' => COMPAT_DOC,
        'smartposId' => 'SP-NOVO', 'numeroSerieTerminal' => str_repeat('9', 120), 'adquirente' => $reported,
    ]);

    $terminal = PaymentTerminal::withoutGlobalScopes()->findOrFail($sale['terminal']->id);
    expect($terminal->status)->toBe('active')
        ->and($terminal->acquirer_cnpj)->toBe($cnpj)
        ->and(mb_strlen($terminal->acquirer_name))->toBeLessThanOrEqual(80)
        ->and(mb_strlen($terminal->serial_number))->toBe(80);
})->with([
    ['REDE', '01425787000104'], ['Redecard', '01425787000104'],
    ['MERCADOPAGO', '10573521000191'], ['Mercado Pago', '10573521000191'], ['mercadoPago', '10573521000191'],
    ['CIELO', '01027058000191'], ['Stone', '16501555000157'],
    ['PagSeguro', '08561701000101'], ['PAGBANK', '08561701000101'], ['GetNet', '10440482000154'],
    ['Fiserv', '04962772000165'], ['BIN', '04962772000165'],
    ['SafraPay', '58160789000128'], ['Cappta', '13966572000171'],
]);

test('credenciadora desconhecida vincula mesmo assim, sem inventar CNPJ', function () {
    $sale = compatCharge(terminalStatus: 'pending_identification');

    compatEvent('smartpos.identificado', [
        'referencia' => $sale['terminal']->identification_reference, 'documentoCliente' => COMPAT_DOC,
        'smartposId' => 'SP-NOVO', 'adquirente' => 'Vero',
    ]);

    $terminal = PaymentTerminal::withoutGlobalScopes()->findOrFail($sale['terminal']->id);
    expect($terminal->status)->toBe('active')->and($terminal->acquirer_name)->toBe('VERO')->and($terminal->acquirer_cnpj)->toBeNull();
});

test('toda razão social configurada cabe na coluna e todo CNPJ tem 14 dígitos válidos', function () {
    $valid = function (string $cnpj): bool {
        foreach ([12, 13] as $length) {
            $weights = $length === 12 ? [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2] : [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
            $sum = array_sum(array_map(fn ($weight, $i) => $weight * (int) $cnpj[$i], $weights, array_keys($weights)));
            if ((int) $cnpj[$length] !== ($sum % 11 < 2 ? 0 : 11 - $sum % 11)) {
                return false;
            }
        }

        return strlen($cnpj) === 14;
    };

    foreach (config('acquirers') as $code => $acquirer) {
        expect(mb_strlen($acquirer['name']))->toBeLessThanOrEqual(80, $code)
            ->and($valid($acquirer['cnpj']))->toBeTrue($code)
            ->and(Acquirers::find($code)['cnpj'])->toBe($acquirer['cnpj']);
    }
});

test('maquininha vinculada antes da lista ganha o CNPJ sem refazer o vínculo', function () {
    $sale = compatCharge();
    $sale['terminal']->update(['acquirer_name' => 'CIELO', 'acquirer_cnpj' => null]);

    expect(PaymentTerminal::withoutGlobalScopes()->findOrFail($sale['terminal']->id)->acquirer_cnpj)->toBe('01027058000191');
});

test('bandeiras como cada adquirente escreve', function (?string $reported, ?string $code) {
    $sale = compatCharge();

    compatEvent('pagamento.aprovado', compatApproved($sale['payment'], ['bandeiraCartao' => $reported]));

    expect($sale['payment']->refresh()->status)->toBe('paid')->and($sale['payment']->card_brand)->toBe($code);
})->with([
    ['VISA CREDITO', 'visa'], ['master', 'mastercard'], ['MASTERCARD CREDITO', 'mastercard'], ['ELECTRON', 'visa'],
    ['MAESTRO', 'mastercard'], ['ELO DEBITO', 'elo'], ['Hipercard', 'hipercard'], ['AMERICAN EXPRESS', 'amex'],
    ['DINERS CLUB', 'diners'], ['CABAL', 'cabal'], ['SOROCRED', 'sorocred'], ['ALELO', 'outra'],
    ['BANRICOMPRAS', 'outra'], ['', null], [null, null],
]);

test('variações de forma, valor e autorização não perdem a venda', function (array $overrides, array $without, array $expected) {
    $sale = compatCharge();

    compatEvent('pagamento.aprovado', compatApproved($sale['payment'], $overrides, $without));

    $payment = $sale['payment']->refresh();
    expect($payment->status)->toBe('paid')->and((float) $payment->amount)->toBe(50.0);

    foreach ($expected as $field => $value) {
        expect(data_get($payment, $field))->toBe($value, $field);
    }
})->with([
    'forma acentuada' => [['formaPagamento' => 'Crédito'], [], ['card_type' => 'credit', 'terminal_status' => 'approved']],
    'débito em maiúsculas' => [['formaPagamento' => 'DEBITO'], [], ['card_type' => 'debit']],
    'sem forma no evento' => [['autorizacao' => ['codigo' => 'A1', 'numeroTransacao' => 'N1']], ['formaPagamento'], ['card_type' => 'credit']],
    'só valor formatado' => [[], ['valorCentavos'], ['terminal_status' => 'approved']],
    'valor com vírgula' => [['valorFormatado' => '50,00'], ['valorCentavos'], ['terminal_status' => 'approved']],
    'sem valor nenhum' => [[], ['valorCentavos', 'valorFormatado'], ['terminal_status' => 'needs_review']],
    'números como texto' => [['valorCentavos' => '5000', 'parcelas' => '1'], [], ['installments' => 1]],
    'código no topo' => [['autorizacao' => ['numeroTransacao' => 'N1'], 'codigoAutorizacao' => 'TOPO1'], [], ['card_auth_code' => 'TOPO1', 'terminal_authorization.codigo' => 'TOPO1']],
    'sem autorização' => [[], ['autorizacao'], ['card_auth_code' => null]],
    'identificadores longos' => [
        ['autorizacao' => ['codigo' => str_repeat('A', 100), 'numeroTransacao' => str_repeat('7', 60)]], [],
        ['card_auth_code' => str_repeat('A', 64), 'acquirer_transaction_id' => str_repeat('7', 35), 'terminal_authorization.numeroTransacao' => str_repeat('7', 60)],
    ],
    'dados dentro de pagamentos' => [
        ['pagamentos' => [['formaPagamento' => 'debito', 'bandeiraCartao' => 'MAESTRO', 'autorizacao' => ['codigo' => 'P1']]]],
        ['formaPagamento', 'bandeiraCartao', 'autorizacao'],
        ['card_type' => 'debit', 'card_brand' => 'mastercard', 'card_auth_code' => 'P1'],
    ],
]);

test('pix ou voucher escolhido na máquina entra para revisão e trava a nota automática', function (string $form) {
    $sale = compatCharge();

    compatEvent('pagamento.aprovado', compatApproved($sale['payment'], ['formaPagamento' => $form]));

    expect($sale['payment']->refresh()->terminal_status)->toBe('needs_review')
        // Pix fica registrado como Pix (caixa e nota pelo que o cliente fez); voucher segue sem tipo.
        ->and($sale['payment']->card_type)->toBe($form === 'pix' ? 'pix' : null)
        ->and((bool) $sale['order']->refresh()->fiscal_auto_skip)->toBeTrue();
})->with(['pix', 'voucher']);

test('aviso cru do terminal em qualquer situação responde 200 e não mexe na venda', function (string $status) {
    config(['connecttef.webhook_token' => 'tok-compat']);
    $sale = compatCharge();

    $this->postJson('/webhooks/connecttef', [
        'statusOperacao' => $status, 'identificacao' => $sale['payment']->terminal_charge_id, 'cnpj' => COMPAT_DOC,
    ], ['Authorization' => 'Bearer tok-compat'])->assertOk();

    expect($sale['payment']->refresh()->status)->toBe('pending')->and(CardTerminalEvent::count())->toBe(0);
})->with(['RECEBIDA_POS', 'EM_PROCESSAMENTO', 'QUALQUER <coisa>']);
