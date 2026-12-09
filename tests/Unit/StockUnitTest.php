<?php

use App\Support\StockUnit;

it('converte kg para g', function () {
    expect(StockUnit::toBase(1.5, 'kg'))->toBe(1500.0);
});

it('converte l para ml', function () {
    expect(StockUnit::toBase(0.5, 'l'))->toBe(500.0);
});

it('mantém un sem conversão', function () {
    expect(StockUnit::toBase(3.0, 'un'))->toBe(3.0);
});

it('exibe g acima de 1000 como kg', function () {
    [$value, $unit] = StockUnit::toDisplay(1500.0, 'g');
    expect($value)->toBe(1.5)->and($unit)->toBe('kg');
});

it('exibe ml abaixo de 1000 como ml', function () {
    [$value, $unit] = StockUnit::toDisplay(500.0, 'ml');
    expect($value)->toBe(500.0)->and($unit)->toBe('ml');
});

it('verifica compatibilidade de unidades', function () {
    expect(StockUnit::compatible('kg', 'g'))->toBeTrue();
    expect(StockUnit::compatible('l', 'ml'))->toBeTrue();
    expect(StockUnit::compatible('un', 'g'))->toBeFalse();
});

it('calcula quantidade da unidade de compra', function () {
    // 2 pacotes de 24 un
    expect(StockUnit::fromPurchaseUnit(2.0, 24.0, 'un'))->toBe(48.0);
});

it('formata inteiros múltiplos de 10 e decimais sem cortar zeros à esquerda da vírgula', function () {
    expect(StockUnit::format(0.0, 'un'))->toBe('0 un')
        ->and(StockUnit::format(10.0, 'un'))->toBe('10 un')
        ->and(StockUnit::format(100.0, 'un'))->toBe('100 un')
        ->and(StockUnit::format(1000.0, 'un'))->toBe('1.000 un')
        ->and(StockUnit::format(1500.0, 'g'))->toBe('1,5 kg')
        ->and(StockUnit::format(250.5, 'ml'))->toBe('250,5 ml');
});
