<?php

use App\Contracts\AsaasServiceInterface;
use App\Livewire\Admin\Settings\ActivationPayment;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    $asaas->shouldReceive('getSubscriptionsByReference')->andReturn([]);
    $asaas->shouldReceive('createSubscription')
        ->once()
        ->withArgs(fn ($customerId, $plan, $billingType, $creditCard, $holderInfo, $nextDueDate) => $billingType === 'CREDIT_CARD'
            && $nextDueDate === now()->addDays(7)->toDateString())
        ->andReturn([
            'id' => 'sub_recuperada',
            'value' => 59.0,
            'nextDueDate' => now()->addDays(7)->toDateString(),
            'creditCard' => ['creditCardToken' => 'tok_rec_001', 'creditCardNumber' => '2220', 'creditCardBrand' => 'VISA'],
        ]);
    $asaas->shouldNotReceive('createCreditCardCharge');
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
        ->and($company->asaas_credit_card_token)->toBe('tok_rec_001')
        ->and($company->setup_fee_paid_at)->toBeNull()
        ->and($company->setup_fee_due_at?->toDateString())->toBe(now()->addDays(7)->toDateString());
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

test('sem pagar a ativação não há módulos, e trocar de plano não cobra nada', function () {
    [$company, $admin] = pendingActivationCompany();
    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::test(BillingSettings::class)
        ->assertSee('Ative sua conta agora')
        ->assertSee('R$ 0,00 hoje')
        ->assertDontSeeHtml('wire:click="confirmModuleActivation')
        ->assertDontSee('link PIX por e-mail')
        ->set('targetPlan', 'veddi')
        ->set('acceptedTerms', true)
        ->call('changePlan');

    $company->refresh();

    // Só o plano escolhido muda; a cobrança sai quando pagar a ativação.
    expect($company->plan->value)->toBe('veddi')
        ->and($company->status)->toBe('PENDING_PAYMENT')
        ->and($company->asaas_subscription_id)->toBeNull();
});

test('endereço mostrado ao cliente leva número e bairro', function () {
    [$company] = pendingActivationCompany();
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Centro', 'address' => 'Avenida Brasil', 'number' => '100',
        'neighborhood' => 'Zona 01', 'city' => 'Maringá', 'active' => true,
    ]);

    expect($branch->fresh()->displayAddress())->toBe('Avenida Brasil, 100 — Zona 01, Maringá');
});
