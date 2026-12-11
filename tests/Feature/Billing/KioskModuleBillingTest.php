<?php

use App\Contracts\AsaasServiceInterface;
use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Models\Company;
use App\Models\Kiosk;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\SubscriptionBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Empresa no estado da MISTER COXINHA APUCARANA logo após o cadastro de 24/10:
 * Essencial pago, assinatura no cartão com a 1ª fatura (já gerada) vencendo em 24/11.
 */
function kbmCompany(array $attributes = []): Company
{
    $company = Company::create(array_merge([
        'name' => 'Empresa Cobrança',
        'slug' => 'empresa-cobranca-'.uniqid(),
        'order_prefix' => 'COB',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'essencial',
        'asaas_customer_id' => 'cus_cobranca',
        'asaas_subscription_id' => 'sub_atual',
    ], $attributes));

    if ($company->asaas_subscription_id) {
        Subscription::create([
            'company_id' => $company->id,
            'asaas_subscription_id' => $company->asaas_subscription_id,
            'plan' => $company->plan->value,
            'status' => 'active',
            'amount' => 59.0,
            'billing_cycle' => 'MONTHLY',
            'next_due_date' => '2026-11-24',
        ]);
    }

    moduleBranch($company);

    return $company;
}

function kbmActiveSubscription($mock, string $nextDueDate = '2026-11-24', string $id = 'sub_atual', array $payments = []): void
{
    $mock->shouldReceive('getSubscriptionPayments')->with($id)->andReturn($payments);
    $mock->shouldReceive('getSubscription')->with($id)->andReturn([
        'id' => $id, 'status' => 'ACTIVE', 'deleted' => false, 'value' => 59.0,
        'nextDueDate' => now()->parse($nextDueDate)->addMonth()->toDateString(), 'billingType' => 'CREDIT_CARD',
    ]);
    $mock->shouldReceive('getPendingSubscriptionPayments')->with($id)->andReturn([
        ['id' => 'pay_proxima', 'status' => 'PENDING', 'value' => 59.0, 'dueDate' => $nextDueDate],
    ]);
}

function kbmCard(): array
{
    return [
        new CreditCardDTO(holderName: 'FULANO', number: '4111111111111111', expiryMonth: '12', expiryYear: '2030', ccv: '123'),
        new CreditCardHolderDTO(name: 'Fulano', email: 'fulano@example.com', cpfCnpj: '12345678909', postalCode: '01310000', addressNumber: '100', mobilePhone: '11999990000', phone: '11999990000'),
    ];
}

function kbmActivate(Company $company, string $module): array
{
    [$card, $holder] = kbmCard();

    return app(SubscriptionBillingService::class)->activateModule($company, $module, moduleBranch($company), $card, $holder);
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 10, 24)->setTime(12, 25));
});

test('Totem entra na mesma fatura: cobra só o mês do módulo e soma R$ 199 por empresa', function () {
    $company = kbmCompany();
    $charged = [];

    $this->mock(AsaasServiceInterface::class, function ($mock) use (&$charged) {
        kbmActiveSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_atual', 258.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo Totem')
            ->andReturn(['id' => 'sub_atual', 'status' => 'ACTIVE', 'value' => 258.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()
            ->andReturnUsing(function ($customerId, $amount) use (&$charged) {
                $charged[] = $amount;

                return ['id' => 'pay_1', 'status' => 'CONFIRMED'];
            });
        $mock->shouldNotReceive('createSubscription');
        $mock->shouldNotReceive('cancelSubscription');
    });

    $result = kbmActivate($company, 'kiosk');

    expect($charged)->toBe([199.0])
        ->and($result['monthly_total'])->toBe(258.0)
        ->and($company->fresh()->kiosk_module_enabled)->toBeTrue()
        ->and((float) Subscription::where('asaas_subscription_id', 'sub_atual')->value('amount'))->toBe(258.0);
});

test('ativar o Totem duas vezes não cobra de novo', function () {
    $company = kbmCompany(['kiosk_module_enabled' => true]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        kbmActiveSubscription($mock);
        $mock->shouldNotReceive('createCreditCardCharge');
        $mock->shouldNotReceive('updateSubscriptionValue');
    });

    expect(fn () => kbmActivate($company, 'kiosk'))->toThrow(\App\Exceptions\SubscriptionBillingException::class);
});

test('tela Assinatura: cancelar o Totem desativa os totens e mantém o histórico', function () {
    $this->travelTo(now()->setDate(2026, 11, 9)->setTime(9, 0));
    $company = kbmCompany(['kiosk_module_enabled' => true]);
    app()->instance('current.company', $company);
    $branch = moduleBranch($company);
    $kiosk = Kiosk::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'T1']);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        kbmActiveSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()->andReturn(['id' => 'sub_atual', 'status' => 'ACTIVE', 'value' => 59.0]);
    });

    Livewire::actingAs($admin)->test(BillingSettings::class)
        ->assertSee('Módulo Totem')
        ->assertSet('moduleBranches.0.modules.kiosk', 'active')
        ->call('confirmModuleCancellation', 'kiosk', $branch->id)
        ->call('cancelModule')
        ->assertSet('moduleError', null)
        ->assertSet('moduleBranches.0.modules.kiosk', 'off');

    expect($company->fresh()->kiosk_module_enabled)->toBeFalse()
        ->and(Kiosk::withoutGlobalScopes()->find($kiosk->id)->status)->toBe(Kiosk::STATUS_DISABLED);
});

test('estado do módulo Totem na tela não é forjável pelo cliente (Locked)', function () {
    $company = kbmCompany();
    app()->instance('current.company', $company);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $this->mock(AsaasServiceInterface::class, fn ($mock) => kbmActiveSubscription($mock));

    Livewire::actingAs($admin)->test(BillingSettings::class)->set('moduleBranches', []);
})->throws(\Exception::class, 'Cannot update locked property');
