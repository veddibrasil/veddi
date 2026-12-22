<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\FinanceTransfer;
use App\Models\Order;
use App\Models\PdvAuditLog;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\PaymentReceivableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('finance.enabled', true);
    config()->set('finance.company_ids', []);
    Cache::flush();
});

function f2bWorld(array $settings = [], bool $module = true): array
{
    $company = Company::create([
        'name' => 'F2B '.uniqid(), 'slug' => 'f2b-'.uniqid(), 'order_prefix' => 'F2B', 'email' => 'f2b@teste.com',
        'plan' => 'essencial', 'active' => true, 'status' => 'ACTIVE', 'finance_module_enabled' => $module, 'finance_settings' => $settings ?: null,
    ]);
    app()->instance('current.company', $company);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua 1', 'city' => 'SP', 'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59']);

    return compact('company', 'branch');
}

function f2bOrder(array $w, array $attributes = []): Order
{
    return Order::withoutGlobalScopes()->create(array_merge([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'subtotal' => 90.00, 'total' => 100.00,
        'delivery_fee' => 10.00, 'discount' => 0, 'fee' => 0, 'net_value' => 0, 'status' => 'pending',
        'payment_method' => 'ifood', 'order_type' => 'delivery', 'channel' => 'ifood', 'order_number' => 'F2B-'.random_int(100000, 999999),
    ], $attributes));
}

function f2bDaily(Company $company)
{
    return FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'daily_receivable')->orderBy('id')->get();
}

it('pedido iFood só entra no financeiro quando aceito, com comissão e repasse configurados', function () {
    $w = f2bWorld(['marketplaces' => ['ifood' => ['commission_pct' => 12, 'payment_fee_pct' => 3.5, 'payout_weekday' => 3]]]);
    $order = f2bOrder($w);
    expect(f2bDaily($w['company']))->toHaveCount(0);

    $order->update(['status' => 'preparing']);
    $order->update(['status' => 'ready']);

    $entry = f2bDaily($w['company'])->sole();
    $expectedDue = Carbon::parse($order->created_at)->startOfDay();
    do {
        $expectedDue->addDay();
    } while ($expectedDue->dayOfWeek !== 3);

    expect($entry->amountCents())->toBe(10000)
        ->and((float) $entry->expected_fee)->toBe(15.50)
        ->and($entry->account->system_key)->toBe('marketplace:ifood')
        ->and($entry->category->system_key)->toBe('sales.ifood')
        ->and($entry->due_date->toDateString())->toBe($expectedDue->toDateString())
        ->and($entry->meta['fee_rule_missing'] ?? false)->toBeFalse();
});

it('sem comissão configurada: taxa zero, repasse em 7 dias e marcado para configurar', function () {
    $w = f2bWorld();
    f2bOrder($w, ['channel' => '99food', 'status' => 'preparing']);

    $entry = f2bDaily($w['company'])->sole();

    expect((float) $entry->expected_fee)->toBe(0.0)
        ->and($entry->category->system_key)->toBe('sales.99food')
        ->and($entry->due_date->toDateString())->toBe(now()->addDays(7)->toDateString())
        ->and($entry->meta['fee_rule_missing'])->toBeTrue();
});

it('Keeta com parte cobrada na entrega divide em recebível do marketplace e caixa da filial', function () {
    $w = f2bWorld();
    f2bOrder($w, ['channel' => 'keeta', 'status' => 'preparing', 'external_metadata' => ['payment_methods' => [
        ['label' => 'Pix', 'value' => 70.0, 'prepaid' => true],
        ['label' => 'Dinheiro', 'value' => 30.0, 'prepaid' => false],
    ]]]);

    $entries = f2bDaily($w['company'])->keyBy(fn ($e) => $e->account->type);
    $cash = FinanceAccount::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('system_key', 'cash:'.$w['branch']->id)->sole();

    expect($entries['marketplace']->amountCents())->toBe(7000)
        ->and($entries['cash']->amountCents())->toBe(3000)->and($entries['cash']->status)->toBe('settled')
        ->and(app(FinanceLedger::class)->balance($cash))->toBe(3000);
});

it('reentrega do mesmo status não duplica e cancelamento desfaz', function () {
    $w = f2bWorld();
    $order = f2bOrder($w);
    $order->update(['status' => 'preparing']);
    $order->update(['status' => 'delivered']);
    app(PaymentReceivableService::class)->postOrder($order->fresh());

    expect(f2bDaily($w['company'])->sole()->amountCents())->toBe(10000);

    $order->update(['status' => 'cancelled']);

    expect(f2bDaily($w['company'])->sole()->status)->toBe('cancelled');
});

it('pedido de chat nunca passa pelo gancho de marketplace', function () {
    $w = f2bWorld();
    f2bOrder($w, ['channel' => 'chat', 'status' => 'preparing']);

    expect(f2bDaily($w['company']))->toHaveCount(0);
});

it('empresa sem o módulo não lança marketplace', function () {
    $w = f2bWorld([], false);
    f2bOrder($w, ['status' => 'preparing']);

    expect(FinanceEntry::withoutGlobalScopes()->count())->toBe(0);
});

function f2bAudit(array $w, string $action, array $attributes = []): PdvAuditLog
{
    return PdvAuditLog::withoutGlobalScopes()->create(array_merge([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'pdv_cash_session_id' => null,
        'action' => $action, 'amount' => 100.00, 'reason' => 'Levar ao banco',
    ], $attributes));
}

it('sangria move do caixa para o cofre e suprimento volta, sem entrar no DRE', function () {
    $w = f2bWorld();
    f2bAudit($w, 'cash_withdrawal', ['amount' => 250.00]);
    f2bAudit($w, 'cash_supply', ['amount' => 50.00, 'reason' => 'Troco']);

    $cash = FinanceAccount::withoutGlobalScopes()->where('system_key', 'cash:'.$w['branch']->id)->sole();
    $safe = FinanceAccount::withoutGlobalScopes()->where('system_key', 'safe:'.$w['branch']->id)->sole();

    expect(FinanceTransfer::withoutGlobalScopes()->count())->toBe(2)
        ->and(app(FinanceLedger::class)->balance($safe))->toBe(20000)
        ->and(app(FinanceLedger::class)->balance($cash))->toBe(-20000)
        ->and(FinanceEntry::withoutGlobalScopes()->count())->toBe(0);
});

it('fechamento com falta gera quebra de caixa baixada; sobra gera entrada; zero não gera nada', function () {
    $w = f2bWorld();
    $user = \App\Models\User::factory()->create();
    $session = fn () => \App\Models\PdvCashSession::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'user_id' => $user->id, 'opening_amount' => 100])->id;
    f2bAudit($w, 'cash_closed', ['pdv_cash_session_id' => $session(), 'metadata' => ['difference' => -12.50]]);
    f2bAudit($w, 'cash_closed', ['pdv_cash_session_id' => $session(), 'metadata' => ['difference' => 3.00]]);
    f2bAudit($w, 'cash_closed', ['pdv_cash_session_id' => $session(), 'metadata' => ['difference' => 0]]);

    $entries = FinanceEntry::withoutGlobalScopes()->where('source_type', 'cash_difference')->orderBy('id')->get();
    $cash = FinanceAccount::withoutGlobalScopes()->where('system_key', 'cash:'.$w['branch']->id)->sole();

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->direction)->toBe('out')->and($entries[0]->category->system_key)->toBe('admin.cash_shortage')->and($entries[0]->status)->toBe('settled')
        ->and($entries[1]->direction)->toBe('in')
        ->and(app(FinanceLedger::class)->balance($cash))->toBe(-1250 + 300);
});

it('caixa sem o módulo financeiro segue igual', function () {
    $w = f2bWorld([], false);
    f2bAudit($w, 'cash_withdrawal');

    expect(FinanceTransfer::withoutGlobalScopes()->count())->toBe(0);
});

function f2bAdmin(array $w): \App\Models\User
{
    test()->seed(\Database\Seeders\PermissionSeeder::class);
    $admin = \App\Models\User::factory()->create();
    $admin->companies()->attach($w['company']->id, ['role' => 'company_admin']);
    \App\Services\Company\UserPermissionService::assignRolePermissions($admin, $w['company'], 'company_admin');

    return $admin;
}

it('tela de taxas salva regra de maquininha e a venda seguinte usa a taxa', function () {
    $w = f2bWorld();
    $this->actingAs(f2bAdmin($w));
    $account = app(\App\Services\Finance\FinanceSetupService::class)->acquirerAccount($w['company'], 'stone');

    \Livewire\Livewire::test(\App\Livewire\Admin\Finance\Settings::class)
        ->set('rule_account_id', (string) $account->id)->set('rule_method', 'credit')->set('rule_brand', 'Visa')
        ->set('rule_fee_rate', '3,19')->set('rule_fee_fixed', '0,10')->set('rule_settlement_days', '30')
        ->call('saveRule')->assertHasNoErrors();

    $rule = \App\Models\AcquirerFeeRule::withoutGlobalScopes()->sole();
    expect($rule->brand)->toBe('visa')->and((float) $rule->fee_rate)->toBe(3.19)->and((float) $rule->fee_fixed)->toBe(0.10)
        ->and($rule->company_id)->toBe($w['company']->id);
});

it('tela de taxas recusa maquininha de outra empresa e percentual fora de 0 a 100', function () {
    $a = f2bWorld();
    $b = f2bWorld();
    $foreign = app(\App\Services\Finance\FinanceSetupService::class)->acquirerAccount($b['company'], 'cielo');
    app()->instance('current.company', $a['company']);
    $this->actingAs(f2bAdmin($a));

    \Livewire\Livewire::test(\App\Livewire\Admin\Finance\Settings::class)
        ->set('rule_account_id', (string) $foreign->id)->set('rule_fee_rate', '2')
        ->call('saveRule')->assertHasErrors('rule_account_id');

    $own = app(\App\Services\Finance\FinanceSetupService::class)->acquirerAccount($a['company'], 'stone');
    \Livewire\Livewire::test(\App\Livewire\Admin\Finance\Settings::class)
        ->set('rule_account_id', (string) $own->id)->set('rule_fee_rate', '150')
        ->call('saveRule')->assertHasErrors('rule_fee_rate');

    expect(\App\Models\AcquirerFeeRule::withoutGlobalScopes()->count())->toBe(0);
});

it('tela de taxas salva os termos do marketplace na empresa', function () {
    $w = f2bWorld();
    $this->actingAs(f2bAdmin($w));

    \Livewire\Livewire::test(\App\Livewire\Admin\Finance\Settings::class)
        ->set('marketplaces.ifood.commission_pct', '12,5')->set('marketplaces.ifood.payout_weekday', '3')
        ->call('saveMarketplaces')->assertHasNoErrors();

    $terms = $w['company']->fresh()->financeSetting('marketplaces.ifood');
    expect($terms['commission_pct'])->toBe(12.5)->and($terms['payout_weekday'])->toBe(3);
});

it('gerente de filial não abre a tela de taxas', function () {
    $w = f2bWorld();
    $this->seed(\Database\Seeders\PermissionSeeder::class);
    $manager = \App\Models\User::factory()->create();
    $manager->companies()->attach($w['company']->id, ['role' => 'branch_manager', 'branch_id' => $w['branch']->id]);
    \App\Services\Company\UserPermissionService::assignRolePermissions($manager, $w['company'], 'branch_manager');
    $this->actingAs($manager);

    \Livewire\Livewire::test(\App\Livewire\Admin\Finance\Settings::class)->assertForbidden();
});

it('painel avisa quando há recebível sem taxa cadastrada', function () {
    $w = f2bWorld();
    $this->actingAs(f2bAdmin($w));
    f2bOrder($w, ['status' => 'preparing']);

    \Livewire\Livewire::test(\App\Livewire\Admin\Finance\Dashboard::class)
        ->assertSee('sem taxa cadastrada')->assertSee('Cadastrar taxas e repasses');
});

it('mostra a opção de recebimento mensal e valida tarifa e percentual no campo correto', function () {
    $w = f2bWorld();
    app(\App\Services\Finance\FinanceSetupService::class)->acquirerAccount($w['company'], 'stone');
    \Livewire\Livewire::actingAs(f2bAdmin($w))->test(\App\Livewire\Admin\Finance\Settings::class)
        ->call('openRuleCreate')->set('rule_installments_to', '3')->assertSee('Recebo uma parcela por mês')
        ->set('rule_method', 'debit')->assertDontSee('Recebo uma parcela por mês')
        ->set('rule_fee_rate', '2')->set('rule_fee_fixed', '-1.50')->call('saveRule')->assertHasErrors('rule_fee_fixed')
        ->set('marketplaces.ifood.payment_fee_pct', '150')->call('saveMarketplaces')->assertHasErrors('marketplaces.ifood.payment_fee_pct');
});
