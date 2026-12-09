<?php

require_once __DIR__.'/../Audit/Flows/flows_helpers.php';

use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Services\Chat\ChatAccess;
use App\Support\Chat\OrderTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Event::fake([OrderStatusUpdated::class, NewOrderPlaced::class]);
    Queue::fake();
});

function trackingPageFor(array $ctx, \App\Models\Order $order): \Illuminate\Testing\TestResponse
{
    app(ChatAccess::class)->grantOrder($order, false);
    session(["chat_tracking.{$ctx['company']->id}" => $order->id]);

    return test()->get('/'.$ctx['company']->slug.'/acompanhar')->assertOk();
}

test('acompanhamento mostra andamento, itens, total e loja', function () {
    $ctx = flowAuditContext();
    $order = flowAuditChatOrder($ctx, qty: 2, status: 'preparing');

    trackingPageFor($ctx, $order)
        ->assertSee('Em preparo')
        ->assertSee($order->order_number)
        ->assertSee('2× Coxinha')
        ->assertSee('R$ 40,00')
        ->assertSee('Filial Fluxo')
        ->assertSee('Andamento do pedido');
});

test('link compartilhável não mostra dados pessoais nem observação do pedido', function () {
    $ctx = flowAuditContext();
    $order = flowAuditChatOrder($ctx, status: 'preparing');
    $order->update(['notes' => 'Interfone 42, falar com Fulano']);

    trackingPageFor($ctx, $order)
        ->assertDontSee('Interfone 42')
        ->assertDontSee($ctx['customer']->name)
        ->assertDontSee($ctx['customer']->phone);
});

test('pedido cancelado fica na própria tela de acompanhamento, sem linha do tempo', function () {
    $ctx = flowAuditContext();
    $order = flowAuditChatOrder($ctx, status: 'cancelled');

    trackingPageFor($ctx, $order)
        ->assertSee('Pedido cancelado')
        ->assertSee('Fazer uma nova compra')
        ->assertDontSee('Andamento do pedido');
});

test('sem acesso ao pedido a tela pede o link', function () {
    $ctx = flowAuditContext();
    flowAuditChatOrder($ctx);

    $this->get('/'.$ctx['company']->slug.'/acompanhar')->assertOk()
        ->assertSee('Abra o link exclusivo')
        ->assertDontSee('Itens do pedido');
});

test('cada situação do pedido aponta a etapa certa', function (string $status, string $type, bool $onDelivery, string $headline, ?string $current) {
    $ctx = flowAuditContext();
    $order = flowAuditChatOrder($ctx, status: $status);
    $order->forceFill(['order_type' => $type, 'payment_on_delivery' => $onDelivery, 'chat_acceptance_expires_at' => null, 'chat_accepted_at' => now()])->save();

    $tracking = OrderTracking::for($order->fresh());

    expect($tracking['headline'])->toBe($headline)
        ->and(collect($tracking['steps'])->firstWhere('state', 'current')['label'] ?? null)->toBe($current);
})->with([
    'pix sem pagar' => ['awaiting_payment', 'pickup', false, 'Aguardando pagamento', 'Recebido'],
    'paga na retirada' => ['awaiting_payment', 'pickup', true, 'Pedido confirmado', 'Confirmado'],
    'preparando' => ['preparing', 'delivery', false, 'Em preparo', 'Em preparo'],
    'pronto para retirar' => ['ready', 'pickup', false, 'Pronto para retirada', 'Pronto para retirar'],
    'a caminho' => ['out_for_delivery', 'delivery', false, 'Saiu para entrega', 'Saiu para entrega'],
    'entregue' => ['delivered', 'delivery', false, 'Pedido entregue', null],
    'cancelado' => ['cancelled', 'delivery', false, 'Pedido cancelado', null],
]);
