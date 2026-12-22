<?php

use App\Livewire\Admin\Finance\Accounts;
use App\Livewire\Admin\Finance\Entries;
use App\Models\BankTransaction;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Finance\Bank\BankReconciliationService;
use App\Services\Finance\FinanceLedger;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['finance.enabled' => true, 'finance.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'F1 '.uniqid(), 'slug' => 'f1-'.uniqid(), 'order_prefix' => 'F1X',
        'active' => true, 'plan' => 'pro', 'finance_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'cnpj' => '11222333000181', 'active' => true]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $this->actingAs($admin);
    app()->instance('current.company', $company);
    $this->company = $company;
    $this->branch = $branch;
    $this->bank = FinanceAccount::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'type' => 'bank', 'name' => 'Banco Matriz', 'active' => true]);
    $this->entry = app(FinanceLedger::class)->createEntry($company, [
        'direction' => 'out', 'description' => 'Luz', 'amount' => 2000, 'competence_date' => '2026-12-01', 'branch_id' => $branch->id,
    ]);
});

it('abre o histórico quitado e recalcula o saldo após estorno', function () {
    $payment = app(FinanceLedger::class)->settle($this->entry, $this->bank, 2000, '2026-12-01');

    Livewire::test(Entries::class)->call('openSettle', $this->entry->id)
        ->assertSee('Histórico de baixas')->assertSee('Estornar')->assertDontSee('Registrar baixa')
        ->call('reverseSettlement', $payment->id)->assertHasNoErrors()
        ->assertSet('settle_amount', '20,00')->assertSee('Registrar baixa');
});

it('exige desfazer o vínculo bancário antes de estornar baixa manual', function () {
    $payment = app(FinanceLedger::class)->settle($this->entry, $this->bank, 2000, '2026-12-01');
    $tx = BankTransaction::create([
        'company_id' => $this->company->id, 'account_id' => $this->bank->id, 'external_id' => 'tx1',
        'posted_at' => '2026-12-01', 'amount' => '-20.00', 'memo' => 'Luz', 'status' => 'unmatched',
    ]);
    app(BankReconciliationService::class)->applySettlement($tx, $payment->id);

    Livewire::test(Entries::class)->call('openSettle', $this->entry->id)
        ->assertSee('Conciliada')->call('reverseSettlement', $payment->id)->assertHasErrors('reversal');
    expect($this->entry->fresh()->status)->toBe('settled');
});

it('limita conta prevista e baixa à filial do gerente e a contas ativas', function () {
    $manager = User::factory()->create();
    $manager->companies()->attach($this->company->id, ['role' => 'branch_manager', 'branch_id' => $this->branch->id]);
    UserPermissionService::assignRolePermissions($manager, $this->company, 'branch_manager');
    $this->actingAs($manager);
    $other = Branch::create(['company_id' => $this->company->id, 'name' => 'Outra', 'active' => true]);
    $bank = FinanceAccount::create(['company_id' => $this->company->id, 'branch_id' => $other->id, 'type' => 'bank', 'name' => 'Banco Outra', 'active' => true]);
    $component = Livewire::test(Entries::class)->assertSee('Banco Matriz')->assertDontSee('Banco Outra')
        ->set('form_description', 'Conta')->set('form_amount', '5,00')->set('form_due_date', '2026-12-01')
        ->set('form_account_id', (string) $bank->id)->call('save')->assertHasErrors('form_account_id')
        ->call('openSettle', $this->entry->id)->set('settle_account_id', (string) $bank->id)
        ->call('settle')->assertHasErrors('settle_account_id');
    $this->bank->update(['active' => false]);
    $component->set('settle_account_id', (string) $this->bank->id)->call('settle')->assertHasErrors('settle_account_id');
    expect($this->entry->fresh()->status)->toBe('open');
});

it('mantém a filial do caixa do sistema e recusa filial de outra empresa', function () {
    $screen = Livewire::test(Accounts::class);
    $cash = FinanceAccount::where('system_key', 'cash:'.$this->branch->id)->firstOrFail();
    $screen->call('edit', $cash->id)->set('form_branch_id', '')->call('save')->assertHasErrors('form_branch_id');
    expect($cash->fresh()->branch_id)->toBe($this->branch->id);

    $foreign = Company::create(['name' => 'Outra', 'slug' => 'outra', 'order_prefix' => 'OUT', 'active' => true]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $foreign->id, 'name' => 'Outra', 'active' => true]);
    $screen->call('openCreate')->set('form_name', 'Conta inválida')->set('form_branch_id', (string) $branch->id)
        ->call('save')->assertHasErrors('form_branch_id');
    expect(FinanceAccount::where('name', 'Conta inválida')->exists())->toBeFalse();
});

it('preserva a filial e só oferece limpeza para os demais filtros', function () {
    Branch::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Outra', 'active' => true]);
    Livewire::test(Entries::class)->set('branchFilter', (string) $this->branch->id)
        ->assertDontSee('Limpar filtros')->call('dueToday')
        ->assertSee('Limpar filtros')->call('resetFilters')->assertSet('branchFilter', (string) $this->branch->id)
        ->assertDontSee('Limpar filtros');
});
