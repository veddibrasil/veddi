<?php

use App\Livewire\Admin\Pdv\Terminal;
use App\Models\Company;
use App\Models\Order;
use App\Models\PdvCashSession;
use App\Services\Pdv\CashClosingReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function sellCardWithNsu(Company $company, array $ctx, string $nsu, array $extra = []): void
{
    $company->update(['pdv_card_details_mode' => 'full']);

    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->set('cardDetails.brand', $extra['brand'] ?? 'visa')
        ->set('cardDetails.type', $extra['type'] ?? 'credit')
        ->set('cardDetails.nsu', $nsu)
        ->call('processOrder')
        ->assertHasNoErrors();
}

test('fechamento de caixa soma cartões por tipo, bandeira e NSU sem listar cada pedido', function () {
    $ctx = pdvContext();
    $this->actingAs($ctx['admin']);

    sellCardWithNsu($ctx['company'], $ctx, 'NSU-A1', ['type' => 'credit', 'brand' => 'visa']);
    sellCardWithNsu($ctx['company'], $ctx, 'NSU-B2', ['type' => 'debit', 'brand' => 'elo']);

    $session = PdvCashSession::withoutGlobalScopes()->where('company_id', $ctx['company']->id)->firstOrFail();
    $session->update(['closing_amount' => 0.0, 'expected_amount' => 0.0, 'closed_at' => now()]);

    $report = app(CashClosingReportService::class)->build($session->fresh());
    $cards = $report['cards'];

    expect($cards['count'])->toBe(2);
    expect($cards['total'])->toBe(16.0);
    expect($cards['by_type']['credit'])->toBe(8.0);
    expect($cards['by_type']['debit'])->toBe(8.0);
    expect($cards['by_brand']['Visa'])->toBe(8.0);
    expect($cards['by_brand']['Elo'])->toBe(8.0);
    expect($cards['with_nsu'])->toBe(2);
    expect($cards['without_nsu'])->toBe(0);
    expect($cards)->not->toHaveKey('items');

    $orderNumbers = Order::withoutGlobalScopes()->where('pdv_cash_session_id', $session->id)->pluck('order_number');
    $html = view('livewire.admin.pdv.cash-closing-receipt', [
        'report' => $report,
        'company' => $ctx['company'],
    ])->render();

    expect($html)
        ->toContain('CARTÕES (MAQUININHA)')
        ->toContain('2 venda(s) · 2 com NSU · 0 sem NSU')
        ->toContain('Visa')
        ->toContain('Elo')
        ->not->toContain('NSU-A1')
        ->not->toContain('NSU-B2');

    foreach ($orderNumbers as $number) {
        expect($html)->not->toContain($number);
    }
});

test('cartão não entra no esperado em dinheiro do fechamento', function () {
    $ctx = pdvContext();
    $this->actingAs($ctx['admin']);

    sellCardWithNsu($ctx['company'], $ctx, 'NSU-C3');

    $session = PdvCashSession::withoutGlobalScopes()->where('company_id', $ctx['company']->id)->firstOrFail();
    $breakdown = app(CashClosingReportService::class)->breakdown($session);

    expect($breakdown['cash_sales'])->toBe(0.0);
    expect($breakdown['expected'])->toBe(0.0);
});

test('NSU já registrado hoje nesta empresa mostra aviso mas não bloqueia a venda', function () {
    $ctx = pdvContext();
    $this->actingAs($ctx['admin']);

    sellCardWithNsu($ctx['company'], $ctx, 'NSU-REPETIDO');

    $ctx['company']->update(['pdv_card_details_mode' => 'full']);

    Livewire::test(Terminal::class)
        ->call('addProduct', $ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->set('cardDetails.brand', 'visa')
        ->set('cardDetails.nsu', 'NSU-REPETIDO')
        ->assertSee('Este NSU já foi registrado hoje')
        ->call('processOrder')
        ->assertHasNoErrors()
        ->assertSet('step', 'catalog');

    expect(Order::withoutGlobalScopes()->count())->toBe(2);
});

test('aviso de NSU repetido ignora NSU de outra empresa', function () {
    $ctx = pdvContext();
    $this->actingAs($ctx['admin']);

    sellCardWithNsu($ctx['company'], $ctx, 'NSU-DE-OUTRA');

    $otherCtx = pdvContext();
    $this->actingAs($otherCtx['admin']);
    $otherCtx['company']->update(['pdv_card_details_mode' => 'full']);

    Livewire::test(Terminal::class)
        ->call('addProduct', $otherCtx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->set('cardDetails.brand', 'visa')
        ->set('cardDetails.nsu', 'NSU-DE-OUTRA')
        ->assertDontSee('Este NSU já foi registrado hoje');
});

test('fechamento soma a maquininha integrada no cartão e separa integrada de manual', function () {
    $ctx = pdvContext();
    $this->actingAs($ctx['admin']);

    sellCardWithNsu($ctx['company'], $ctx, 'NSU-MAN');

    $session = PdvCashSession::withoutGlobalScopes()->where('company_id', $ctx['company']->id)->firstOrFail();
    $integrated = Order::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'pdv_cash_session_id' => $session->id,
        'subtotal' => 20, 'total' => 20, 'status' => 'paid', 'payment_method' => 'credit_card', 'order_type' => 'pdv', 'fee' => 0,
    ]);
    \App\Models\Payment::create([
        'order_id' => $integrated->id, 'payment_gateway' => 'connecttef', 'amount' => 20, 'status' => 'paid',
        'payment_token' => \Illuminate\Support\Str::random(20), 'integration_type' => 'integrated',
        'card_type' => 'credit', 'card_brand' => 'mastercard', 'acquirer_transaction_id' => 'NSU-INT', 'paid_at' => now(),
    ]);

    $report = app(CashClosingReportService::class)->build($session);

    expect($report['payments']['credit_card'])->toBe(28.0);
    expect($report['cards']['total'])->toBe(28.0);
    expect($report['cards']['by_integration'])->toBe(['integrated' => 20.0, 'manual' => 8.0]);
});
