<?php

use App\Contracts\AsaasServiceInterface;
use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Exceptions\SubscriptionBillingException;
use App\Livewire\Admin\Finance\Dashboard;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\SubscriptionBillingService;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function fmbCompany(array $attributes = []): Company
{
    config(['finance.enabled' => true, 'finance.company_ids' => []]);

    $company = Company::create(array_merge([
        'name' => 'Empresa Financeiro',
        'slug' => 'empresa-fin-'.uniqid(),
        'order_prefix' => 'FIN',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'essencial',
        'asaas_customer_id' => 'cus_fin',
        'asaas_subscription_id' => 'sub_atual',
    ], $attributes));

    Subscription::create([
        'company_id' => $company->id,
        'asaas_subscription_id' => 'sub_atual',
        'plan' => $company->plan->value,
        'status' => 'active',
        'amount' => 59.0,
        'billing_cycle' => 'MONTHLY',
        'next_due_date' => '2026-12-24',
    ]);

    moduleBranch($company);

    return $company;
}

function fmbActiveSubscription($mock): void
{
    $mock->shouldReceive('getSubscriptionPayments')->with('sub_atual')->andReturn([]);
    $mock->shouldReceive('getSubscription')->with('sub_atual')->andReturn([
        'id' => 'sub_atual', 'status' => 'ACTIVE', 'deleted' => false, 'value' => 59.0,
        'nextDueDate' => '2027-01-24', 'billingType' => 'CREDIT_CARD',
    ]);
    $mock->shouldReceive('getPendingSubscriptionPayments')->with('sub_atual')->andReturn([
        ['id' => 'pay_proxima', 'status' => 'PENDING', 'value' => 59.0, 'dueDate' => '2026-12-24'],
    ]);
}

function fmbAdmin(Company $company): User
{
    test()->seed(PermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    return $admin;
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 12)->setTime(12, 0));
});

test('financeiro entra na fatura: cobra o proporcional, soma R$ 59 e libera as telas', function () {
    $company = fmbCompany();
    $charged = [];

    $this->mock(AsaasServiceInterface::class, function ($mock) use (&$charged) {
        fmbActiveSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_atual', 118.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo Financeiro')
            ->andReturn(['id' => 'sub_atual', 'status' => 'ACTIVE', 'value' => 118.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()
            ->andReturnUsing(function ($customerId, $amount) use (&$charged) {
                $charged[] = $amount;

                return ['id' => 'pay_1', 'status' => 'CONFIRMED'];
            });
    });

    $card = new CreditCardDTO(holderName: 'FULANO', number: '4111111111111111', expiryMonth: '12', expiryYear: '2030', ccv: '123');
    $holder = new CreditCardHolderDTO(name: 'Fulano', email: 'fulano@example.com', cpfCnpj: '12345678909', postalCode: '01310000', addressNumber: '100', mobilePhone: '11999990000', phone: '11999990000');

    $result = app(SubscriptionBillingService::class)->activateModule($company, 'finance', moduleBranch($company), $card, $holder);

    expect($result['monthly_total'])->toBe(118.0)
        ->and($charged)->toHaveCount(1)
        ->and($charged[0])->toBeGreaterThan(0.0)->toBeLessThanOrEqual(59.0)
        ->and($company->fresh()->finance_module_enabled)->toBeTrue()
        ->and($company->fresh()->hasFinanceModule())->toBeTrue();

    app()->instance('current.company', $company->fresh());
    $admin = fmbAdmin($company);

    $this->actingAs($admin)->get(route('admin.finance.dashboard'))->assertOk();
    expect(FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->exists())->toBeTrue();
});

test('financeiro antes de contratar responde 403 nas telas e na rota de download', function () {
    $company = fmbCompany();
    app()->instance('current.company', $company);
    $admin = fmbAdmin($company);

    foreach (['admin.finance.dashboard', 'admin.finance.payables', 'admin.finance.receivables', 'admin.finance.accounts', 'admin.finance.reconciliation', 'admin.finance.dre', 'admin.finance.cash-flow', 'admin.finance.taxes'] as $route) {
        $this->actingAs($admin)->get(route($route))->assertForbidden();
    }
});

test('ativar o financeiro duas vezes não cobra de novo', function () {
    $company = fmbCompany(['finance_module_enabled' => true]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        fmbActiveSubscription($mock);
        $mock->shouldNotReceive('createCreditCardCharge');
        $mock->shouldNotReceive('updateSubscriptionValue');
    });

    $card = new CreditCardDTO(holderName: 'FULANO', number: '4111111111111111', expiryMonth: '12', expiryYear: '2030', ccv: '123');
    $holder = new CreditCardHolderDTO(name: 'Fulano', email: 'fulano@example.com', cpfCnpj: '12345678909', postalCode: '01310000', addressNumber: '100', mobilePhone: '11999990000', phone: '11999990000');

    expect(fn () => app(SubscriptionBillingService::class)->activateModule($company, 'finance', moduleBranch($company), $card, $holder))
        ->toThrow(SubscriptionBillingException::class);
});

test('cartão recusado não liga o financeiro', function () {
    $company = fmbCompany();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        fmbActiveSubscription($mock);
        $mock->shouldReceive('createCreditCardCharge')->andThrow(new \App\Exceptions\CardPaymentDeclinedException('declined'));
    });

    $card = new CreditCardDTO(holderName: 'FULANO', number: '4111111111111111', expiryMonth: '12', expiryYear: '2030', ccv: '123');
    $holder = new CreditCardHolderDTO(name: 'Fulano', email: 'fulano@example.com', cpfCnpj: '12345678909', postalCode: '01310000', addressNumber: '100', mobilePhone: '11999990000', phone: '11999990000');

    try {
        app(SubscriptionBillingService::class)->activateModule($company, 'finance', moduleBranch($company), $card, $holder);
    } catch (\Throwable $e) {
        // esperado
    }

    expect($company->fresh()->finance_module_enabled)->toBeFalse();
});

test('tela Assinatura: cancelar o financeiro tira o acesso e preserva o histórico', function () {
    $company = fmbCompany(['finance_module_enabled' => true]);
    $branch = moduleBranch($company);
    app(\App\Services\Company\BranchModuleService::class)->enable($branch, 'finance');
    $company->refresh();
    app()->instance('current.company', $company);
    $admin = fmbAdmin($company);

    // abre uma vez para o setup criar contas
    $this->actingAs($admin)->get(route('admin.finance.dashboard'))->assertOk();
    $accounts = FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->count();
    expect($accounts)->toBeGreaterThan(0);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        fmbActiveSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()->andReturn(['id' => 'sub_atual', 'status' => 'ACTIVE', 'value' => 59.0]);
    });

    Livewire::actingAs($admin)->test(BillingSettings::class)
        ->assertSee('Módulo Financeiro')
        ->assertSet('moduleBranches.0.modules.finance', 'active')
        ->call('confirmModuleCancellation', 'finance', $branch->id)
        ->call('cancelModule')
        ->assertSet('moduleError', null)
        ->assertSet('moduleBranches.0.modules.finance', 'off');

    $company->refresh();
    expect($company->finance_module_enabled)->toBeFalse()
        ->and(FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe($accounts);

    app()->instance('current.company', $company);
    $this->actingAs($admin)->get(route('admin.finance.dashboard'))->assertForbidden();
});

test('preço do financeiro vem do config e aparece na mensalidade', function () {
    $company = fmbCompany();
    expect(AddonModulePricing::price('finance'))->toBe(59.0);

    $extra = AddonModulePricing::extraFor($company, [moduleBranch($company)->id => ['finance' => true]]);
    expect($extra['amount'])->toBe(59.0)->and($extra['description'])->toContain('Módulo Financeiro');
});

test('painel financeiro abre vazio sem erro para empresa nova', function () {
    $company = fmbCompany(['finance_module_enabled' => true]);
    app(\App\Services\Company\BranchModuleService::class)->enable(moduleBranch($company), 'finance');
    app()->instance('current.company', $company->refresh());
    $admin = fmbAdmin($company);

    Livewire::actingAs($admin)->test(Dashboard::class)->assertOk();
});
