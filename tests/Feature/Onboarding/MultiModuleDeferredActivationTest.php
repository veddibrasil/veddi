<?php

use App\Contracts\AsaasServiceInterface;
use App\Livewire\Admin\Settings\ActivationPayment;
use App\Livewire\Onboarding\RegisterForm;
use App\Mail\BillingNotice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\LegalAcceptance;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\BillingLifecycleService;
use App\Services\Company\BranchModuleService;
use App\Services\Company\SetupProgress;
use App\Services\Company\SubscriptionBillingService;
use App\Support\Modules\ModuleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    config([
        'plans.trial_days' => 7,
        'plans.activation_billing_delay_days' => 7,
        'stock.enabled' => true,
        'stock.company_ids' => [],
        'delivery.enabled' => true,
        'delivery.company_ids' => [],
        'finance.enabled' => true,
        'finance.company_ids' => [],
    ]);
});

function createTrialCompanyWithBranch(array $companyOverrides = []): array
{
    $company = Company::create(array_merge([
        'name' => 'Hamburgueria Multi',
        'slug' => 'hamburgueria-multi-'.uniqid(),
        'order_prefix' => 'MLT',
        'plan' => 'veddi',
        'status' => 'ACTIVE',
        'active' => true,
        'trial_ends_at' => now()->addDays(7),
        'asaas_customer_id' => 'cus_multi',
        'owner_cpf_cnpj' => '52998224725',
        'subscription_payment_method' => 'CREDIT_CARD',
    ], $companyOverrides));

    $company->forceFill(['setup_state' => ['redirect' => false]])->save();

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'phone' => '(11) 99999-9999',
        'address' => 'Rua Teste',
        'city' => 'São Paulo',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $company->users()->attach($admin->id, ['role' => 'company_admin', 'branch_id' => null]);

    return [$company, $branch, $admin];
}

test('cadastro permite selecionar vários módulos no teste grátis sem cobrar, respeitando combo PDV+Fiscal', function () {
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('createCustomer')->once()->andReturn('cus_cadastro_multi');
        $mock->shouldNotReceive('createSubscription');
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    Livewire::test(RegisterForm::class)
        ->set('companyName', 'Pizzaria Multi')
        ->set('slug', 'pizzaria-multi')
        ->set('branchName', 'Matriz')
        ->set('branchPhone', '(11) 91234-5678')
        ->set('userName', 'Maria Admin')
        ->set('userEmail', 'maria@pizzariamulti.com')
        ->set('userPassword', 'SenhaForte1!')
        ->set('plan', 'veddi')
        ->set('selectedModules', ['pdv', 'fiscal', 'waiter', 'finance', 'delivery'])
        ->set('termsAccepted', true)
        ->set('asaasCpfCnpj', '529.982.247-25')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.dashboard'));

    $company = Company::where('slug', 'pizzaria-multi')->firstOrFail();
    $branch = Branch::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
    $access = app(ModuleAccess::class);
    $access->flush();

    expect([
        'trial' => $company->isOnTrial(),
        'flags' => [
            'pdv' => $company->pdv_module_enabled,
            'fiscal' => $company->fiscal_notes_enabled,
            'waiter' => $company->waiter_module_enabled,
            'stock' => $company->stock_module_enabled,
            'finance' => $company->finance_module_enabled,
            'delivery' => $company->delivery_module_enabled,
        ],
        'branch_modules' => collect(array_keys($access->modulesOf($branch->id)))->sort()->values()->all(),
    ])->toBe([
        'trial' => true,
        'flags' => [
            'pdv' => true,
            'fiscal' => true,
            'waiter' => true,
            'stock' => true,
            'finance' => true,
            'delivery' => true,
        ],
        'branch_modules' => ['delivery', 'finance', 'fiscal', 'pdv', 'stock', 'waiter'],
    ]);

    // Estoque incluído gratuitamente pelo combo PDV + Fiscal não soma no valor extra.
    $expectedExtra = AddonModulePricing::price('pdv')
        + AddonModulePricing::price('fiscal')
        + AddonModulePricing::price('waiter')
        + AddonModulePricing::price('finance')
        + AddonModulePricing::price('delivery');

    expect(AddonModulePricing::extraFor($company)['amount'])->toBe(round($expectedExtra, 2));

    // Primeiros Passos já nasce com todos os módulos adquiridos listados.
    $steps = app(SetupProgress::class)->steps($company, $branch);
    expect($steps)->toHaveKeys(['pdv', 'maquininha', 'garcom', 'fiscal', 'estoque', 'entregas', 'financeiro']);
});

test('cadastro ignora módulos bloqueados por feature flag e garçom sem PDV', function () {
    config([
        'finance.enabled' => false,
        'delivery.enabled' => false,
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('createCustomer')->once()->andReturn('cus_tamper');
    });

    Livewire::test(RegisterForm::class)
        ->set('companyName', 'Loja Tamper')
        ->set('slug', 'loja-tamper')
        ->set('branchName', 'Matriz')
        ->set('branchPhone', '(11) 91234-5678')
        ->set('userName', 'Carlos Admin')
        ->set('userEmail', 'carlos@lojatamper.com')
        ->set('userPassword', 'SenhaForte1!')
        ->set('plan', 'veddi')
        ->set('selectedModules', ['waiter', 'finance', 'delivery', 'kiosk', 'inexistente'])
        ->set('termsAccepted', true)
        ->set('asaasCpfCnpj', '529.982.247-25')
        ->call('submit')
        ->assertHasNoErrors();

    $company = Company::where('slug', 'loja-tamper')->firstOrFail();

    expect($company->kiosk_module_enabled)->toBeTrue()
        ->and($company->waiter_module_enabled)->toBeFalse()
        ->and($company->finance_module_enabled)->toBeFalse()
        ->and($company->delivery_module_enabled)->toBeFalse();
});

test('ativação permite selecionar vários módulos de uma vez, ativa imediatamente e agenda cobrança para D+7', function () {
    [$company, $branch, $admin] = createTrialCompanyWithBranch();

    $expectedExtra = round(
        AddonModulePricing::price('pdv')
        + AddonModulePricing::price('fiscal')
        + AddonModulePricing::price('finance')
        + AddonModulePricing::price('delivery'),
        2,
    );
    $expectedMonthly = round($company->plan->monthlyPrice() + $expectedExtra, 2);
    $expectedDueDate = now()->addDays(7)->toDateString();

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($expectedExtra, $expectedMonthly, $expectedDueDate) {
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        $mock->shouldReceive('createSubscription')
            ->once()
            ->withArgs(fn ($customerId, $plan, $billingType, $creditCard, $holderInfo, $nextDueDate, $extraAmount) => $billingType === 'CREDIT_CARD'
                && $creditCard !== null
                && $nextDueDate === $expectedDueDate
                && abs($extraAmount - $expectedExtra) < 0.01)
            ->andReturn([
                'id' => 'sub_multi_d7',
                'value' => $expectedMonthly,
                'nextDueDate' => $expectedDueDate,
                'creditCard' => [
                    'creditCardToken' => 'tok_multi_d7',
                    'creditCardNumber' => '2220',
                    'creditCardBrand' => 'VISA',
                ],
            ]);
        // Nenhuma cobrança imediata no D0!
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::test(ActivationPayment::class)
        ->set("moduleGrid.{$branch->id}.pdv", true)
        ->set("moduleGrid.{$branch->id}.fiscal", true)
        ->set("moduleGrid.{$branch->id}.finance", true)
        ->set("moduleGrid.{$branch->id}.delivery", true)
        ->set('cardHolderName', 'FULANO ADMIN')
        ->set('cardCpfCnpj', '529.982.247-25')
        ->set('cardPostalCode', '01001-000')
        ->set('cardAddressNumber', '100')
        ->call('submitCard', ['number' => '4539 6560 4839 2220', 'expiry' => '12/35', 'cvv' => '123'])
        ->assertSet('cardError', null)
        ->assertRedirect(route('admin.setup'));

    $company->refresh();
    app(ModuleAccess::class)->flush();

    expect($company->status)->toBe('ACTIVE')
        ->and($company->active)->toBeTrue()
        ->and($company->trial_ends_at)->toBeNull()
        ->and($company->asaas_subscription_id)->toBe('sub_multi_d7')
        ->and($company->asaas_credit_card_token)->toBe('tok_multi_d7')
        ->and($company->setup_fee_paid_at)->toBeNull()
        ->and($company->setup_fee_due_at?->toDateString())->toBe($expectedDueDate)
        ->and($company->pdv_module_enabled)->toBeTrue()
        ->and($company->fiscal_notes_enabled)->toBeTrue()
        ->and($company->stock_module_enabled)->toBeTrue()
        ->and($company->finance_module_enabled)->toBeTrue()
        ->and($company->delivery_module_enabled)->toBeTrue()
        ->and(Subscription::where('company_id', $company->id)->where('asaas_subscription_id', 'sub_multi_d7')->first()?->amount)->toEqual($expectedMonthly)
        ->and(LegalAcceptance::where('company_id', $company->id)->where('context', 'subscription')->exists())->toBeTrue();
});

test('ativação D+7 com cartão recusado não ativa módulos nem a conta', function () {
    [$company, $branch, $admin] = createTrialCompanyWithBranch([
        'status' => 'PENDING_PAYMENT',
        'active' => false,
        'trial_ends_at' => now()->subDay(),
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        $mock->shouldReceive('createSubscription')->once()->andThrow(new RuntimeException('Cartão recusado', 400));
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::test(ActivationPayment::class)
        ->set("moduleGrid.{$branch->id}.pdv", true)
        ->set("moduleGrid.{$branch->id}.finance", true)
        ->set('cardHolderName', 'FULANO ADMIN')
        ->set('cardCpfCnpj', '529.982.247-25')
        ->set('cardPostalCode', '01001-000')
        ->set('cardAddressNumber', '100')
        ->call('submitCard', ['number' => '4539 6560 4839 2220', 'expiry' => '12/35', 'cvv' => '123'])
        ->assertSet('cardSuccess', false);

    $company->refresh();

    expect($company->status)->toBe('PENDING_PAYMENT')
        ->and($company->asaas_subscription_id)->toBeNull()
        ->and($company->setup_fee_due_at)->toBeNull()
        ->and($company->pdv_module_enabled)->toBeFalse()
        ->and($company->finance_module_enabled)->toBeFalse();
});

test('cancelar antes do D+7 cancela a assinatura e a taxa de ativação agendada sem cobrar nada', function () {
    [$company, $branch] = createTrialCompanyWithBranch([
        'trial_ends_at' => null,
        'asaas_subscription_id' => 'sub_d7_cancel',
        'asaas_credit_card_token' => 'tok_d7',
        'setup_fee_paid_at' => null,
        'setup_fee_due_at' => now()->addDays(7)->startOfDay(),
    ]);

    $dueDate = now()->addDays(7)->toDateString();

    Subscription::create([
        'company_id' => $company->id,
        'asaas_subscription_id' => 'sub_d7_cancel',
        'plan' => 'veddi',
        'status' => 'active',
        'amount' => 198.0,
        'billing_cycle' => 'MONTHLY',
        'next_due_date' => $dueDate,
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($dueDate) {
        $mock->shouldReceive('getSubscription')->with('sub_d7_cancel')->andReturn([
            'id' => 'sub_d7_cancel', 'status' => 'ACTIVE', 'deleted' => false, 'value' => 198.0, 'nextDueDate' => $dueDate, 'billingType' => 'CREDIT_CARD',
        ]);
        $mock->shouldReceive('getPendingSubscriptionPayments')->with('sub_d7_cancel')->andReturn([
            ['id' => 'pay_pendente', 'status' => 'PENDING', 'value' => 198.0, 'dueDate' => $dueDate],
        ]);
        $mock->shouldReceive('cancelSubscription')->once()->with('sub_d7_cancel');
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    app(SubscriptionBillingService::class)->cancelPlan($company);

    $company->refresh();
    expect($company->asaas_subscription_id)->toBeNull()
        ->and($company->setup_fee_due_at)->toBeNull()
        ->and($company->cancels_at?->toDateString())->toBe($dueDate);

    // Mesmo após passar os 7 dias, nenhuma taxa de ativação é cobrada.
    $this->travel(8)->days();
    $result = app(BillingLifecycleService::class)->run();

    expect($result['setup_fees_charged'])->toBe(0)
        ->and($result['cancelled'])->toBe(1)
        ->and($company->refresh()->status)->toBe('CANCELLED');
});

test('no D+7 o ciclo cobra a taxa de ativação única uma vez no cartão salvo e é idempotente', function () {
    [$company] = createTrialCompanyWithBranch([
        'trial_ends_at' => null,
        'asaas_subscription_id' => 'sub_d7_charge',
        'asaas_credit_card_token' => 'tok_d7_valid',
        'setup_fee_paid_at' => null,
        'setup_fee_due_at' => now()->addDays(7)->startOfDay(),
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($company) {
        $mock->shouldReceive('getPaymentsByReference')
            ->once()
            ->with('cus_multi', "setup_fee_{$company->id}")
            ->andReturn([]);
        $mock->shouldReceive('createCreditCardCharge')
            ->once()
            ->withArgs(fn ($customerId, $amount, $desc, $ref, $card, $holder, $inst, $token) => $customerId === 'cus_multi'
                && abs($amount - 99.0) < 0.01
                && $ref === "setup_fee_{$company->id}"
                && $token === 'tok_d7_valid')
            ->andReturn(['id' => 'pay_setup_d7', 'status' => 'CONFIRMED']);
    });

    // Antes do D+7 não cobra.
    expect(app(BillingLifecycleService::class)->run()['setup_fees_charged'])->toBe(0);

    // No D+7 cobra uma vez.
    $this->travel(7)->days();
    expect(app(BillingLifecycleService::class)->run()['setup_fees_charged'])->toBe(1);

    // Rodada seguinte não cobra novamente.
    expect(app(BillingLifecycleService::class)->run()['setup_fees_charged'])->toBe(0);

    $company->refresh();
    expect($company->setup_fee_paid_at)->not->toBeNull()
        ->and($company->setup_fee_due_at)->toBeNull()
        ->and($company->asaas_setup_charge_id)->toBe('pay_setup_d7');
});

test('taxa de ativação D+7 recusada marca empresa em atraso e avisa admin sem entrar em loop de cobrança', function () {
    [$company] = createTrialCompanyWithBranch([
        'trial_ends_at' => null,
        'asaas_subscription_id' => 'sub_d7_decline',
        'asaas_credit_card_token' => 'tok_d7_sem_saldo',
        'setup_fee_paid_at' => null,
        'setup_fee_due_at' => now()->subHour(),
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getPaymentsByReference')->once()->andReturn([]);
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn([
            'id' => 'pay_declined',
            'status' => 'DECLINED',
            'creditCard' => ['declineReason' => 'Saldo insuficiente'],
        ]);
    });

    expect(app(BillingLifecycleService::class)->run()['setup_fees_charged'])->toBe(0);
    // Segunda execução não tenta cobrar novamente.
    expect(app(BillingLifecycleService::class)->run()['setup_fees_charged'])->toBe(0);

    $company->refresh();
    expect($company->status)->toBe('OVERDUE')
        ->and($company->setup_fee_due_at)->toBeNull()
        ->and($company->setup_fee_paid_at)->toBeNull()
        ->and(isset($company->billing_notices['deferred_setup_failed']))->toBeTrue()
        ->and(CompanyNotification::withoutGlobalScopes()->where('company_id', $company->id)->where('type', 'billing')->exists())->toBeTrue();

    Mail::assertQueued(BillingNotice::class, 1);
});

test('BranchModuleService::normalizeActivationSelection preserva cortesia e aplica combo e dependências', function () {
    [$company, $branch] = createTrialCompanyWithBranch();
    $service = app(BranchModuleService::class);
    $service->enable($branch, 'kiosk', complimentary: true);

    $normalized = $service->normalizeActivationSelection($company, [
        $branch->id => [
            'pdv' => true,
            'fiscal' => true,
            'waiter' => true,
            'kiosk' => true,
        ],
    ]);

    expect($normalized['grid'][$branch->id]['pdv'])->toBe('paid')
        ->and($normalized['grid'][$branch->id]['fiscal'])->toBe('paid')
        ->and($normalized['grid'][$branch->id]['waiter'])->toBe('paid')
        ->and($normalized['grid'][$branch->id]['stock'])->toBe('paid')
        ->and($normalized['grid'][$branch->id]['kiosk'])->toBe('complimentary');

    // Sem PDV, garçom é removido automaticamente.
    $withoutPdv = $service->normalizeActivationSelection($company, [
        $branch->id => [
            'pdv' => false,
            'waiter' => true,
        ],
    ]);

    expect($withoutPdv['grid'][$branch->id]['waiter'])->toBe('off');
});

test('webhook de cobrança avulsa de módulo durante D+0..D+6 não quita a taxa de ativação adiada', function () {
    [$company] = createTrialCompanyWithBranch([
        'trial_ends_at' => null,
        'asaas_subscription_id' => 'sub_d7_webhook',
        'asaas_credit_card_token' => 'tok_d7',
        'setup_fee_paid_at' => null,
        'setup_fee_due_at' => now()->addDays(5)->startOfDay(),
    ]);

    (new \App\Jobs\ProcessAsaasWebhook('PAYMENT_CONFIRMED', [
        'payment' => [
            'id' => 'pay_prorata_modulo',
            'customer' => 'cus_multi',
            'subscription' => null,
            'externalReference' => "pdv_module_activation_{$company->id}",
        ],
    ]))->handle(app(\App\Services\Company\CompanyService::class));

    $company->refresh();
    expect($company->setup_fee_paid_at)->toBeNull()
        ->and($company->setup_fee_due_at)->not->toBeNull();
});

test('cancelar e desfazer cancelamento durante D+0..D+6 restaura setup_fee_due_at sem isentar a taxa', function () {
    $dueDate = now()->addDays(5)->startOfDay();
    [$company] = createTrialCompanyWithBranch([
        'trial_ends_at' => null,
        'asaas_subscription_id' => null,
        'asaas_credit_card_token' => 'tok_d7_resume',
        'setup_fee_paid_at' => null,
        'setup_fee_due_at' => null,
        'cancels_at' => $dueDate,
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($dueDate) {
        $mock->shouldReceive('createSubscription')->once()->andReturn([
            'id' => 'sub_retomada_d7',
            'value' => 99.0,
            'nextDueDate' => $dueDate->toDateString(),
        ]);
    });

    app(SubscriptionBillingService::class)->resumePlan($company);

    $company->refresh();
    expect($company->cancels_at)->toBeNull()
        ->and($company->setup_fee_due_at?->toDateString())->toBe($dueDate->toDateString());
});

test('atualizar cartão após recusa da taxa D+7 quita a taxa, salva token e reativa a conta', function () {
    [$company] = createTrialCompanyWithBranch([
        'status' => 'OVERDUE',
        'overdue_since' => now()->toDateString(),
        'trial_ends_at' => null,
        'asaas_subscription_id' => 'sub_overdue_setup',
        'asaas_credit_card_token' => 'tok_velho',
        'setup_fee_paid_at' => null,
        'setup_fee_due_at' => null,
        'billing_notices' => ['deferred_setup_failed' => now()->subHour()->toDateTimeString()],
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($company) {
        $mock->shouldReceive('getSubscription')->with('sub_overdue_setup')->andReturn([
            'id' => 'sub_overdue_setup', 'status' => 'ACTIVE', 'deleted' => false, 'value' => 99.0,
            'nextDueDate' => now()->addMonth()->toDateString(), 'billingType' => 'CREDIT_CARD',
        ]);
        $mock->shouldReceive('getCustomerOverduePayments')->with('cus_multi')->andReturn([]);
        $mock->shouldReceive('getPaymentsByReference')->with('cus_multi', "setup_fee_{$company->id}")->andReturn([]);
        $mock->shouldReceive('createCreditCardCharge')
            ->once()
            ->withArgs(fn ($customerId, $amount, $desc, $ref) => $customerId === 'cus_multi' && abs($amount - 99.0) < 0.01 && $ref === "setup_fee_{$company->id}")
            ->andReturn([
                'id' => 'pay_setup_quitado',
                'status' => 'CONFIRMED',
                'creditCard' => ['creditCardToken' => 'tok_novo', 'creditCardNumber' => '1111', 'creditCardBrand' => 'VISA'],
            ]);
        $mock->shouldReceive('updateSubscriptionCreditCard')->once()->andReturn([
            'creditCard' => ['creditCardToken' => 'tok_novo', 'creditCardNumber' => '1111', 'creditCardBrand' => 'VISA'],
        ]);
    });

    $service = app(SubscriptionBillingService::class);
    $quote = $service->quoteCardUpdate($company);
    expect($quote['overdue_count'])->toBe(1)->and($quote['overdue_total'])->toBe(99.0);

    $result = $service->updateCard(
        $company,
        new \App\DTOs\CreditCardDTO('FULANO', '4539656048392220', '12', '2035', '123'),
        new \App\DTOs\CreditCardHolderDTO('Fulano', 'fulano@example.com', '52998224725', '01001000', '1', '11999999999', '11999999999'),
        '127.0.0.1',
    );

    $company->refresh();
    expect($result['reactivated'])->toBeTrue()
        ->and($result['paid_count'])->toBe(1)
        ->and($company->status)->toBe('ACTIVE')
        ->and($company->setup_fee_paid_at)->not->toBeNull()
        ->and($company->asaas_setup_charge_id)->toBe('pay_setup_quitado')
        ->and($company->asaas_credit_card_token)->toBe('tok_novo')
        ->and(isset($company->billing_notices['deferred_setup_failed']))->toBeFalse();
});

test('empresa cancelada ou que já usou carência D+7 não recebe novos 7 dias grátis na reativação', function () {
    [$company, $branch, $admin] = createTrialCompanyWithBranch([
        'status' => 'CANCELLED',
        'active' => false,
        'trial_ends_at' => null,
        'cancels_at' => now()->subDay(),
        'setup_fee_paid_at' => null,
        'billing_notices' => ['deferred_activation_used' => now()->subDays(10)->toDateTimeString()],
    ]);

    expect(\App\Services\Company\ActivationPaymentService::canUseDeferredActivation($company))->toBeFalse();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getPaymentsByReference')->andReturn([]);
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        $mock->shouldReceive('createSubscription')->once()->andReturn([
            'id' => 'sub_imediata', 'value' => 99.0, 'nextDueDate' => now()->addMonthNoOverflow()->toDateString(),
        ]);
        // Cobra na hora: não ganha outros 7 dias grátis.
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn([
            'id' => 'pay_imediato', 'status' => 'CONFIRMED', 'creditCard' => ['creditCardToken' => 'tok_imediato'],
        ]);
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::test(ActivationPayment::class)
        ->set('cardHolderName', 'FULANO ADMIN')
        ->set('cardCpfCnpj', '529.982.247-25')
        ->set('cardPostalCode', '01001-000')
        ->set('cardAddressNumber', '100')
        ->call('submitCard', ['number' => '4539 6560 4839 2220', 'expiry' => '12/35', 'cvv' => '123'])
        ->assertSet('cardError', null);

    expect($company->refresh()->setup_fee_paid_at)->not->toBeNull()
        ->and($company->setup_fee_due_at)->toBeNull();
});

test('erro 429 ou análise de risco na taxa D+7 não marca empresa em atraso nem apaga setup_fee_due_at', function () {
    [$company] = createTrialCompanyWithBranch([
        'trial_ends_at' => null,
        'asaas_subscription_id' => 'sub_d7_risk',
        'asaas_credit_card_token' => 'tok_d7_risk',
        'setup_fee_paid_at' => null,
        'setup_fee_due_at' => now()->subHour(),
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getPaymentsByReference')->twice()->andReturn([]);
        $mock->shouldReceive('createCreditCardCharge')->once()->andThrow(new RuntimeException('Rate limit', 429));
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn(['id' => 'pay_risk_1', 'status' => 'AWAITING_RISK_ANALYSIS']);
    });

    // 1ª chamada: 429 -> falha temporária, mantém setup_fee_due_at e status ACTIVE.
    expect(app(BillingLifecycleService::class)->run()['setup_fees_charged'])->toBe(0);
    expect($company->refresh()->status)->toBe('ACTIVE')
        ->and($company->setup_fee_due_at)->not->toBeNull();

    // 2ª chamada: AWAITING_RISK_ANALYSIS -> guarda charge id sem marcar OVERDUE.
    expect(app(BillingLifecycleService::class)->run()['setup_fees_charged'])->toBe(0);
    expect($company->refresh()->status)->toBe('ACTIVE')
        ->and($company->asaas_setup_charge_id)->toBe('pay_risk_1')
        ->and($company->setup_fee_due_at)->not->toBeNull();
});

test('cadastro permite incluir maquininhas junto com o PDV e ignora maquininhas sem PDV', function () {
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('createCustomer')->twice()->andReturn('cus_maq_1', 'cus_maq_2');
    });

    Livewire::test(RegisterForm::class)
        ->set('companyName', 'Lanchonete Maq')
        ->set('slug', 'lanchonete-maq')
        ->set('branchName', 'Matriz')
        ->set('branchPhone', '(11) 91234-5678')
        ->set('userName', 'João Maq')
        ->set('userEmail', 'joao@lanchonetemaq.com')
        ->set('userPassword', 'SenhaForte1!')
        ->set('plan', 'veddi')
        ->set('selectedModules', ['pdv'])
        ->call('incrementTerminals')
        ->call('incrementTerminals')
        ->assertSet('cardTerminals', 2)
        ->set('termsAccepted', true)
        ->set('asaasCpfCnpj', '529.982.247-25')
        ->call('submit')
        ->assertHasNoErrors();

    $company = Company::where('slug', 'lanchonete-maq')->firstOrFail();
    $terminals = \App\Models\PaymentTerminal::withoutGlobalScopes()->where('company_id', $company->id)->get();

    expect($terminals)->toHaveCount(2)
        ->and($terminals->every(fn ($t) => $t->status === \App\Models\PaymentTerminal::STATUS_PENDING && ! $t->billing_exempt))->toBeTrue()
        ->and(AddonModulePricing::billableTerminalCount($company))->toBe(2);

    // Sem PDV, maquininha não é criada mesmo com tentativa direta de tampering.
    Livewire::test(RegisterForm::class)
        ->set('companyName', 'Sem PDV Maq')
        ->set('slug', 'sem-pdv-maq')
        ->set('branchName', 'Matriz')
        ->set('branchPhone', '(11) 91234-5678')
        ->set('userName', 'Ana Sem PDV')
        ->set('userEmail', 'ana@sempdvmaq.com')
        ->set('userPassword', 'SenhaForte1!')
        ->set('plan', 'veddi')
        ->set('selectedModules', ['fiscal'])
        ->set('cardTerminals', 3)
        ->set('termsAccepted', true)
        ->set('asaasCpfCnpj', '529.982.247-25')
        ->call('submit')
        ->assertHasNoErrors();

    $companyNoPdv = Company::where('slug', 'sem-pdv-maq')->firstOrFail();
    expect(\App\Models\PaymentTerminal::withoutGlobalScopes()->where('company_id', $companyNoPdv->id)->count())->toBe(0);
});

test('ativação D+7 inclui maquininhas na mesma assinatura, cria vagas prontas para QR e ignora filial alheia', function () {
    [$company, $branch, $admin] = createTrialCompanyWithBranch();
    [$otherCompany, $otherBranch] = createTrialCompanyWithBranch();

    $expectedExtra = round(AddonModulePricing::price('pdv') + (2 * AddonModulePricing::terminalPrice()), 2);
    $expectedMonthly = round($company->plan->monthlyPrice() + $expectedExtra, 2);
    $expectedDueDate = now()->addDays(7)->toDateString();

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($expectedExtra, $expectedMonthly, $expectedDueDate) {
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        $mock->shouldReceive('createSubscription')
            ->once()
            ->withArgs(fn ($customerId, $plan, $billingType, $creditCard, $holderInfo, $nextDueDate, $extraAmount, $extraDescription) => $billingType === 'CREDIT_CARD'
                && $nextDueDate === $expectedDueDate
                && abs($extraAmount - $expectedExtra) < 0.01
                && str_contains($extraDescription, 'Maquininhas x 2'))
            ->andReturn([
                'id' => 'sub_com_maq',
                'value' => $expectedMonthly,
                'nextDueDate' => $expectedDueDate,
                'creditCard' => ['creditCardToken' => 'tok_maq_d7', 'creditCardNumber' => '2220', 'creditCardBrand' => 'VISA'],
            ]);
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::test(ActivationPayment::class)
        ->set("moduleGrid.{$branch->id}.pdv", true)
        ->call('incrementBranchTerminals', $branch->id)
        ->call('incrementBranchTerminals', $branch->id)
        // Tentativa de injetar filial de outra empresa é ignorada.
        ->set("terminalCounts.{$otherBranch->id}", 5)
        ->set('cardHolderName', 'FULANO ADMIN')
        ->set('cardCpfCnpj', '529.982.247-25')
        ->set('cardPostalCode', '01001-000')
        ->set('cardAddressNumber', '100')
        ->call('submitCard', ['number' => '4539 6560 4839 2220', 'expiry' => '12/35', 'cvv' => '123'])
        ->assertSet('cardError', null)
        ->assertRedirect(route('admin.setup'));

    $company->refresh();

    expect(AddonModulePricing::billableTerminalCount($company, $branch->id))->toBe(2)
        ->and(AddonModulePricing::billableTerminalCount($otherCompany))->toBe(0);

    // Passo Maquininha nos Primeiros Passos fica pendente pedindo para gerar o QR da vaga contratada.
    $steps = app(SetupProgress::class)->steps($company, $branch);
    expect($steps['maquininha']['done'])->toBeFalse()
        ->and($steps['maquininha']['missing'])->toContain('Gerar o QR e vincular a maquininha contratada no aparelho');

    // Gerar o QR da vaga já contratada na tela de Maquininhas NÃO cobra no Asaas novamente.
    \Illuminate\Support\Facades\Http::fake([
        '*/customers' => \Illuminate\Support\Facades\Http::response(['activationCode' => 'ACT-123'], 201),
        '*/qrcode' => \Illuminate\Support\Facades\Http::response(['qrCode' => 'QR-VAGA-PAGA', 'expiresAt' => now()->addMinutes(5)->timestamp], 201),
    ]);

    $terminal = \App\Models\PaymentTerminal::withoutGlobalScopes()
        ->where('company_id', $company->id)
        ->where('branch_id', $branch->id)
        ->firstOrFail();

    Livewire::actingAs($admin)
        ->test(\App\Livewire\Admin\Settings\CardTerminalSettings::class, ['branch' => $branch])
        ->assertSee('Gerar QR de vínculo')
        ->call('restartLinking', $terminal->id)
        ->assertSet('qrCode', 'QR-VAGA-PAGA');
});
