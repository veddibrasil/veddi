<?php

use App\Livewire\Admin\Pdv\Terminal;
use App\Models\Company;
use App\Models\Order;
use App\Models\Payment;
use Livewire\Livewire;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

function setCardDetailsMode(Company $company, string $mode): void
{
    $company->update(['pdv_card_details_mode' => $mode]);
}

// ─── Forma única ──────────────────────────────────────────────────────────────

test('modo básico registra crédito parcelado sem exigir NSU', function () {
    ['admin' => $admin, 'product' => $product, 'company' => $company] = pdvContext();
    setCardDetailsMode($company, 'basic');
    $this->actingAs($admin);

    Livewire::test(Terminal::class)
        ->call('addProduct', $product->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->set('cardDetails.installments', 3)
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    $payment = Payment::where('order_id', Order::withoutGlobalScopes()->first()->id)->firstOrFail();
    expect($payment->payment_gateway)->toBe('card_machine');
    expect($payment->card_type)->toBe('credit');
    expect($payment->installments)->toBe(3);
    expect($payment->acquirer_transaction_id)->toBeNull();
    expect($payment->integration_type)->toBe('manual');
});

test('débito sai sempre à vista, mesmo com parcelas selecionadas antes', function () {
    ['admin' => $admin, 'product' => $product, 'company' => $company] = pdvContext();
    setCardDetailsMode($company, 'basic');
    $this->actingAs($admin);

    Livewire::test(Terminal::class)
        ->call('addProduct', $product->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->set('cardDetails.installments', 5)
        ->set('cardDetails.type', 'debit')
        ->call('processOrder')
        ->assertHasNoErrors();

    $payment = Payment::where('order_id', Order::withoutGlobalScopes()->first()->id)->firstOrFail();
    expect($payment->card_type)->toBe('debit');
    expect($payment->installments)->toBe(1);
});

test('modo completo bloqueia a venda sem NSU e não cria pedido', function () {
    ['admin' => $admin, 'product' => $product, 'company' => $company] = pdvContext();
    setCardDetailsMode($company, 'full');
    $this->actingAs($admin);

    Livewire::test(Terminal::class)
        ->call('addProduct', $product->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->set('cardDetails.brand', 'visa')
        ->call('processOrder')
        ->assertHasErrors(['order'])
        ->assertSet('step', 'payment');

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
    expect(Payment::count())->toBe(0);
});

test('modo completo grava NSU, bandeira e autorização', function () {
    ['admin' => $admin, 'product' => $product, 'company' => $company] = pdvContext();
    setCardDetailsMode($company, 'full');
    $this->actingAs($admin);

    Livewire::test(Terminal::class)
        ->call('addProduct', $product->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->set('cardDetails.brand', 'mastercard')
        ->set('cardDetails.nsu', ' 000123456 ')
        ->set('cardDetails.auth_code', '998877')
        ->call('processOrder')
        ->assertHasNoErrors();

    $payment = Payment::where('order_id', Order::withoutGlobalScopes()->first()->id)->firstOrFail();
    expect($payment->card_brand)->toBe('mastercard');
    expect($payment->acquirer_transaction_id)->toBe('000123456');
    expect($payment->card_auth_code)->toBe('998877');
});

test('modo com bandeira bloqueia sem bandeira mas dispensa NSU', function () {
    ['admin' => $admin, 'product' => $product, 'company' => $company] = pdvContext();
    setCardDetailsMode($company, 'brand');
    $this->actingAs($admin);

    $component = Livewire::test(Terminal::class)
        ->call('addProduct', $product->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder')
        ->assertHasErrors(['order']);

    expect(Order::withoutGlobalScopes()->count())->toBe(0);

    $component
        ->set('cardDetails.brand', 'elo')
        ->call('processOrder')
        ->assertHasNoErrors();

    expect(Payment::first()->card_brand)->toBe('elo');
});

// ─── Split ───────────────────────────────────────────────────────────────────

test('split com dinheiro e cartão completo grava NSU só na parte do cartão', function () {
    ['admin' => $admin, 'product' => $product, 'company' => $company] = pdvContext();
    setCardDetailsMode($company, 'full');
    $this->actingAs($admin);

    Livewire::test(Terminal::class)
        ->call('addProduct', $product->id)
        ->call('proceedToPayment')
        ->set('isSplitPayment', true)
        ->set('splitPayments.0.method', 'cash')
        ->set('splitPayments.0.amount', '3.00')
        ->set('splitPayments.0.cash_received', '3.00')
        ->set('splitPayments.1.method', 'credit_card')
        ->set('splitPayments.1.amount', '5.00')
        ->set('splitPayments.1.card.brand', 'visa')
        ->set('splitPayments.1.card.nsu', 'NSU-777')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    $payments = Payment::where('order_id', Order::withoutGlobalScopes()->first()->id)->orderBy('id')->get();
    expect($payments[0]->payment_gateway)->toBe('cash');
    expect($payments[0]->acquirer_transaction_id)->toBeNull();
    expect($payments[1]->payment_gateway)->toBe('card_machine');
    expect($payments[1]->acquirer_transaction_id)->toBe('NSU-777');
    expect($payments[1]->card_brand)->toBe('visa');
});

test('split com duas partes de cartão guarda tipo e parcelas de cada uma', function () {
    ['admin' => $admin, 'product' => $product, 'company' => $company] = pdvContext();
    setCardDetailsMode($company, 'basic');
    $this->actingAs($admin);

    Livewire::test(Terminal::class)
        ->call('addProduct', $product->id)
        ->call('proceedToPayment')
        ->set('isSplitPayment', true)
        ->set('splitPayments.0.method', 'credit_card')
        ->set('splitPayments.0.amount', '5.00')
        ->set('splitPayments.0.card.installments', 2)
        ->set('splitPayments.1.method', 'credit_card')
        ->set('splitPayments.1.amount', '3.00')
        ->set('splitPayments.1.card.type', 'debit')
        ->call('processOrder')
        ->assertHasNoErrors();

    $payments = Payment::where('order_id', Order::withoutGlobalScopes()->first()->id)->orderBy('id')->get();
    expect($payments)->toHaveCount(2);
    expect($payments[0]->card_type)->toBe('credit');
    expect($payments[0]->installments)->toBe(2);
    expect($payments[1]->card_type)->toBe('debit');
    expect($payments[1]->installments)->toBe(1);
});

test('split bloqueia parte de cartão sem NSU no modo completo', function () {
    ['admin' => $admin, 'product' => $product, 'company' => $company] = pdvContext();
    setCardDetailsMode($company, 'full');
    $this->actingAs($admin);

    Livewire::test(Terminal::class)
        ->call('addProduct', $product->id)
        ->call('proceedToPayment')
        ->set('isSplitPayment', true)
        ->set('splitPayments.0.method', 'pix')
        ->set('splitPayments.0.amount', '3.00')
        ->set('splitPayments.1.method', 'credit_card')
        ->set('splitPayments.1.amount', '5.00')
        ->set('splitPayments.1.card.brand', 'visa')
        ->call('processOrder')
        ->assertHasErrors(['order']);

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});
