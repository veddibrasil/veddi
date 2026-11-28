<?php

use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Livewire\Admin\Pdv\CardChargeReconciliation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PdvAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** Cobrança da maquininha pendente (sem retorno) de uma empresa, com pedido aguardando pagamento. */
function reconcileCharge(string $slug, float $amount = 40.0): array
{
    $company = Company::create([
        'name' => "Empresa {$slug}", 'slug' => $slug.'-'.uniqid(), 'order_prefix' => strtoupper(substr($slug, 0, 3)),
        'active' => true, 'status' => 'ACTIVE', 'plan' => 'essencial', 'card_terminal_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cliente', 'phone' => '11999999999']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
        'subtotal' => $amount, 'total' => $amount, 'status' => 'awaiting_payment', 'payment_method' => 'credit_card',
        'order_type' => 'pdv', 'fee' => 0,
    ]);
    $payment = Payment::create([
        'order_id' => $order->id, 'payment_gateway' => 'connecttef', 'amount' => $amount, 'status' => 'pending',
        'payment_token' => Str::random(20), 'integration_type' => 'integrated', 'terminal_charge_id' => (string) Str::uuid(),
        'terminal_status' => 'sent', 'terminal_requested_at' => now()->subMinutes(15),
    ]);

    return compact('company', 'order', 'payment');
}

function reconcileAdmin(Company $company): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => 'company_admin']);

    return $user;
}

test('gerente concilia com NSU: cobrança paga, pedido fecha, auditoria e eventos', function () {
    Event::fake([OrderStatusUpdated::class, NewOrderPlaced::class]);
    $sale = reconcileCharge('conc');
    app()->instance('current.company', $sale['company']);
    $admin = reconcileAdmin($sale['company']);

    Livewire::actingAs($admin)
        ->test(CardChargeReconciliation::class)
        ->set('forms.'.$sale['payment']->id.'.nsu', 'NSU-777')
        ->set('forms.'.$sale['payment']->id.'.card_type', 'debit')
        ->call('reconcile', $sale['payment']->id)
        ->assertHasNoErrors();

    $payment = $sale['payment']->refresh();
    expect($payment->status)->toBe('paid');
    expect($payment->acquirer_transaction_id)->toBe('NSU-777');
    expect($payment->card_type)->toBe('debit');
    expect($payment->terminal_status)->toBe('needs_review');
    expect($sale['order']->refresh()->status)->toBe('paid');

    expect(PdvAuditLog::withoutGlobalScopes()->where('action', 'card_charge_reconciled')->count())->toBe(1);
    Event::assertDispatched(OrderStatusUpdated::class);
    Event::assertDispatched(NewOrderPlaced::class);
});

test('conciliação sem NSU mostra erro e não altera a cobrança', function () {
    $sale = reconcileCharge('semnsu');
    app()->instance('current.company', $sale['company']);

    Livewire::actingAs(reconcileAdmin($sale['company']))
        ->test(CardChargeReconciliation::class)
        ->set('forms.'.$sale['payment']->id.'.nsu', '  ')
        ->call('reconcile', $sale['payment']->id)
        ->assertHasErrors(['charge-'.$sale['payment']->id]);

    expect($sale['payment']->refresh()->status)->toBe('pending');
    expect($sale['order']->refresh()->status)->toBe('awaiting_payment');
});

test('descartar cobrança não cobrada cancela o pedido parado aguardando pagamento', function () {
    $sale = reconcileCharge('desc');
    app()->instance('current.company', $sale['company']);

    Livewire::actingAs(reconcileAdmin($sale['company']))
        ->test(CardChargeReconciliation::class)
        ->call('discard', $sale['payment']->id);

    expect($sale['payment']->refresh()->status)->toBe('failed');
    expect($sale['payment']->terminal_status)->toBe('cancelled');

    $order = $sale['order']->refresh();
    expect($order->status)->toBe('cancelled');
    expect($order->cancellation_reason)->toContain('descartada');
    expect(PdvAuditLog::withoutGlobalScopes()->where('action', 'card_charge_discarded')->first()->metadata['order_cancelled'])->toBeTrue();
});

test('descartar uma parte não cancela o pedido que tem outra parte paga', function () {
    $sale = reconcileCharge('descparte');
    app()->instance('current.company', $sale['company']);
    Payment::create([
        'order_id' => $sale['order']->id, 'payment_gateway' => 'cash', 'amount' => 10, 'status' => 'paid',
        'payment_token' => Str::random(20),
    ]);

    Livewire::actingAs(reconcileAdmin($sale['company']))
        ->test(CardChargeReconciliation::class)
        ->call('discard', $sale['payment']->id);

    expect($sale['order']->refresh()->status)->toBe('awaiting_payment');
});

test('tipo do cartão já vem marcado com o que foi pedido à maquininha', function () {
    $sale = reconcileCharge('tipo');
    $sale['payment']->update(['card_type' => 'debit']);
    app()->instance('current.company', $sale['company']);

    Livewire::actingAs(reconcileAdmin($sale['company']))
        ->test(CardChargeReconciliation::class)
        ->assertSet('forms.'.$sale['payment']->id.'.card_type', 'debit');
});

test('aprovada depois do cancelamento aparece para o gerente e sai da lista ao resolver', function () {
    $sale = reconcileCharge('aprovcanc');
    $sale['order']->update(['status' => 'cancelled']);
    $sale['payment']->update(['status' => 'paid', 'paid_at' => now(), 'terminal_status' => 'needs_review']);
    app()->instance('current.company', $sale['company']);

    $component = Livewire::actingAs(reconcileAdmin($sale['company']))
        ->test(CardChargeReconciliation::class)
        ->assertSee('Aprovadas depois do cancelamento')
        ->assertSee($sale['order']->order_number);

    $component->call('markReviewed', $sale['payment']->id)->assertDontSee('Aprovadas depois do cancelamento');

    expect($sale['payment']->refresh()->terminal_status)->toBe('reviewed');
    expect(PdvAuditLog::withoutGlobalScopes()->where('action', 'card_charge_reviewed')->count())->toBe(1);
});

test('usuário sem permissão de conciliação não abre a tela', function () {
    $sale = reconcileCharge('sempermissao');
    app()->instance('current.company', $sale['company']);

    $user = User::factory()->create();
    $user->companies()->attach($sale['company']->id, ['role' => 'branch_manager']);

    Livewire::actingAs($user)->test(CardChargeReconciliation::class)->assertStatus(403);
});

test('conciliação de cobrança de outra empresa não é encontrada', function () {
    $mine = reconcileCharge('minha');
    $other = reconcileCharge('outra');
    app()->instance('current.company', $mine['company']);

    expect(fn () => Livewire::actingAs(reconcileAdmin($mine['company']))
        ->test(CardChargeReconciliation::class)
        ->call('reconcile', $other['payment']->id))
        ->toThrow(ModelNotFoundException::class);

    expect($other['payment']->refresh()->status)->toBe('pending');
});
