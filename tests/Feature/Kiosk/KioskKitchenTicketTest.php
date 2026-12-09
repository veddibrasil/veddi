<?php

use App\Models\Order;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Services\Kiosk\KioskCatalog;
use App\Services\Order\CartOptionPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

test('opções do totem chegam à cozinha com o nome do grupo e da escolha', function () {
    $ctx = kioskFixture('k');
    $group = ProductOptionGroup::create(['company_id' => $ctx['company']->id, 'name' => 'Ponto da carne', 'total_qty' => 1, 'min_qty' => 1, 'fixed' => false]);
    $ctx['product']->optionGroups()->attach($group->id, ['sort_order' => 0]);
    $option = ProductOption::create(['product_option_group_id' => $group->id, 'name' => 'Ao ponto', 'additional_price' => 0, 'active' => true]);

    // O carrinho do totem guarda só ids e quantidades: o mesmo payload vai ao OrderService.
    $line = app(KioskCatalog::class)->line($ctx['kiosk'], $ctx['product']->id, 1, [$group->id => [$option->id => 1]]);
    $stored = app(CartOptionPricing::class)->resolve($ctx['product']->fresh(), $line)['options'];

    expect($stored[$group->id]['group_name'])->toBe('Ponto da carne')
        ->and($stored[$group->id]['selections'][$option->id]['name'])->toBe('Ao ponto');
});

test('senha só existe em pedido do totem', function () {
    expect((new Order)->forceFill(['channel' => 'totem', 'pickup_code' => 7])->totemTicket())->toBe('007')
        ->and((new Order)->forceFill(['channel' => 'totem'])->totemTicket())->toBeNull()
        ->and((new Order)->forceFill(['channel' => 'chat', 'pickup_code' => 7])->totemTicket())->toBeNull();
});
