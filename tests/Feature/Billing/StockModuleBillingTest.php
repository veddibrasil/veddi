<?php

use App\Contracts\AsaasServiceInterface;
use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Exceptions\SubscriptionBillingException;
use App\Jobs\CreateAsaasSubscription;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Livewire\Admin\Stock\Settings as StockSettings;
use App\Livewire\SuperAdmin\Companies\Index as SuperAdminCompaniesIndex;
use App\Livewire\SuperAdmin\Dashboard as SuperAdminDashboard;
use App\Models\Company;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\SubscriptionBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function smbCompany(array $attributes = []): Company
{
    $company = Company::create(array_merge([
        'name' => 'Empresa Estoque Cobrança',
        'slug' => 'empresa-estoque-cobranca-'.uniqid(),
        'order_prefix' => 'EST',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'essencial',
        'asaas_customer_id' => 'cus_estoque',
        'asaas_subscription_id' => 'sub_estoque',
    ], $attributes));

    if ($company->asaas_subscription_id) {
        Subscription::create([
            'company_id' => $company->id,
            'asaas_subscription_id' => $company->asaas_subscription_id,
            'plan' => $company->plan->value,
            'status' => 'active',
            'amount' => ($company->plan?->monthlyPrice() ?? 0.0) + AddonModulePricing::extraFor($company)['amount'],
            'billing_cycle' => 'MONTHLY',
            'next_due_date' => '2026-11-24',
        ]);
    }

    return $company;
}

function smbActiveSubscription($mock, string $nextDueDate = '2026-11-24', string $id = 'sub_estoque', float $value = 59.0, array $payments = []): void
{
    $mock->shouldReceive('getSubscriptionPayments')->with($id)->andReturn($payments);
    $mock->shouldReceive('getSubscription')->with($id)->andReturn([
        'id' => $id,
        'status' => 'ACTIVE',
        'deleted' => false,
        'value' => $value,
        'nextDueDate' => now()->parse($nextDueDate)->addMonth()->toDateString(),
        'billingType' => 'CREDIT_CARD',
    ]);
    $mock->shouldReceive('getPendingSubscriptionPayments')->with($id)->andReturn([
        ['id' => 'pay_proxima', 'status' => 'PENDING', 'value' => $value, 'dueDate' => $nextDueDate],
    ]);
}

function smbCard(): array
{
    return [
        new CreditCardDTO(holderName: 'FULANO', number: '4111111111111111', expiryMonth: '12', expiryYear: '2030', ccv: '123'),
        new CreditCardHolderDTO(name: 'Fulano', email: 'fulano@example.com', cpfCnpj: '12345678909', postalCode: '01310000', addressNumber: '100', mobilePhone: '11999990000', phone: '11999990000'),
    ];
}

function smbActivate(Company $company, string $module): array
{
    [$card, $holder] = smbCard();

    return app(SubscriptionBillingService::class)->activateModule($company, $module, $card, $holder);
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 10, 24)->setTime(12, 25));
    config([
        'plans.essencial.monthly_price' => 59.00,
        'plans.pro.monthly_price' => 119.00,
        'pdv.addon_monthly_price' => 99.00,
        'fiscal.addon_monthly_price' => 149.00,
        'waiter.addon_monthly_price' => 99.00,
        'kiosk.addon_monthly_price' => 199.00,
        'stock.enabled' => true,
        'stock.company_ids' => [],
        'stock.addon_monthly_price' => 49.00,
    ]);
});

// ─── Matriz de precificação (AddonModulePricing) ─────────────────────────────

test('matriz de precificacao: Estoque Geral custa R$ 49,00 avulso e sai gratis com PDV + Nota Fiscal', function (
    bool $pdv,
    bool $fiscal,
    bool $stock,
    float $expectedExtraAmount,
    string $expectedDescription,
    bool $expectedIncluded,
    float $expectedEffectivePrice,
) {
    $company = smbCompany([
        'asaas_subscription_id' => null,
        'pdv_module_enabled' => $pdv,
        'fiscal_notes_enabled' => $fiscal,
        'stock_module_enabled' => $stock,
    ]);

    expect(AddonModulePricing::price('stock'))->toBe(49.0)
        ->and(AddonModulePricing::isIncludedByBundle('stock', $company))->toBe($expectedIncluded)
        ->and(AddonModulePricing::effectivePrice('stock', $company))->toBe($expectedEffectivePrice)
        ->and(AddonModulePricing::hasAccess('stock', $company))->toBe($stock || $expectedIncluded)
        ->and(AddonModulePricing::extraFor($company))->toBe([
            'amount' => $expectedExtraAmount,
            'description' => $expectedDescription,
        ]);
})->with([
    'nenhum modulo' => [false, false, false, 0.0, '', false, 49.0],
    'estoque avulso' => [false, false, true, 49.0, 'Módulo Estoque Geral', false, 49.0],
    'so PDV' => [true, false, false, 99.0, 'Módulo PDV', false, 49.0],
    'PDV + estoque avulso' => [true, false, true, 148.0, 'Módulo PDV + Módulo Estoque Geral', false, 49.0],
    'so Fiscal' => [false, true, false, 149.0, 'Módulo Fiscal', false, 49.0],
    'Fiscal + estoque avulso' => [false, true, true, 198.0, 'Módulo Fiscal + Módulo Estoque Geral', false, 49.0],
    'PDV + Fiscal sem flag stock ganha acesso gratis' => [true, true, false, 248.0, 'Módulo PDV + Módulo Fiscal', true, 0.0],
    'PDV + Fiscal + stock nao cobra os R$ 49' => [true, true, true, 248.0, 'Módulo PDV + Módulo Fiscal', true, 0.0],
]);

// ─── Ativacao avulsa e proporcional ──────────────────────────────────────────

test('Estoque Geral avulso entra na mesma fatura somando R$ 49,00 e grava stock_module_enabled_at', function () {
    $company = smbCompany();
    $charged = [];

    $this->mock(AsaasServiceInterface::class, function ($mock) use (&$charged) {
        smbActiveSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_estoque', 108.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo Estoque Geral')
            ->andReturn(['id' => 'sub_estoque', 'status' => 'ACTIVE', 'value' => 108.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()
            ->andReturnUsing(function ($customerId, $amount) use (&$charged) {
                $charged[] = $amount;

                return ['id' => 'pay_stock_1', 'status' => 'CONFIRMED'];
            });
    });

    $result = smbActivate($company, 'stock');

    expect($charged)->toBe([49.0])
        ->and($result['monthly_total'])->toBe(108.0)
        ->and($company->fresh()->stock_module_enabled)->toBeTrue()
        ->and($company->fresh()->stock_module_enabled_at)->not->toBeNull()
        ->and((float) Subscription::where('asaas_subscription_id', 'sub_estoque')->value('amount'))->toBe(108.0);
});

test('ativacao avulsa de Estoque Geral no meio do ciclo cobra proporcional de R$ 49,00', function () {
    // 15 de 31 dias (24/10 -> 24/11): 49 * 15 / 31 = 23,71
    $this->travelTo(now()->setDate(2026, 11, 9)->setTime(10, 0));
    $company = smbCompany();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        smbActiveSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_estoque', 108.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo Estoque Geral')
            ->andReturn(['id' => 'sub_estoque', 'status' => 'ACTIVE', 'value' => 108.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()
            ->withArgs(fn ($customerId, $amount) => $amount === 23.71)
            ->andReturn(['id' => 'pay_stock_pro', 'status' => 'CONFIRMED']);
    });

    $quote = app(SubscriptionBillingService::class)->quoteModuleActivation($company, 'stock');
    expect($quote['charge_now'])->toBe(23.71)
        ->and($quote['monthly_total'])->toBe(108.0);

    $result = smbActivate($company, 'stock');
    expect($result['charged'])->toBe(23.71)
        ->and($company->fresh()->stock_module_enabled)->toBeTrue();
});

test('Estoque Geral avulso no plano Gratis sem assinatura cria assinatura de R$ 49,00', function () {
    $company = smbCompany(['plan' => 'free', 'asaas_subscription_id' => null]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('createSubscription')->once()
            ->withArgs(fn ($customerId, $plan, $billingType, $card, $holder, $nextDue, $extraAmount, $extraDesc) => $extraAmount === 49.0 && $extraDesc === 'Módulo Estoque Geral')
            ->andReturn(['id' => 'sub_free_stock', 'value' => 49.0, 'nextDueDate' => '2026-11-24']);
        $mock->shouldReceive('createCreditCardCharge')->once()
            ->withArgs(fn ($customerId, $amount) => $amount === 49.0)
            ->andReturn(['id' => 'pay_free_stock', 'status' => 'CONFIRMED']);
    });

    $result = smbActivate($company, 'stock');

    expect($result['charged'])->toBe(49.0)
        ->and($result['monthly_total'])->toBe(49.0)
        ->and($company->fresh()->stock_module_enabled)->toBeTrue()
        ->and($company->fresh()->asaas_subscription_id)->toBe('sub_free_stock');
});

test('ativar Estoque Geral duas vezes nao cobra de novo', function () {
    $company = smbCompany(['stock_module_enabled' => true]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldNotReceive('createCreditCardCharge');
        $mock->shouldNotReceive('updateSubscriptionValue');
    });

    expect(fn () => smbActivate($company, 'stock'))->toThrow(SubscriptionBillingException::class);
});

// ─── Combo PDV + Nota Fiscal ganha Estoque Geral ─────────────────────────────

test('contratar Fiscal quando PDV ja esta ativo libera Estoque Geral gratis automaticamente', function () {
    $company = smbCompany(['pdv_module_enabled' => true]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        smbActiveSubscription($mock, value: 158.0);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_estoque', 307.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo PDV + Módulo Fiscal')
            ->andReturn(['id' => 'sub_estoque', 'status' => 'ACTIVE', 'value' => 307.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()
            ->withArgs(fn ($customerId, $amount) => $amount === 149.0)
            ->andReturn(['id' => 'pay_fiscal_combo', 'status' => 'CONFIRMED']);
    });

    $result = smbActivate($company, 'fiscal');
    $company->refresh();

    expect($result['charged'])->toBe(149.0)
        ->and($result['monthly_total'])->toBe(307.0)
        ->and($company->pdv_module_enabled)->toBeTrue()
        ->and($company->fiscal_notes_enabled)->toBeTrue()
        ->and($company->stock_module_enabled)->toBeTrue()
        ->and($company->stock_module_enabled_at)->not->toBeNull();
});

test('contratar PDV quando Fiscal ja esta ativo libera Estoque Geral gratis automaticamente', function () {
    $company = smbCompany(['fiscal_notes_enabled' => true]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        smbActiveSubscription($mock, value: 208.0);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_estoque', 307.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo PDV + Módulo Fiscal')
            ->andReturn(['id' => 'sub_estoque', 'status' => 'ACTIVE', 'value' => 307.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()
            ->withArgs(fn ($customerId, $amount) => $amount === 99.0)
            ->andReturn(['id' => 'pay_pdv_combo', 'status' => 'CONFIRMED']);
    });

    $result = smbActivate($company, 'pdv');
    $company->refresh();

    expect($result['charged'])->toBe(99.0)
        ->and($result['monthly_total'])->toBe(307.0)
        ->and($company->pdv_module_enabled)->toBeTrue()
        ->and($company->fiscal_notes_enabled)->toBeTrue()
        ->and($company->stock_module_enabled)->toBeTrue()
        ->and($company->stock_module_enabled_at)->not->toBeNull();
});

test('quem ja pagava Estoque avulso + PDV e contrata Fiscal paga so a diferenca (R$ 100) e deixa de pagar os R$ 49', function () {
    $enabledAt = now()->subDays(10);
    $company = smbCompany([
        'pdv_module_enabled' => true,
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => $enabledAt,
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        smbActiveSubscription($mock, value: 207.0);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_estoque', 307.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo PDV + Módulo Fiscal')
            ->andReturn(['id' => 'sub_estoque', 'status' => 'ACTIVE', 'value' => 307.0]);
        // Antes: 59 + 99 + 49 = 207. Depois: 59 + 99 + 149 + 0 = 307. Delta = 100,00!
        $mock->shouldReceive('createCreditCardCharge')->once()
            ->withArgs(fn ($customerId, $amount) => $amount === 100.0)
            ->andReturn(['id' => 'pay_fiscal_upgrade', 'status' => 'CONFIRMED']);
    });

    $quote = app(SubscriptionBillingService::class)->quoteModuleActivation($company, 'fiscal');
    expect($quote['charge_now'])->toBe(100.0)
        ->and($quote['monthly_total'])->toBe(307.0);

    $result = smbActivate($company, 'fiscal');
    $company->refresh();

    expect($result['charged'])->toBe(100.0)
        ->and($result['monthly_total'])->toBe(307.0)
        ->and($company->stock_module_enabled)->toBeTrue()
        ->and($company->stock_module_enabled_at->toDateTimeString())->toBe($enabledAt->toDateTimeString());
});

test('empresa que ja tem PDV + Fiscal ativa Estoque Geral gratuitamente sem cobrar nem chamar Asaas', function () {
    $company = smbCompany(['pdv_module_enabled' => true, 'fiscal_notes_enabled' => true, 'stock_module_enabled' => false]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldNotReceive('createCreditCardCharge');
        $mock->shouldNotReceive('updateSubscriptionValue');
        $mock->shouldNotReceive('createSubscription');
    });

    $result = app(SubscriptionBillingService::class)->activateModule($company, 'stock', null, null);

    expect($result['charged'])->toBe(0.0)
        ->and($result['monthly_total'])->toBe(307.0)
        ->and($company->fresh()->stock_module_enabled)->toBeTrue()
        ->and($company->fresh()->stock_module_enabled_at)->not->toBeNull();
});

// ─── Cancelamentos e downgrade ───────────────────────────────────────────────

test('cancelar Fiscal com combo PDV + Fiscal desativa Estoque bonus junto sem gerar cobranca surpresa de R$ 49', function () {
    $company = smbCompany([
        'pdv_module_enabled' => true,
        'fiscal_notes_enabled' => true,
        'stock_module_enabled' => true,
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        smbActiveSubscription($mock, value: 307.0);
        // Deve cair de 307 para 158 (59 + 99), nunca 207 (59 + 99 + 49)
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_estoque', 158.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo PDV')
            ->andReturn(['id' => 'sub_estoque', 'status' => 'ACTIVE', 'value' => 158.0]);
    });

    $result = app(SubscriptionBillingService::class)->cancelModule($company, 'fiscal');
    $company->refresh();

    expect($result['monthly_total'])->toBe(158.0)
        ->and($company->fiscal_notes_enabled)->toBeFalse()
        ->and($company->pdv_module_enabled)->toBeTrue()
        ->and($company->stock_module_enabled)->toBeFalse();
});

test('cancelar PDV com combo PDV + Fiscal desativa Garcom e Estoque bonus junto sem cobranca surpresa', function () {
    $company = smbCompany([
        'pdv_module_enabled' => true,
        'waiter_module_enabled' => true,
        'fiscal_notes_enabled' => true,
        'stock_module_enabled' => true,
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        smbActiveSubscription($mock, value: 406.0);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_estoque', 208.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo Fiscal')
            ->andReturn(['id' => 'sub_estoque', 'status' => 'ACTIVE', 'value' => 208.0]);
    });

    $result = app(SubscriptionBillingService::class)->cancelModule($company, 'pdv');
    $company->refresh();

    expect($result['monthly_total'])->toBe(208.0)
        ->and($company->pdv_module_enabled)->toBeFalse()
        ->and($company->waiter_module_enabled)->toBeFalse()
        ->and($company->fiscal_notes_enabled)->toBeTrue()
        ->and($company->stock_module_enabled)->toBeFalse();
});

test('cancelar Fiscal sem PDV mantem Estoque avulso ativo cobrando R$ 49,00', function () {
    $company = smbCompany([
        'pdv_module_enabled' => false,
        'fiscal_notes_enabled' => true,
        'stock_module_enabled' => true,
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        smbActiveSubscription($mock, value: 257.0);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_estoque', 108.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo Estoque Geral')
            ->andReturn(['id' => 'sub_estoque', 'status' => 'ACTIVE', 'value' => 108.0]);
    });

    $result = app(SubscriptionBillingService::class)->cancelModule($company, 'fiscal');
    $company->refresh();

    expect($result['monthly_total'])->toBe(108.0)
        ->and($company->fiscal_notes_enabled)->toBeFalse()
        ->and($company->stock_module_enabled)->toBeTrue();
});

test('cancelar Estoque Geral avulso no plano Gratis cancela a assinatura no Asaas', function () {
    $company = smbCompany([
        'plan' => 'free',
        'stock_module_enabled' => true,
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('cancelSubscription')->once()->with('sub_estoque');
    });

    $result = app(SubscriptionBillingService::class)->cancelModule($company, 'stock');
    $company->refresh();

    expect($result['monthly_total'])->toBe(0.0)
        ->and($result['subscription_id'])->toBeNull()
        ->and($company->stock_module_enabled)->toBeFalse()
        ->and($company->asaas_subscription_id)->toBeNull();
});

test('downgrade para plano Gratis mantendo Estoque avulso recria assinatura de R$ 49,00', function () {
    Queue::fake();
    $company = smbCompany(['stock_module_enabled' => true]);
    app()->instance('current.company', $company);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getSubscriptionPayments')->andReturn([]);
        $mock->shouldReceive('cancelSubscription')->once()->with('sub_estoque');
    });

    Livewire::actingAs($admin)
        ->test(BillingSettings::class)
        ->call('confirmChangePlan', 'free')
        ->call('changePlan')
        ->assertSet('plan', 'free')
        ->assertSet('combinedMonthlyAmount', 49.0);

    Queue::assertPushed(CreateAsaasSubscription::class);
});

// ─── Telas Livewire e Seguranca ──────────────────────────────────────────────

test('tela Assinatura mostra R$ 49,00 avulso, ativa gratis com combo PDV + Fiscal e trava propriedades Locked', function () {
    $company = smbCompany(['pdv_module_enabled' => true, 'fiscal_notes_enabled' => true, 'stock_module_enabled' => false]);
    app()->instance('current.company', $company);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $this->mock(AsaasServiceInterface::class, fn ($mock) => smbActiveSubscription($mock, value: 307.0));

    Livewire::actingAs($admin)
        ->test(BillingSettings::class)
        ->assertSee('Módulo Estoque Geral')
        ->assertSee('Grátis com PDV + Fiscal')
        ->assertSet('stockIncludedByBundle', true)
        ->assertSet('stockModuleEnabled', false)
        ->call('activateIncludedStockModule')
        ->assertSet('stockModuleEnabled', true)
        ->assertSee('Ativo · Incluso (PDV + Fiscal)');

    expect($company->fresh()->stock_module_enabled)->toBeTrue();

    foreach ([['stockModuleEnabled', false], ['stockIncludedByBundle', false], ['stockAddonAmount', 0.0]] as [$prop, $val]) {
        expect(fn () => Livewire::actingAs($admin)->test(BillingSettings::class)->set($prop, $val))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    }
});

test('Ajustes de estoque bloqueia toggle gratuito sem combo PDV + Fiscal (403) e permite com combo', function () {
    $company = smbCompany(['pdv_module_enabled' => false, 'fiscal_notes_enabled' => false, 'stock_module_enabled' => false]);
    app()->instance('current.company', $company);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(StockSettings::class)
        ->assertSee('R$ 49,00/mês')
        ->assertSee('grátis ao contratar PDV + Nota Fiscal')
        ->call('toggleStockModule')
        ->assertForbidden();

    expect($company->fresh()->stock_module_enabled)->toBeFalse();

    // Com combo PDV + Fiscal, pode ligar/desligar operacionalmente sem pagar nada
    $company->update(['pdv_module_enabled' => true, 'fiscal_notes_enabled' => true]);
    Livewire::actingAs($admin)
        ->test(StockSettings::class)
        ->assertSet('stockIncludedByBundle', true)
        ->call('toggleStockModule')
        ->assertHasNoErrors()
        ->assertSet('stockEnabled', true);

    expect($company->fresh()->stock_module_enabled)->toBeTrue()
        ->and($company->fresh()->stock_module_enabled_at)->not->toBeNull();
});

// ─── SuperAdmin MRR e filtro de oportunidade ─────────────────────────────────

test('SuperAdmin Dashboard conta MRR apenas de Estoque avulso e filtro Sem Estoque exclui combo PDV + Fiscal', function () {
    Cache::forget('superadmin:dashboard');

    $paidStockOnly = smbCompany([
        'name' => 'Loja Estoque Avulso',
        'plan' => 'free',
        'asaas_subscription_id' => null,
        'stock_module_enabled' => true,
    ]);
    $comboCompany = smbCompany([
        'name' => 'Loja Combo PDV Fiscal',
        'plan' => 'free',
        'asaas_subscription_id' => null,
        'pdv_module_enabled' => true,
        'fiscal_notes_enabled' => true,
        'stock_module_enabled' => true,
    ]);
    $comboWithoutFlag = smbCompany([
        'name' => 'Loja Combo Sem Flag',
        'plan' => 'free',
        'asaas_subscription_id' => null,
        'pdv_module_enabled' => true,
        'fiscal_notes_enabled' => true,
        'stock_module_enabled' => false,
    ]);
    $withoutStock = smbCompany([
        'name' => 'Loja Sem Estoque',
        'plan' => 'free',
        'asaas_subscription_id' => null,
        'pdv_module_enabled' => true,
        'fiscal_notes_enabled' => false,
        'stock_module_enabled' => false,
    ]);

    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    // MRR de Estoque Geral = apenas 1 empresa avulsa (R$ 49,00), nao as do combo
    Livewire::actingAs($superAdmin)
        ->test(SuperAdminDashboard::class)
        ->assertViewHas('mrrStockAddon', 49.0)
        ->assertSee('Módulo Estoque Geral')
        ->assertSee('R$ 49,00');

    // Filtro "Sem Módulo Estoque Geral" mostra Loja Sem Estoque, e oculta avulso + combos PDV+Fiscal
    Livewire::actingAs($superAdmin)
        ->test(SuperAdminCompaniesIndex::class)
        ->set('missingModule', 'stock')
        ->assertSee($withoutStock->name)
        ->assertDontSee($paidStockOnly->name)
        ->assertDontSee($comboCompany->name)
        ->assertDontSee($comboWithoutFlag->name);
});
