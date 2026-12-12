<?php

use App\Support\Money;

it('converte para centavos sem perda', function () {
    expect(Money::toCents('12.34'))->toBe(1234)
        ->and(Money::toCents('0.005'))->toBe(1)
        ->and(Money::toCents('-5.50'))->toBe(-550)
        ->and(Money::toCents(19.99))->toBe(1999)
        ->and(Money::toCents(7))->toBe(700)
        ->and(Money::toCents(null))->toBe(0)
        ->and(Money::toCents('1.234,56'))->toBe(123456);
});

it('formata em reais', function () {
    expect(Money::format(123456))->toBe('R$ 1.234,56')
        ->and(Money::format(-50))->toBe('-R$ 0,50')
        ->and(Money::toDecimal(-5))->toBe('-0.05')
        ->and(Money::toDecimal(100000))->toBe('1000.00');
});

it('calcula percentual meio para cima', function () {
    expect(Money::percent(10000, 0.85))->toBe(85)
        ->and(Money::percent(333, 3))->toBe(10);
});

it('rateia sem perder centavo', function () {
    $parts = Money::allocate(100, [1, 1, 1]);

    expect(array_sum($parts))->toBe(100)->and($parts)->toBe([34, 33, 33]);
    expect(array_sum(Money::allocate(1001, [70, 20, 10])))->toBe(1001);
    expect(Money::split(100, 3))->toBe([34, 33, 33]);
});
