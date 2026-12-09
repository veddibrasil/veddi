<?php

require_once __DIR__.'/../Audit/Flows/flows_helpers.php';

use App\Livewire\Admin\Orders\Report;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('relatório de pedidos trata card (chat) e credit_card (PDV) como Cartão', function () {
    $ctx = flowAuditContext(stock: null);

    foreach (['card', 'credit_card', 'pix'] as $method) {
        Order::withoutGlobalScopes()->create([
            'company_id' => $ctx['company']->id,
            'branch_id' => $ctx['branch']->id,
            'customer_id' => $ctx['customer']->id,
            'subtotal' => 10,
            'total' => 10,
            'status' => 'delivered',
            'payment_method' => $method,
            'order_type' => 'delivery',
        ]);
    }

    $component = Livewire::actingAs(User::factory()->create(['is_super_admin' => true]))
        ->test(Report::class)
        ->assertDontSee('credit_card')
        ->assertViewHas('topPaymentLabel', 'Cartão')
        ->set('paymentMethod', 'card');

    expect($component->viewData('orders')->total())->toBe(2);
});

test('relatório de pedidos mostra e filtra o tipo real dos pedidos do PDV', function () {
    $ctx = flowAuditContext(stock: null);

    $make = fn (array $attributes) => Order::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'customer_id' => $ctx['customer']->id,
        'subtotal' => 10,
        'total' => 10,
        'status' => 'delivered',
        'payment_method' => 'cash',
        ...$attributes,
    ]);

    $counter = $make(['order_type' => 'pdv']);
    $table = $make(['order_type' => 'pdv', 'table_label' => 'Mesa 7']);
    $pdvPickup = $make(['order_type' => 'pdv', 'delivery_type' => 'retirar']);
    $pickup = $make(['order_type' => 'pickup']);
    $delivery = $make(['order_type' => 'delivery']);

    $component = Livewire::actingAs(User::factory()->create(['is_super_admin' => true]))
        ->test(Report::class)
        ->assertSee('Balcão')
        ->assertSee('Mesa 7');

    $ids = fn (string $type) => $component->set('orderType', $type)->viewData('orders')->pluck('id')->sort()->values()->all();

    expect($ids('on_premises'))->toBe([$counter->id, $table->id])
        ->and($ids('pickup'))->toBe([$pdvPickup->id, $pickup->id])
        ->and($ids('delivery'))->toBe([$delivery->id]);
});

test('pagamento no cartão recebido no caixa não aparece como dinheiro', function () {
    $order = new Order(['payment_on_delivery' => true, 'payment_method' => 'credit_card', 'order_type' => 'pickup']);

    expect($order->paymentOnDeliveryLabel())->toBe('Cartão na retirada');
});

test('e-mail de confirmação mostra o nome da forma de pagamento, não o código', function () {
    $ctx = flowAuditContext(stock: null);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'customer_id' => $ctx['customer']->id,
        'subtotal' => 10,
        'total' => 10,
        'status' => 'paid',
        'payment_method' => 'credit_card',
        'order_type' => 'pickup',
    ]);

    $mail = new \App\Mail\OrderConfirmation($order, $ctx['customer'], $ctx['company']);

    $mail->assertSeeInHtml('Cartão');
    $mail->assertDontSeeInHtml('CREDIT_CARD');
});
