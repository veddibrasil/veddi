<?php

use App\Support\Chat\BrandContrast;

function contrastRatio(string $first, string $second): float
{
    $luminance = function (string $hex): float {
        [$r, $g, $b] = array_map(function (string $pair) {
            $value = hexdec($pair) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    };

    $values = [$luminance($first), $luminance($second)];

    return (max($values) + 0.05) / (min($values) + 0.05);
}

test('texto sobre a cor da loja continua legível', function (string $color) {
    expect(contrastRatio(BrandContrast::textOn($color), $color))->toBeGreaterThanOrEqual(4.5);
})->with(['#b3261e', '#5c347f', '#166534', '#f2a900', '#ffff00', '#ffffff', '#000000']);

test('a cor usada em texto é legível no branco', function (string $color) {
    expect(contrastRatio(BrandContrast::ink($color), '#ffffff'))->toBeGreaterThanOrEqual(4.5);
})->with(['#b3261e', '#5c347f', '#f2a900', '#ffff00', '#ffffff', '#00ffff']);

test('cor escura não é alterada e valor inválido não quebra a página', function () {
    expect(BrandContrast::ink('#5c347f'))->toBe('#5c347f')
        ->and(BrandContrast::textOn('#5c347f'))->toBe('#ffffff')
        ->and(BrandContrast::textOn('roxo'))->toBe('#ffffff')
        ->and(BrandContrast::ink(null))->toBe('#111b21');
});
