<?php

use App\Events\OrderStatusUpdated;
use App\Livewire\Admin\Orders\Show;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function statusButtonsOrder(array $attributes = []): Order
{
    $company = Company::create([
        'name' => 'Loja Status', 'slug' => 'loja-status-'.uniqid(), 'order_prefix' => 'STS',
        'plan' => 'essencial', 'status' => 'ACTIVE', 'active' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Centro', 'active' => true]);
    app()->instance('current.company', $company);

    return Order::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'channel' => 'chat', 'order_type' => 'pickup',
        'status' => 'preparing', 'subtotal' => 20, 'total' => 20, 'payment_method' => 'cash', 'payment_on_delivery' => false,
    ], $attributes));
}

function statusButtons(Order $order)
{
    $admin = User::factory()->create(['is_super_admin' => true]);

    return Livewire::actingAs($admin)->test(Show::class, ['order' => $order]);
}

test('pedido a pagar ao receber não oferece etapas de pagamento', function () {
    $visible = statusButtons(statusButtonsOrder(['payment_on_delivery' => true]))->instance()->visibleStatusMap;

    expect(array_keys($visible))->toBe(['preparing', 'ready', 'delivered', 'cancelled']);
});

test('pedido pago online mantém as etapas de pagamento', function () {
    $visible = statusButtons(statusButtonsOrder(['payment_method' => 'pix']))->instance()->visibleStatusMap;

    expect($visible)->toHaveKeys(['awaiting_payment', 'paid']);
});

test('voltar etapa pede confirmação e avançar não', function () {
    $advancing = statusButtons(statusButtonsOrder(['status' => 'preparing', 'payment_on_delivery' => true]));
    $advancing->assertDontSeeHtml('wire:confirm="Este pedido já passou dessa etapa.');

    $delivered = statusButtons(statusButtonsOrder(['status' => 'delivered', 'payment_on_delivery' => true]));
    $delivered->assertSeeHtml('Voltar para &quot;Preparando&quot;?')
        ->assertDontSeeHtml('Voltar para &quot;Cancelado&quot;?')
        ->assertDontSeeHtml('Voltar para &quot;Entregue&quot;?');
});

test('clicar na etapa atual não grava histórico nem avisa de novo', function () {
    Event::fake([OrderStatusUpdated::class]);
    $order = statusButtonsOrder(['status' => 'ready', 'payment_on_delivery' => true]);

    statusButtons($order)->call('updateStatus', 'ready');

    expect(OrderStatusHistory::withoutGlobalScopes()->where('order_id', $order->id)->count())->toBe(0);
    Event::assertNotDispatched(OrderStatusUpdated::class);
});
