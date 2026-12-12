<?php

use App\Exceptions\Finance\FinanceException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceEntry;
use App\Models\FinancePeriodClose;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function financeCompany(bool $enabled = true): Company
{
    config(['finance.enabled' => true, 'finance.company_ids' => []]);

    $company = Company::create([
        'name' => 'Fin '.uniqid(), 'slug' => 'fin-'.uniqid(), 'order_prefix' => 'FIN',
        'active' => true, 'plan' => 'pro', 'finance_module_enabled' => $enabled,
    ]);
    Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);

    return $company;
}

function bankAccount(Company $company, string $opening = '0'): FinanceAccount
{
    return FinanceAccount::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'type' => 'bank', 'name' => 'Banco '.uniqid(), 'opening_balance' => $opening, 'active' => true,
    ]);
}

function payable(FinanceLedger $ledger, Company $company, int $cents, array $extra = []): FinanceEntry
{
    return $ledger->createEntry($company, $extra + [
        'direction' => 'out', 'description' => 'Aluguel', 'amount' => $cents,
        'competence_date' => '2026-12-05', 'due_date' => '2026-12-05',
    ]);
}

it('baixa parcial e total muda status e saldo', function () {
    $company = financeCompany();
    $account = bankAccount($company, '1000.00');
    $ledger = app(FinanceLedger::class);
    $entry = payable($ledger, $company, 30000);

    $ledger->settle($entry, $account, 10000, '2026-12-06');
    expect($entry->fresh()->status)->toBe('partial')->and($ledger->balance($account))->toBe(90000);

    $ledger->settle($entry, $account, 20000, '2026-12-07', ['interest' => 500, 'discount' => 200]);
    expect($entry->fresh()->status)->toBe('settled')
        ->and($entry->fresh()->openCents())->toBe(0)
        ->and($ledger->balance($account))->toBe(100000 - 30000 - 500 + 200);
});

it('recusa baixa maior que o saldo em aberto', function () {
    $company = financeCompany();
    $account = bankAccount($company);
    $ledger = app(FinanceLedger::class);
    $entry = payable($ledger, $company, 1000);

    $ledger->settle($entry, $account, 1001, '2026-12-06');
})->throws(FinanceException::class);

it('estorna baixa com linha negativa e devolve o título para aberto', function () {
    $company = financeCompany();
    $account = bankAccount($company, '500.00');
    $ledger = app(FinanceLedger::class);
    $entry = payable($ledger, $company, 20000);
    $settlement = $ledger->settle($entry, $account, 20000, '2026-12-06');

    $reversal = $ledger->reverseSettlement($settlement);

    expect($reversal->reverses_id)->toBe($settlement->id)
        ->and($entry->fresh()->status)->toBe('open')
        ->and($ledger->balance($account))->toBe(50000)
        ->and($settlement->fresh())->not->toBeNull();

    expect(fn () => $ledger->reverseSettlement($settlement->fresh()))->toThrow(FinanceException::class);
    expect(fn () => $ledger->reverseSettlement($reversal))->toThrow(FinanceException::class);
});

it('título entrada soma no saldo', function () {
    $company = financeCompany();
    $account = bankAccount($company);
    $ledger = app(FinanceLedger::class);
    $entry = $ledger->createEntry($company, [
        'direction' => 'in', 'description' => 'Venda', 'amount' => 5000, 'competence_date' => '2026-12-01',
    ]);

    $ledger->settle($entry, $account, 5000, '2026-12-02', ['fee' => 150]);

    expect($ledger->balance($account))->toBe(4850);
});

it('transferência move o saldo e a tarifa vira despesa baixada na origem', function () {
    $company = financeCompany();
    app(FinanceSetupService::class)->ensure($company);
    $from = bankAccount($company, '1000.00');
    $to = bankAccount($company);
    $ledger = app(FinanceLedger::class);

    $transfer = $ledger->transfer($company, $from, $to, 30000, '2026-12-08', ['fee' => 990]);

    expect($ledger->balance($to))->toBe(30000)
        ->and($ledger->balance($from))->toBe(100000 - 30000 - 990)
        ->and($transfer->fee_entry_id)->not->toBeNull();

    $fee = FinanceEntry::withoutGlobalScopes()->find($transfer->fee_entry_id);
    expect($fee->status)->toBe('settled')
        ->and($fee->category_id)->toBe(FinanceCategory::withoutGlobalScopes()->where('company_id', $company->id)->where('system_key', 'admin.bank_fees')->value('id'));

    $ledger->reverseTransfer($transfer);
    expect($ledger->balance($to))->toBe(0)->and($ledger->balance($from))->toBe(100000 - 990);
});

it('transferência com source_key é idempotente', function () {
    $company = financeCompany();
    $from = bankAccount($company, '100.00');
    $to = bankAccount($company);
    $ledger = app(FinanceLedger::class);
    $opts = ['source_type' => 'pdv_cash_session', 'source_key' => 'sangria:1'];

    $a = $ledger->transfer($company, $from, $to, 1000, '2026-12-08', $opts);
    $b = $ledger->transfer($company, $from, $to, 1000, '2026-12-08', $opts);

    expect($b->id)->toBe($a->id)->and($ledger->balance($to))->toBe(1000);
});

it('título automático é idempotente por source_key', function () {
    $company = financeCompany();
    $ledger = app(FinanceLedger::class);
    $data = ['source_type' => 'daily_receivable', 'source_key' => '2026-12-05:1:vindi:pix', 'direction' => 'in', 'description' => 'Pix', 'amount' => 1000, 'competence_date' => '2026-12-05'];

    $a = $ledger->createEntry($company, $data);
    $b = $ledger->createEntry($company, $data);

    expect($b->id)->toBe($a->id)
        ->and(FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(1);
});

it('mês fechado bloqueia título, baixa e transferência', function () {
    $company = financeCompany();
    $account = bankAccount($company, '100.00');
    $other = bankAccount($company);
    $ledger = app(FinanceLedger::class);
    $entry = payable($ledger, $company, 1000);

    FinancePeriodClose::withoutGlobalScopes()->create(['company_id' => $company->id, 'month' => '2026-12-01', 'closed_at' => now()]);

    expect(fn () => payable($ledger, $company, 500))->toThrow(FinanceException::class)
        ->and(fn () => $ledger->settle($entry, $account, 1000, '2026-12-10'))->toThrow(FinanceException::class)
        ->and(fn () => $ledger->transfer($company, $account, $other, 100, '2026-12-10'))->toThrow(FinanceException::class);

    // Outro mês segue livre.
    expect(payable($ledger, $company, 500, ['competence_date' => '2027-01-05'])->id)->not->toBeNull();

    // Reaberto, volta a aceitar.
    FinancePeriodClose::withoutGlobalScopes()->where('company_id', $company->id)->update(['reopened_at' => now()->addMinute()]);
    expect($ledger->settle($entry, $account, 1000, '2026-12-10')->id)->not->toBeNull();
});

it('empresa sem o módulo não grava nada', function () {
    $company = financeCompany(false);
    $ledger = app(FinanceLedger::class);

    expect(fn () => payable($ledger, $company, 1000))->toThrow(FinanceException::class)
        ->and(FinanceEntry::withoutGlobalScopes()->count())->toBe(0);
});

it('não mistura contas de empresas diferentes', function () {
    $a = financeCompany();
    $b = financeCompany();
    $ledger = app(FinanceLedger::class);
    $entry = payable($ledger, $a, 1000);

    expect(fn () => $ledger->settle($entry, bankAccount($b), 1000, '2026-12-06'))->toThrow(FinanceException::class);
});

it('cancelar exige baixas estornadas', function () {
    $company = financeCompany();
    $account = bankAccount($company);
    $ledger = app(FinanceLedger::class);
    $entry = payable($ledger, $company, 1000);
    $settlement = $ledger->settle($entry, $account, 1000, '2026-12-06');

    expect(fn () => $ledger->cancelEntry($entry))->toThrow(FinanceException::class);

    $ledger->reverseSettlement($settlement);
    expect($ledger->cancelEntry($entry->fresh(), null, 'Duplicado')->status)->toBe('cancelled');
    expect(fn () => $ledger->settle($entry->fresh(), $account, 1000, '2026-12-06'))->toThrow(FinanceException::class);
});

it('setup do financeiro é idempotente e cria caixa por filial', function () {
    $company = financeCompany();
    $setup = app(FinanceSetupService::class);

    $setup->ensure($company);
    $count = FinanceCategory::withoutGlobalScopes()->where('company_id', $company->id)->count();
    $setup->flush();
    $setup->ensure($company);

    expect(FinanceCategory::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe($count)
        ->and(FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->where('system_key', 'like', 'cash:%')->count())->toBe(1)
        ->and(FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->where('system_key', 'vindi')->count())->toBe(1);
});
