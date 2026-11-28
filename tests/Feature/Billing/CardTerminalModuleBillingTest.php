<?php

use App\Contracts\AsaasServiceInterface;
use App\Exceptions\SubscriptionBillingException;
use App\Models\Company;
use App\Services\Company\SubscriptionBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function cardTerminalCompany(array $overrides = []): Company
{
    return Company::create(array_merge([
        'name' => 'Empresa Maquininha',
        'slug' => 'empresa-maquininha-'.uniqid(),
        'order_prefix' => 'MQN',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'essencial',
        'asaas_customer_id' => 'cus_000000000002',
        'asaas_subscription_id' => 'sub_000000000002',
        'pdv_module_enabled' => true,
    ], $overrides))->fresh();
}

/** Assinatura ativa no Asaas (plano Essencial = R$ 59) sem faturas pagas, próximo vencimento em $nextDueDate. */
function cardTerminalAsaasMock($mock, string $nextDueDate, float $currentValue): void
{
    $mock->shouldReceive('getSubscription')->andReturn([
        'id' => 'sub_000000000002', 'status' => 'ACTIVE', 'deleted' => false,
        'value' => $currentValue, 'nextDueDate' => now()->parse($nextDueDate)->addMonth()->toDateString(), 'billingType' => 'BOLETO',
    ]);
    $mock->shouldReceive('getPendingSubscriptionPayments')->andReturn([
        ['id' => 'pay_next', 'status' => 'PENDING', 'value' => $currentValue, 'dueDate' => $nextDueDate],
    ]);
    $mock->shouldReceive('getSubscriptionPayments')->andReturn([]);
}

test('ativar a maquininha com 2 licenças cobra o proporcional de R$ 89,80', function () {
    // Faltam 15 dos 31 dias do ciclo 24/10 → 24/11: 89,80 × 15/31 = 43,45.
    $this->travelTo(now()->setDate(2026, 11, 9)->setTime(10, 0));
    $company = cardTerminalCompany(['card_terminal_licenses' => 0]);
    app()->instance('current.company', $company);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        cardTerminalAsaasMock($mock, '2026-11-24', 59.0);
        $mock->shouldReceive('updateSubscriptionValue')
            ->once()
            ->withArgs(fn ($id, $value, $description) => $id === 'sub_000000000002'
                && $value === 59.0 + 99.0 + 59.90 + 29.90
                && str_contains($description, 'Módulo Maquininha Integrada (2 maquininhas)'))
            ->andReturn(['id' => 'sub_000000000002', 'value' => 247.8]);
        $mock->shouldReceive('createCreditCardCharge')
            ->once()
            ->withArgs(fn ($customerId, $amount, $description) => $amount === 43.45
                && str_contains($description, 'Módulo Maquininha Integrada')
                && str_contains($description, 'proporcional até 24/11/2026'))
            ->andReturn(['id' => 'pay_card', 'status' => 'CONFIRMED']);
    });

    $result = app(SubscriptionBillingService::class)->activateModule($company, 'card_terminal', null, null, 'tok_cartao', 2);

    $company->refresh();
    expect($company->card_terminal_module_enabled)->toBeTrue();
    expect($company->card_terminal_licenses)->toBe(2);
    expect($result['charged'])->toBe(43.45);
});

test('ativar a maquininha exige o módulo PDV', function () {
    $company = cardTerminalCompany(['pdv_module_enabled' => false]);
    app()->instance('current.company', $company);

    expect(fn () => app(SubscriptionBillingService::class)->activateModule($company, 'card_terminal', null, null, 'tok', 1))
        ->toThrow(SubscriptionBillingException::class, 'Ative o módulo PDV antes de ativar a Maquininha Integrada.');
});

test('licenças acima do teto configurado são recusadas', function () {
    config(['card_terminal.max_licenses' => 5]);
    $company = cardTerminalCompany();
    app()->instance('current.company', $company);

    expect(fn () => app(SubscriptionBillingService::class)->activateModule($company, 'card_terminal', null, null, 'tok', 6))
        ->toThrow(SubscriptionBillingException::class, 'Escolha entre 1 e 5 maquininhas.');
});

test('aumentar licenças cobra o proporcional só das licenças novas', function () {
    // De 1 para 3 licenças: +2 × R$ 29,90 = R$ 59,80; faltam 15 de 31 dias → 28,94.
    $this->travelTo(now()->setDate(2026, 11, 9)->setTime(10, 0));
    $company = cardTerminalCompany(['card_terminal_module_enabled' => true, 'card_terminal_licenses' => 1]);
    app()->instance('current.company', $company);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        cardTerminalAsaasMock($mock, '2026-11-24', 217.90);
        $mock->shouldReceive('updateSubscriptionValue')
            ->once()
            ->with('sub_000000000002', 59.0 + 99.0 + 59.90 + 2 * 29.90, \Mockery::type('string'))
            ->andReturn(['id' => 'sub_000000000002', 'value' => 277.7]);
        $mock->shouldReceive('createCreditCardCharge')
            ->once()
            ->withArgs(fn ($customerId, $amount) => $amount === 28.94)
            ->andReturn(['id' => 'pay_lic', 'status' => 'CONFIRMED']);
    });

    $result = app(SubscriptionBillingService::class)->changeCardTerminalLicenses($company, 3, null, null, 'tok_cartao');

    expect($result['charged'])->toBe(28.94);
    expect($company->refresh()->card_terminal_licenses)->toBe(3);
});

test('reduzir licenças não cobra nada e vale a partir do próximo vencimento', function () {
    $company = cardTerminalCompany(['card_terminal_module_enabled' => true, 'card_terminal_licenses' => 3]);
    app()->instance('current.company', $company);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        cardTerminalAsaasMock($mock, '2026-11-24', 277.70);
        $mock->shouldReceive('updateSubscriptionValue')
            ->once()
            ->with('sub_000000000002', 59.0 + 99.0 + 59.90, \Mockery::type('string'))
            ->andReturn(['id' => 'sub_000000000002', 'value' => 217.9]);
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    $result = app(SubscriptionBillingService::class)->changeCardTerminalLicenses($company, 1);

    expect($result['charged'])->toBe(0.0);
    expect($company->refresh()->card_terminal_licenses)->toBe(1);
});

test('desligar o PDV desliga a maquininha junto e zera as licenças', function () {
    $company = cardTerminalCompany([
        'card_terminal_module_enabled' => true,
        'card_terminal_licenses' => 2,
        'waiter_module_enabled' => false,
    ]);
    app()->instance('current.company', $company);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        // Plano R$ 59 sem módulos: a assinatura continua com o plano, sem faturas pagas.
        $mock->shouldReceive('getSubscription')->andReturn(['id' => 'sub_000000000002', 'billingType' => 'BOLETO', 'status' => 'ACTIVE', 'deleted' => false, 'value' => 247.8, 'nextDueDate' => now()->addMonth()->toDateString()]);
        $mock->shouldReceive('getSubscriptionPayments')->andReturn([]);
        $mock->shouldReceive('updateSubscriptionValue')->once()->with('sub_000000000002', 59.0, 'Assinatura Plano VEDDI ESSENCIAL')->andReturn(['value' => 59.0]);
    });

    app(SubscriptionBillingService::class)->cancelModule($company, 'pdv');

    $company->refresh();
    expect($company->pdv_module_enabled)->toBeFalse();
    expect($company->card_terminal_module_enabled)->toBeFalse();
    expect($company->card_terminal_licenses)->toBe(0);
});

test('tela de assinatura ativa a maquininha com 2 licenças pelo cartão', function () {
    $this->travelTo(now()->setDate(2026, 11, 9)->setTime(10, 0));
    // Provisionamento do cliente ConnectTEF vai para a fila: não chama a API real no teste.
    \Illuminate\Support\Facades\Bus::fake();
    $company = cardTerminalCompany(['card_terminal_licenses' => 0]);
    app()->instance('current.company', $company);

    $admin = \App\Models\User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        cardTerminalAsaasMock($mock, '2026-11-24', 158.9);
        $mock->shouldReceive('updateSubscriptionValue')
            ->once()
            ->withArgs(fn ($id, $value, $description) => $value === 59.0 + 99.0 + 59.90 + 29.90
                && str_contains($description, 'Módulo Maquininha Integrada (2 maquininhas)'))
            ->andReturn(['id' => 'sub_000000000002', 'value' => 247.8]);
        $mock->shouldReceive('createCreditCardCharge')
            ->once()
            ->withArgs(fn ($customerId, $amount, $description) => $amount === 43.45
                && str_contains($description, 'Módulo Maquininha Integrada'))
            ->andReturn(['id' => 'pay_card', 'status' => 'CONFIRMED']);
    });

    $test = \Livewire\Livewire::actingAs($admin)
        ->test(\App\Livewire\Admin\Settings\BillingSettings::class)
        ->set('cardTerminalLicenseChoice', 2)
        ->call('confirmCardTerminalActivation')
        ->assertHasNoErrors()
        ->set('cardTerminalAcceptedTerms', true)
        ->call('proceedToCardTerminalCardModal')
        ->set('cardNumber', '4111111111111111')
        ->set('cardExpiry', '12/30')
        ->set('cardCvv', '123')
        ->set('cardHolderName', 'FULANO DA SILVA')
        ->set('cardCpfCnpj', '12345678909')
        ->set('cardPostalCode', '01310000')
        ->set('cardAddressNumber', '100')
        ->call('activateCardTerminalModule');

    $test->assertSet('cardTerminalSuccess', true)->assertSet('cardTerminalError', null);

    $company->refresh();
    expect($company->card_terminal_module_enabled)->toBeTrue();
    expect($company->card_terminal_licenses)->toBe(2);
    \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\ProvisionCardTerminalCustomer::class);
});

test('aumentar maquininhas sem cartão salvo é recusado sem cobrar', function () {
    $company = cardTerminalCompany(['card_terminal_module_enabled' => true, 'card_terminal_licenses' => 1, 'asaas_credit_card_token' => null]);
    app()->instance('current.company', $company);

    $admin = \App\Models\User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldNotReceive('createCreditCardCharge');
        $mock->shouldNotReceive('updateSubscriptionValue');
    });

    \Livewire\Livewire::actingAs($admin)
        ->test(\App\Livewire\Admin\Settings\BillingSettings::class)
        ->set('cardTerminalLicenseChoice', 3)
        ->call('updateCardTerminalLicenses')
        ->assertSet('cardTerminalLicenseError', 'Cadastre um cartão em Faturamento para cobrar as maquininhas extras.');

    expect($company->refresh()->card_terminal_licenses)->toBe(1);
});
