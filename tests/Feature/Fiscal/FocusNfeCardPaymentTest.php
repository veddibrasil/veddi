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
