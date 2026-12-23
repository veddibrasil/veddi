<?php

use App\Contracts\AsaasServiceInterface;
use App\Enums\Plan;
use App\Livewire\Admin\Branches\Form;
use App\Livewire\Admin\Branches\Index;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Livewire\Onboarding\RegisterForm;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\SubscriptionBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 10)->setTime(12, 0));
});

/** @return array{0: Company, 1: User} empresa paga no cartão, com `$branches` filiais ativas */
function veddiCompany(int $branches, array $attributes = []): array
{
    $company = Company::create(array_merge([
        'name' => 'Veddi Teste',
        'slug' => 'veddi-'.uniqid(),
        'order_prefix' => 'VDD',
        'plan' => 'veddi',
        'status' => 'ACTIVE',
        'active' => true,
        'setup_fee_paid_at' => now()->subMonth(),
        'asaas_customer_id' => 'cus_veddi',
        'asaas_subscription_id' => 'sub_veddi',
        'subscription_payment_method' => 'CREDIT_CARD',
        'asaas_credit_card_token' => 'tok_salvo',
    ], $attributes));

    app()->instance('current.company', $company);

    if ($company->asaas_subscription_id) {
        Subscription::create([
            'company_id' => $company->id,
            'asaas_subscription_id' => $company->asaas_subscription_id,
            'plan' => $company->plan->value,
            'status' => 'active',
            'amount' => AddonModulePricing::extraFor($company, activeBranches: $branches)['amount'] + $company->plan->monthlyPrice(),
            'billing_cycle' => 'MONTHLY',
            'next_due_date' => '2026-12-25',
        ]);
    }

    for ($number = 1; $number <= $branches; $number++) {
        veddiBranch($company, "Filial {$number}");
    }

    $admin = User::factory()->create();
    $company->users()->attach($admin->id, ['role' => 'company_admin', 'branch_id' => null]);

    return [$company, $admin];
}

function veddiBranch(Company $company, string $name, bool $active = true): Branch
{
    return Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => $name,
        'address' => 'Rua A, 1',
        'city' => 'Maringá',
        'state' => 'PR',
        'active' => $active,
    ]);
}

function veddiSubscription($mock, float $value = 99.0): void
{
    $mock->shouldReceive('getSubscription')->with('sub_veddi')->andReturn([
        'id' => 'sub_veddi', 'status' => 'ACTIVE', 'deleted' => false, 'value' => $value,
        'nextDueDate' => '2027-01-25', 'billingType' => 'CREDIT_CARD',
    ]);
    $mock->shouldReceive('getPendingSubscriptionPayments')->andReturn([
        ['id' => 'pay_proxima', 'status' => 'PENDING', 'value' => $value, 'dueDate' => '2026-12-25'],
    ]);
    $mock->shouldReceive('getSubscriptionPayments')->andReturn([]);
}

function veddiNewBranchForm(User $admin)
{
    return Livewire::actingAs($admin)->test(Form::class)
        ->set('name', 'Filial Nova')
        ->set('address', 'Rua B, 2')
        ->set('city', 'Maringá')
        ->set('state', 'PR')
        ->set('cep', '87000-000');
}

// ─── Preço ──────────────────────────────────────────────────────────────────

test('VEDDI cobra 99 com 1 filial e 79 por filial ativa a mais', function (int $branches, float $total) {
    [$company] = veddiCompany($branches);

    expect(Plan::Veddi->monthlyPrice() + AddonModulePricing::extraFor($company)['amount'])->toBe($total);
})->with([[1, 99.0], [2, 178.0], [3, 257.0], [5, 415.0], [10, 810.0]]);

test('filial inativa não conta e a fatura descreve as filiais extras', function () {
    [$company] = veddiCompany(3, ['pdv_module_enabled' => true]);
    veddiBranch($company, 'Fechada', active: false);

    $extra = AddonModulePricing::extraFor($company);

    expect($extra['amount'])->toBe(99.0 + 158.0)
        ->and($extra['description'])->toBe('Módulo PDV + Filiais extras x 2');
});

test('planos antigos mantêm o preço e não cobram filial', function () {
    [$company] = veddiCompany(3, ['plan' => 'pro']);

    expect($company->plan->monthlyPrice())->toBe(119.0)
        ->and(AddonModulePricing::extraFor($company)['amount'])->toBe(0.0)
        ->and(Plan::sellable())->toBe([Plan::Veddi]);
});

// ─── Limite ─────────────────────────────────────────────────────────────────

test('VEDDI pago permite filiais adicionais', function () {
    [$company] = veddiCompany(1);

    expect($company->maxBranches())->toBeNull()
        ->and($company->canAddBranch())->toBeTrue();
});

test('VEDDI permite filiais durante o teste e volta ao limite incluso após vencer sem ativação', function () {
    [$company] = veddiCompany(1, [
        'trial_ends_at' => now()->addDays(3),
        'asaas_subscription_id' => null,
        'setup_fee_paid_at' => null,
    ]);

    expect($company->maxBranches())->toBeNull()
        ->and($company->canAddBranch())->toBeTrue();

    $this->travel(4)->days();

    expect($company->maxBranches())->toBe(1)
        ->and($company->canAddBranch())->toBeFalse();
});

test('plano antigo sem assinatura continua barrando no limite', function () {
    [, $admin] = veddiCompany(1, ['plan' => 'essencial', 'asaas_subscription_id' => null]);

    Livewire::actingAs($admin)->test(Form::class)
        ->assertSee('Limite de filiais do plano atual atingido')
        ->assertSee('plano VEDDI');
});

// ─── Filial extra ───────────────────────────────────────────────────────────

test('2ª filial pede confirmação e só então cobra o proporcional e sobe a mensalidade', function () {
    [$company, $admin] = veddiCompany(1);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        veddiSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_veddi', 178.0, Mockery::on(fn (string $d) => str_contains($d, 'Filiais extras x 1')))
            ->andReturn(['value' => 178.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()
            ->andReturn(['id' => 'pay_filial', 'status' => 'CONFIRMED']);
    });

    $form = veddiNewBranchForm($admin)->call('save');

    $form->assertHasNoErrors()->assertSee('Filial cobrada à parte')->assertDontSee('preço do seu plano atual deixa de valer');
    expect($form->get('extraBranchQuote')['monthly_total'])->toBe(178.0)
        ->and($form->get('extraBranchQuote')['charge_now'])->toBeGreaterThan(0.0)
        ->and($company->branches()->count())->toBe(1);

    $form->call('confirmExtraBranch')->assertHasNoErrors();

    expect($company->branches()->count())->toBe(2)
        ->and((float) Subscription::where('asaas_subscription_id', 'sub_veddi')->value('amount'))->toBe(178.0);
});

test('cartão recusado não cria a filial e devolve o valor da assinatura', function () {
    [$company, $admin] = veddiCompany(1);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        veddiSubscription($mock);
        $mock->shouldReceive('updateSubscriptionValue')->once()->with('sub_veddi', 178.0, Mockery::any())->andReturn(['value' => 178.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn(['status' => 'DECLINED']);
        $mock->shouldReceive('updateSubscriptionValue')->once()->with('sub_veddi', 99.0, Mockery::any())->andReturn(['value' => 99.0]);
    });

    veddiNewBranchForm($admin)->call('save')->call('confirmExtraBranch')->assertHasErrors('active');

    expect($company->branches()->count())->toBe(1);
});

test('confirmação sem cotação é recusada', function () {
    [, $admin] = veddiCompany(1);

    veddiNewBranchForm($admin)->call('confirmExtraBranch')->assertForbidden();
});

// ─── Preço antigo ───────────────────────────────────────────────────────────

test('assinante antigo que adiciona filial passa para o VEDDI depois de confirmar', function (string $plan, int $branches, float $total) {
    [$company, $admin] = veddiCompany($branches, ['plan' => $plan]);
    $old = Plan::from($plan)->monthlyPrice();

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($old, $total) {
        veddiSubscription($mock, $old);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_veddi', $total, Mockery::on(fn (string $d) => str_starts_with($d, 'Assinatura Plano VEDDI +')))
            ->andReturn(['value' => $total]);
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn(['id' => 'pay_filial', 'status' => 'CONFIRMED']);
    });

    $form = veddiNewBranchForm($admin)->call('save')->assertSee('preço do seu plano atual deixa de valer');

    expect($company->fresh()->plan)->toBe(Plan::from($plan));

    $form->call('confirmExtraBranch')->assertHasNoErrors();

    $subscription = Subscription::where('asaas_subscription_id', 'sub_veddi')->first();

    expect($company->fresh()->plan)->toBe(Plan::Veddi)
        ->and($company->branches()->count())->toBe($branches + 1)
        ->and((float) $subscription->amount)->toBe($total)
        ->and($subscription->plan)->toBe('veddi');
})->with([['essencial', 1, 178.0], ['pro', 2, 257.0], ['pro', 3, 336.0]]);

test('cartão recusado mantém o assinante no plano e preço antigos', function () {
    [$company, $admin] = veddiCompany(2, ['plan' => 'pro']);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        veddiSubscription($mock, 119.0);
        $mock->shouldReceive('updateSubscriptionValue')->once()->with('sub_veddi', 257.0, Mockery::any())->andReturn(['value' => 257.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn(['status' => 'DECLINED']);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_veddi', 119.0, 'Assinatura Plano VEDDI PRO')->andReturn(['value' => 119.0]);
    });

    veddiNewBranchForm($admin)->call('save')->call('confirmExtraBranch')->assertHasErrors('active');

    expect($company->fresh()->plan)->toBe(Plan::Pro)
        ->and($company->branches()->count())->toBe(2);
});

test('com fatura já paga a assinatura é recriada no plano VEDDI', function () {
    [$company, $admin] = veddiCompany(1, ['plan' => 'essencial']);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getSubscription')->andReturn([
            'id' => 'sub_veddi', 'status' => 'ACTIVE', 'deleted' => false, 'value' => 59.0,
            'nextDueDate' => '2027-01-25', 'billingType' => 'CREDIT_CARD',
        ]);
        $mock->shouldReceive('getPendingSubscriptionPayments')->andReturn([]);
        $mock->shouldReceive('getSubscriptionPayments')->andReturn([['status' => 'CONFIRMED']]);
        $mock->shouldReceive('createSubscription')->once()
            ->withArgs(fn (...$args) => in_array(Plan::Veddi, $args, true) && in_array(79.0, $args, true))
            ->andReturn(['id' => 'sub_nova', 'value' => 178.0, 'nextDueDate' => '2027-01-25']);
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn(['id' => 'pay_filial', 'status' => 'CONFIRMED']);
        $mock->shouldReceive('cancelSubscription')->once()->with('sub_veddi');
    });

    veddiNewBranchForm($admin)->call('save')->call('confirmExtraBranch')->assertHasNoErrors();

    expect($company->fresh()->plan)->toBe(Plan::Veddi)
        ->and($company->fresh()->asaas_subscription_id)->toBe('sub_nova')
        ->and(Subscription::where('asaas_subscription_id', 'sub_nova')->value('plan'))->toBe('veddi');
});

test('plano antigo não se contrata mais, nem no cadastro nem na troca', function () {
    [$company, $admin] = veddiCompany(1, ['trial_ends_at' => now()->addDays(5), 'setup_fee_paid_at' => null, 'asaas_subscription_id' => null]);

    Livewire::actingAs($admin)->test(BillingSettings::class)
        ->assertDontSee('Plano PRO')
        ->call('confirmChangePlan', 'pro')
        ->call('changePlan');

    expect($company->fresh()->plan)->toBe(Plan::Veddi)
        ->and((new ReflectionClass(RegisterForm::class))->getDefaultProperties()['plan'])->toBe('veddi');

    $rules = (new App\Http\Requests\RegisterCompanyRequest)->rules()['plan'];
    expect($rules)->toContain('in:veddi');
});

test('assinante antigo pode migrar para o VEDDI pela tela de assinatura', function () {
    [, $admin] = veddiCompany(1, ['plan' => 'pro', 'trial_ends_at' => now()->addDays(5), 'asaas_subscription_id' => null]);

    Livewire::actingAs($admin)->test(BillingSettings::class)->assertSee('Plano VEDDI');
});

// ─── Saída de filial ────────────────────────────────────────────────────────

test('desativar e excluir filial extra reduzem a mensalidade sem cobrar', function (string $how) {
    [$company, $admin] = veddiCompany(3);
    $last = $company->branches()->orderByDesc('id')->first();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        veddiSubscription($mock, 257.0);
        $mock->shouldReceive('updateSubscriptionValue')->once()->with('sub_veddi', 178.0, Mockery::any())->andReturn(['value' => 178.0]);
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    if ($how === 'excluir') {
        Livewire::actingAs($admin)->test(Index::class)->call('confirmDelete', $last->id)->call('delete')->assertHasNoErrors();
        expect(Branch::withoutGlobalScopes()->find($last->id))->toBeNull();
    } else {
        Livewire::actingAs($admin)->test(Form::class, ['branch' => $last])
            ->set('cep', '87000-000')
            ->set('active', false)
            ->call('save')
            ->assertSee('A mensalidade vai mudar')
            ->call('confirmDeactivation')
            ->assertHasNoErrors();
        expect($last->fresh()->active)->toBeFalse();
    }

    expect((float) Subscription::where('asaas_subscription_id', 'sub_veddi')->value('amount'))->toBe(178.0);
})->with(['excluir', 'desativar']);

test('remover filial nunca aumenta uma assinatura que já está mais barata', function () {
    [$company] = veddiCompany(4);
    $last = $company->branches()->orderByDesc('id')->first();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        veddiSubscription($mock, 99.0);
        $mock->shouldNotReceive('updateSubscriptionValue');
    });

    app(SubscriptionBillingService::class)->removeBranch($company, fn () => $last->delete());

    expect($company->branches()->count())->toBe(3);
});

// ─── Migração e MRR ─────────────────────────────────────────────────────────

test('migração mantém o preço antigo só para quem já pagou', function () {
    $make = fn (string $slug, array $attributes) => Company::create(array_merge([
        'name' => $slug, 'slug' => $slug, 'order_prefix' => 'MIG', 'status' => 'ACTIVE', 'active' => true,
    ], $attributes));

    $paying = $make('paga', ['plan' => 'pro', 'asaas_subscription_id' => 'sub_x']);
    $paidFee = $make('taxa', ['plan' => 'essencial', 'setup_fee_paid_at' => now()]);
    $charged = $make('cobrada', ['plan' => 'essencial', 'asaas_setup_charge_id' => 'pay_x']);
    $never = $make('nunca', ['plan' => 'essencial']);
    $free = $make('gratis', ['plan' => 'essencial']);
    DB::table('companies')->where('id', $free->id)->update(['plan' => 'free']);

    $migration = require database_path('migrations/2026_12_11_000001_replace_free_plan_with_trial.php');
    $migration->down();
    $migration->up();

    $plan = fn (Company $company) => DB::table('companies')->where('id', $company->id)->value('plan');

    expect($plan($paying))->toBe('pro')
        ->and($plan($paidFee))->toBe('essencial')
        ->and($plan($charged))->toBe('essencial')
        ->and($plan($never))->toBe('veddi')
        ->and($plan($free))->toBe('veddi');
});

test('MRR do super admin soma as filiais extras', function () {
    veddiCompany(3);
    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    Livewire::actingAs($superAdmin)->test(App\Livewire\SuperAdmin\Dashboard::class)
        ->assertViewHas('mrrPlans', 257.0);
});
