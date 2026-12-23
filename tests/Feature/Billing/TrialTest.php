<?php

use App\Contracts\AsaasServiceInterface;
use App\Exceptions\SubscriptionBillingException;
use App\Jobs\ProcessAsaasWebhook;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Livewire\Onboarding\RegisterForm;
use App\Mail\BillingNotice;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\ActivationPaymentService;
use App\Services\Company\BillingLifecycleService;
use App\Services\Company\CompanyService;
use App\Services\Company\SubscriptionBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(fn () => Mail::fake());

function trialCompany(array $attributes = []): array
{
    $company = Company::create(array_merge([
        'name' => 'Loja em Teste',
        'slug' => 'loja-teste-'.uniqid(),
        'order_prefix' => 'TST',
        'plan' => 'essencial',
        'status' => 'ACTIVE',
        'active' => true,
        'trial_ends_at' => now()->addDays(7),
        'asaas_customer_id' => 'cus_teste',
    ], $attributes));

    $admin = User::factory()->create();
    $company->users()->attach($admin->id, ['role' => 'company_admin', 'branch_id' => null]);

    return [$company, $admin];
}

function paidCompany(array $attributes = []): array
{
    [$company, $admin] = trialCompany(array_merge([
        'trial_ends_at' => null,
        'setup_fee_paid_at' => now()->subMonth(),
        'asaas_subscription_id' => 'sub_paga',
        'subscription_payment_method' => 'CREDIT_CARD',
        'asaas_credit_card_token' => 'tok_salvo',
    ], $attributes));

    Subscription::create([
        'company_id' => $company->id,
        'asaas_subscription_id' => 'sub_paga',
        'plan' => 'essencial',
        'status' => 'active',
        'amount' => 59.0,
        'billing_cycle' => 'MONTHLY',
        'next_due_date' => now()->addDays(20)->toDateString(),
    ]);

    return [$company, $admin];
}

test('cadastro entra em teste grátis sem cobrar nada', function () {
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('createCustomer')->once()->andReturn('cus_novo');
        $mock->shouldNotReceive('createSubscription');
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    Livewire::test(RegisterForm::class)
        ->set('companyName', 'Loja Nova')
        ->set('slug', 'loja-nova')
        ->set('branchName', 'Matriz')
        ->set('branchPhone', '(11) 91234-5678')
        ->set('userName', 'Fulano Admin')
        ->set('userEmail', 'fulano@example.com')
        ->set('userPassword', 'SenhaForte1!')
        ->set('plan', 'veddi')
        ->set('termsAccepted', true)
        ->set('asaasCpfCnpj', '123.456.789-09')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.dashboard'));

    $company = Company::where('slug', 'loja-nova')->firstOrFail();

    expect($company->status)->toBe('ACTIVE')
        ->and($company->active)->toBeTrue()
        ->and($company->isOnTrial())->toBeTrue()
        ->and($company->trialDaysLeft())->toBe(7)
        ->and($company->setup_fee_paid_at)->toBeNull();
});

test('o plano grátis não existe no cadastro', function () {
    Livewire::test(RegisterForm::class)
        ->set('currentStep', 4)
        ->set('plan', 'free')
        ->set('termsAccepted', true)
        ->set('asaasCpfCnpj', '123.456.789-09')
        ->call('nextStep')
        ->assertHasErrors('plan');
});

test('teste avisa dois dias antes e suspende no fim, uma vez só', function () {
    [$company] = trialCompany();
    $this->mock(AsaasServiceInterface::class);

    $this->travel(5)->days();
    $this->travel(1)->hours();

    expect(app(BillingLifecycleService::class)->run()['reminded'])->toBe(1)
        ->and(app(BillingLifecycleService::class)->run()['reminded'])->toBe(0);

    $this->travel(3)->days();

    expect(app(BillingLifecycleService::class)->run()['expired'])->toBe(1)
        ->and(app(BillingLifecycleService::class)->run()['expired'])->toBe(0);

    $company->refresh();

    expect($company->status)->toBe('PENDING_PAYMENT')
        ->and($company->active)->toBeFalse()
        ->and(ActivationPaymentService::isAwaitingActivation($company))->toBeTrue()
        ->and(ActivationPaymentService::amountFor($company))->toBe(99.0 + 59.0)
        ->and(CompanyNotification::withoutGlobalScopes()->where('company_id', $company->id)->where('type', 'billing')->count())->toBe(2);

    Mail::assertQueued(BillingNotice::class, 2);
});

test('empresa paga não é afetada pelo comando', function () {
    [$company] = paidCompany();
    $this->mock(AsaasServiceInterface::class);

    $this->travel(40)->days();

    expect(app(BillingLifecycleService::class)->run())->toBe(['announced' => 0, 'reminded' => 0, 'expired' => 0, 'cancelled' => 0, 'setup_fees_charged' => 0]);
    expect($company->refresh()->status)->toBe('ACTIVE');
});

test('conta do antigo grátis é avisada e converte sem taxa de ativação', function () {
    [$company] = trialCompany([
        'setup_fee_paid_at' => now()->subYear(),
        'billing_notices' => ['free_ended' => null],
    ]);
    $this->mock(AsaasServiceInterface::class);

    expect(app(BillingLifecycleService::class)->run()['announced'])->toBe(1)
        ->and(app(BillingLifecycleService::class)->run()['announced'])->toBe(0)
        ->and(ActivationPaymentService::amountFor($company->refresh()))->toBe(59.0);
});

test('em teste não ativa módulo pago', function () {
    [$company] = trialCompany();
    $this->mock(AsaasServiceInterface::class);

    expect(fn () => app(SubscriptionBillingService::class)->activateModule($company, 'pdv', moduleBranch($company), null, null))
        ->toThrow(SubscriptionBillingException::class, 'Assine o plano');

    expect($company->refresh()->pdv_module_enabled)->toBeFalse();
});

test('em teste a troca de plano não cobra nada', function () {
    [$company, $admin] = trialCompany();
    app()->instance('current.company', $company);
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldNotReceive('createSubscription');
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    Livewire::actingAs($admin)->test(BillingSettings::class)
        ->call('confirmChangePlan', 'veddi')
        ->call('changePlan');

    $company->refresh();

    expect($company->plan->value)->toBe('veddi')
        ->and($company->isOnTrial())->toBeTrue();
});

test('cancelar mantém o acesso até o fim do ciclo e depois suspende', function () {
    [$company] = paidCompany();
    $nextCharge = now()->addDays(20)->toDateString();

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($nextCharge) {
        $mock->shouldReceive('getPendingSubscriptionPayments')->with('sub_paga')->andReturn([
            ['id' => 'pay_proxima', 'status' => 'PENDING', 'value' => 59.0, 'dueDate' => $nextCharge],
        ]);
        $mock->shouldReceive('getSubscription')->andReturn([
            'id' => 'sub_paga', 'status' => 'ACTIVE', 'deleted' => false, 'value' => 59.0, 'nextDueDate' => $nextCharge,
        ]);
        $mock->shouldReceive('getSubscriptionPayments')->andReturn([]);
        $mock->shouldReceive('cancelSubscription')->once()->with('sub_paga');
    });

    $endsAt = app(SubscriptionBillingService::class)->cancelPlan($company);

    expect($endsAt->toDateString())->toBe($nextCharge)
        ->and($company->refresh()->status)->toBe('ACTIVE')
        ->and($company->asaas_subscription_id)->toBeNull();

    expect(app(BillingLifecycleService::class)->run()['cancelled'])->toBe(0);

    $this->travel(21)->days();

    expect(app(BillingLifecycleService::class)->run()['cancelled'])->toBe(1);

    $company->refresh();

    expect($company->status)->toBe('CANCELLED')
        ->and($company->active)->toBeFalse()
        // Quem volta paga só a mensalidade: a taxa de ativação já foi paga.
        ->and(ActivationPaymentService::amountFor($company))->toBe(59.0);
});

test('desfazer o cancelamento recria a assinatura sem cobrar agora', function () {
    [$company] = paidCompany(['asaas_subscription_id' => null, 'cancels_at' => now()->addDays(10)->startOfDay()]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('createSubscription')->once()->andReturn([
            'id' => 'sub_retomada', 'value' => 59.0, 'nextDueDate' => now()->addDays(10)->toDateString(),
        ]);
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    app(SubscriptionBillingService::class)->resumePlan($company);

    $company->refresh();

    expect($company->cancels_at)->toBeNull()
        ->and($company->asaas_subscription_id)->toBe('sub_retomada');
});

test('pagamento antigo liquidando depois não recria a assinatura de conta cancelada', function () {
    [$company] = paidCompany(['asaas_setup_charge_id' => 'pay_ativacao', 'asaas_subscription_id' => null, 'status' => 'CANCELLED', 'active' => false, 'cancels_at' => now()->subDay()]);
    $this->mock(AsaasServiceInterface::class, fn ($mock) => $mock->shouldNotReceive('createSubscription'));

    (new ProcessAsaasWebhook('PAYMENT_RECEIVED', ['payment' => ['id' => 'pay_ativacao', 'customer' => 'cus_teste']]))->handle(app(CompanyService::class));

    expect($company->refresh()->status)->toBe('CANCELLED')
        ->and($company->asaas_subscription_id)->toBeNull();
});

test('quem volta e a gravação falha é reativado pelo webhook com a referência do ciclo', function () {
    [$company] = paidCompany(['asaas_subscription_id' => null, 'status' => 'CANCELLED', 'active' => false, 'cancels_at' => now()->subDay()->startOfDay()]);
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([
            ['id' => 'sub_volta', 'status' => 'ACTIVE', 'deleted' => false, 'value' => 59.0, 'nextDueDate' => now()->addMonth()->toDateString()],
        ]);
        $mock->shouldNotReceive('createSubscription');
    });

    (new ProcessAsaasWebhook('PAYMENT_CONFIRMED', ['payment' => [
        'id' => 'pay_volta', 'customer' => 'cus_teste', 'externalReference' => ActivationPaymentService::chargeReference($company),
    ]]))->handle(app(CompanyService::class));

    $company->refresh();

    expect($company->status)->toBe('ACTIVE')
        ->and($company->cancels_at)->toBeNull()
        ->and($company->asaas_subscription_id)->toBe('sub_volta');
});
