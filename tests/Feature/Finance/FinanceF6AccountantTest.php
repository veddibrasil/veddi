<?php

use App\Exceptions\Finance\FinanceException;
use App\Jobs\BuildAccountingPackageJob;
use App\Livewire\Admin\Finance\Accountant;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinancePeriodCloseLog;
use App\Models\Order;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Finance\Accountant\AccountingPackageService;
use App\Services\Finance\Accountant\CsvBuilder;
use App\Services\Finance\Accountant\PeriodCloseService;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function f6World(string $role = 'company_admin'): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => [], 'stock.enabled' => false]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'F6 '.uniqid(), 'slug' => 'f6-'.uniqid(), 'order_prefix' => 'FS',
        'active' => true, 'plan' => 'pro', 'finance_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);
    app()->instance('current.company', $company);
    app(FinanceSetupService::class)->ensure($company);
    $bank = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $company->id, 'type' => 'bank', 'name' => 'Banco Itaú', 'opening_balance' => '1000.00', 'active' => true]);

    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => null]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return [$company, $branch, $bank, $user, app(FinanceLedger::class), app(FinanceSetupService::class)];
}

function f6Month(): CarbonImmutable
{
    return CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth();
}

it('não fecha mês que ainda não terminou', function () {
    [$company, , , $user] = f6World();

    expect(fn () => app(PeriodCloseService::class)->close($company, CarbonImmutable::today()->startOfMonth(), $user, true))
        ->toThrow(FinanceException::class, 'depois do último dia');
});

it('fecha o mês, bloqueia baixa nele e a reabertura exige motivo e fica na trilha', function () {
    [$company, , $bank, $user, $ledger, $setup] = f6World();
    $month = f6Month();
    $date = $month->addDays(9)->toDateString();
    $entry = $ledger->createEntry($company, [
        'direction' => 'out', 'description' => 'Aluguel', 'amount' => 10000, 'competence_date' => $date, 'due_date' => $date,
        'category_id' => $setup->categoryId($company->id, 'occupancy.rent'),
    ]);
    $service = app(PeriodCloseService::class);

    // Extrato do banco não importado: pendência que pede confirmação.
    expect(fn () => $service->close($company, $month, $user))->toThrow(FinanceException::class, 'pendências');
    expect($service->status($company, $month)['pending'])->toContain('statements');

    $service->close($company, $month, $user, true);

    expect($service->status($company, $month)['closed'])->toBeTrue()
        ->and(fn () => $ledger->settle($entry, $bank, 10000, $date))->toThrow(FinanceException::class, 'fechado')
        ->and(fn () => $service->close($company, $month, $user, true))->toThrow(FinanceException::class, 'já está fechado')
        ->and(fn () => $service->reopen($company, $month, $user, 'x'))->toThrow(FinanceException::class, 'motivo');

    $service->reopen($company, $month, $user, 'Ajuste de uma nota esquecida');

    expect($service->status($company, $month)['closed'])->toBeFalse()
        ->and($ledger->settle($entry, $bank, 10000, $date)->amount)->toBe('100.00');

    $logs = FinancePeriodCloseLog::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('id')->get();
    expect($logs->pluck('action')->all())->toBe(['close', 'reopen'])
        ->and($logs[1]->reason)->toBe('Ajuste de uma nota esquecida')
        ->and($logs[1]->user_id)->toBe($user->id);

    // Fechar de novo depois de reabrir funciona.
    $service->close($company, $month, $user, true);
    expect($service->status($company, $month)['closed'])->toBeTrue();
});

it('monta o pacote com os arquivos do mês, de-para e avisos', function () {
    Storage::fake('local');
    [$company, $branch, $bank, $user, $ledger, $setup] = f6World();
    $month = f6Month();
    $date = $month->addDays(4)->toDateString();

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'C', 'phone' => '41999990000']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id, 'subtotal' => 50, 'delivery_fee' => 0, 'discount' => 0,
        'total' => 50, 'fee' => 0, 'net_value' => 50, 'status' => 'paid', 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'pdv',
    ]);
    DB::table('orders')->where('id', $order->id)->update(['created_at' => $month->addDays(4)->setTime(12, 0)]);

    $rentCategory = $setup->categoryId($company->id, 'occupancy.rent');
    $salesCategory = $setup->categoryId($company->id, 'sales.pdv');
    FinanceCategory::withoutGlobalScopes()->whereKey($rentCategory)->update(['accounting_code' => '4.1.01']);
    FinanceAccount::withoutGlobalScopes()->whereKey($bank->id)->update(['accounting_code' => '1.1.02']);

    $rent = $ledger->createEntry($company, ['direction' => 'out', 'description' => '=Aluguel', 'amount' => 10000, 'competence_date' => $date, 'due_date' => $date, 'category_id' => $rentCategory]);
    $ledger->settle($rent, $bank, 10000, $date);
    $sale = $ledger->createEntry($company, ['direction' => 'in', 'description' => 'Venda sem código', 'amount' => 5000, 'competence_date' => $date, 'due_date' => $date, 'category_id' => $salesCategory]);
    $ledger->settle($sale, $bank, 5000, $date);
    $ledger->createEntry($company, ['direction' => 'out', 'description' => 'Fornecedor em aberto', 'amount' => 7000, 'competence_date' => $date, 'due_date' => $month->addMonth()->addDays(5)->toDateString(), 'category_id' => $rentCategory]);

    $package = app(AccountingPackageService::class)->request($company, $month, $user->id);
    app(AccountingPackageService::class)->build($package);
    $package->refresh();

    expect($package->status)->toBe('ready');
    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('local')->path($package->path)))->toBeTrue();
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->all();

    expect($names)->toContain('vendas_diarias.csv', 'recebimentos.csv', 'pagamentos.csv', 'titulos_abertos.csv', 'transferencias.csv', 'lancamentos_contabeis.csv', 'dre.pdf', 'LEIA-ME.txt')
        ->and($names)->not->toContain('imposto_estimado.pdf');

    $sales = $zip->getFromName('vendas_diarias.csv');
    expect($sales)->toContain($month->addDays(4)->toDateString())->toContain('Matriz')->toContain('50,00');

    // Texto que começa com "=" não vira fórmula na planilha.
    expect($zip->getFromName('pagamentos.csv'))->toContain("'=Aluguel")->toContain('100,00');
    expect($zip->getFromName('titulos_abertos.csv'))->toContain('Fornecedor em aberto')->toContain('70,00')->not->toContain('=Aluguel');

    // Saída: débito na despesa, crédito no banco. A entrada sem código na categoria fica de fora e vira aviso.
    $ledgerCsv = $zip->getFromName('lancamentos_contabeis.csv');
    expect($ledgerCsv)->toContain('4.1.01;1.1.02;100,00')->not->toContain('Venda sem código');
    expect(implode(' ', $package->warnings))->toContain('sem código no de-para')->toContain('Sem estimativa de imposto')->toContain('Notas fiscais desligadas');
    expect($zip->getFromName('LEIA-ME.txt'))->toContain('Não substituem a apuração');
    $zip->close();
});

it('sem de-para o pacote não leva lançamentos contábeis', function () {
    Storage::fake('local');
    [$company, , , $user] = f6World();

    $package = app(AccountingPackageService::class)->request($company, f6Month(), $user->id);
    app(AccountingPackageService::class)->build($package);
    $package->refresh();

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($package->path));
    expect($zip->locateName('lancamentos_contabeis.csv'))->toBeFalse()
        ->and(implode(' ', $package->warnings))->toContain('De-para contábil não preenchido');
    $zip->close();
});

it('CsvBuilder protege fórmula e mantém número negativo', function () {
    $csv = new CsvBuilder(['A', 'B']);
    $csv->add(['=1+1', '-12,30']);
    $csv->add(['@cmd', 'texto; com ponto e vírgula']);

    $text = $csv->toString();
    expect($text)->toStartWith("\xEF\xBB\xBF")->toContain("'=1+1;-12,30")->toContain("'@cmd")->toContain('"texto; com ponto e vírgula"')
        ->and(CsvBuilder::money(-1234))->toBe('-12,34');
});

it('contador baixa o pacote da própria empresa e outra empresa recebe 404', function () {
    Storage::fake('local');
    [$company, , , $accountant] = f6World('contador');
    $package = app(AccountingPackageService::class)->request($company, f6Month(), $accountant->id);
    app(AccountingPackageService::class)->build($package);

    $this->actingAs($accountant)->get(route('admin.finance.accountant.download', $package->id))->assertOk()->assertHeader('content-type', 'application/zip');

    [, , , $stranger] = f6World('company_admin');
    $this->actingAs($stranger)->get(route('admin.finance.accountant.download', $package->id))->assertNotFound();
});

it('gerente de filial não abre a tela do contador nem baixa o pacote', function () {
    Storage::fake('local');
    [$company, $branch, , $manager] = f6World('branch_manager');
    $package = app(AccountingPackageService::class)->request($company, f6Month(), $manager->id);
    app(AccountingPackageService::class)->build($package);

    $this->actingAs($manager)->get(route('admin.finance.accountant'))->assertForbidden();
    $this->actingAs($manager)->get(route('admin.finance.accountant.download', $package->id))->assertForbidden();
});

it('contador vê a tela mas não fecha mês nem edita o de-para; admin fecha e enfileira o pacote', function () {
    Queue::fake();
    [$company, , , $accountant] = f6World('contador');

    $this->actingAs($accountant);
    Livewire::test(Accountant::class)->assertOk()->call('closeMonth')->assertForbidden();
    Livewire::test(Accountant::class)->call('saveCodes')->assertForbidden();
    Livewire::test(Accountant::class)->call('generatePackage')->assertHasNoErrors();
    Queue::assertPushed(BuildAccountingPackageJob::class, 1);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin', 'branch_id' => null]);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $this->actingAs($admin);
    // Pacote do contador ainda na fila: o clique do admin não enfileira outro do mesmo mês.
    Livewire::test(Accountant::class)->set('acceptPending', true)->call('closeMonth')->assertHasNoErrors();
    Queue::assertPushed(BuildAccountingPackageJob::class, 1);
    expect(app(PeriodCloseService::class)->status($company, f6Month())['closed'])->toBeTrue();
});

it('admin salva o de-para só da própria empresa', function () {
    [$company, , $bank, $admin] = f6World();
    [$other, , $otherBank] = f6World();
    app()->instance('current.company', $company);

    $otherCategory = FinanceCategory::withoutGlobalScopes()->where('company_id', $other->id)->first();

    $this->actingAs($admin);
    Livewire::test(Accountant::class)
        ->set('accountCodes.'.$bank->id, ' 1.1.02 ')
        ->set('accountCodes.'.$otherBank->id, '9.9.99')
        ->set('categoryCodes.'.$otherCategory->id, '9.9.98')
        ->call('saveCodes')->assertHasNoErrors();

    expect($bank->fresh()->accounting_code)->toBe('1.1.02')
        ->and($otherBank->fresh()->accounting_code)->toBeNull()
        ->and($otherCategory->fresh()->accounting_code)->toBeNull();
});

it('contador cai no financeiro depois do login e sem o módulo não tem tela', function () {
    [$company, , , $accountant] = f6World('contador');

    expect($accountant->homeRouteName())->toBe('admin.finance.dashboard')
        ->and($accountant->canAccessDashboard($company))->toBeFalse();

    $company->update(['finance_module_enabled' => false]);
    expect($accountant->fresh()->homeRouteName())->toBe('admin.no-access');
});

it('leva a memória do imposto em PDF quando o mês tem estimativa', function () {
    Storage::fake('local');
    [$company, , , $user] = f6World();
    $month = f6Month();

    $tax = app(\App\Services\Finance\Tax\TaxEstimationService::class);
    $profile = $tax->ensureProfiles($company)->first();
    $tax->estimate($company, $profile, $month);

    $package = app(AccountingPackageService::class)->request($company, $month, $user->id);
    app(AccountingPackageService::class)->build($package);

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($package->refresh()->path));
    expect($zip->locateName('imposto_estimado.pdf'))->not->toBeFalse();
    $zip->close();
    expect(implode(' ', (array) $package->warnings))->not->toContain('Sem estimativa de imposto');
});

it('avisa por e-mail quem pediu o pacote e os contadores quando fica pronto, sem duplicar e sem derrubar', function () {
    Storage::fake('local');
    \Illuminate\Support\Facades\Mail::fake();
    [$company, , , $admin] = f6World();
    $accountant = User::factory()->create();
    $accountant->companies()->attach($company->id, ['role' => 'contador', 'branch_id' => null]);
    // Contador de outra empresa nunca recebe.
    [$other] = f6World();
    $stranger = User::factory()->create();
    $stranger->companies()->attach($other->id, ['role' => 'contador', 'branch_id' => null]);
    app()->instance('current.company', $company);

    $package = app(AccountingPackageService::class)->request($company, f6Month(), $admin->id);
    (new BuildAccountingPackageJob($package->id))->handle(app(AccountingPackageService::class));

    \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\AccountingPackageReady::class, 2);
    \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\AccountingPackageReady::class, fn ($m) => $m->hasTo($admin->email) && $m->package->is($package));
    \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\AccountingPackageReady::class, fn ($m) => $m->hasTo($accountant->email));
    \Illuminate\Support\Facades\Mail::assertNotQueued(\App\Mail\AccountingPackageReady::class, fn ($m) => $m->hasTo($stranger->email));

    // Job reexecutado com pacote já pronto não reenvia.
    (new BuildAccountingPackageJob($package->id))->handle(app(AccountingPackageService::class));
    \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\AccountingPackageReady::class, 2);

    $html = (new \App\Mail\AccountingPackageReady($admin, $company, $package->refresh()))->render();
    expect($html)->toContain($company->name)->toContain('/admin/finance/accountant');
});

it('trocar o mês descarta a confirmação de pendências e o motivo da reabertura anterior', function () {
    [, , , $user] = f6World();
    Livewire::actingAs($user)->test(Accountant::class)
        ->set('acceptPending', true)->set('reopenReason', 'Ajuste do mês anterior')
        ->set('month', '')->assertSet('acceptPending', false)->assertSet('reopenReason', '')
        ->assertSee('Selecione um mês válido')->assertDontSee('Mês aberto')
        ->set('month', '2026-01')->assertSee('Mês aberto');
});
