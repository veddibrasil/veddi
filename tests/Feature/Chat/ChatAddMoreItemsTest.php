<?php

use App\Livewire\Chat\OrderChat;

function addMoreComponent(string $step, ?int $orderId = null): OrderChat
{
    $component = new OrderChat;
    $component->step = $step;
    $component->orderId = $orderId;
    $component->cart = ['1' => ['product_id' => 1, 'qty' => 2, 'name' => 'Item', 'price' => 10.0]];
    $component->name = 'Cliente Teste';
    $component->phone = '(44) 99999-0000';

    return $component;
}

test('volta ao cardápio no meio do fechamento sem perder carrinho nem dados', function (string $step) {
    $component = addMoreComponent($step);

    $component->addMoreItems();

    expect($component->step)->toBe('MENU_BROWSE')
        ->and($component->cart['1']['qty'])->toBe(2)
        ->and($component->name)->toBe('Cliente Teste')
        ->and($component->phone)->toBe('(44) 99999-0000');
})->with(['IDENTIFY_PHONE', 'CHECKOUT_ORDER_TYPE', 'CHECKOUT_DELIVERY_ADDRESS', 'CHECKOUT_PAYMENT_METHOD', 'CHECKOUT_CONFIRM']);

test('não reabre o cardápio depois que existe pedido ou cobrança', function (string $step, ?int $orderId) {
    $component = addMoreComponent($step, $orderId);

    $component->addMoreItems();

    expect($component->step)->toBe($step)->and($component->messages)->toBe([]);
})->with([
    ['PAYMENT_PIX', 1],
    ['PAYMENT_CARD_FORM', 1],
    ['PAYMENT_CARD_AWAITING', 1],
    ['ORDER_CONFIRMED', 1],
    ['ORDER_FAILED', null],
    ['CHECKOUT_CONFIRM', 1],
]);
