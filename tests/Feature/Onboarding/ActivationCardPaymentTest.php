<?php

use App\Contracts\AsaasServiceInterface;
use App\Livewire\Admin\Settings\ActivationPayment;
use App\Livewire\Onboarding\RegisterForm;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(fn () => config(['plans.activation_billing_delay_days' => 0]));

/** Teste grátis encerrado sem pagamento: o primeiro cartão é cobrado na tela de Assinatura. */
function cardActivationScreen(): array
{
    $company = Company::create([
        'name' => 'Empresa Essencial', 'slug' => 'empresa-essencial-'.uniqid(), 'order_prefix' => 'ESS',
        'plan' => 'essencial', 'status' => 'PENDING_PAYMENT', 'active' => false, 'trial_ends_at' => now()->subDay(),
        'asaas_customer_id' => 'cus_new', 'owner_cpf_cnpj' => '12345678909',
    ]);
    $admin = User::factory()->create();
    $company->users()->attach($admin->id, ['role' => 'company_admin', 'branch_id' => null]);
    test()->actingAs($admin);
    app()->instance('current.company', $company);

    $screen = Livewire::test(ActivationPayment::class)
        ->set('cardHolderName', 'FULANO ADMIN')
        ->set('cardCpfCnpj', '12345678909')
        ->set('cardPostalCode', '01310000')
        ->set('cardAddressNumber', '100');

    return [$screen, $company];
}

function payFirstCharge($screen, string $number = '4111111111111111')
{
    return $screen->call('submitCard', ['number' => $number, 'expiry' => '12/35', 'cvv' => '123']);
}

test('ativação via cartão cria a assinatura recorrente antes de cobrar o 1º mês', function () {
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        // Antes de cobrar, o sistema confere no Asaas se já existe cobrança ou assinatura desta empresa.
        $mock->shouldReceive('getPaymentsByReference')->andReturn([]);
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        $mock->shouldReceive('createSubscription')
            ->once()
            ->ordered()
            ->withArgs(fn ($customerId, $plan, $billingType, $creditCard, $holderInfo, $nextDueDate, $extraAmount = 0.0, $extraDescription = '', $creditCardToken = null) => $creditCard !== null
                && $billingType === 'CREDIT_CARD'
                && $nextDueDate === now()->addMonthNoOverflow()->toDateString()
            )
            ->andReturn([
                'id' => 'sub_new_001',
                'value' => 59.0,
                'nextDueDate' => now()->addMonth()->toDateString(),
            ]);
        $mock->shouldReceive('createCreditCardCharge')
            ->once()
            ->ordered()
            ->withArgs(fn ($customerId, $amount) => $amount === 99.0 + 59.0)
            ->andReturn([
                'status' => 'CONFIRMED',
                'id' => 'pay_setup_001',
                'creditCard' => ['creditCardToken' => 'tok_001'],
            ]);
    });

    [$screen, $company] = cardActivationScreen();

    payFirstCharge($screen)->assertSet('cardError', null);

    $company->refresh();

    expect($company->asaas_subscription_id)->toBe('sub_new_001');
    expect($company->asaas_setup_charge_id)->toBe('pay_setup_001');
    expect($company->active)->toBeTrue();
});

test('ativação com cartão recusado na cobrança apaga a assinatura recém-criada e deixa tentar de novo', function () {
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        // Antes de cobrar, o sistema confere no Asaas se já existe cobrança ou assinatura desta empresa.
        $mock->shouldReceive('getPaymentsByReference')->andReturn([]);
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        $mock->shouldReceive('createSubscription')->once()->andReturn([
            'id' => 'sub_temporaria',
            'value' => 59.0,
            'nextDueDate' => now()->addMonth()->toDateString(),
        ]);
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn([
            'status' => 'DECLINED',
            'creditCard' => ['declineReason' => 'Saldo insuficiente'],
        ]);
        $mock->shouldReceive('cancelSubscription')->once()->with('sub_temporaria');
    });

    [$screen] = cardActivationScreen();

    payFirstCharge($screen)
        ->assertSet('cardError', 'Pagamento não aprovado. Confira os dados do cartão ou use outro cartão.');

    $company = Company::where('slug', 'like', 'empresa-essencial-%')->firstOrFail();

    expect($company->status)->toBe('PENDING_PAYMENT')
        ->and($company->setup_fee_paid_at)->toBeNull()
        ->and($company->asaas_subscription_id)->toBeNull();
});

test('ativação com cartão recusado na criação da assinatura não chega a cobrar', function () {
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        // Antes de cobrar, o sistema confere no Asaas se já existe cobrança ou assinatura desta empresa.
        $mock->shouldReceive('getPaymentsByReference')->andReturn([]);
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        // Foi o que o Asaas devolveu no caso da empresa 5 (24/10): 400 invalid_creditCard.
        $mock->shouldReceive('createSubscription')->once()->andThrow(new RuntimeException(
            'Asaas subscription error: {"errors":[{"code":"invalid_creditCard","description":"Transação não autorizada."}]}',
            400,
        ));
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    [$screen] = cardActivationScreen();

    payFirstCharge($screen)
        ->assertSet('cardError', 'Pagamento não aprovado. Confira os dados do cartão ou use outro cartão.');

    expect(Company::where('slug', 'like', 'empresa-essencial-%')->firstOrFail()->setup_fee_paid_at)->toBeNull();
});

test('cartão recusado na ativação devolve mensagem genérica e o modal tem limite de tentativas', function () {
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        // Antes de cobrar, o sistema confere no Asaas se já existe cobrança ou assinatura desta empresa.
        $mock->shouldReceive('getPaymentsByReference')->andReturn([]);
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        // 5 tentativas chegam ao gateway; a 6ª é barrada antes. Cada recusa apaga a
        // assinatura criada naquela tentativa.
        $mock->shouldReceive('createSubscription')->times(5)->andReturn([
            'id' => 'sub_tentativa',
            'value' => 59.0,
            'nextDueDate' => now()->addMonth()->toDateString(),
        ]);
        $mock->shouldReceive('createCreditCardCharge')->times(5)->andReturn([
            'status' => 'DECLINED',
            'creditCard' => ['declineReason' => 'Saldo insuficiente'],
        ]);
        $mock->shouldReceive('cancelSubscription')->times(5)->with('sub_tentativa');
    });

    [$screen] = cardActivationScreen();

    foreach (range(1, 5) as $i) {
        payFirstCharge($screen);

        expect($screen->get('cardError'))->toStartWith('Pagamento não aprovado')
            ->not->toContain('Saldo insuficiente');
    }

    payFirstCharge($screen);

    expect($screen->get('cardError'))->toContain('Muitas tentativas');
    expect(Company::where('slug', 'like', 'empresa-essencial-%')->firstOrFail()->status)->toBe('PENDING_PAYMENT');
});

test('número e CVV do cartão não são estado do Livewire e a senha não é enviada a cada tecla', function () {
    $signup = Livewire::test(RegisterForm::class)->set('currentStep', 3)->html();

    expect($signup)->toContain('wire:model="userPassword"')
        ->not->toContain('wire:model.live="userPassword"');

    [$screen] = cardActivationScreen();

    expect($screen->html())->not->toContain('wire:model="cardNumber"')
        ->not->toContain('wire:model="cardCvv"')
        ->not->toContain("\$wire.set('cardNumber'")
        ->not->toContain("\$wire.set('cardCvv'")
        ->toContain('$wire.submitCard(')
        ->and($screen->snapshot['data'])->not->toHaveKeys(['cardNumber', 'cardCvv', 'cardExpiry']);
});
