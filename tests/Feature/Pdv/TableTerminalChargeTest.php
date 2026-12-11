<?php

use App\Jobs\ProcessCardTerminalEvent;
use App\Livewire\Admin\Pdv\CardChargeReconciliation;
use App\Livewire\Admin\Pdv\TabTerminal;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payment\Terminal\CardChargeReconciler;
use App\Services\Pdv\TabPaymentService;
use App\Services\Refund\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function combinedTableContext(): array
{
    Http::fake(['*/v1/payments' => Http::response(pdvAcceptedResponse(), 202)]);
    config()->set('pdv.tab_payments.enabled', true);
    $ctx = pdvIntegratedSetup();
    $table = openTable($ctx['company'], $ctx['branch']);
    test()->actingAs($ctx['admin']);
    $component = Livewire::test(TabTerminal::class);
    for ($index = 0; $index < 3; $index++) {
        $component->set('selectedTableId', $table->id)
            ->set('openingNewTabForTable', $index > 0)
            ->call('addProduct', $ctx['product']->id)
            ->call('deselectOpenTab');
    }

    return [$ctx, $table, $component, Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->orderBy('id')->get()];
}

test('caixa recebe primeira pessoa em dinheiro sem escolher forma da segunda e depois cobra o saldo na maquininha', function () {
    [, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)
        ->assertSee('Receber uma pessoa por vez')
        ->assertSee('Valor que esta pessoa paga agora')
        ->set('tablePaymentAmount', '10.00')
        ->set('tablePaymentMethod', 'cash')
        ->call('receiveCombinedTablePayment')->assertHasNoErrors();

    expect($component->get('closingTableId'))->toBe($table->id)
        ->and($component->get('tablePaymentAmount'))->toBe('14.00')
        ->and($orders->first()->fresh()->is_open_tab)->toBeFalse()
        ->and($orders->last()->fresh()->is_open_tab)->toBeTrue()
        ->and(Payment::where('origin', 'pdv_table')->exists())->toBeFalse();

    $component->set('tablePaymentMethod', 'pix')->call('receiveCombinedTablePayment')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    expect($charge->amount)->toEqual(14);
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 1400,
        'formaPagamento' => 'pix',
    ], 'evt_table_cash_then_pix')->id);
    $component->call('pollCombinedTableCharge')->assertHasNoErrors();

    expect($orders->every(fn ($order) => ! $order->fresh()->is_open_tab))->toBeTrue()
        ->and(Payment::where('origin', 'pdv_tab')->whereIn('order_id', $orders->pluck('id'))->sum('amount'))->toEqual(24);
});

test('mesa permite Pix manual e débito manual sem enviar cobrança e respeita dados obrigatórios do cartão', function () {
    [$ctx, $table, $component, $orders] = combinedTableContext();
    $ctx['company']->update(['pdv_card_details_mode' => 'full']);
    $component->call('proceedToCloseTableTabs', $table->id)
        ->set('tablePaymentAmount', '10')
        ->set('tablePaymentMethod', 'pix')
        ->set('tablePaymentChannel', 'manual')
        ->call('receiveCombinedTablePayment')->assertHasNoErrors()
        ->assertSet('tablePaymentAmount', '14.00')
        ->set('tablePaymentMethod', 'debit')
        ->call('receiveCombinedTablePayment')->assertHasErrors('order');

    expect(Payment::where('payment_gateway', 'card_machine')->exists())->toBeFalse();
    $component->set('cardDetails.brand', 'visa')->set('cardDetails.nsu', 'NSU-TEST')
        ->call('receiveCombinedTablePayment')->assertSet('step', 'catalog');
    expect($orders->every(fn ($order) => ! $order->fresh()->is_open_tab))->toBeTrue()
        ->and(Payment::where('payment_gateway', 'card_machine')->where('card_type', 'debit')->sum('amount'))->toEqual(14)
        ->and(Payment::where('payment_gateway', 'pix_manual')->sum('amount'))->toEqual(10);
    Http::assertNothingSent();
});

test('taxa da mesa não é recalculada quando a primeira pessoa quita uma comanda inteira', function () {
    [$ctx, $table, , $orders] = combinedTableContext();
    $session = \App\Models\PdvCashSession::withoutGlobalScopes()->where('company_id', $ctx['company']->id)->firstOrFail();
    $service = app(\App\Services\Pdv\TableTerminalChargeService::class);

    $service->receiveCash($table->id, $ctx['company']->id, $ctx['branch']->id, 10, $session, $ctx['admin'], 2, 0);
    expect($orders->first()->fresh()->is_open_tab)->toBeFalse()
        ->and($orders->sum(fn ($order) => $order->fresh()->service_fee))->toEqual(2);

    $service->receiveCash($table->id, $ctx['company']->id, $ctx['branch']->id, 16, $session, $ctx['admin'], 2, 0);
    expect($orders->sum(fn ($order) => $order->fresh()->service_fee))->toEqual(2)
        ->and($orders->sum(fn ($order) => $order->fresh()->total))->toEqual(26)
        ->and($orders->every(fn ($order) => ! $order->fresh()->is_open_tab))->toBeTrue();
});

test('primeira cobrança integrada parcial deixa saldo aberto para outra pessoa pagar depois em dinheiro', function () {
    [, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)
        ->set('tablePaymentAmount', '10.00')
        ->call('receiveCombinedTablePayment')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    expect($charge->amount)->toEqual(10);

    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 1000,
        'formaPagamento' => 'credito',
    ], 'evt_table_credit_then_cash')->id);
    $component->call('pollCombinedTableCharge')->assertHasNoErrors();
    expect($component->get('closingTableId'))->toBe($table->id)
        ->and($component->get('tablePaymentAmount'))->toBe('14.00');

    $component->set('tablePaymentMethod', 'cash')->call('receiveCombinedTablePayment')->assertHasNoErrors();
    expect($orders->every(fn ($order) => ! $order->fresh()->is_open_tab))->toBeTrue()
        ->and(Payment::where('origin', 'pdv_tab')->whereIn('order_id', $orders->pluck('id'))->sum('amount'))->toEqual(24);
});

test('nova ocupação da mesma mesa começa sem pagamentos da ocupação anterior', function () {
    [$ctx, $table, $component] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)
        ->set('tablePaymentMethod', 'cash')
        ->call('receiveCombinedTablePayment')->assertHasNoErrors();

    $component->set('selectedTableId', $table->id)
        ->call('addProduct', $ctx['product']->id)
        ->call('deselectOpenTab')
        ->call('proceedToCloseTableTabs', $table->id)
        ->assertHasNoErrors()
        ->assertSee('Já recebido: R$ 0,00');

    expect($component->get('tablePaymentAmount'))->toBe('8.00');
});

test('estorno de primeira cobrança parcial restaura saldo e mantém a mesa aberta', function () {
    [$ctx, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)
        ->set('tablePaymentAmount', '10.00')
        ->call('receiveCombinedTablePayment')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 1000,
        'formaPagamento' => 'credito',
    ], 'evt_table_partial_before_refund')->id);

    Queue::fake();
    $refund = app(RefundService::class)->initiateRefund($orders->first(), $charge->fresh(), 10, 'admin', $ctx['admin']->id);
    app(RefundService::class)->markSucceeded($refund, ['external_status' => 'estornado']);

    expect($orders->first()->fresh()->is_open_tab)->toBeTrue()
        ->and($orders->first()->fresh()->status)->toBe('pending')
        ->and($orders->sum(fn ($order) => $order->fresh()->tabBalance()))->toEqual(24)
        ->and(Payment::where('origin', 'pdv_tab')->where('status', 'refunded')->count())->toBe(2);
});

test('uma cobrança integrada quita três comandas e distribui o recebimento uma vez', function () {
    [$ctx, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)
        ->call('startCombinedTableCharge')->assertHasNoErrors();

    $charge = Payment::where('origin', 'pdv_table')->sole();
    expect($charge->status)->toBe('pending')
        ->and($charge->amount)->toEqual(24)
        ->and($orders->every(fn ($order) => $order->fresh()->is_open_tab))->toBeTrue()
        ->and(DB::table('pdv_table_charge_allocations')->where('charge_payment_id', $charge->id)->count())->toBe(3);

    $event = pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 2400,
        'formaPagamento' => 'credito',
        'autorizacao' => ['numeroTransacao' => 'NSU-MESA-1', 'codigo' => 'AUTH-1'],
    ], 'evt_combined_table_approved');
    ProcessCardTerminalEvent::dispatchSync($event->id);
    ProcessCardTerminalEvent::dispatchSync($event->id);
    $component->call('pollCombinedTableCharge')->assertHasNoErrors();

    expect($charge->fresh()->status)->toBe('allocated')
        ->and($orders->every(fn ($order) => ! $order->fresh()->is_open_tab && $order->fresh()->status === 'paid'))->toBeTrue()
        ->and(Payment::where('origin', 'pdv_tab')->whereIn('order_id', $orders->pluck('id'))->where('status', 'paid')->count())->toBe(3)
        ->and(Payment::where('origin', 'pdv_tab')->whereIn('order_id', $orders->pluck('id'))->sum('amount'))->toEqual(24);
});

test('recusa da cobrança conjunta mantém as comandas abertas e permite nova tentativa', function () {
    [, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)->call('startCombinedTableCharge')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.recusado', [
        'referencia' => $charge->terminal_charge_id, 'documentoCliente' => PDV_CT_DOC,
    ], 'evt_combined_table_declined')->id);

    $component->call('pollCombinedTableCharge')->assertHasErrors(['order'])
        ->call('startCombinedTableCharge')->assertHasNoErrors();

    expect($charge->fresh()->status)->toBe('failed')
        ->and(Payment::where('origin', 'pdv_table')->count())->toBe(2)
        ->and($orders->every(fn ($order) => $order->fresh()->is_open_tab))->toBeTrue();
});

test('valor divergente segura todas as comandas sem distribuir dinheiro', function () {
    [, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)->call('startCombinedTableCharge')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 2300,
        'formaPagamento' => 'credito',
    ], 'evt_combined_table_mismatch')->id);

    expect($charge->fresh()->status)->toBe('review')
        ->and($orders->every(fn ($order) => $order->fresh()->is_open_tab && $order->fresh()->tabPendingAmount() > 0))->toBeTrue()
        ->and(Payment::where('origin', 'pdv_tab')->exists())->toBeFalse();
});

test('gerente concilia cobrança conjunta sem retorno e fecha as três comandas', function () {
    [$ctx, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)->call('startCombinedTableCharge')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();

    app(CardChargeReconciler::class)->reconcile($charge, $ctx['admin']->id, 'NSU-MANUAL', 'AUTH', 'credit');

    expect($charge->fresh()->status)->toBe('allocated')
        ->and($orders->every(fn ($order) => ! $order->fresh()->is_open_tab))->toBeTrue()
        ->and(Payment::where('origin', 'pdv_tab')->whereIn('order_id', $orders->pluck('id'))->count())->toBe(3);
});

test('gerente descarta cobrança conjunta não paga sem cancelar comandas', function () {
    [$ctx, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)->call('startCombinedTableCharge')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();

    app(CardChargeReconciler::class)->discard($charge, $ctx['admin']->id);

    expect($charge->fresh()->status)->toBe('failed')
        ->and($orders->every(fn ($order) => $order->fresh()->is_open_tab))->toBeTrue();
});

test('aprovação tardia após descarte exige revisão e não duplica recebimentos', function () {
    [$ctx, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)->call('startCombinedTableCharge')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    app(CardChargeReconciler::class)->discard($charge, $ctx['admin']->id);
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 2400,
    ], 'evt_combined_table_late')->id);

    expect($charge->fresh()->status)->toBe('review')
        ->and($orders->every(fn ($order) => $order->fresh()->is_open_tab && $order->fresh()->tabPendingAmount() > 0))->toBeTrue()
        ->and(Payment::where('origin', 'pdv_tab')->exists())->toBeFalse();
});

test('estorno integral da cobrança conjunta alcança as três comandas uma só vez', function () {
    [$ctx, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)->call('startCombinedTableCharge')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 2400,
    ], 'evt_combined_table_before_refund')->id);

    Queue::fake();
    $refund = app(RefundService::class)->initiateRefund($orders->first(), $charge->fresh(), 24, 'admin', $ctx['admin']->id);
    app(RefundService::class)->markSucceeded($refund, ['external_status' => 'estornado']);
    app(RefundService::class)->markSucceeded($refund, ['external_status' => 'estornado']);

    expect($refund->fresh()->status)->toBe('succeeded')
        ->and($charge->fresh()->status)->toBe('refunded')
        ->and($orders->every(fn ($order) => $order->fresh()->status === 'refunded'))->toBeTrue()
        ->and(Payment::where('origin', 'pdv_tab')->whereIn('order_id', $orders->pluck('id'))->where('status', 'refunded')->count())->toBe(3);
});

test('comanda já quitada fecha junto sem gerar segundo recebimento', function () {
    [$ctx, $table, $component, $orders] = combinedTableContext();
    $session = \App\Models\PdvCashSession::withoutGlobalScopes()->where('user_id', $ctx['admin']->id)->whereNull('closed_at')->firstOrFail();
    app(TabPaymentService::class)->receiveManual($orders->first(), 'cash', 8, 8, null, $session, $ctx['admin']);
    $component->call('proceedToCloseTableTabs', $table->id)->call('startCombinedTableCharge')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    expect($charge->amount)->toEqual(16);

    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 1600,
    ], 'evt_combined_table_one_paid')->id);

    expect($orders->every(fn ($order) => ! $order->fresh()->is_open_tab))->toBeTrue()
        ->and($orders->first()->payments()->where('status', 'paid')->count())->toBe(1)
        ->and(Payment::where('origin', 'pdv_tab')->whereIn('order_id', $orders->pluck('id'))->sum('amount'))->toEqual(24);

    Queue::fake();
    $refund = app(RefundService::class)->initiateRefund($orders->first(), $charge->fresh(), 16, 'admin', $ctx['admin']->id);
    app(RefundService::class)->markSucceeded($refund, ['external_status' => 'estornado']);
    expect($refund->fresh()->status)->toBe('succeeded')
        ->and($orders->first()->payments()->where('status', 'paid')->count())->toBe(1);
});

test('gerente libera mesa após registrar devolução externa de valor divergente', function () {
    [, $table, $component, $orders] = combinedTableContext();
    $component->call('proceedToCloseTableTabs', $table->id)->call('startCombinedTableCharge')->assertHasNoErrors();
    $charge = Payment::where('origin', 'pdv_table')->sole();
    ProcessCardTerminalEvent::dispatchSync(pdvWebhookEvent('pagamento.aprovado', [
        'referencia' => $charge->terminal_charge_id,
        'documentoCliente' => PDV_CT_DOC,
        'valorCentavos' => 2300,
    ], 'evt_combined_table_review_release')->id);

    Livewire::test(CardChargeReconciliation::class)
        ->call('markTableChargeRefundedOutside', $charge->id)
        ->assertHasNoErrors();

    expect($charge->fresh()->status)->toBe('failed')
        ->and($orders->every(fn ($order) => $order->fresh()->tabPendingAmount() === 0.0))->toBeTrue();
});
