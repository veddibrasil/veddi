<?php

use App\Livewire\Admin\Pdv\TabTerminal;
use App\Models\Order;
use App\Models\PdvCashSession;
use Livewire\Livewire;

function itemReceiptContext(bool $integrated = false, int $quantity = 2): array
{
    $ctx = $integrated ? pdvIntegratedSetup() : pdvContext();
    config()->set('pdv.tab_payments.enabled', true);
    $table = openTable($ctx['company'], $ctx['branch']);
    test()->actingAs($ctx['admin']);
    $component = Livewire::test(TabTerminal::class)->set('selectedTableId', $table->id);
    for ($i = 0; $i < $quantity; $i++) {
        $component->call('addProduct', $ctx['product']->id)->assertHasNoErrors();
    }
    $order = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->sole();
    $item = $order->items()->sole();
    $session = PdvCashSession::withoutGlobalScopes()->where('user_id', $ctx['admin']->id)->sole();

    return $ctx + compact('component', 'order', 'item', 'session', 'table');
}

function itemReceiptSelection(int $id, int $quantity = 1, int $people = 1): array
{
    return [$id => ['selected' => true, 'quantity' => $quantity, 'people' => $people]];
}
