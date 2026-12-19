<?php

use App\Models\AcquirerFeeRule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\FinancePaymentPosting;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use App\Services\Finance\PaymentReceivableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('finance.enabled', true);
    config()->set('finance.company_ids', []);
    config()->set('payments.vindi_pix_rate', 0.0085);
    config()->set('plans.essencial.fee_percentage', 0.01);
    Cache::flush();
});

function f2World(bool $module = true): array
{
    $company = Company::create([
        'name' => 'F2 '.uniqid(), 'slug' => 'f2-'.uniqid(), 'order_prefix' => 'F2X', 'email' => 'f2@teste.com',
        'plan' => 'essencial', 'active' => true, 'status' => 'ACTIVE', 'finance_module_enabled' => $module,
    ]);
    app()->instance('current.company', $company);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua 1', 'city' => 'SP', 'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59']);

    return compact('company', 'branch');
}

function f2Order(array $w, array $attributes = []): Order
{
    return Order::withoutGlobalScopes()->create(array_merge([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'subtotal' => 100.00, 'total' => 110.00,
        'delivery_fee' => 10.00, 'discount' => 0, 'fee' => 0, 'net_value' => 0, 'status' => 'paid',
        'payment_method' => 'pix', 'order_type' => 'delivery', 'order_number' => 'F2X-'.random_int(100000, 999999),
    ], $attributes));
}

function f2Pay(Order $order, array $attributes = []): Payment
{
    return Payment::create(array_merge([
        'order_id' => $order->id, 'payment_gateway' => 'vindi', 'vindi_transaction_token' => 'tok'.uniqid(),
        'amount' => 110.00, 'platform_fee' => 1.00, 'company_net_amount' => 108.00,
        'status' => 'paid', 'paid_at' => now(), 'payment_token' => hash('sha256', uniqid()),
    ], $attributes));
}

function f2Daily(Company $company)
{
    return FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'daily_receivable')->orderBy('id')->get();
}

it('pix online pago gera receita e recebível na conta Vindi com taxa e data previstas', function () {
    $w = f2World();
    f2Pay(f2Order($w));

    $entry = f2Daily($w['company'])->sole();

    expect($entry->direction)->toBe('in')
        ->and($entry->amountCents())->toBe(11000)
        ->and((float) $entry->expected_fee)->toBe(2.00)
        ->and((float) $entry->expected_net)->toBe(108.00)
        ->and($entry->account->system_key)->toBe('vindi')
        ->and($entry->category->system_key)->toBe('sales.chat')
        ->and($entry->branch_id)->toBe($w['branch']->id)
        ->and($entry->competence_date->toDateString())->toBe(now()->toDateString())
        ->and($entry->due_date->toDateString())->toBe(now()->addDays((int) config('payments.release_days.pix', 1))->toDateString());
});

it('webhook repetido não duplica: mesmo pagamento salvo 2x e serviço 2x lançam uma vez', function () {
    $w = f2World();
    $payment = f2Pay(f2Order($w));

    $payment->update(['status' => 'paid']);
    $payment->update(['webhook_payload' => ['x' => 1]]);
    app(PaymentReceivableService::class)->post($payment->fresh());
    app(PaymentReceivableService::class)->post($payment->fresh());

    expect(f2Daily($w['company']))->toHaveCount(1)
        ->and(f2Daily($w['company'])->first()->amountCents())->toBe(11000)
        ->and(FinancePaymentPosting::withoutGlobalScopes()->count())->toBe(1);
});

it('dois pagamentos do mesmo dia, meio e canal somam no mesmo agregado', function () {
    $w = f2World();
    f2Pay(f2Order($w));
    f2Pay(f2Order($w), ['amount' => 50.00, 'platform_fee' => 0.5, 'company_net_amount' => 49.0]);

    $entry = f2Daily($w['company'])->sole();

    expect($entry->amountCents())->toBe(16000)->and((float) $entry->expected_fee)->toBe(3.00);
});

it('canal diferente cai em outro agregado e outra categoria', function () {
    $w = f2World();
    f2Pay(f2Order($w));
    f2Pay(f2Order($w, ['channel' => 'totem', 'order_type' => 'pickup']));

    $keys = f2Daily($w['company'])->map(fn ($e) => $e->category->system_key)->sort()->values()->all();

    expect($keys)->toBe(['sales.chat', 'sales.totem']);
});

it('empresa sem o módulo não grava nada', function () {
    $w = f2World(false);
    f2Pay(f2Order($w));

    expect(FinanceEntry::withoutGlobalScopes()->count())->toBe(0)->and(FinancePaymentPosting::withoutGlobalScopes()->count())->toBe(0);
});

it('pagamento pendente ou consumo de funcionário não geram recebível', function () {
    $w = f2World();
    f2Pay(f2Order($w), ['status' => 'pending', 'paid_at' => null]);
    f2Pay(f2Order($w), ['payment_gateway' => 'staff_account', 'vindi_transaction_token' => null]);

    expect(FinanceEntry::withoutGlobalScopes()->where('source_type', 'daily_receivable')->count())->toBe(0);
});

it('pendente que vira pago lança na confirmação', function () {
    $w = f2World();
    $payment = f2Pay(f2Order($w), ['status' => 'pending', 'paid_at' => null]);
    expect(f2Daily($w['company']))->toHaveCount(0);

    $payment->update(['status' => 'paid', 'paid_at' => now()]);

    expect(f2Daily($w['company']))->toHaveCount(1);
});

it('dinheiro do PDV entra no caixa da filial e já nasce baixado', function () {
    $w = f2World();
    f2Pay(f2Order($w, ['order_type' => 'pdv']), ['payment_gateway' => 'cash', 'vindi_transaction_token' => null, 'amount' => 40.00, 'company_net_amount' => null, 'platform_fee' => null]);

    $entry = f2Daily($w['company'])->sole();
    $cash = FinanceAccount::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('system_key', 'cash:'.$w['branch']->id)->sole();

    expect($entry->status)->toBe('settled')
        ->and($entry->category->system_key)->toBe('sales.pdv')
        ->and(app(FinanceLedger::class)->balance($cash))->toBe(4000);
});

it('maquininha sem regra de taxa fica sem taxa, crédito em 30 dias e marcada para cadastrar a regra', function () {
    $w = f2World();
    f2Pay(f2Order($w, ['order_type' => 'pdv', 'payment_method' => 'card']), [
        'payment_gateway' => 'card_machine', 'vindi_transaction_token' => null, 'amount' => 100.00, 'company_net_amount' => null,
        'platform_fee' => null, 'card_type' => 'credit', 'card_brand' => 'Visa', 'installments' => 1,
    ]);

    $entry = f2Daily($w['company'])->sole();

    expect($entry->account->type)->toBe('acquirer')
        ->and((float) $entry->expected_fee)->toBe(0.0)
        ->and($entry->due_date->toDateString())->toBe(now()->addDays(30)->toDateString())
        ->and($entry->meta['fee_rule_missing'])->toBeTrue();
});

it('maquininha com regra aplica percentual, tarifa fixa e prazo da bandeira', function () {
    $w = f2World();
    $account = app(FinanceSetupService::class)->acquirerAccount($w['company'], null);
    AcquirerFeeRule::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'account_id' => $account->id, 'method' => 'credit', 'brand' => null, 'fee_rate' => 3.0, 'fee_fixed' => 0.10, 'settlement_days' => 30]);
    AcquirerFeeRule::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'account_id' => $account->id, 'method' => 'credit', 'brand' => 'visa', 'fee_rate' => 2.0, 'fee_fixed' => 0, 'settlement_days' => 2]);

    f2Pay(f2Order($w, ['order_type' => 'pdv', 'payment_method' => 'card']), [
        'payment_gateway' => 'card_machine', 'vindi_transaction_token' => null, 'amount' => 100.00, 'company_net_amount' => null,
        'platform_fee' => null, 'card_type' => 'credit', 'card_brand' => 'Visa',
    ]);
    f2Pay(f2Order($w, ['order_type' => 'pdv', 'payment_method' => 'card']), [
        'payment_gateway' => 'card_machine', 'vindi_transaction_token' => null, 'amount' => 100.00, 'company_net_amount' => null,
        'platform_fee' => null, 'card_type' => 'credit', 'card_brand' => 'Elo',
    ]);

    $byBrand = f2Daily($w['company'])->keyBy(fn ($e) => str_contains($e->source_key, ':visa:') ? 'visa' : 'elo');

    expect((float) $byBrand['visa']->expected_fee)->toBe(2.00)
        ->and($byBrand['visa']->due_date->toDateString())->toBe(now()->addDays(2)->toDateString())
        ->and((float) $byBrand['elo']->expected_fee)->toBe(3.10)
        ->and($byBrand['elo']->meta['fee_rule_missing'] ?? false)->toBeFalse();
});

it('estorno de agregado ainda sem baixa encolhe o título, e o último zera e cancela', function () {
    $w = f2World();
    $a = f2Pay(f2Order($w));
    $b = f2Pay(f2Order($w), ['amount' => 50.00, 'platform_fee' => 0.5, 'company_net_amount' => 49.0]);

    $b->update(['status' => 'refunded']);
    $entry = f2Daily($w['company'])->sole();
    expect($entry->amountCents())->toBe(11000)->and((float) $entry->expected_fee)->toBe(2.00);

    $a->update(['status' => 'refunded']);
    expect(f2Daily($w['company'])->sole()->status)->toBe('cancelled');

    // Estorno repetido não mexe de novo.
    app(PaymentReceivableService::class)->reverse($a->fresh());
    expect(f2Daily($w['company'])->sole()->amountCents())->toBe(0);
});

it('pagamento novo reabre o agregado zerado do mesmo dia', function () {
    $w = f2World();
    $a = f2Pay(f2Order($w));
    $a->update(['status' => 'refunded']);
    f2Pay(f2Order($w), ['amount' => 30.00, 'platform_fee' => 0.3, 'company_net_amount' => 29.5]);

    $entry = f2Daily($w['company'])->sole();

    expect($entry->status)->toBe('open')->and($entry->amountCents())->toBe(3000);
});

it('estorno de dinheiro já baixado gera saída de estorno paga no caixa', function () {
    $w = f2World();
    $payment = f2Pay(f2Order($w, ['order_type' => 'pdv']), ['payment_gateway' => 'cash', 'vindi_transaction_token' => null, 'amount' => 40.00, 'company_net_amount' => null, 'platform_fee' => null]);
    $cash = FinanceAccount::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('system_key', 'cash:'.$w['branch']->id)->sole();

    $payment->update(['status' => 'refunded']);

    $refund = FinanceEntry::withoutGlobalScopes()->where('source_type', 'payment_refund')->sole();
    expect($refund->direction)->toBe('out')->and($refund->status)->toBe('settled')->and($refund->amountCents())->toBe(4000)
        ->and($refund->category->system_key)->toBe('deductions.refunds')
        ->and(app(FinanceLedger::class)->balance($cash))->toBe(0)
        ->and(f2Daily($w['company'])->sole()->amountCents())->toBe(4000);
});

it('estorno de recebível já baixado (Vindi) gera saída de estorno a pagar', function () {
    $w = f2World();
    $payment = f2Pay(f2Order($w));
    $entry = f2Daily($w['company'])->sole();
    app(FinanceLedger::class)->settle($entry, $entry->account, 10800, now(), ['fee' => 200]);

    $payment->update(['status' => 'refunded']);

    $refund = FinanceEntry::withoutGlobalScopes()->where('source_type', 'payment_refund')->sole();
    expect($refund->status)->toBe('open')->and($refund->amountCents())->toBe(11000);
});

it('isolamento: pagamento de uma empresa não toca contas nem agregados de outra', function () {
    $a = f2World();
    $b = f2World();
    f2Pay(f2Order($a));
    f2Pay(f2Order($b));

    $accountOwner = fn (Company $c) => FinanceAccount::withoutGlobalScopes()->whereKey(f2Daily($c)->first()->account_id)->value('company_id');

    expect(f2Daily($a['company']))->toHaveCount(1)->and(f2Daily($b['company']))->toHaveCount(1)
        ->and($accountOwner($a['company']))->toBe($a['company']->id)
        ->and($accountOwner($b['company']))->toBe($b['company']->id);
});

it('falha no financeiro nunca derruba a gravação do pagamento', function () {
    $w = f2World();
    app()->bind(PaymentReceivableService::class, fn () => throw new RuntimeException('boom'));

    $payment = f2Pay(f2Order($w));

    expect($payment->fresh()->status)->toBe('paid');
});

it('ficha comercial do super admin conhece o módulo Financeiro sem quebrar', function () {
    $w = f2World(false);
    $super = \App\Models\User::factory()->create(['is_super_admin' => true]);

    $this->actingAs($super)->get(route('superadmin.companies.show', $w['company']))->assertOk();
});

it('crédito parcelado recebido por mês vira uma parcela por mês, com taxa rateada e estorno em todas', function () {
    $w = f2World();
    $acquirer = app(FinanceSetupService::class)->acquirerAccount($w['company'], null);
    AcquirerFeeRule::create([
        'company_id' => $w['company']->id, 'account_id' => $acquirer->id, 'method' => 'credit',
        'installments_from' => 2, 'installments_to' => 12, 'fee_rate' => 5, 'settlement_days' => 30, 'monthly_installments' => true,
    ]);

    $payment = f2Pay(f2Order($w, ['payment_method' => 'credit_card']), [
        'payment_gateway' => 'card_machine', 'card_type' => 'credit', 'card_brand' => 'Visa', 'installments' => 3,
        'amount' => 100.00, 'platform_fee' => 0, 'company_net_amount' => 100.00,
    ]);

    $entries = f2Daily($w['company']);
    expect($entries)->toHaveCount(3)
        ->and($entries->sum(fn ($e) => $e->amountCents()))->toBe(10000)
        ->and($entries->sum(fn ($e) => (int) round($e->expected_fee * 100)))->toBe(500)
        ->and($entries->pluck('due_date')->map->toDateString()->all())->toBe([
            now()->addDays(30)->toDateString(),
            now()->addDays(30)->addMonthsNoOverflow(1)->toDateString(),
            now()->addDays(30)->addMonthsNoOverflow(2)->toDateString(),
        ])
        ->and($entries->pluck('amount')->map(fn ($v) => (float) $v)->all())->toBe([33.34, 33.33, 33.33]);

    // Repetir o lançamento não soma de novo.
    app(PaymentReceivableService::class)->post($payment);
    expect(f2Daily($w['company']))->toHaveCount(3)
        ->and(FinancePaymentPosting::withoutGlobalScopes()->where('payment_id', $payment->id)->count())->toBe(3);

    app(PaymentReceivableService::class)->reverse($payment);
    expect(f2Daily($w['company'])->every(fn ($e) => $e->status === FinanceEntry::STATUS_CANCELLED || $e->amountCents() === 0))->toBeTrue();
});

it('finance:backfill lança pagamentos antigos uma vez só e o dry-run não grava', function () {
    $w = f2World(false);
    $order = f2Order($w);
    f2Pay($order, ['paid_at' => now()->subMonths(2)]);
    f2Pay(f2Order($w), ['paid_at' => now()->subMonths(20)]); // fora da janela de 13 meses
    $w['company']->update(['finance_module_enabled' => true]);
    Cache::flush();

    $this->artisan('finance:backfill', ['company' => $w['company']->id, '--dry-run' => true])->assertSuccessful();
    expect(FinancePaymentPosting::withoutGlobalScopes()->count())->toBe(0);

    $this->artisan('finance:backfill', ['company' => $w['company']->id])->assertSuccessful();
    $this->artisan('finance:backfill', ['company' => $w['company']->id])->assertSuccessful();

    expect(FinancePaymentPosting::withoutGlobalScopes()->count())->toBe(1)
        ->and(f2Daily($w['company']))->toHaveCount(1)
        ->and(f2Daily($w['company'])->first()->amountCents())->toBe(11000);
});

it('concilia faturamento dos canais com a DRE antes e depois da baixa', function () {
    $world = f2World();
    $company = $world['company'];
    $branch = $world['branch']->id;
    f2Pay(f2Order($world));
    $service = app(\App\Services\Finance\ChannelProfitabilityService::class);
    expect($service->build($company, today(), today(), $branch, 'cash')['rows'])->toBeEmpty();
    $entry = f2Daily($company)->sole();
    app(FinanceLedger::class)->settle($entry, $entry->account, 11000, now(), ['fee' => 200]);
    foreach (['cash', 'accrual'] as $basis) {
        $report = $service->build($company, today(), today(), $branch, $basis);
        $dre = app(\App\Services\Finance\FinanceReportService::class)->dre($company, \Illuminate\Support\Carbon::today(), \Illuminate\Support\Carbon::today(), $basis, $branch);
        expect($report['totals']['gross_cents'])->toBe(11000)
            ->toBe(collect($dre['sections'])->firstWhere('key', 'gross_revenue')['total'])
            ->and($report['totals']['fees_cents'])->toBe(200);
    }
});
