<?php

use App\Contracts\AsaasServiceInterface;
use App\Exceptions\SubscriptionBillingException;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Livewire\SuperAdmin\Companies\Show;
use App\Mail\BillingNotice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\Kiosk;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\BranchModuleService;
use App\Services\Company\SubscriptionBillingService;
use App\Support\Modules\ModuleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Assinante PRO como a migration dos módulos por filial deixou: PDV e Fiscal pagos na matriz
 * e de cortesia nas outras duas.
 *
 * @return array{0: Company, 1: list<Branch>}
 */
function lpmCompany(array $attributes = []): array
{
    $company = Company::create(array_merge([
        'name' => 'Empresa Antiga',
        'slug' => 'empresa-antiga-'.uniqid(),
        'order_prefix' => 'ANT',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'pro',
        'asaas_customer_id' => 'cus_antigo',
        'asaas_subscription_id' => 'sub_antiga',
        'subscription_payment_method' => 'PIX',
    ], $attributes));

    if ($company->asaas_subscription_id) {
        Subscription::create([
            'company_id' => $company->id,
            'asaas_subscription_id' => $company->asaas_subscription_id,
            'plan' => 'pro',
            'status' => 'active',
            'amount' => 297.0,
            'billing_cycle' => 'MONTHLY',
            'next_due_date' => '2026-12-22',
        ]);
    }

    $branches = [];

    foreach (['Matriz', 'Centro', 'Norte'] as $index => $name) {
        $branches[] = $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => $name, 'active' => true]);

        foreach (['pdv', 'fiscal'] as $module) {
            app(BranchModuleService::class)->enable($branch, $module, $index > 0);
        }
    }

    return [$company->refresh(), $branches];
}

function lpmModules(Branch $branch): array
{
    $access = app(ModuleAccess::class);
    $access->flush();

    return $access->modulesOf($branch->id);
}

function lpmSubscription($mock, string $billingType = 'PIX', bool $paid = true, string $status = 'ACTIVE'): void
{
    $mock->shouldReceive('getSubscription')->with('sub_antiga')->andReturn([
        'id' => 'sub_antiga', 'status' => $status, 'deleted' => false, 'value' => 297.0,
        'nextDueDate' => '2027-01-22', 'billingType' => $billingType,
    ]);
    $mock->shouldReceive('getPendingSubscriptionPayments')->with('sub_antiga')->andReturn([
        ['id' => 'pay_proxima', 'status' => 'PENDING', 'value' => 297.0, 'dueDate' => '2026-12-22'],
    ]);
    $mock->shouldReceive('getSubscriptionPayments')->with('sub_antiga')->andReturn(
        $paid ? [['id' => 'pay_paga', 'status' => 'CONFIRMED', 'value' => 297.0, 'dueDate' => '2026-11-22']] : [],
    );
}

function lpmAdmin(Company $company): User
{
    $user = User::factory()->create();
    $company->users()->attach($user, ['role' => 'company_admin']);

    return $user;
}

function lpmCardInput($component)
{
    return $component->set('cardNumber', '4111 1111 1111 1111')
        ->set('cardExpiry', '12/30')
        ->set('cardCvv', '123')
        ->set('cardHolderName', 'FULANO DE TAL')
        ->set('cardCpfCnpj', '123.456.789-09')
        ->set('cardPostalCode', '01310-000')
        ->set('cardAddressNumber', '100');
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
});

// ─── Preço e grade ──────────────────────────────────────────────────────────

test('mantendo tudo, o total soma filiais extras e cada módulo por filial, com estoque incluso', function () {
    [$company] = lpmCompany();

    $price = app(SubscriptionBillingService::class)->migrationPrice($company, []);

    expect($price['total'])->toBe(99.0 + 2 * 79.0 + 3 * (99.0 + 149.0))
        ->and($price['error'])->toBeNull();
});

test('dependências: sem Fiscal sai o estoque do combo e sem PDV sai o Garçom', function () {
    [$company, $branches] = lpmCompany();
    app(BranchModuleService::class)->enable($branches[0], 'waiter');
    $service = app(SubscriptionBillingService::class);

    $noFiscal = $service->migrationPrice($company, [$branches[2]->id => ['fiscal' => 'off']]);
    $noPdv = $service->migrationPrice($company, [$branches[0]->id => ['pdv' => 'off']]);

    expect($noFiscal['grid'][$branches[2]->id])->toMatchArray(['pdv' => 'paid', 'fiscal' => 'off'])
        ->and($noFiscal['grid'][$branches[2]->id]['stock'] ?? 'off')->toBe('off')
        ->and($noPdv['grid'][$branches[0]->id])->toMatchArray(['pdv' => 'off', 'waiter' => 'off'])
        ->and($noPdv['grid'][$branches[0]->id]['stock'] ?? 'off')->toBe('off');
});

test('cortesia só vale quando a plataforma escolhe; módulo não contratado e filial alheia são ignorados', function () {
    [$company, $branches] = lpmCompany();
    [, $others] = lpmCompany(['asaas_subscription_id' => null]);
    $service = app(SubscriptionBillingService::class);
    $grid = [
        $branches[1]->id => ['pdv' => 'complimentary', 'fiscal' => 'complimentary', 'kiosk' => 'paid'],
        $others[0]->id => ['pdv' => 'off'],
    ];

    $client = $service->migrationPrice($company, $grid);
    $platform = $service->migrationPrice($company, $grid, allowComplimentary: true);

    expect($client['total'])->toBe(99.0 + 2 * 79.0 + 3 * (99.0 + 149.0))
        ->and($platform['total'])->toBe($client['total'] - 99.0 - 149.0)
        ->and($client['grid'])->not->toHaveKey($others[0]->id)
        ->and($client['grid'][$branches[1]->id])->not->toHaveKey('kiosk');
});

// ─── Migração ───────────────────────────────────────────────────────────────

test('PIX: muda o valor da assinatura e a cortesia mantida passa a ser cobrada', function () {
    [$company, $branches] = lpmCompany();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        lpmSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->withArgs(fn ($id, $value) => $id === 'sub_antiga' && $value === 1001.0)
            ->andReturn(['id' => 'sub_antiga', 'status' => 'ACTIVE', 'value' => 1001.0]);
        $mock->shouldNotReceive('createSubscription');
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    $result = app(SubscriptionBillingService::class)->migrateToCurrentPlan($company, []);

    expect($result)->toBe(['path' => 'value_update', 'monthly_total' => 1001.0])
        ->and($company->refresh()->plan->value)->toBe('veddi')
        ->and((float) Subscription::where('asaas_subscription_id', 'sub_antiga')->value('amount'))->toBe(1001.0)
        ->and(Subscription::where('asaas_subscription_id', 'sub_antiga')->first()->plan)->toBe('veddi');

    foreach ($branches as $branch) {
        expect(lpmModules($branch)['pdv'])->toBeFalse()
            ->and(lpmModules($branch)['fiscal'])->toBeFalse();
    }
});

test('cartão com token: assinatura nova no mesmo vencimento, sem cobrança', function () {
    [$company] = lpmCompany(['asaas_credit_card_token' => 'tok_salvo', 'subscription_payment_method' => 'CREDIT_CARD']);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        lpmSubscription($mock, 'CREDIT_CARD');
        $mock->shouldReceive('createSubscription')->once()
            ->andReturn(['id' => 'sub_nova', 'status' => 'ACTIVE', 'value' => 1001.0, 'nextDueDate' => '2026-12-22']);
        $mock->shouldReceive('cancelSubscription')->once()->with('sub_antiga');
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    $result = app(SubscriptionBillingService::class)->migrateToCurrentPlan($company, []);

    $new = Subscription::where('asaas_subscription_id', 'sub_nova')->first();
    expect($result['path'])->toBe('replace_token')
        ->and($company->refresh()->asaas_subscription_id)->toBe('sub_nova')
        ->and($company->plan->value)->toBe('veddi')
        ->and((float) $new->amount)->toBe(1001.0)
        ->and($new->next_due_date->toDateString())->toBe('2026-12-22');
});

test('remover o Totem na migração desativa os aparelhos da filial', function () {
    [$company, $branches] = lpmCompany();
    app(BranchModuleService::class)->enable($branches[0], 'kiosk');
    $kiosk = Kiosk::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branches[0]->id, 'name' => 'Totem 1', 'status' => Kiosk::STATUS_ACTIVE,
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        lpmSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()->andReturn(['id' => 'sub_antiga', 'status' => 'ACTIVE', 'value' => 1001.0]);
    });

    app(SubscriptionBillingService::class)->migrateToCurrentPlan($company, [$branches[0]->id => ['kiosk' => 'off']]);

    expect(Kiosk::withoutGlobalScopes()->find($kiosk->id)->status)->toBe(Kiosk::STATUS_DISABLED)
        ->and(lpmModules($branches[0]))->not->toHaveKey('kiosk');
});

test('sem cartão salvo nada muda: a grade fica guardada e o administrador é avisado', function () {
    Mail::fake();
    [$company, $branches] = lpmCompany(['subscription_payment_method' => 'CREDIT_CARD']);
    $admin = lpmAdmin($company);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        lpmSubscription($mock, 'CREDIT_CARD');
        $mock->shouldNotReceive('updateSubscriptionValue');
        $mock->shouldNotReceive('createSubscription');
        $mock->shouldNotReceive('cancelSubscription');
    });

    $result = app(SubscriptionBillingService::class)
        ->migrateToCurrentPlan($company, [$branches[2]->id => ['fiscal' => 'off']]);

    $company->refresh();
    expect($result['path'])->toBe('needs_card')
        ->and($company->plan->value)->toBe('pro')
        ->and($company->asaas_subscription_id)->toBe('sub_antiga')
        ->and($company->plan_migration_requested_at)->not->toBeNull()
        ->and($company->plan_migration_selection[$branches[2]->id]['fiscal'])->toBe('off')
        ->and(lpmModules($branches[2]))->toHaveKey('fiscal')
        ->and(CompanyNotification::withoutGlobalScopes()->where('type', 'billing_plan_migration')->count())->toBe(1);

    Mail::assertQueued(BillingNotice::class, fn (BillingNotice $mail) => $mail->hasTo($admin->email));
});

test('falha no Asaas deixa plano e módulos intactos', function () {
    [$company, $branches] = lpmCompany();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        lpmSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()->andThrow(new RuntimeException('Asaas fora', 500));
    });

    expect(fn () => app(SubscriptionBillingService::class)->migrateToCurrentPlan($company, [$branches[2]->id => ['fiscal' => 'off']]))
        ->toThrow(RuntimeException::class);

    expect($company->refresh()->plan->value)->toBe('pro')
        ->and(lpmModules($branches[2]))->toHaveKey('fiscal')
        ->and(lpmModules($branches[1])['pdv'])->toBeTrue();
});

test('atraso, cancelada e já no plano atual são recusados', function (array $attributes) {
    [$company] = lpmCompany($attributes);

    $this->mock(AsaasServiceInterface::class, fn ($mock) => $mock->shouldNotReceive('updateSubscriptionValue'));

    expect(fn () => app(SubscriptionBillingService::class)->migrateToCurrentPlan($company, []))
        ->toThrow(SubscriptionBillingException::class);
})->with([
    'em atraso' => [['status' => 'OVERDUE']],
    'cancelada' => [['status' => 'CANCELLED']],
    'já VEDDI' => [['plan' => 'veddi']],
]);

test('sem assinatura ou com cancelamento agendado só o plano e os módulos mudam', function (array $attributes) {
    [$company, $branches] = lpmCompany($attributes);

    $this->mock(AsaasServiceInterface::class, fn ($mock) => $mock->shouldNotReceive('updateSubscriptionValue'));

    $result = app(SubscriptionBillingService::class)->migrateToCurrentPlan($company, [$branches[2]->id => ['pdv' => 'off']]);

    expect($result['path'])->toBe('local_only')
        ->and($company->refresh()->plan->value)->toBe('veddi')
        ->and(lpmModules($branches[2]))->not->toHaveKey('pdv');
})->with([
    'sem assinatura' => [['asaas_subscription_id' => null]],
    'cancelamento agendado' => [['cancels_at' => '2026-12-31']],
]);

// ─── Confirmação do cartão ──────────────────────────────────────────────────

test('confirmar o cartão aplica a grade, troca a assinatura sem cobrar e salva o token', function () {
    [$company, $branches] = lpmCompany([
        'subscription_payment_method' => 'CREDIT_CARD',
        'plan_migration_requested_at' => now(),
    ]);
    $company->update(['plan_migration_selection' => [$branches[1]->id => ['pdv' => 'complimentary', 'fiscal' => 'paid']]]);
    $admin = lpmAdmin($company);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        lpmSubscription($mock, 'CREDIT_CARD');
        $mock->shouldReceive('getCustomerOverduePayments')->andReturn([]);
        $mock->shouldReceive('createSubscription')->once()->andReturn([
            'id' => 'sub_nova', 'status' => 'ACTIVE', 'value' => 902.0, 'nextDueDate' => '2026-12-22',
            'creditCard' => ['creditCardToken' => 'tok_novo', 'creditCardNumber' => '1111', 'creditCardBrand' => 'VISA'],
        ]);
        $mock->shouldReceive('cancelSubscription')->once()->with('sub_antiga');
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    $component = Livewire::test(BillingSettings::class)
        ->assertSee('Confirmar cartão')
        ->call('openPlanMigration')
        ->assertSet('migrationNeedsCard', true)
        // A cortesia que a plataforma salvou não pode ser tirada nem criada pelo cliente.
        ->set("migrationGrid.{$branches[2]->id}.pdv", 'complimentary')
        ->set('migrationAcceptedTerms', true);

    lpmCardInput($component)->call('migratePlan')
        ->assertSet('migrationError', null)
        ->assertSet('cardNumber', '');

    $company->refresh();
    expect($company->plan->value)->toBe('veddi')
        ->and($company->asaas_subscription_id)->toBe('sub_nova')
        ->and($company->asaas_credit_card_token)->toBe('tok_novo')
        ->and($company->plan_migration_requested_at)->toBeNull()
        ->and($company->plan_migration_selection)->toBeNull()
        ->and(lpmModules($branches[1])['pdv'])->toBeTrue()
        ->and(lpmModules($branches[2])['pdv'])->toBeFalse();
});

test('cartão recusado na confirmação não muda nada', function () {
    [$company, $branches] = lpmCompany(['subscription_payment_method' => 'CREDIT_CARD']);
    $admin = lpmAdmin($company);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        lpmSubscription($mock, 'CREDIT_CARD');
        $mock->shouldReceive('getCustomerOverduePayments')->andReturn([]);
        $mock->shouldReceive('createSubscription')->once()->andThrow(new RuntimeException('invalid_creditCard', 400));
        $mock->shouldNotReceive('cancelSubscription');
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    $component = Livewire::test(BillingSettings::class)
        ->call('openPlanMigration')
        ->set("migrationGrid.{$branches[2]->id}.pdv", 'off')
        ->set('migrationAcceptedTerms', true);

    lpmCardInput($component)->call('migratePlan')->assertSee('Pagamento recusado');

    expect($company->refresh()->plan->value)->toBe('pro')
        ->and($company->asaas_subscription_id)->toBe('sub_antiga')
        ->and(lpmModules($branches[2]))->toHaveKey('pdv');
});

test('cartão: sem aceitar os termos o cliente não migra', function () {
    [$company] = lpmCompany();
    $admin = lpmAdmin($company);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        lpmSubscription($mock);
        $mock->shouldNotReceive('updateSubscriptionValue');
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::test(BillingSettings::class)
        ->assertSee('Mudar para o VEDDI')
        ->assertDontSee('Trocar plano')
        ->call('openPlanMigration')
        ->assertSee('R$ 1.001,00')
        ->call('migratePlan')
        ->assertSee('aceitar os Termos');

    expect($company->refresh()->plan->value)->toBe('pro');
});

// ─── Super admin ────────────────────────────────────────────────────────────

test('super admin monta a grade, vê o total e migra com cortesia', function () {
    [$company, $branches] = lpmCompany();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        lpmSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->withArgs(fn ($id, $value) => $value === 753.0)
            ->andReturn(['id' => 'sub_antiga', 'status' => 'ACTIVE', 'value' => 753.0]);
    });

    Livewire::actingAs(User::factory()->create(['is_super_admin' => true]))
        ->test(Show::class, ['company' => $company])
        ->call('openMigration')
        ->assertSee('hoje: cortesia')
        ->assertSee('R$ 1.001,00')
        ->set("migrationGrid.{$branches[1]->id}.pdv", 'complimentary')
        ->set("migrationGrid.{$branches[1]->id}.fiscal", 'complimentary')
        ->assertSee('R$ 753,00')
        ->call('migratePlan')
        ->assertSet('migrationError', null);

    expect($company->refresh()->plan->value)->toBe('veddi')
        ->and(lpmModules($branches[1])['pdv'])->toBeTrue()
        ->and(lpmModules($branches[2])['pdv'])->toBeFalse();
});

test('quem não é super admin não abre a migração do super admin', function () {
    [$company] = lpmCompany();

    Livewire::actingAs(lpmAdmin($company))
        ->test(Show::class, ['company' => $company])
        ->assertForbidden();
});
