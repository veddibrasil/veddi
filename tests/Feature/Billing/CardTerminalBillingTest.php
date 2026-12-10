<?php

use App\Contracts\AsaasServiceInterface;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Livewire\Admin\Settings\CardTerminalSettings;
use App\Livewire\SuperAdmin\Companies\Form;
use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\Company;
use App\Models\PaymentTerminal;
use App\Models\User;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\SubscriptionBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * @return array{0: Company, 1: Branch, 2: User}
 */
function terminalBillingCompany(array $attributes = []): array
{
    $company = Company::create(array_merge([
        'name' => 'Empresa Maquininha', 'slug' => 'maq-'.uniqid(), 'order_prefix' => strtoupper(substr(uniqid(), -4)),
        'active' => true, 'status' => 'ACTIVE', 'plan' => 'essencial', 'owner_cpf_cnpj' => '12345678000199',
        'pdv_module_enabled' => true, 'card_terminal_provisioned_at' => now(), 'setup_fee_paid_at' => now()->subMonth(),
        'asaas_customer_id' => 'cus_maq', 'asaas_subscription_id' => 'sub_maq', 'asaas_credit_card_token' => 'tok_maq',
    ], $attributes))->fresh();

    CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'provider' => 'connecttef', 'document' => '12345678000199',
        'request_identifier' => "veddi-company-{$company->id}", 'active' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);
    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return [$company, $branch, $admin];
}

function billedTerminal(Branch $branch, array $attributes = []): PaymentTerminal
{
    return PaymentTerminal::withoutGlobalScopes()->create(array_merge([
        'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'name' => 'Caixa '.uniqid(),
        'mode' => PaymentTerminal::MODE_CONNECTTEF, 'status' => PaymentTerminal::STATUS_ACTIVE,
    ], $attributes));
}

function fakeTerminalSubscription($mock, float $value): void
{
    $mock->shouldReceive('getSubscription')->andReturn([
        'id' => 'sub_maq', 'status' => 'ACTIVE', 'deleted' => false, 'billingType' => 'PIX',
        'value' => $value, 'nextDueDate' => now()->addDays(15)->toDateString(),
    ]);
    $mock->shouldReceive('getPendingSubscriptionPayments')->andReturn([]);
    $mock->shouldReceive('getSubscriptionPayments')->andReturn([]);
}

function fakeLinkQr(): void
{
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR-PAGO', 'expiresAt' => now()->addMinutes(5)->timestamp], 201)]);
}

function terminalScreen(User $admin, Branch $branch)
{
    return Livewire::actingAs($admin)->test(CardTerminalSettings::class, ['branch' => $branch]);
}

test('cada maquininha vinculada soma 60 reais; isenta, inativa e de filial desativada não', function () {
    [$company, $branch] = terminalBillingCompany();
    $base = AddonModulePricing::extraFor($company)['amount'];

    billedTerminal($branch);
    billedTerminal($branch, ['status' => PaymentTerminal::STATUS_PENDING]);
    billedTerminal($branch, ['billing_exempt' => true]);
    billedTerminal($branch, ['status' => PaymentTerminal::STATUS_INACTIVE]);
    $closed = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Fechada', 'active' => false]);
    billedTerminal($closed);

    $extra = AddonModulePricing::extraFor($company->fresh());

    expect($extra['amount'])->toBe($base + 120.0)
        ->and($extra['description'])->toContain('Maquininhas x 2');
});

test('a tela mostra o valor antes e só cobra depois da confirmação', function () {
    fakeLinkQr();
    [$company, $branch, $admin] = terminalBillingCompany();
    $monthly = 59.0 + AddonModulePricing::extraFor($company)['amount'];

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($monthly) {
        fakeTerminalSubscription($mock, $monthly);
        $mock->shouldReceive('updateSubscriptionValue')->once()->with('sub_maq', $monthly + 60, Mockery::any())->andReturn([]);
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn(['id' => 'pay_1', 'status' => 'CONFIRMED']);
    });

    $screen = terminalScreen($admin, $branch)
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertSet('qrCode', null)
        ->assertSee('Confirmar e gerar QR');

    expect($screen->get('linkQuote')['monthly_total'])->toBe($monthly + 60)
        ->and(PaymentTerminal::withoutGlobalScopes()->count())->toBe(0);
    Http::assertNothingSent();

    $screen->call('confirmLinking')->assertHasNoErrors()->assertSet('qrCode', 'QR-PAGO');

    $terminal = PaymentTerminal::withoutGlobalScopes()->sole();
    expect($terminal->status)->toBe(PaymentTerminal::STATUS_PENDING)
        ->and($terminal->billing_exempt)->toBeFalse();
});

test('cartão recusado não cria vaga nem mostra o QR', function () {
    fakeLinkQr();
    [$company, $branch, $admin] = terminalBillingCompany();
    $monthly = 59.0 + AddonModulePricing::extraFor($company)['amount'];

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($monthly) {
        fakeTerminalSubscription($mock, $monthly);
        // Sobe o valor, a cobrança falha e o valor anterior volta.
        $mock->shouldReceive('updateSubscriptionValue')->twice()->andReturn([]);
        $mock->shouldReceive('createCreditCardCharge')->once()->andReturn(['id' => 'pay_1', 'status' => 'REFUSED']);
    });

    terminalScreen($admin, $branch)
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->call('confirmLinking')
        ->assertHasErrors(['name'])
        ->assertSet('qrCode', null);

    expect(PaymentTerminal::withoutGlobalScopes()->licensed()->count())->toBe(0);
});

test('falha no ConnectTEF não cobra nada', function () {
    Http::fake(['*/qrcode' => Http::response(['codigo' => 'ERRO'], 500)]);
    [$company, $branch, $admin] = terminalBillingCompany();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        fakeTerminalSubscription($mock, 158.0);
        $mock->shouldNotReceive('updateSubscriptionValue', 'createCreditCardCharge');
    });

    terminalScreen($admin, $branch)
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->call('confirmLinking')
        ->assertHasErrors(['name']);

    expect(PaymentTerminal::withoutGlobalScopes()->licensed()->count())->toBe(0);
});

test('durante o teste grátis não vincula maquininha', function () {
    Http::fake();
    [, $branch, $admin] = terminalBillingCompany(['trial_ends_at' => now()->addDays(5)]);

    terminalScreen($admin, $branch)
        ->assertSee('Assine o plano para vincular maquininhas')
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertHasErrors(['name'])
        ->assertSet('linkQuote', null);

    Http::assertNothingSent();
});

test('QR vencido mantém a vaga paga e o novo QR não cobra de novo', function () {
    fakeLinkQr();
    [, $branch, $admin] = terminalBillingCompany();
    $terminal = billedTerminal($branch, ['status' => PaymentTerminal::STATUS_PENDING, 'identification_reference' => 'ref-antiga']);
    $this->mock(AsaasServiceInterface::class, fn ($mock) => $mock->shouldNotReceive('updateSubscriptionValue', 'createCreditCardCharge'));

    $screen = terminalScreen($admin, $branch)->call('restartLinking', $terminal->id)->assertSet('qrCode', 'QR-PAGO');

    $this->travel(10)->minutes();
    $screen->call('checkLinking')->assertSet('qrCode', null);

    expect($terminal->fresh()->status)->toBe(PaymentTerminal::STATUS_PENDING)
        ->and($terminal->fresh()->identification_reference)->not->toBe('ref-antiga')
        ->and(PaymentTerminal::withoutGlobalScopes()->count())->toBe(1);
});

test('inativar baixa a assinatura; se o Asaas falhar a maquininha continua', function () {
    [$company, $branch, $admin] = terminalBillingCompany();
    $terminal = billedTerminal($branch);
    $monthly = 59.0 + AddonModulePricing::extraFor($company)['amount'];

    $this->mock(AsaasServiceInterface::class, function ($mock) use ($monthly) {
        fakeTerminalSubscription($mock, $monthly);
        $mock->shouldReceive('updateSubscriptionValue')->once()->andThrow(new RuntimeException('timeout'));
        $mock->shouldReceive('updateSubscriptionValue')->once()->with('sub_maq', $monthly - 60, Mockery::any())->andReturn([]);
        $mock->shouldNotReceive('createCreditCardCharge');
    });

    $screen = terminalScreen($admin, $branch)->call('deactivate', $terminal->id)->assertHasErrors(['testPrint']);
    expect($terminal->fresh()->status)->toBe(PaymentTerminal::STATUS_ACTIVE);

    $screen->call('deactivate', $terminal->id)->assertHasNoErrors();
    expect($terminal->fresh()->status)->toBe(PaymentTerminal::STATUS_INACTIVE);
});

test('PDV não sai da filial com maquininha cobrada', function () {
    [$company, $branch] = terminalBillingCompany();
    billedTerminal($branch);
    $this->mock(AsaasServiceInterface::class, fn ($mock) => $mock->shouldNotReceive('updateSubscriptionValue'));

    expect(fn () => app(SubscriptionBillingService::class)->cancelModule($company, 'pdv', $branch))
        ->toThrow(App\Exceptions\SubscriptionBillingException::class, 'Desvincule as maquininhas');
});

test('desativar a filial inativa as cobradas e preserva as isentas', function () {
    [, $branch] = terminalBillingCompany();
    $billed = billedTerminal($branch);
    $exempt = billedTerminal($branch, ['billing_exempt' => true]);

    $branch->update(['active' => false]);

    expect($billed->fresh()->status)->toBe(PaymentTerminal::STATUS_INACTIVE)
        ->and($exempt->fresh()->status)->toBe(PaymentTerminal::STATUS_ACTIVE);
});

test('quem já tinha maquininha vinculada no deploy fica isento', function () {
    [, $branch] = terminalBillingCompany();
    $linked = billedTerminal($branch);
    $inactive = billedTerminal($branch, ['status' => PaymentTerminal::STATUS_INACTIVE]);

    $migration = require database_path('migrations/2026_12_13_000001_add_billing_exempt_to_payment_terminals_table.php');
    $migration->down();
    $migration->up();

    expect($linked->fresh()->billing_exempt)->toBeTrue()
        ->and($inactive->fresh()->billing_exempt)->toBeFalse();
});

test('assinatura mostra a cobrança por filial', function () {
    [, $branch, $admin] = terminalBillingCompany();
    billedTerminal($branch);
    $this->mock(AsaasServiceInterface::class)->shouldIgnoreMissing([]);

    Livewire::actingAs($admin)->test(BillingSettings::class)
        ->assertSee('Maquininhas integradas')
        ->assertSee('1 vinculada')
        ->assertSee('R$ 60,00/mês');
});

test('super admin isenta uma maquininha', function () {
    [$company, $branch] = terminalBillingCompany();
    $terminal = billedTerminal($branch);
    $super = User::factory()->create(['is_super_admin' => true]);
    $this->mock(AsaasServiceInterface::class)->shouldIgnoreMissing([]);

    Livewire::actingAs($super)->test(Form::class, ['company' => $company])
        ->assertSet("terminalExempt.{$terminal->id}", false)
        ->set("terminalExempt.{$terminal->id}", true)
        ->call('save')
        ->assertHasNoErrors();

    expect($terminal->fresh()->billing_exempt)->toBeTrue()
        ->and(AddonModulePricing::billableTerminalCount($company))->toBe(0);
});
