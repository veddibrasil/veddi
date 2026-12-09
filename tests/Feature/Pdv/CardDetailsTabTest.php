<?php

use App\Livewire\Admin\Pdv\TabTerminal;
use App\Models\Company;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function setTabCardMode(Company $company, string $mode): void
{
    $company->update(['pdv_card_details_mode' => $mode]);
}

test('fechar comanda no cartão em modo completo exige NSU e grava o comprovante', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    setTabCardMode($company, 'full');
    $table = openTable($company, $branch);
    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class)
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $product->id)
        ->assertHasNoErrors();

    $orderId = Order::withoutGlobalScopes()->first()->id;

    $component
        ->call('proceedToCloseTab', $orderId)
        ->assertSet('step', 'payment')
        ->set('paymentMethod', 'credit_card')
        ->set('cardDetails.brand', 'visa')
        ->call('confirmCloseTab')
        ->assertHasErrors(['order'])
        ->assertSet('step', 'payment');

    expect(Payment::where('order_id', $orderId)->count())->toBe(0);

    $component
        ->set('cardDetails.nsu', 'NSU-42')
        ->call('confirmCloseTab')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    $payment = Payment::where('order_id', $orderId)->firstOrFail();
    expect($payment->payment_gateway)->toBe('card_machine');
    expect($payment->acquirer_transaction_id)->toBe('NSU-42');
    expect($payment->card_brand)->toBe('visa');
    expect($payment->card_type)->toBe('credit');
});

test('pagar a mesa toda com parte no cartão leva o NSU só para o pagamento do cartão', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    setTabCardMode($company, 'full');
    $table = openTable($company, $branch);
    $this->actingAs($admin);

    // Comanda A: 8.00 · Comanda B: 16.00 · total da mesa 24.00
    Livewire::test(TabTerminal::class)
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $product->id)
        ->assertHasNoErrors();

    $component = Livewire::test(TabTerminal::class)
        ->call('deselectOpenTab')
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $product->id)
        ->call('addProduct', $product->id)
        ->assertHasNoErrors();

    $orders = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->orderBy('id')->get();

    $component
        ->call('proceedToCloseTableTabs', $table->id)
        ->assertSet('step', 'payment')
        ->set('isSplitPayment', true)
        ->set('splitPayments.0.method', 'cash')
        ->set('splitPayments.0.amount', '10.00')
        ->set('splitPayments.0.cash_received', '10.00')
        ->set('splitPayments.1.method', 'credit_card')
        ->set('splitPayments.1.amount', '14.00')
        ->set('splitPayments.1.card.brand', 'elo')
        ->set('splitPayments.1.card.nsu', 'NSU-MESA')
        ->call('confirmCloseTableTabs')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    $cardPayment = Payment::whereIn('order_id', $orders->pluck('id'))
        ->where('payment_gateway', 'card_machine')
        ->firstOrFail();

    expect((float) $cardPayment->amount)->toBe(14.0);
    expect($cardPayment->acquirer_transaction_id)->toBe('NSU-MESA');
    expect($cardPayment->card_brand)->toBe('elo');

    expect(Payment::whereIn('order_id', $orders->pluck('id'))->where('payment_gateway', 'cash')->whereNotNull('acquirer_transaction_id')->count())->toBe(0);
});
