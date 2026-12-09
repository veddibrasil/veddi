<?php

use App\Contracts\AsaasServiceInterface;
use App\Events\CompanyActivated;
use App\Livewire\Admin\Settings\ActivationPayment;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Livewire\Onboarding\RegisterForm;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function pendingActivationCompany(array $overrides = []): array
{
    $company = Company::create(array_merge([
        'name' => 'Loja Pendente',
        'slug' => 'loja-pendente-'.uniqid(),
        'order_prefix' => 'PEN',
        'plan' => 'essencial',
        'status' => 'PENDING_PAYMENT',
        'active' => false,
        'asaas_customer_id' => 'cus_pendente',
        'owner_cpf_cnpj' => '52998224725',
        'subscription_payment_method' => 'CREDIT_CARD',
    ], $overrides));
    $admin = User::factory()->create();
    $company->users()->attach($admin->id, ['role' => 'company_admin', 'branch_id' => null]);

    return [$company, $admin];
}

function fakeApprovedActivation(): void
{
    $asaas = Mockery::mock(AsaasServiceInterface::class);
    $asaas->shouldReceive('getPaymentsByReference')->andReturn([]);
    $asaas->shouldReceive('getSubscriptionsByReference')->andReturn([]);
    $asaas->shouldReceive('createSubscription')->once()->andReturn([
        'id' => 'sub_recuperada', 'value' => 59.0, 'nextDueDate' => now()->addMonth()->toDateString(),
    ]);
    $asaas->shouldReceive('createCreditCardCharge')->once()->andReturn([
        'id' => 'pay_recuperado', 'status' => 'CONFIRMED',
    ]);
    app()->instance(AsaasServiceInterface::class, $asaas);
}

function payActivation($component)
{
    return $component
        ->set('cardHolderName', 'FULANO ADMIN')
        ->set('cardCpfCnpj', '529.982.247-25')
        ->set('cardPostalCode', '01001-000')
        ->set('cardAddressNumber', '1')
        ->call('submitCard', ['number' => '4539 6560 4839 2220', 'expiry' => '12/35', 'cvv' => '123']);
}

test('cadastro recarregado antes de pagar volta direto ao pagamento', function () {
    [$company] = pendingActivationCompany();
    session()->put('onboarding.pending_company_id', $company->id);

    Livewire::test(RegisterForm::class)
        ->assertSet('pendingCompanyId', $company->id)
        ->assertSee('Falta só o pagamento')
        ->call('submit')
        ->assertDispatched('open-card-modal')
        ->assertHasNoErrors();
});

test('pagar no cadastro já entra no painel', function () {
    [$company, $admin] = pendingActivationCompany();
    session()->put('onboarding.pending_company_id', $company->id);
    fakeApprovedActivation();

    payActivation(Livewire::test(RegisterForm::class))->assertRedirect(route('admin.dashboard'));

    $this->assertAuthenticatedAs($admin);
    expect($company->refresh()->status)->toBe('ACTIVE');
});

test('quem saiu do cadastro sem pagar consegue pagar pela Assinatura', function () {
    [$company, $admin] = pendingActivationCompany();
    $this->actingAs($admin);
    app()->instance('current.company', $company);
    fakeApprovedActivation();

    payActivation(Livewire::test(ActivationPayment::class))
        ->assertSet('cardError', null)
        ->assertRedirect(route('admin.dashboard'));

    $company->refresh();

    expect($company->status)->toBe('ACTIVE')
        ->and($company->asaas_subscription_id)->toBe('sub_recuperada')
        ->and($company->setup_fee_paid_at)->not->toBeNull();
});

test('pagamento da ativação não cobra empresa já ativa', function () {
    $asaas = Mockery::mock(AsaasServiceInterface::class);
    $asaas->shouldNotReceive('createCreditCardCharge');
    $asaas->shouldNotReceive('createSubscription');
    app()->instance(AsaasServiceInterface::class, $asaas);

    [$company, $admin] = pendingActivationCompany(['status' => 'ACTIVE', 'active' => true, 'setup_fee_paid_at' => now()]);
    $this->actingAs($admin);
    app()->instance('current.company', $company);

    payActivation(Livewire::test(ActivationPayment::class))->assertSet('cardSuccess', false);
});

test('sem pagar a ativação não há módulos nem troca para outro plano pago', function () {
    [$company, $admin] = pendingActivationCompany();
    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::test(BillingSettings::class)
        ->assertSee('Pague para ativar sua conta')
        ->assertDontSeeHtml('wire:click="confirmPdvActivation"')
        ->assertDontSee('link PIX por e-mail')
        ->set('targetPlan', 'pro')
        ->set('acceptedTerms', true)
        ->call('changePlan');

    $company->refresh();

    expect($company->plan->value)->toBe('essencial')
        ->and($company->pending_plan)->toBeNull();
});

test('endereço mostrado ao cliente leva número e bairro', function () {
    [$company] = pendingActivationCompany();
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Centro', 'address' => 'Avenida Brasil', 'number' => '100',
        'neighborhood' => 'Zona 01', 'city' => 'Maringá', 'active' => true,
    ]);

    expect($branch->fresh()->displayAddress())->toBe('Avenida Brasil, 100 — Zona 01, Maringá');
});

test('pendente que escolhe o plano Grátis passa pela ativação normal da conta', function () {
    Event::fake([CompanyActivated::class]);
    [$company, $admin] = pendingActivationCompany(['pending_plan' => 'pro']);
    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::test(BillingSettings::class)
        ->call('confirmChangePlan', 'free')
        ->assertSee('Ficar no plano Grátis?')
        ->assertDontSee('a taxa de ativação já foi paga')
        ->call('changePlan')
        ->assertRedirect(route('admin.dashboard'));

    $company->refresh();

    expect($company->status)->toBe('ACTIVE')
        ->and($company->plan->value)->toBe('free')
        ->and($company->pending_plan)->toBeNull()
        ->and($company->setup_fee_paid_at)->not->toBeNull();

    Event::assertDispatchedTimes(CompanyActivated::class, 1);
});
