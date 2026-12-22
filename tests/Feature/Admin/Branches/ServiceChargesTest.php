<?php

use App\Livewire\Admin\Branches\ServiceCharges;
use App\Livewire\Admin\Pdv\ServiceChargeSettlements;
use App\Models\Branch;
use App\Models\BranchServiceCharge;
use App\Models\Company;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function makeServiceChargeTestCompany(): Company
{
    return Company::create([
        'name' => 'Service Charge Teste '.uniqid(),
        'slug' => 'service-charge-'.uniqid(),
        'order_prefix' => 'SCT',
        'active' => true,
        'pdv_module_enabled' => true,
    ]);
}

function makeServiceChargeTestBranch(Company $company, string $name = 'Filial 1'): Branch
{
    return Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => $name,
        'address' => 'Rua A, 1',
        'city' => 'SP',
        'active' => true,
    ]);
}

function setServiceChargePermission(User $user, Company $company, string $permissionName, bool $granted = true): void
{
    $group = str_contains($permissionName, '.') ? explode('.', $permissionName)[0] : 'general';
    $permission = Permission::firstOrCreate(
        ['name' => $permissionName],
        ['group' => $group, 'label' => $permissionName]
    );

    UserPermission::updateOrCreate(
        [
            'user_id' => $user->id,
            'company_id' => $company->id,
            'permission_id' => $permission->id,
        ],
        ['granted' => $granted]
    );

    User::clearPermissionCache($user->id, $company->id);
}

function grantServiceChargePermission(User $user, Company $company, string $permissionName): void
{
    setServiceChargePermission($user, $company, $permissionName, true);
}

// ─── Tela unificada (PDV › Taxa de serviço e gorjetas) ─────────────────────

test('company_admin salva taxa de serviço e couvert na tela unificada do PDV', function () {
    $company = makeServiceChargeTestCompany();
    $branch = makeServiceChargeTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(ServiceChargeSettlements::class)
        ->set('service_fee_enabled', true)
        ->set('service_fee_type', 'percent')
        ->set('service_fee_value', '10')
        ->set('couvert_enabled', true)
        ->set('couvert_type', 'fixed')
        ->set('couvert_value', '5')
        ->call('saveCharges')
        ->assertHasNoErrors()
        ->assertSee('Taxa de serviço: 10%')
        ->assertSee('Couvert: R$ 5,00')
        ->assertSee('não entra no rateio de gorjetas');

    $charge = BranchServiceCharge::where('branch_id', $branch->id)->first();
    expect($charge->service_fee_enabled)->toBeTrue()
        ->and((float) $charge->service_fee_value)->toBe(10.0)
        ->and($charge->couvert_enabled)->toBeTrue()
        ->and((float) $charge->couvert_value)->toBe(5.0);
});

test('company_admin troca de filial na tela unificada e carrega a cobrança de cada uma', function () {
    $company = makeServiceChargeTestCompany();
    $branchA = makeServiceChargeTestBranch($company, 'Filial A');
    $branchB = makeServiceChargeTestBranch($company, 'Filial B');

    BranchServiceCharge::create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'service_fee_enabled' => true,
        'service_fee_type' => 'percent',
        'service_fee_value' => 10,
        'couvert_enabled' => false,
        'couvert_type' => 'fixed',
        'couvert_value' => 0,
    ]);

    BranchServiceCharge::create([
        'company_id' => $company->id,
        'branch_id' => $branchB->id,
        'service_fee_enabled' => true,
        'service_fee_type' => 'fixed',
        'service_fee_value' => 7.5,
        'couvert_enabled' => true,
        'couvert_type' => 'fixed',
        'couvert_value' => 12,
    ]);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(ServiceChargeSettlements::class)
        ->assertSet('branchId', $branchA->id)
        ->assertSet('service_fee_value', '10')
        ->assertSet('couvert_enabled', false)
        ->set('branchId', $branchB->id)
        ->assertSet('service_fee_type', 'fixed')
        ->assertSet('service_fee_value', '7.5')
        ->assertSet('couvert_enabled', true)
        ->assertSet('couvert_value', '12');
});

test('caixa vê a cobrança em modo leitura na tela unificada e leva 403 ao tentar salvar cobrança', function () {
    $company = makeServiceChargeTestCompany();
    $branch = makeServiceChargeTestBranch($company);

    BranchServiceCharge::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'service_fee_enabled' => true,
        'service_fee_type' => 'percent',
        'service_fee_value' => 10,
        'couvert_enabled' => true,
        'couvert_type' => 'fixed',
        'couvert_value' => 8,
    ]);

    app()->instance('current.company', $company);
    app()->instance('current.branch', $branch);

    $cashier = User::factory()->create();
    $cashier->companies()->attach($company->id, ['role' => 'caixa', 'branch_id' => $branch->id]);
    grantServiceChargePermission($cashier, $company, 'pdv.operate');

    Livewire::actingAs($cashier)
        ->test(ServiceChargeSettlements::class)
        ->assertOk()
        ->assertSee('Taxa de serviço: 10%')
        ->assertSee('Couvert: R$ 8,00')
        ->assertSee('Somente leitura')
        ->assertDontSee('Salvar cobrança')
        ->set('service_fee_enabled', false)
        ->call('saveCharges')
        ->assertForbidden();

    expect(BranchServiceCharge::where('branch_id', $branch->id)->first()->service_fee_enabled)->toBeTrue();
});

test('branch_manager sem permissão branches.update não consegue salvar cobrança na tela unificada', function () {
    $company = makeServiceChargeTestCompany();
    $branch = makeServiceChargeTestBranch($company);

    app()->instance('current.company', $company);
    app()->instance('current.branch', $branch);

    $manager = User::factory()->create();
    $manager->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $branch->id]);
    grantServiceChargePermission($manager, $company, 'pdv.operate');

    Livewire::actingAs($manager)
        ->test(ServiceChargeSettlements::class)
        ->assertSee('Somente leitura')
        ->set('service_fee_enabled', true)
        ->call('saveCharges')
        ->assertForbidden();
});

test('branch_manager com branches.update salva cobrança só da própria filial na tela unificada', function () {
    $company = makeServiceChargeTestCompany();
    $ownBranch = makeServiceChargeTestBranch($company, 'Filial do gerente');
    $otherBranch = makeServiceChargeTestBranch($company, 'Outra filial');

    app()->instance('current.company', $company);
    app()->instance('current.branch', $ownBranch);

    $manager = User::factory()->create();
    $manager->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $ownBranch->id]);
    grantServiceChargePermission($manager, $company, 'pdv.operate');
    grantServiceChargePermission($manager, $company, 'branches.update');

    Livewire::actingAs($manager)
        ->withQueryParams(['branch' => $otherBranch->id])
        ->test(ServiceChargeSettlements::class)
        ->assertSet('branchId', $ownBranch->id)
        ->set('branchId', $otherBranch->id)
        ->assertSet('branchId', $ownBranch->id)
        ->set('couvert_enabled', true)
        ->set('couvert_type', 'fixed')
        ->set('couvert_value', '8')
        ->call('saveCharges')
        ->assertHasNoErrors();

    expect((float) BranchServiceCharge::where('branch_id', $ownBranch->id)->first()->couvert_value)->toBe(8.0)
        ->and(BranchServiceCharge::where('branch_id', $otherBranch->id)->exists())->toBeFalse();
});

test('percentual acima de 100 é rejeitado na tela unificada', function () {
    $company = makeServiceChargeTestCompany();
    makeServiceChargeTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(ServiceChargeSettlements::class)
        ->set('service_fee_enabled', true)
        ->set('service_fee_type', 'percent')
        ->set('service_fee_value', '150')
        ->call('saveCharges')
        ->assertHasErrors('service_fee_value');

    Livewire::actingAs($admin)
        ->test(ServiceChargeSettlements::class)
        ->set('couvert_enabled', true)
        ->set('couvert_type', 'percent')
        ->set('couvert_value', '120')
        ->call('saveCharges')
        ->assertHasErrors('couvert_value');
});

test('filial sem modulo PDV não permite salvar cobrança na tela unificada', function () {
    $company = makeServiceChargeTestCompany();
    $company->update(['pdv_module_enabled' => false]);
    makeServiceChargeTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(ServiceChargeSettlements::class)
        ->assertSee('O módulo PDV não está ativo nesta filial.')
        ->call('saveCharges')
        ->assertForbidden();
});

// ─── Rota da filial (redirecionamento para a tela unificada + fallback) ─────

test('rota da filial redireciona admin para a tela unificada com a filial e o guia preservados', function () {
    $company = makeServiceChargeTestCompany();
    $branch = makeServiceChargeTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->withQueryParams(['origem' => 'guia', 'passo' => 'operacao'])
        ->test(ServiceCharges::class, ['branch' => $branch])
        ->assertRedirect(route('admin.pdv.service-charges', [
            'branch' => $branch->id,
            'origem' => 'guia',
            'passo' => 'operacao',
        ]));
});

test('rota da filial continua negando acesso sem módulo PDV ou para outra filial', function () {
    $company = makeServiceChargeTestCompany();
    $ownBranch = makeServiceChargeTestBranch($company, 'Filial do gerente');
    $otherBranch = makeServiceChargeTestBranch($company, 'Outra filial');

    app()->instance('current.company', $company);
    app()->instance('current.branch', $ownBranch);

    $manager = User::factory()->create();
    $manager->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $ownBranch->id]);

    Livewire::actingAs($manager)
        ->test(ServiceCharges::class, ['branch' => $otherBranch])
        ->assertForbidden();

    $company->update(['pdv_module_enabled' => false]);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(ServiceCharges::class, ['branch' => $ownBranch])
        ->assertForbidden();
});

test('decimal com vírgula (pt-BR) é normalizado ao salvar cobrança', function () {
    $company = makeServiceChargeTestCompany();
    $branch = makeServiceChargeTestBranch($company);

    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(ServiceChargeSettlements::class)
        ->set('service_fee_enabled', true)
        ->set('service_fee_type', 'percent')
        ->set('service_fee_value', '10,5')
        ->set('couvert_enabled', true)
        ->set('couvert_type', 'fixed')
        ->set('couvert_value', '5,50')
        ->call('saveCharges')
        ->assertHasNoErrors();

    $charge = BranchServiceCharge::where('branch_id', $branch->id)->first();
    expect((float) $charge->service_fee_value)->toBe(10.5)
        ->and((float) $charge->couvert_value)->toBe(5.5);
});

test('caixa com filial inativa não vaza ID de outra filial ativa da empresa', function () {
    $company = makeServiceChargeTestCompany();
    $inactiveBranch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Inativa',
        'address' => 'Rua A, 1',
        'city' => 'SP',
        'active' => false,
    ]);
    $otherBranch = makeServiceChargeTestBranch($company, 'Filial Ativa Alheia');

    app()->instance('current.company', $company);
    app()->instance('current.branch', $inactiveBranch);

    $cashier = User::factory()->create();
    $cashier->companies()->attach($company->id, ['role' => 'caixa', 'branch_id' => $inactiveBranch->id]);
    grantServiceChargePermission($cashier, $company, 'pdv.operate');

    Livewire::actingAs($cashier)
        ->test(ServiceChargeSettlements::class)
        ->assertSet('branchId', null)
        ->assertDontSee($otherBranch->name)
        ->assertSee('Nenhuma filial ativa disponível');
});

test('caixa sem finance.manage não lança contas a pagar no Financeiro ao fechar acerto', function () {
    config(['finance.enabled' => true, 'finance.company_ids' => []]);
    $company = makeServiceChargeTestCompany();
    $company->update(['finance_module_enabled' => true]);
    $branch = makeServiceChargeTestBranch($company);

    app()->instance('current.company', $company);
    app()->instance('current.branch', $branch);

    $cashier = User::factory()->create();
    $cashier->companies()->attach($company->id, ['role' => 'caixa', 'branch_id' => $branch->id]);
    grantServiceChargePermission($cashier, $company, 'pdv.operate');
    setServiceChargePermission($cashier, $company, 'finance.manage', false);

    $waiter = User::factory()->create(['name' => 'Garçom 1']);
    $waiter->companies()->attach($company->id, ['role' => 'garcom', 'branch_id' => $branch->id]);

    $customer = \App\Models\Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Cli',
        'phone' => '41999990001',
    ]);
    \App\Models\Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'attendant_id' => $waiter->id,
        'order_type' => 'pdv',
        'channel' => 'pdv',
        'status' => 'delivered',
        'payment_method' => 'cash',
        'subtotal' => 100,
        'service_fee' => 10,
        'delivery_fee' => 0,
        'discount' => 0,
        'total' => 110,
        'fee' => 0,
        'net_value' => 110,
        'notes' => '',
    ]);

    $draft = app(\App\Services\Pdv\ServiceChargeDistributionService::class)
        ->createDraft($branch, now()->startOfDay(), now()->endOfDay());

    Livewire::actingAs($cashier)
        ->test(ServiceChargeSettlements::class)
        ->assertDontSee('Lançar contas a pagar no Financeiro ao fechar')
        ->set('postToFinance', true)
        ->call('closeSettlement', $draft->id)
        ->assertHasNoErrors();

    expect($draft->fresh()->status)->toBe('closed')
        ->and(\App\Models\FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'service_charge_payout')->count())->toBe(0);
});

test('branch_manager com branches.update mas sem pdv.operate nem finance.manage ainda salva pelo fallback da filial', function () {
    $company = makeServiceChargeTestCompany();
    $branch = makeServiceChargeTestBranch($company);

    app()->instance('current.company', $company);
    app()->instance('current.branch', $branch);

    $manager = User::factory()->create();
    $manager->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $branch->id]);
    grantServiceChargePermission($manager, $company, 'branches.update');
    setServiceChargePermission($manager, $company, 'pdv.operate', false);
    setServiceChargePermission($manager, $company, 'finance.manage', false);

    Livewire::actingAs($manager)
        ->test(ServiceCharges::class, ['branch' => $branch])
        ->set('service_fee_enabled', true)
        ->set('service_fee_type', 'percent')
        ->set('service_fee_value', '10')
        ->call('save')
        ->assertHasNoErrors();

    expect((float) BranchServiceCharge::where('branch_id', $branch->id)->first()->service_fee_value)->toBe(10.0);
});
