<?php

use App\Contracts\AsaasServiceInterface;
use App\Models\Company;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function legacyTerminalSubscription(array $attributes = []): Company
{
    $company = Company::create(array_merge([
        'name' => 'Empresa com maquininha antiga',
        'slug' => 'maquininha-antiga-'.uniqid(),
        'order_prefix' => 'MQA',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'essencial',
        'pdv_module_enabled' => true,
        'asaas_customer_id' => 'cus_terminal',
        'asaas_subscription_id' => 'sub_terminal',
    ], $attributes));

    moduleBranch($company);

    Subscription::create([
        'company_id' => $company->id,
        'asaas_subscription_id' => 'sub_terminal',
        'plan' => 'essencial',
        'status' => 'active',
        'amount' => 217.90,
        'billing_cycle' => 'MONTHLY',
        'next_due_date' => now()->addMonth(),
    ]);

    DB::table('card_terminal_billing_reconciliations')->insert([
        'company_id' => $company->id,
        'subscription_id_at_removal' => 'sub_terminal',
        'legacy_licenses' => 1,
    ]);

    return $company;
}

test('conferência não altera o Asaas sem a opção apply', function () {
    legacyTerminalSubscription();
    $this->mock(AsaasServiceInterface::class)->shouldNotReceive('getSubscription', 'updateSubscriptionValue');

    $this->artisan('billing:reconcile-free-card-terminals')->assertSuccessful();

    expect(DB::table('card_terminal_billing_reconciliations')->whereNull('reconciled_at')->count())->toBe(1);
});

test('remove a cobrança legada da maquininha e atualiza o valor local', function () {
    $company = legacyTerminalSubscription();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getSubscription')->twice()->with('sub_terminal')->andReturn([
            'id' => 'sub_terminal', 'status' => 'ACTIVE', 'deleted' => false,
            'value' => 217.90, 'billingType' => 'PIX', 'nextDueDate' => now()->addMonth()->toDateString(),
        ]);
        $mock->shouldReceive('updateSubscriptionValue')->once()
            ->with('sub_terminal', 158.0, 'Assinatura Plano VEDDI ESSENCIAL + Módulo PDV')
            ->andReturn(['value' => 158.0]);
    });

    $this->artisan('billing:reconcile-free-card-terminals', ['--apply' => true])->assertSuccessful();

    expect((float) Subscription::where('company_id', $company->id)->value('amount'))->toBe(158.0)
        ->and(DB::table('card_terminal_billing_reconciliations')->where('company_id', $company->id)->value('reconciled_at'))->not->toBeNull();
});

test('assinatura já ajustada é marcada como conferida sem nova cobrança', function () {
    $company = legacyTerminalSubscription();

    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getSubscription')->once()->with('sub_terminal')->andReturn([
            'id' => 'sub_terminal', 'status' => 'ACTIVE', 'deleted' => false,
            'value' => 158.0, 'billingType' => 'PIX', 'nextDueDate' => now()->addMonth()->toDateString(),
        ]);
        $mock->shouldNotReceive('updateSubscriptionValue', 'cancelSubscription');
    });

    $this->artisan('billing:reconcile-free-card-terminals', ['--apply' => true])->assertSuccessful();

    expect((float) Subscription::where('company_id', $company->id)->value('amount'))->toBe(158.0)
        ->and(DB::table('card_terminal_billing_reconciliations')->where('company_id', $company->id)->value('reconciled_at'))->not->toBeNull();
});

test('assinatura substituída após a migração não é alterada pela reconciliação antiga', function () {
    $company = legacyTerminalSubscription();
    $company->update(['asaas_subscription_id' => 'sub_nova']);
    $this->mock(AsaasServiceInterface::class)->shouldNotReceive('getSubscription', 'updateSubscriptionValue');

    $this->artisan('billing:reconcile-free-card-terminals', ['--apply' => true])->assertSuccessful();

    expect($company->fresh()->asaas_subscription_id)->toBe('sub_nova')
        ->and(DB::table('card_terminal_billing_reconciliations')->where('company_id', $company->id)->value('reconciled_at'))->not->toBeNull();
});

test('falha no Asaas mantém a empresa pendente para nova tentativa', function () {
    $company = legacyTerminalSubscription();
    $this->mock(AsaasServiceInterface::class, function ($mock) {
        $mock->shouldReceive('getSubscription')->once()->with('sub_terminal')->andThrow(new RuntimeException('Asaas indisponível'));
    });

    $this->artisan('billing:reconcile-free-card-terminals', ['--apply' => true])->assertFailed();

    expect(DB::table('card_terminal_billing_reconciliations')->where('company_id', $company->id)->value('reconciled_at'))->toBeNull();
});
