<?php

use App\DTOs\FiscalNoteDTO;
use App\Services\Fiscal\FocusNfeService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function nfceDtoWithPayments(array $payments): FiscalNoteDTO
{
    return new FiscalNoteDTO(
        emitenteCnpj: '12345678000100',
        emitenteNome: 'Empresa Teste',
        emitenteLogradouro: 'Rua A',
        emitenteNumero: '100',
        emitenteBairro: 'Centro',
        emitenteMunicipio: 'São Paulo',
        emitenteUf: 'SP',
        emitenteCep: '01310000',
        emitenteCrt: 1,
        emitenteInscricaoEstadual: 'ISENTO',
        nfceSerie: '1',
        orderId: 1,
        total: 30.00,
        paymentMethod: 'credit_card',
        items: [],
        payments: $payments,
    );
}

/** @return array<int, array{forma_pagamento: string, valor_pagamento: float}> */
function sentFormasPagamento(): array
{
    $captured = [];

    Http::assertSent(function (Request $request) use (&$captured) {
        if (str_contains($request->url(), '/v2/nfce')) {
            $captured = $request->data()['formas_pagamento'] ?? [];
        }

        return true;
    });

    return $captured;
}

test('cartão de débito sai com forma 04 e cada pagamento vira uma forma', function () {
    Http::fake(['*/v2/nfce*' => Http::response(['status' => 'processando_autorizacao'], 202)]);

    $service = new FocusNfeService('tok', 'https://homologacao.focusnfe.com.br');
    $service->issue(nfceDtoWithPayments([
        ['method' => 'cash', 'amount' => 10.00],
        ['method' => 'debit_card', 'amount' => 20.00],
    ]));

    $formas = sentFormasPagamento();

    expect($formas)->toHaveCount(2);
    expect($formas[0]['forma_pagamento'])->toBe('01');
    expect($formas[1]['forma_pagamento'])->toBe('04');
    expect((float) $formas[1]['valor_pagamento'])->toBe(20.0);
});

test('cartão de crédito continua saindo com forma 03', function () {
    Http::fake(['*/v2/nfce*' => Http::response(['status' => 'processando_autorizacao'], 202)]);

    $service = new FocusNfeService('tok', 'https://homologacao.focusnfe.com.br');
    $service->issue(nfceDtoWithPayments([
        ['method' => 'credit_card', 'amount' => 30.00],
    ]));

    expect(sentFormasPagamento()[0]['forma_pagamento'])->toBe('03');
});

/** @return array<string, mixed> corpo JSON enviado à Focus na emissão */
function sentNfceBody(): array
{
    $body = [];

    Http::assertSent(function (Request $request) use (&$body) {
        if (str_contains($request->url(), '/v2/nfce')) {
            $body = $request->data();
        }

        return true;
    });

    return $body;
}

test('cartão manual na NFC-e sai como não integrado (tipo_integracao 2)', function () {
    Http::fake(['*/v2/nfce*' => Http::response(['status' => 'processando_autorizacao'], 202)]);

    $service = new FocusNfeService('tok', 'https://homologacao.focusnfe.com.br');
    $service->issue(nfceDtoWithPayments([
        ['method' => 'credit_card', 'amount' => 30.00, 'card' => ['integrated' => false, 'authorization' => null, 'brand' => null, 'acquirer' => null]],
    ]));

    $forma = sentNfceBody()['formas_pagamento'][0];
    expect($forma['forma_pagamento'])->toBe('03');
    expect($forma['tipo_integracao'])->toBe('2');
    expect($forma)->not->toHaveKeys(['numero_autorizacao', 'bandeira_operadora', 'nome_credenciadora']);
});

test('cartão cobrado na maquininha integrada leva autorização, bandeira e CNPJ da credenciadora (sem o nome)', function () {
    Http::fake(['*/v2/nfce*' => Http::response(['status' => 'processando_autorizacao'], 202)]);

    $service = new FocusNfeService('tok', 'https://homologacao.focusnfe.com.br');
    $service->issue(nfceDtoWithPayments([
        ['method' => 'debit_card', 'amount' => 30.00, 'card' => ['integrated' => true, 'authorization' => 'AUT998', 'brand' => 'mastercard', 'acquirer' => 'Rede', 'acquirer_cnpj' => '01.425.787/0001-04']],
    ]));

    $forma = sentNfceBody()['formas_pagamento'][0];
    expect($forma['forma_pagamento'])->toBe('04');
    expect($forma['tipo_integracao'])->toBe('1');
    expect($forma['numero_autorizacao'])->toBe('AUT998');
    expect($forma['bandeira_operadora'])->toBe('02');
    expect($forma)->not->toHaveKey('nome_credenciadora'); // a Focus recusa nome fora da lista dela
    expect($forma['cnpj_credenciadora'])->toBe('01425787000104');
});

test('bandeira fora da lista da Focus vai como 99 (Outros)', function () {
    Http::fake(['*/v2/nfce*' => Http::response(['status' => 'processando_autorizacao'], 202)]);

    $service = new FocusNfeService('tok', 'https://homologacao.focusnfe.com.br');
    $service->issue(nfceDtoWithPayments([
        ['method' => 'credit_card', 'amount' => 30.00, 'card' => ['integrated' => true, 'authorization' => 'X1', 'brand' => 'elo', 'acquirer' => null]],
    ]));

    expect(sentNfceBody()['formas_pagamento'][0]['bandeira_operadora'])->toBe('99');
});

test('dinheiro não recebe campos de cartão', function () {
    Http::fake(['*/v2/nfce*' => Http::response(['status' => 'processando_autorizacao'], 202)]);

    $service = new FocusNfeService('tok', 'https://homologacao.focusnfe.com.br');
    $service->issue(nfceDtoWithPayments([
        ['method' => 'cash', 'amount' => 30.00, 'card' => null],
    ]));

    expect(sentNfceBody()['formas_pagamento'][0])->not->toHaveKey('tipo_integracao');
});
