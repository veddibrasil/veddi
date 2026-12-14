<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\FinanceSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function f4World(): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => [], 'stock.enabled' => false]);
    $company = Company::create([
        'name' => 'F4 '.uniqid(), 'slug' => 'f4-'.uniqid(), 'order_prefix' => 'FQ',
        'active' => true, 'plan' => 'pro', 'finance_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);
    app()->instance('current.company', $company);
    $setup = app(FinanceSetupService::class);
    $setup->ensure($company);
    $bank = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $company->id, 'type' => 'bank', 'name' => 'Banco', 'opening_balance' => '1000.00', 'active' => true]);

    return [$company, $branch, $bank, $setup, app(FinanceLedger::class), app(FinanceReportService::class)];
}

it('DRE por competência soma receita, CMV, despesas e calcula subtotais', function () {
    [$company, $branch, $bank, $setup, $ledger, $report] = f4World();
    $mk = fn (string $dir, string $key, int $cents, string $date = '2026-12-10', array $x = []) => $ledger->createEntry($company, $x + [
        'direction' => $dir, 'description' => $key, 'amount' => $cents, 'competence_date' => $date, 'due_date' => $date,
        'category_id' => $setup->categoryId($company->id, $key), 'branch_id' => $branch->id,
    ]);

    $mk('in', 'sales.pdv', 100000);
    $mk('out', 'deductions.refunds', 5000);
    $mk('out', 'cogs.purchases', 30000);
    $mk('out', 'occupancy.rent', 10000);
    $mk('out', 'personnel.salaries', 20000);
    $mk('out', 'off.investments', 99999);          // fora do DRE
    $mk('out', 'cogs.purchases', 7777, '2026-11-30'); // fora do período

    $dre = $report->dre($company, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

    expect($dre['subtotals']['net_revenue'])->toBe(95000)
        ->and($dre['subtotals']['gross_profit'])->toBe(65000)
        ->and($dre['subtotals']['ebitda'])->toBe(35000)
        ->and($dre['subtotals']['net_result'])->toBe(35000)
        ->and($dre['indicators']['cmv_pct'])->toBe(31.6)
        ->and($dre['cmv_mode'])->toBe('purchases');
});

it('DRE por caixa usa a data da baixa e estorno sai do resultado', function () {
    [$company, $branch, $bank, $setup, $ledger, $report] = f4World();
    $entry = $ledger->createEntry($company, [
        'direction' => 'out', 'description' => 'Aluguel', 'amount' => 10000, 'competence_date' => '2026-11-20', 'due_date' => '2026-12-05',
        'category_id' => $setup->categoryId($company->id, 'occupancy.rent'),
    ]);
    $settlement = $ledger->settle($entry, $bank, 10000, '2026-12-06');

    $cash = $report->dre($company, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'), 'cash');
    $accrual = $report->dre($company, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

    expect($cash['subtotals']['ebitda'])->toBe(-10000)->and($accrual['subtotals']['ebitda'])->toBe(0);

    $ledger->reverseSettlement($settlement);
    expect($report->dre($company, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'), 'cash')['subtotals']['ebitda'])->toBe(0);
});

it('taxa prevista do recebível entra como despesa variável', function () {
    [$company, $branch, $bank, $setup, $ledger, $report] = f4World();
    $acquirer = $setup->acquirerAccount($company, null);
    $ledger->createEntry($company, [
        'direction' => 'in', 'description' => 'Cartão dia', 'amount' => 100000, 'competence_date' => '2026-12-10', 'due_date' => '2026-12-12',
        'category_id' => $setup->categoryId($company->id, 'sales.pdv'), 'account_id' => $acquirer->id,
        'source_type' => 'daily_receivable', 'source_key' => 'x1', 'expected_fee' => 2000, 'expected_net' => 98000,
    ]);

    $dre = $report->dre($company, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

    expect($dre['subtotals']['contribution_margin'])->toBe(98000);
});

it('fluxo de caixa mistura realizado e previsto e acha o primeiro dia negativo', function () {
    [$company, $branch, $bank, $setup, $ledger, $report] = f4World();
    Carbon::setTestNow('2026-12-10 10:00:00');

    $paid = $ledger->createEntry($company, ['direction' => 'out', 'description' => 'Pago', 'amount' => 20000, 'competence_date' => '2026-12-08', 'due_date' => '2026-12-08']);
    $ledger->settle($paid, $bank, 20000, '2026-12-08');
    $ledger->createEntry($company, ['direction' => 'out', 'description' => 'Futuro', 'amount' => 150000, 'competence_date' => '2026-12-12', 'due_date' => '2026-12-12', 'account_id' => $bank->id]);

    $flow = $report->cashFlow($company, Carbon::parse('2026-12-08'), Carbon::parse('2026-12-14'), 'day', $bank->id);

    expect($flow['opening'])->toBe(100000)
        ->and($flow['rows'][0]['realized_out'])->toBe(20000)
        ->and($flow['closing'])->toBe(100000 - 20000 - 150000)
        ->and($flow['first_negative'])->toBe('2026-12-12');

    Carbon::setTestNow();
});

it('fluxo de caixa por dia rotula o dia da semana em português', function () {
    [$company, , , , , $report] = f4World();
    app()->setLocale('pt_BR');

    $flow = $report->cashFlow($company, Carbon::parse('2026-12-07'), Carbon::parse('2026-12-08'), 'day', null);

    expect($flow['rows'][0]['label'])->toBe('07/12 (seg)')
        ->and($flow['rows'][1]['label'])->toBe('08/12 (ter)');
});

function f4Screen(string $role = 'company_admin'): array
{
    [$company, $branch, $bank, $setup, $ledger] = f4World();
    Illuminate\Support\Facades\Cache::flush();
    test()->seed(Database\Seeders\PermissionSeeder::class);
    $user = App\Models\User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role]);
    App\Services\Company\UserPermissionService::assignRolePermissions($user, $company, $role);

    return [$company, $branch, $bank, $setup, $ledger, $user];
}

it('tela do DRE renderiza com os números e não vaza outra empresa', function () {
    [$company, $branch, $bank, $setup, $ledger, $user] = f4Screen();
    $ledger->createEntry($company, ['direction' => 'in', 'description' => 'Venda', 'amount' => 123456, 'competence_date' => now()->toDateString(), 'category_id' => $setup->categoryId($company->id, 'sales.pdv')]);

    [$other, , , $otherSetup, $otherLedger] = f4World();
    $otherLedger->createEntry($other, ['direction' => 'in', 'description' => 'Alheia', 'amount' => 999900, 'competence_date' => now()->toDateString(), 'category_id' => $otherSetup->categoryId($other->id, 'sales.pdv')]);

    app()->instance('current.company', $company);
    $this->actingAs($user);

    Livewire\Livewire::test(App\Livewire\Admin\Finance\Dre::class)
        ->assertSee('1.234,56')->assertDontSee('9.999,00');
});

it('DRE e fluxo de caixa exigem finance.reports', function () {
    [$company, , , , , $user] = f4Screen('caixa');
    app()->instance('current.company', $company);
    $this->actingAs($user);

    Livewire\Livewire::test(App\Livewire\Admin\Finance\Dre::class)->assertForbidden();
    Livewire\Livewire::test(App\Livewire\Admin\Finance\CashFlow::class)->assertForbidden();
});

it('tela do fluxo de caixa renderiza e avisa saldo negativo', function () {
    [$company, $branch, $bank, $setup, $ledger, $user] = f4Screen();
    $ledger->createEntry($company, ['direction' => 'out', 'description' => 'Conta grande', 'amount' => 500000, 'competence_date' => now()->addDays(3)->toDateString(), 'due_date' => now()->addDays(3)->toDateString(), 'account_id' => $bank->id]);
    app()->instance('current.company', $company);
    $this->actingAs($user);

    Livewire\Livewire::test(App\Livewire\Admin\Finance\CashFlow::class)
        ->set('accountFilter', (string) $bank->id)
        ->assertSee('O saldo previsto fica negativo');
});

it('painel mostra vencimentos de pagar e receber só da empresa', function () {
    [$company, $branch, $bank, $setup, $ledger, $user] = f4Screen();
    $ledger->createEntry($company, ['direction' => 'out', 'description' => 'Atrasada', 'amount' => 45000, 'competence_date' => now()->subDays(3)->toDateString(), 'due_date' => now()->subDays(2)->toDateString()]);
    $ledger->createEntry($company, ['direction' => 'in', 'description' => 'Próxima', 'amount' => 70000, 'competence_date' => now()->toDateString(), 'due_date' => now()->addDays(5)->toDateString()]);
    [$other, , , , $otherLedger] = f4World();
    $otherLedger->createEntry($other, ['direction' => 'out', 'description' => 'Alheia', 'amount' => 888800, 'competence_date' => now()->toDateString(), 'due_date' => now()->addDay()->toDateString()]);

    $summary = app(FinanceReportService::class)->dueSummary($company);
    expect($summary['payable_overdue'])->toBe(45000)->and($summary['receivable_7'])->toBe(70000)->and($summary['payable_30'])->toBe(0);

    app()->instance('current.company', $company);
    $this->actingAs($user);
    Livewire\Livewire::test(App\Livewire\Admin\Finance\Dashboard::class)->assertSee('450,00')->assertDontSee('8.888,00');
});

it('fluxo de caixa mostra o gráfico com o resumo acessível e marca saldo negativo', function () {
    [$company, $branch, $bank, $setup, $ledger, $user] = f4Screen();
    $ledger->createEntry($company, ['direction' => 'out', 'description' => 'Conta grande', 'amount' => 500000, 'competence_date' => now()->addDays(3)->toDateString(), 'due_date' => now()->addDays(3)->toDateString(), 'account_id' => $bank->id]);
    app()->instance('current.company', $company);
    $this->actingAs($user);

    Livewire\Livewire::test(App\Livewire\Admin\Finance\CashFlow::class)
        ->set('accountFilter', (string) $bank->id)
        ->assertSeeHtml('data-testid="cash-flow-chart"')
        ->assertSeeHtml('<circle')
        ->assertSeeHtml('role="img"')
        ->assertSee('Entradas, saídas e saldo');
});

it('fluxo de caixa de um período só não desenha gráfico, nem quebra', function () {
    [$company, , , , , $user] = f4Screen();
    app()->instance('current.company', $company);
    $this->actingAs($user);

    Livewire\Livewire::test(App\Livewire\Admin\Finance\CashFlow::class)
        ->set('from', now()->toDateString())->set('to', now()->toDateString())
        ->assertDontSeeHtml('data-testid="cash-flow-chart"')->assertOk();
});

it('DRE mostra as barras do faturamento ao resultado só quando há movimento', function () {
    [$company, , , $setup, $ledger, $user] = f4Screen();
    app()->instance('current.company', $company);
    $this->actingAs($user);

    Livewire\Livewire::test(App\Livewire\Admin\Finance\Dre::class)->assertDontSeeHtml('data-testid="dre-chart"');

    $ledger->createEntry($company, ['direction' => 'in', 'description' => 'Venda', 'amount' => 123456, 'competence_date' => now()->toDateString(), 'category_id' => $setup->categoryId($company->id, 'sales.pdv')]);

    Livewire\Livewire::test(App\Livewire\Admin\Finance\Dre::class)
        ->assertSeeHtml('data-testid="dre-chart"')->assertSee('Do faturamento ao resultado')->assertSee('Resultado líquido');
});
