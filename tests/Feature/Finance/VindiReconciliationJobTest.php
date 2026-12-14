<?php

use App\Jobs\VindiReconciliationJob;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyTransaction;
use App\Models\FinancePaymentPosting;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Finance\FinanceSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('finance.enabled', true);
    config()->set('finance.company_ids', []);
});

function r6World(bool $module = true): array
{
    $company = Company::create([
        'name' => 'R6 '.uniqid(), 'slug' => 'r6-'.uniqid(), 'order_prefix' => 'R6X', 'email' => 'r6@teste.com',
        'plan' => 'essencial', 'active' => true, 'status' => 'ACTIVE', 'finance_module_enabled' => $module,
    ]);
    app()->instance('current.company', $company);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua 1', 'city' => 'SP', 'active' => true]);
    if ($module) {
        app(FinanceSetupService::class)->ensure($company);
        // Ativado há 5 dias: pagamentos de ontem já são de responsabilidade do listener.
        \App\Models\FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->update(['created_at' => now()->subDays(5)]);
    }

    return compact('company', 'branch');
}

function r6Payment(array $w, bool $withTransaction, bool $withPosting, ?string $paidAt = null): Payment
{
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'subtotal' => 50, 'total' => 50, 'delivery_fee' => 0, 'discount' => 0,
        'fee' => 0, 'net_value' => 0, 'status' => 'paid', 'payment_method' => 'pix', 'order_type' => 'delivery', 'order_number' => 'R6-'.random_int(100000, 999999),
    ]);
    $payment = Payment::create([
        'order_id' => $order->id, 'payment_gateway' => 'vindi', 'vindi_transaction_token' => 'tok-'.uniqid(), 'amount' => 50, 'status' => 'paid',
        'paid_at' => $paidAt ?? now()->subDay(), 'payment_token' => hash('sha256', uniqid()),
    ]);

    FinancePaymentPosting::withoutGlobalScopes()->where('payment_id', $payment->id)->delete();
    CompanyTransaction::withoutGlobalScopes()->where('payment_id', $payment->id)->delete();

    if ($withTransaction) {
        CompanyTransaction::withoutGlobalScopes()->create([
            'company_id' => $w['company']->id, 'order_id' => $order->id, 'payment_id' => $payment->id, 'type' => 'pix', 'status' => 'confirmed',
            'value' => 50, 'net_value' => 49, 'payment_date' => now()->toDateString(), 'release_date' => now()->addDay()->toDateString(),
        ]);
    }

    if ($withPosting) {
        $entry = \App\Models\FinanceEntry::withoutGlobalScopes()->create([
            'company_id' => $w['company']->id, 'direction' => 'in', 'description' => 'Vendas', 'amount' => 50, 'competence_date' => now()->toDateString(),
            'due_date' => now()->toDateString(), 'status' => 'open', 'source_type' => 'daily_receivable', 'source_key' => 'k'.uniqid(),
        ]);
        FinancePaymentPosting::withoutGlobalScopes()->create([
            'company_id' => $w['company']->id, 'ref' => "payment:{$payment->id}", 'payment_id' => $payment->id, 'order_id' => $order->id,
            'entry_id' => $entry->id, 'gross' => 50, 'fee' => 0,
        ]);
    }

    return $payment;
}

/** @return list<string> mensagens enviadas ao canal discord */
function r6RunJob(): array
{
    $sent = [];
    $discord = Mockery::mock();
    $discord->shouldReceive('critical')->andReturnUsing(function ($message) use (&$sent) {
        $sent[] = $message;
    });
    $payments = Mockery::mock();
    $payments->shouldReceive('info');
    Log::shouldReceive('channel')->with('discord')->andReturn($discord);
    Log::shouldReceive('channel')->with('payments')->andReturn($payments);

    (new VindiReconciliationJob)->handle();

    return $sent;
}

it('R6: pagamento com transação e recebível não gera alerta', function () {
    $w = r6World();
    r6Payment($w, withTransaction: true, withPosting: true);

    expect(r6RunJob())->toBe([]);
});

it('R6: pagamento pago sem recebível dispara alerta no Discord (empresa com módulo)', function () {
    $w = r6World();
    r6Payment($w, withTransaction: true, withPosting: false);

    $sent = r6RunJob();

    expect($sent)->toHaveCount(1)->and($sent[0])->toContain('sem recebível');
});

it('R6: pagamento pago sem CompanyTransaction dispara alerta, com ou sem módulo', function () {
    $w = r6World(module: false);
    r6Payment($w, withTransaction: false, withPosting: false);

    $sent = r6RunJob();

    expect($sent)->toHaveCount(1)->and($sent[0])->toContain('CompanyTransaction');
});

it('R6: empresa sem módulo não é cobrada por recebível', function () {
    $w = r6World(module: false);
    r6Payment($w, withTransaction: true, withPosting: false);

    expect(r6RunJob())->toBe([]);
});

it('R6: pagamento anterior à ativação do financeiro é do backfill e não alerta', function () {
    $w = r6World();
    r6Payment($w, withTransaction: true, withPosting: false, paidAt: now()->subDays(3)->toDateTimeString());
    \App\Models\FinanceAccount::withoutGlobalScopes()->where('company_id', $w['company']->id)->update(['created_at' => now()->subHour()]);

    expect(r6RunJob())->toBe([]);
});

it('R6: pagamento fora da janela de 7 dias é ignorado', function () {
    $w = r6World();
    r6Payment($w, withTransaction: false, withPosting: false, paidAt: now()->subDays(20)->toDateTimeString());

    expect(r6RunJob())->toBe([]);
});
