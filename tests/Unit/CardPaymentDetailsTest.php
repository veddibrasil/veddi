<?php

use App\DTOs\CardPaymentDetails;
use App\Exceptions\PdvPaymentException;

$valid = fn (array $overrides = []) => array_merge(CardPaymentDetails::defaultInput(), $overrides);

test('modo básico aceita crédito sem bandeira nem NSU', function () use ($valid) {
    expect(CardPaymentDetails::validationError($valid(), CardPaymentDetails::MODE_BASIC))->toBeNull();
});

test('parcelas vindas do formulário são ignoradas: crédito e débito saem em 1x', function (string $type) use ($valid) {
    $input = $valid(['type' => $type, 'installments' => 9]);

    expect(CardPaymentDetails::validationError($input, CardPaymentDetails::MODE_BASIC))->toBeNull()
        ->and(CardPaymentDetails::fromInput($input)->toPaymentAttributes()['installments'])->toBe(1);
})->with(['credit', 'debit']);

test('tipo ausente ou inválido é recusado', function () {
    expect(CardPaymentDetails::validationError(['type' => 'pix'], CardPaymentDetails::MODE_BASIC))->not->toBeNull();
    expect(CardPaymentDetails::validationError([], CardPaymentDetails::MODE_BASIC))->not->toBeNull();
});

test('modo com bandeira exige bandeira da lista', function (string $brand, bool $ok) use ($valid) {
    $error = CardPaymentDetails::validationError($valid(['brand' => $brand]), CardPaymentDetails::MODE_BRAND);

    expect($error === null)->toBe($ok);
})->with([
    ['visa', true],
    ['', false],
    ['bandeira-inventada', false],
]);

test('modo completo exige NSU', function () use ($valid) {
    $base = ['brand' => 'visa'];

    expect(CardPaymentDetails::validationError($valid($base), CardPaymentDetails::MODE_FULL))
        ->toContain('NSU');

    expect(CardPaymentDetails::validationError($valid($base + ['nsu' => '   ']), CardPaymentDetails::MODE_FULL))
        ->toContain('NSU');

    expect(CardPaymentDetails::validationError($valid($base + ['nsu' => '123456']), CardPaymentDetails::MODE_FULL))
        ->toBeNull();
});

test('NSU acima de 35 caracteres e autorização acima de 64 são recusados', function () use ($valid) {
    $nsuError = CardPaymentDetails::validationError($valid(['brand' => 'visa', 'nsu' => str_repeat('1', 36)]), CardPaymentDetails::MODE_FULL);
    expect($nsuError)->toBe('NSU deve ter no máximo 35 caracteres.');

    $authError = CardPaymentDetails::validationError($valid(['brand' => 'visa', 'nsu' => '1', 'auth_code' => str_repeat('a', 65)]), CardPaymentDetails::MODE_FULL);
    expect($authError)->toBe('Código de autorização deve ter no máximo 64 caracteres.');
});

test('toPaymentAttributes grava a conciliação e marca integração manual', function () {
    $details = CardPaymentDetails::fromInput([
        'type' => 'credit',
        'brand' => 'elo',
        'auth_code' => ' 998877 ',
        'nsu' => '000123',
    ]);

    expect($details->toPaymentAttributes())->toBe([
        'card_type' => 'credit',
        'installments' => 1,
        'card_brand' => 'elo',
        'card_auth_code' => '998877',
        'acquirer_transaction_id' => '000123',
        'integration_type' => 'manual',
    ]);
});

test('fromArray devolve null sem dados e recusa tipo desconhecido', function () {
    expect(CardPaymentDetails::fromArray(null))->toBeNull();

    expect(fn () => CardPaymentDetails::fromArray(['type' => 'voucher']))
        ->toThrow(PdvPaymentException::class);
});
