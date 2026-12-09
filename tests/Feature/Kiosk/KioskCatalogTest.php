<?php

use App\Exceptions\OrderPlacementException;
use App\Models\Company;
use App\Models\Kiosk;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Services\Kiosk\KioskCatalog;
use App\Services\Kiosk\KioskTheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

test('cardápio do totem só traz produto liberado, ativo, disponível na filial e com estoque', function () {
    $ctx = kioskFixture();
    $catalog = app(KioskCatalog::class);
    $names = fn () => collect($catalog->categories($ctx['kiosk']))->flatMap(fn ($c) => $c['products'])->pluck('name')->all();

    expect($names())->toBe(['Burger a']);

    // Não liberado para o totem (padrão de produto novo).
    $ctx['product']->update(['available_in_totem' => false]);
    Cache::flush();
    expect($names())->toBe([]);

    $ctx['product']->update(['available_in_totem' => true]);
    // Pausado/indisponível na filial e sem estoque somem.
    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['available' => 0]);
    Cache::flush();
    expect($names())->toBe([]);

    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['available' => 1, 'track_stock' => 1, 'quantity' => 0]);
    Cache::flush();
    expect($names())->toBe([]);

    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['quantity' => 2]);
    Cache::flush();
    expect($names())->toBe(['Burger a']);
});

test('cardápio do totem não vaza produto de outra empresa nem de outra filial', function () {
    $a = kioskFixture('a');
    $b = kioskFixture('b');
    $catalog = app(KioskCatalog::class);

    $namesA = collect($catalog->categories($a['kiosk']))->flatMap(fn ($c) => $c['products'])->pluck('name')->all();

    expect($namesA)->toBe(['Burger a'])
        ->and($catalog->sellable($a['kiosk'], $b['product']->id))->toBeNull();

    // Mesmo produto da empresa A, mas fora da filial do totem.
    DB::table('branch_product')->where('product_id', $a['product']->id)->delete();
    Cache::flush();
    expect($catalog->sellable($a['kiosk'], $a['product']->id))->toBeNull();
});

test('linha do carrinho é precificada pelo servidor e exige a escolha obrigatória', function () {
    $ctx = kioskFixture();
    $group = ProductOptionGroup::create(['company_id' => $ctx['company']->id, 'name' => 'Ponto', 'total_qty' => 1, 'min_qty' => 1, 'fixed' => false]);
    $ctx['product']->optionGroups()->attach($group->id, ['sort_order' => 0]);
    $bacon = ProductOption::create(['product_option_group_id' => $group->id, 'name' => 'Bem passado', 'additional_price' => 3.5, 'active' => true]);
    $catalog = app(KioskCatalog::class);

    expect(fn () => $catalog->line($ctx['kiosk'], $ctx['product']->id, 1, []))->toThrow(OrderPlacementException::class, 'Escolha ao menos');

    $line = $catalog->line($ctx['kiosk'], $ctx['product']->id, 2, [$group->id => [$bacon->id => 1]]);

    expect($line['unit'])->toBe(28.5)
        ->and($line['subtotal'])->toBe(57.0)
        ->and($line['summary'])->toBe('Bem passado');

    // Opção de outro grupo/produto adulterada no carrinho é recusada.
    expect(fn () => $catalog->line($ctx['kiosk'], $ctx['product']->id, 1, [$group->id => [999999 => 1]]))->toThrow(OrderPlacementException::class);
});

test('produto indisponível não vira linha do carrinho', function () {
    $ctx = kioskFixture();
    $ctx['product']->update(['available_in_totem' => false]);

    expect(fn () => app(KioskCatalog::class)->line($ctx['kiosk'], $ctx['product']->id, 1, []))->toThrow(OrderPlacementException::class, 'não está disponível');
});

test('tema: cores ruins da empresa nunca geram texto ilegível (contraste mínimo)', function () {
    $theme = new KioskTheme;
    $companies = [
        ['primary_color' => '#5c347f', 'primary_color_dark' => '#19273c', 'secondary_color' => '#e36831', 'accent_color' => '#cad1d8'],
        ['primary_color' => '#ffee00', 'primary_color_dark' => '#ffe066', 'secondary_color' => '#ffffcc', 'accent_color' => '#fff3b0'], // amarelo "perigoso"
        ['primary_color' => '#111111', 'primary_color_dark' => '#222222', 'secondary_color' => '#000000', 'accent_color' => '#222222'],
        ['primary_color' => 'javascript:alert(1)', 'primary_color_dark' => 'red', 'secondary_color' => null, 'accent_color' => '#xyz'], // inválidas caem no padrão
    ];

    foreach ($companies as $colors) {
        $company = new Company($colors);

        foreach ($theme->checks($company) as [$label, $ratio, $minimum]) {
            expect($ratio)->toBeGreaterThanOrEqual($minimum, "{$label} com ".json_encode($colors));
        }

        foreach ($theme->variables($company, new Kiosk) as $name => $value) {
            expect($value)->not->toContain('<')->and($value)->not->toContain('javascript');
        }
    }
});
