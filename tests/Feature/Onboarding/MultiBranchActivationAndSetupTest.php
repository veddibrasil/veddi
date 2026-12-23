<?php

use App\Contracts\AsaasServiceInterface;
use App\Livewire\Admin\Branches\DeliverySettings;
use App\Livewire\Admin\Branches\Form as BranchForm;
use App\Livewire\Admin\Settings\ActivationPayment;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Livewire\Admin\Setup\Wizard;
use App\Livewire\Admin\SetupChecklist;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DeliverySetting;
use App\Models\PaymentTerminal;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\ActivationPaymentService;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\SetupProgress;
use App\Services\Company\UserPermissionService;
use App\Support\Modules\ModuleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Tests\TestCase::$mirrorCompanyModules = false;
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

function mbCreateCompany(array $companyOverrides = [], bool $completeBranch = false): array
{
    $company = Company::create(array_merge([
        'name' => 'Rede Multi Filial',
        'slug' => 'rede-multi-'.uniqid(),
        'order_prefix' => 'RMF',
        'plan' => 'veddi',
        'status' => 'ACTIVE',
        'active' => true,
        'email' => 'vindi@redemulti.test',
        'trial_ends_at' => now()->addDays(7),
        'asaas_customer_id' => 'cus_rmf',
        'owner_cpf_cnpj' => '52998224725',
        'subscription_payment_method' => 'CREDIT_CARD',
    ], $companyOverrides));

    $company->forceFill([
        'setup_state' => $completeBranch
            ? ['redirect' => false, 'completed_at' => now()->toDateTimeString()]
            : ['redirect' => false],
    ])->save();

    $branch = Branch::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'phone' => '(11) 99999-9999',
        'address' => $completeBranch ? 'Av Paulista' : '',
        'number' => $completeBranch ? '100' : null,
        'neighborhood' => $completeBranch ? 'Bela Vista' : null,
        'city' => $completeBranch ? 'São Paulo' : '',
        'state' => $completeBranch ? 'SP' : null,
        'cep' => $completeBranch ? '01310-000' : null,
        'active' => true,
        'offers_delivery' => true,
        'requires_delivery_config' => ! $completeBranch,
        'available_days' => [1, 2, 3, 4, 5],
        'business_hours' => $completeBranch ? [
            1 => ['opens_at' => '10:00', 'closes_at' => '23:00'],
            2 => ['opens_at' => '10:00', 'closes_at' => '23:00'],
            3 => ['opens_at' => '10:00', 'closes_at' => '23:00'],
            4 => ['opens_at' => '10:00', 'closes_at' => '23:00'],
            5 => ['opens_at' => '10:00', 'closes_at' => '23:00'],
        ] : null,
        'payment_methods' => $completeBranch ? [
            'chat' => ['delivery' => ['cash'], 'pickup' => ['cash']],
            'pdv' => ['balcao' => ['cash'], 'mesa' => ['cash'], 'delivery' => ['cash'], 'pickup' => ['cash']],
        ] : null,
    ]));

    if ($completeBranch) {
        DeliverySetting::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'fee_type' => 'flat',
            'flat_fee' => 5.0,
            'active' => true,
        ]);

        $category = ProductCategory::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => 'Lanches',
            'active' => true,
        ]);

        $product = Product::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'product_category_id' => $category->id,
            'name' => 'X-Salada',
            'price' => 28.00,
            'active' => true,
            'available_in_delivery' => true,
        ]);
        $product->branches()->attach($branch->id, ['available' => true]);
    }

    $admin = User::factory()->create();
    $company->users()->attach($admin->id, ['role' => 'company_admin', 'branch_id' => null]);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    return [$company->fresh(), $branch->fresh(), $admin];
}

test('ativação D+7 permite adicionar filiais extras uma por vez com módulos e maquininhas na mesma assinatura', function () {
    [$company, $matriz, $admin] = mbCreateCompany(completeBranch: true);

    $extraBranchPrice = (float) $company->plan->extraBranchPrice();
    $pdvPrice = AddonModulePricing::price('pdv');
    $fiscalPrice = AddonModulePricing::price('fiscal');
    $financePrice = AddonModulePricing::price('finance');
    $terminalPrice = AddonModulePricing::terminalPrice();

    // Matriz: PDV + Fiscal (Estoque grátis no combo)
    // Loja Shopping (extra 1): copia PDV + Fiscal (Estoque grátis) + 1 maquininha
    // Loja Zona Sul (extra 2): sem cópia, apenas Financeiro
    $expectedExtra = round(
        (2 * $extraBranchPrice)
        + (2 * $pdvPrice)
        + (2 * $fiscalPrice)
        + $financePrice
        + $terminalPrice,
        2,
    );
    $expectedMonthly = round($company->plan->monthlyPrice() + $expectedExtra, 2);
    $expectedDueDate = now()->addDays(7)->toDateString();

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($expectedExtra, $expectedMonthly, $expectedDueDate) {
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        $mock->shouldReceive('createSubscription')
            ->once()
            ->withArgs(fn ($customerId, $plan, $billingType, $creditCard, $holderInfo, $nextDueDate, $extraAmount, $extraDescription) => $billingType === 'CREDIT_CARD'
                && $nextDueDate === $expectedDueDate
                && abs($extraAmount - $expectedExtra) < 0.01
                && str_contains($extraDescription, 'Filiais extras x 2')
                && str_contains($extraDescription, 'Maquininhas x 1'))
            ->andReturn([
                'id' => 'sub_multi_branch_d7',
                'value' => $expectedMonthly,
                'nextDueDate' => $expectedDueDate,
                'creditCard' => ['creditCardToken' => 'tok_mb', 'creditCardNumber' => '2220', 'creditCardBrand' => 'VISA'],
            ]);
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    $component = Livewire::test(ActivationPayment::class)
        ->set("moduleGrid.{$matriz->id}.pdv", true)
        ->set("moduleGrid.{$matriz->id}.fiscal", true)
        ->call('openAddBranch')
        ->assertSet('newBranchCopyModules', true)
        ->set('newBranchName', 'Loja Shopping')
        ->set('newBranchPhone', '(11) 98888-1111')
        ->call('addPlannedBranch')
        ->assertHasNoErrors()
        ->assertSee('Loja Shopping')
        ->call('incrementBranchTerminals', 'new_1')
        ->call('openAddBranch')
        ->set('newBranchName', 'Loja Zona Sul')
        ->set('newBranchCopyModules', false)
        ->call('addPlannedBranch')
        ->assertHasNoErrors()
        ->set('moduleGrid.new_2.finance', true)
        ->assertSee('Filiais extras (2 ×')
        ->set('cardHolderName', 'FULANO ADMIN')
        ->set('cardCpfCnpj', '529.982.247-25')
        ->set('cardPostalCode', '01001-000')
        ->set('cardAddressNumber', '100')
        ->call('submitCard', ['number' => '4539 6560 4839 2220', 'expiry' => '12/35', 'cvv' => '123'])
        ->assertSet('cardError', null);

    $shopping = Branch::withoutGlobalScopes()
        ->where('company_id', $company->id)
        ->where('name', 'Loja Shopping')
        ->firstOrFail();

    $zonaSul = Branch::withoutGlobalScopes()
        ->where('company_id', $company->id)
        ->where('name', 'Loja Zona Sul')
        ->firstOrFail();

    // Como Matriz já estava pronta, redireciona direto para configurar a primeira filial nova!
    $component->assertRedirect(route('admin.setup', ['passo' => 'filial', 'filial' => $shopping->id]));

    $access = app(ModuleAccess::class);
    $access->flush();

    expect(Branch::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(3)
        ->and(array_keys($access->modulesOf($matriz->id)))->toEqualCanonicalizing(['pdv', 'fiscal', 'stock'])
        ->and(array_keys($access->modulesOf($shopping->id)))->toEqualCanonicalizing(['pdv', 'fiscal', 'stock'])
        ->and(array_keys($access->modulesOf($zonaSul->id)))->toEqualCanonicalizing(['finance'])
        ->and(PaymentTerminal::withoutGlobalScopes()->where('branch_id', $shopping->id)->count())->toBe(1)
        ->and(PaymentTerminal::withoutGlobalScopes()->where('branch_id', $zonaSul->id)->count())->toBe(0);
});

test('ativação recusada no cartão não cria filiais planejadas e remover filial limpa grade', function () {
    [$company, $matriz, $admin] = mbCreateCompany();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getSubscriptionsByReference')->andReturn([]);
        $mock->shouldReceive('createSubscription')->once()->andThrow(new RuntimeException('Cartão recusado', 400));
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::test(ActivationPayment::class)
        ->call('openAddBranch')
        ->set('newBranchName', 'Filial Descartada')
        ->call('addPlannedBranch')
        ->call('removePlannedBranch', 'new_1')
        ->assertSet('plannedBranches', [])
        ->call('openAddBranch')
        ->set('newBranchName', 'Filial Recusada')
        ->call('addPlannedBranch')
        ->set('cardHolderName', 'FULANO ADMIN')
        ->set('cardCpfCnpj', '529.982.247-25')
        ->set('cardPostalCode', '01001-000')
        ->set('cardAddressNumber', '100')
        ->call('submitCard', ['number' => '4539 6560 4839 2220', 'expiry' => '12/35', 'cvv' => '123'])
        ->assertSet('cardSuccess', false);

    expect(Branch::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(1);
});

test('plano legado com limite de 1 filial bloqueia injeção de filiais extras na ativação', function () {
    [$company] = mbCreateCompany(['plan' => 'essencial']);

    $normalized = app(ActivationPaymentService::class)->normalizePlannedBranches($company, [
        ['key' => 'new_1', 'name' => 'Filial Tamper', 'phone' => ''],
    ]);

    expect($normalized['branches'])->toBe([])
        ->and($normalized['total_active_branches'])->toBe(1);
});

test('teste ativo permite criar outra filial dentro do guia sem passar pela assinatura', function () {
    [$company, $matriz, $admin] = mbCreateCompany();
    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Livewire::withQueryParams(['passo' => 'nova-filial', 'filial' => $matriz->id])
        ->test(Wizard::class)
        ->assertSet('step', 'nova-filial')
        ->assertSeeLivewire(BranchForm::class)
        ->assertSee('Após o teste grátis')
        ->assertDontSee('Ativar conta e adicionar filiais');
});

test('limite atingido mantém o usuário no guia mesmo com link antigo de nova filial', function () {
    [$company, $matriz, $admin] = mbCreateCompany(['plan' => 'essencial']);

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    $guide = Livewire::withQueryParams(['filial' => $matriz->id])
        ->test(Wizard::class)
        ->assertDontSee('Nova filial')
        ->assertDontSee('Cadastrar outra filial');

    Livewire::withQueryParams(['passo' => 'nova-filial', 'filial' => $matriz->id])
        ->test(Wizard::class)
        ->assertSet('step', $guide->get('step'))
        ->assertSet('branchId', $matriz->id)
        ->assertDontSee('Ativar conta e adicionar filiais')
        ->assertDontSee(route('admin.billing', ['origem' => 'guia', 'volta' => 'nova-filial']));
});

test('assinatura ainda aceita o contexto de retorno de links antigos', function () {
    [$company, , $admin] = mbCreateCompany(completeBranch: true);
    $this->actingAs($admin);
    app()->instance('current.company', $company);

    Http::fake(['*' => Http::response(['data' => []])]);

    Livewire::withQueryParams(['origem' => 'guia', 'volta' => 'nova-filial'])
        ->test(BillingSettings::class)
        ->assertSet('fromSetup', true)
        ->assertSet('setupReturn', 'nova-filial');
});

test('passo nova-filial em conta paga pré-seleciona cópia de cardápio, pagamentos e horários e guia direto para Entrega', function () {
    [$company, $matriz, $admin] = mbCreateCompany([
        'trial_ends_at' => null,
        'setup_fee_paid_at' => now()->subMonth(),
        'asaas_subscription_id' => 'sub_paid_mb',
        'asaas_credit_card_token' => 'tok_paid_mb',
    ], completeBranch: true);

    Subscription::create([
        'company_id' => $company->id,
        'asaas_subscription_id' => 'sub_paid_mb',
        'plan' => 'veddi',
        'status' => 'active',
        'amount' => 99.0,
        'billing_cycle' => 'MONTHLY',
        'next_due_date' => now()->addDays(15)->toDateString(),
    ]);

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getSubscription')->with('sub_paid_mb')->andReturn([
            'id' => 'sub_paid_mb',
            'status' => 'ACTIVE',
            'deleted' => false,
            'value' => 99.0,
            'nextDueDate' => now()->addMonth()->toDateString(),
            'billingType' => 'CREDIT_CARD',
        ]);
        $mock->shouldReceive('getPendingSubscriptionPayments')->andReturn([
            ['id' => 'pay_next', 'status' => 'PENDING', 'value' => 99.0, 'dueDate' => now()->addDays(15)->toDateString()],
        ]);
        $mock->shouldReceive('getSubscriptionPayments')->andReturn([]);
        $mock->shouldReceive('updateSubscriptionValue')->once()->andReturn(['value' => 178.0]);
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn(['id' => 'pay_extra_b2', 'status' => 'CONFIRMED']);
    });

    $this->actingAs($admin);
    app()->instance('current.company', $company);

    // Wizard renderiza o passo nova-filial com roteiro, transparência de valor e aula.
    Livewire::withQueryParams(['passo' => 'nova-filial', 'filial' => $matriz->id])
        ->test(Wizard::class)
        ->assertSet('step', 'nova-filial')
        ->assertSee('Dados, CEP e cópia do cardápio')
        ->assertSee('Aprenda a usar: Como cadastrar e configurar uma nova filial rapidamente')
        ->assertSee('+ R$ 79,00/mês');

    // Formulário embutido já nasce com Matriz pré-selecionada para copiar cardápio, pagamentos e horários!
    $form = Livewire::test(BranchForm::class, [
        'setupStep' => 'nova-filial',
        'setupBranchId' => $matriz->id,
    ])
        ->assertSet('copyMenuFromBranchId', (string) $matriz->id)
        ->assertSet('copyPaymentsFromSource', true)
        ->assertSet('available_days', [1, 2, 3, 4, 5])
        ->set('name', 'Filial Jardins')
        ->set('cep', '01414-000')
        ->set('address', 'Rua Haddock Lobo')
        ->set('number', '500')
        ->set('city', 'São Paulo')
        ->set('state', 'SP')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Filial cobrada à parte')
        ->call('confirmExtraBranch')
        ->assertHasNoErrors();

    $jardins = Branch::withoutGlobalScopes()
        ->where('company_id', $company->id)
        ->where('name', 'Filial Jardins')
        ->firstOrFail();

    // Cardápio e pagamentos já foram copiados: vai direto para Entrega!
    $form->assertRedirect(route('admin.setup', ['passo' => 'entrega', 'filial' => $jardins->id]));

    $stepsJardins = app(SetupProgress::class)->steps($company, $jardins);
    expect($stepsJardins['filial']['done'])->toBeTrue()
        ->and($stepsJardins['pagamentos']['done'])->toBeTrue()
        ->and($stepsJardins['produtos']['done'])->toBeTrue()
        ->and($stepsJardins['entrega']['done'])->toBeFalse();

    // Checklist do Dashboard e sidebar mostram a filial pendente mesmo com a Matriz pronta.
    $checklist = Livewire::test(SetupChecklist::class);
    expect($checklist->instance()->isComplete())->toBeFalse();
    $checklist->assertSee('Configure suas filiais pendentes')
        ->assertSee('Filial Jardins');

    $this->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee('Primeiros passos')
        ->assertSee('Filial Jardins');

    // Tela "Sua loja está pronta" lista as filiais e oferece configurar a pendente ou cadastrar outra.
    Livewire::withQueryParams(['passo' => 'pronto', 'filial' => $matriz->id])
        ->test(Wizard::class)
        ->assertSee('Suas filiais')
        ->assertSee('Pronta para vender')
        ->assertSee('Filial Jardins')
        ->assertSee('Configurar filial')
        ->assertSee('Cadastrar outra filial');

    // Concluindo a entrega da Filial Jardins, o checklist fica 100% concluído.
    Livewire::test(DeliverySettings::class, [
        'branch' => $jardins,
        'setupStep' => 'entrega',
        'setupBranchId' => $jardins->id,
    ])
        ->set('offers_delivery', false)
        ->call('save')
        ->assertHasNoErrors();

    $checklistAfter = Livewire::test(SetupChecklist::class);
    expect($checklistAfter->instance()->isComplete())->toBeTrue();
    expect(app(SetupProgress::class)->hasIncompleteBranches($company->fresh()))->toBeFalse();
});

test('resumo de filiais e atalho de cópia respeitam isolamento multi-tenant', function () {
    [$companyA, $branchA, $adminA] = mbCreateCompany(['trial_ends_at' => null], completeBranch: true);
    [$companyB, $branchB] = mbCreateCompany(['trial_ends_at' => null], completeBranch: false);

    $progress = app(SetupProgress::class);
    expect($progress->branchSummaries($companyA))->toHaveCount(1)
        ->and($progress->incompleteBranches($companyA))->toBe([])
        ->and($progress->incompleteBranches($companyB))->toHaveCount(1);

    // Empresa A não consegue copiar horários da filial da empresa B.
    $this->actingAs($adminA);
    app()->instance('current.company', $companyA);

    Livewire::test(BranchForm::class)
        ->set('copyMenuFromBranchId', (string) $branchB->id)
        ->call('applyHoursFromSource')
        ->set('name', 'Filial A2')
        ->set('cep', '01310-000')
        ->set('address', 'Rua A')
        ->set('city', 'São Paulo')
        ->set('state', 'SP')
        ->call('save')
        ->assertHasErrors(['copyMenuFromBranchId']);
});
