<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\TaxProfile;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Finance\FinanceSetupService;
use App\Services\Finance\Tax\SimplesEstimator;
use App\Services\Finance\Tax\TaxEstimationService;
use App\Services\Finance\Tax\TaxRevenueService;
use App\Services\Finance\Tax\TaxTableRepository;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function relWorld(array $branchCnpjs = [null]): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => []]);
    $company = Company::create([
        'name' => 'Rel '.uniqid(), 'slug' => 'rel-'.uniqid(), 'order_prefix' => 'RL', 'owner_cpf_cnpj' => '12.345.678/0001-90',
        'active' => true, 'plan' => 'pro', 'finance_module_enabled' => true,
    ]);
    $branches = array_map(fn ($cnpj) => Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Filial '.uniqid(), 'cnpj' => $cnpj, 'active' => true]), $branchCnpjs);
    app()->instance('current.company', $company);
    app(FinanceSetupService::class)->ensure($company);

    return [$company, $branches, app(TaxEstimationService::class)];
}

function relOrder(Company $company, Branch $branch, int $cents, string $date): Order
{
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'subtotal' => $cents / 100, 'total' => $cents / 100, 'delivery_fee' => 0,
        'discount' => 0, 'fee' => 0, 'net_value' => 0, 'status' => 'delivered', 'payment_method' => 'cash', 'order_type' => 'pickup',
        'channel' => 'chat', 'order_number' => 'RL-'.random_int(100000, 999999),
    ]);
    DB::table('orders')->where('id', $order->id)->update(['created_at' => $date.' 12:00:00']);

    return $order->refresh();
}

function relUser(Company $company): User
{
    Cache::flush();
    test()->seed(PermissionSeeder::class);
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($user, $company, 'company_admin');

    return $user;
}

// Correções de liberação do financeiro (docs/financeiro-plano-liberacao.md B1, B2, B4, B5 e B7).

dataset('simples vigencias', [
    '2026' => ['2026-06-01', 'simples-I@2026-01-01', 19.00],
    '2027' => ['2027-01-01', 'simples-I@2027-01-01', 18.90],
    '2028' => ['2028-12-01', 'simples-I@2027-01-01', 18.90],
    '2029' => ['2029-01-01', 'simples-I@2029-01-01', 19.00],
    '2030' => ['2030-07-01', 'simples-I@2030-01-01', 19.00],
    '2031' => ['2031-07-01', 'simples-I@2031-01-01', 19.00],
    '2032' => ['2032-07-01', 'simples-I@2032-01-01', 19.00],
    '2033' => ['2033-01-01', 'simples-I@2033-01-01', 19.00],
    '2040' => ['2040-01-01', 'simples-I@2033-01-01', 19.00],
]);

it('B1: cada competência acha a tabela do Anexo I da sua vigência e a repartição soma 100% em todas as faixas', function (string $month, string $version, float $lastNominal) {
    $table = app(TaxTableRepository::class)->find('simples', 'I', Carbon::parse($month));

    expect($table)->not->toBeNull()
        ->and(app(TaxTableRepository::class)->version($table))->toBe($version)
        ->and($table->brackets)->toHaveCount(6)
        ->and((float) $table->brackets[5]['nominal'])->toBe($lastNominal);

    foreach ($table->brackets as $bracket) {
        expect(round(array_sum($bracket['shares']), 2))->toBe(100.0);
    }
})->with('simples vigencias');

it('B1: repartição do Anexo I conferida com a LC 214/2025 (2027, 2029 e 2033)', function () {
    $repo = app(TaxTableRepository::class);
    $shares = fn (string $month, int $bracket) => $repo->find('simples', 'I', Carbon::parse($month))->brackets[$bracket - 1]['shares'];

    expect($shares('2027-03-01', 1))->toEqual(['irpj' => 5.5, 'csll' => 3.5, 'cbs' => 15.33, 'ibs' => 0.17, 'cpp' => 41.5, 'icms' => 34.0])
        ->and($shares('2027-03-01', 6))->toEqual(['irpj' => 13.58, 'csll' => 10.06, 'cbs' => 34.02, 'cpp' => 42.34])
        ->and($shares('2029-03-01', 3))->toEqual(['irpj' => 5.5, 'csll' => 3.5, 'cbs' => 15.5, 'cpp' => 42.0, 'icms' => 30.15, 'ibs' => 3.35])
        ->and($shares('2032-03-01', 2)['icms'])->toBe(20.4)
        ->and($shares('2033-03-01', 4))->toEqual(['irpj' => 5.5, 'csll' => 3.5, 'cbs' => 15.5, 'cpp' => 42.0, 'ibs' => 33.5])
        ->and($shares('2033-03-01', 6))->toEqual(['irpj' => 13.5, 'csll' => 10.0, 'cbs' => 34.4, 'cpp' => 42.1]);
});

it('B1: DAS de 2033 não tem ICMS e o IBS aparece no detalhe', function () {
    $r = app(SimplesEstimator::class)->estimate(Carbon::parse('2033-03-01'), 20000000, 2000000);

    expect($r['breakdown'])->toHaveKeys(['cbs', 'ibs'])->and($r['breakdown'])->not->toHaveKey('icms')
        ->and(array_sum($r['breakdown']))->toBe($r['estimated']);
});

it('B1: migration de correção fecha a vigência de 2027 em 12/2028 e é idempotente', function () {
    DB::table('tax_tables')->where('valid_from', '>=', '2029-01-01')->where('regime', 'simples')->delete();
    DB::table('tax_tables')->where(['regime' => 'simples', 'annex' => 'I', 'valid_from' => '2027-01-01'])->update(['valid_to' => null]);

    $migration = require base_path('database/migrations/2026_12_24_000001_fix_finance_tax_tables_2027_and_monophasic_ncm.php');
    $migration->up();
    $migration->up();

    expect(DB::table('tax_tables')->where(['regime' => 'simples', 'annex' => 'I', 'valid_from' => '2027-01-01'])->value('valid_to'))->toStartWith('2028-12-31')
        ->and(DB::table('tax_tables')->where('regime', 'simples')->where('valid_from', '>=', '2029-01-01')->count())->toBe(5);
});

it('B2: NCM monofásico são códigos de 8 dígitos e a migration troca os prefixos largos do seed antigo', function () {
    DB::table('tax_monophasic_ncm')->insert([
        ['ncm_prefix' => '2202', 'description' => 'antigo', 'created_at' => now(), 'updated_at' => now()],
        ['ncm_prefix' => '2201', 'description' => 'antigo', 'created_at' => now(), 'updated_at' => now()],
    ]);

    (require base_path('database/migrations/2026_12_24_000001_fix_finance_tax_tables_2027_and_monophasic_ncm.php'))->up();

    $prefixes = DB::table('tax_monophasic_ncm')->pluck('ncm_prefix')->all();
    expect($prefixes)->toContain('22030000', '22021000', '22029100', '22011000')->not->toContain('2202', '2201', '2203');
});

function relMonoWorld(array $settings, string $ncm, string $date = '2026-11-10'): array
{
    [$company, [$branch], $service] = relWorld();
    $company->update(['finance_settings' => $settings]);
    $category = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Bebidas', 'sort_order' => 1, 'active' => true]);
    $product = Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Bebida', 'price' => 10, 'active' => true, 'sort_order' => 1, 'fiscal_data' => ['icms_situation' => '102', 'ncm' => $ncm]]);
    $order = relOrder($company, $branch, 10000, $date);
    OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => 'Bebida', 'unit_price' => 100, 'quantity' => 1, 'subtotal' => 100]);

    return [$company, $service->ensureProfiles($company)->first(), $service];
}

it('B2: NCM de suco (2202.99.00) nunca segrega, nem com a opção ligada; cerveja (2203.00.00) segrega só com a opção', function () {
    [$company, $profile] = relMonoWorld(['tax' => ['segregate_monophasic' => true]], '22029900');
    expect(app(TaxRevenueService::class)->monthFromOrders($company, $profile, Carbon::parse('2026-11-01'))['monophasic'])->toBe(0);

    [$company, $profile] = relMonoWorld(['tax' => ['segregate_monophasic' => true]], '2203.00.00');
    expect(app(TaxRevenueService::class)->monthFromOrders($company, $profile, Carbon::parse('2026-11-01'))['monophasic'])->toBe(10000);

    [$company, $profile] = relMonoWorld([], '2203.00.00');
    expect(app(TaxRevenueService::class)->monthFromOrders($company, $profile, Carbon::parse('2026-11-01'))['monophasic'])->toBe(0);
});

it('B2: a partir de 01/2027 não segrega monofásico mesmo com a opção ligada', function () {
    [$company, $profile] = relMonoWorld(['tax' => ['segregate_monophasic' => true]], '22030000', '2027-02-10');

    expect(app(TaxRevenueService::class)->monthFromOrders($company, $profile, Carbon::parse('2027-02-01'))['monophasic'])->toBe(0);
});

it('B2: com receita monofásica segregada a estimativa avisa para confirmar com o contador', function () {
    [$company, $profile, $service] = relMonoWorld(['tax' => ['segregate_monophasic' => true]], '22030000');

    $e = $service->estimate($company, $profile, Carbon::parse('2026-11-01'));

    expect((float) $e->revenue_monophasic)->toBe(100.0)->and(implode(' ', $e->warnings))->toContain('varejista');
});

it('B5: início de atividade — regra antiga até 12/2026, 1ª faixa no 1º e 2º mês e anualização do 3º ao 13º a partir de 01/2027', function () {
    [$company, [$branch], $service] = relWorld();
    $profile = $service->ensureProfiles($company)->first();
    $revenue = app(TaxRevenueService::class);

    // Regra antiga: abriu em 11/2026, sem 1ª faixa forçada.
    $profile->update(['opening_month' => '2026-11-01']);
    relOrder($company, $branch, 20000000, '2026-11-10'); // R$ 200 mil no 1º mês → RBT12 2,4 mi (4ª faixa)
    $old = $revenue->rbt12($company, $profile->fresh(), Carbon::parse('2026-11-01'), 20000000);
    $estOld = $service->estimate($company, $profile->fresh(), Carbon::parse('2026-11-01'));
    expect($old['first_bracket'])->toBeFalse()->and((int) $estOld->bracket)->toBe(5);

    // Nova regra: abriu em 01/2027.
    $profile->update(['opening_month' => '2027-01-01']);
    relOrder($company, $branch, 20000000, '2027-01-10');
    relOrder($company, $branch, 20000000, '2027-02-10');
    relOrder($company, $branch, 20000000, '2027-03-10');

    $jan = $service->estimate($company, $profile->fresh(), Carbon::parse('2027-01-01'));
    $feb = $service->estimate($company, $profile->fresh(), Carbon::parse('2027-02-01'));
    $mar = $service->estimate($company, $profile->fresh(), Carbon::parse('2027-03-01'));

    expect((int) $jan->bracket)->toBe(1)->and((float) $jan->effective_rate)->toBe(0.04)->and(implode(' ', $jan->warnings))->toContain('1ª faixa')
        ->and((int) $feb->bracket)->toBe(1)->and((float) $feb->effective_rate)->toBe(0.04)
        ->and((int) $mar->bracket)->toBeGreaterThan(1) // anualizado: R$ 200 mil/mês × 12 = R$ 2,4 mi
        ->and((float) $mar->rbt12)->toBe(2400000.0);

    // Janeiro tem 4% sobre R$ 200 mil = R$ 8 mil, e não a alíquota efetiva de uma receita anualizada de R$ 2,4 mi.
    expect((float) $jan->estimated_amount)->toBe(8000.0);
});

it('B5: do 14º mês de atividade em diante usa o RBT12 normal', function () {
    [$company, , $service] = relWorld();
    $profile = $service->ensureProfiles($company)->first();
    $profile->update(['opening_month' => '2027-01-01']);

    $r = app(TaxRevenueService::class)->rbt12($company, $profile->fresh(), Carbon::parse('2028-03-01'), 0);

    expect($r['first_bracket'])->toBeFalse()->and($r['months'])->toBe(12);
});

it('B7: CBS e IBS por fora do DAS saem da estimativa a partir de 2027 e o aviso fica registrado', function () {
    $s = app(SimplesEstimator::class);
    $inside = $s->estimate(Carbon::parse('2027-03-01'), 20000000, 1000000);
    $outside = $s->estimate(Carbon::parse('2027-03-01'), 20000000, 1000000, ibsCbsOutside: true);

    expect($outside['estimated'])->toBe((int) round($inside['estimated'] * (1 - 0.1550)))
        ->and($outside['breakdown'])->not->toHaveKeys(['cbs', 'ibs'])
        ->and(array_sum($outside['breakdown']))->toBe($outside['estimated'])
        ->and(implode(' ', $outside['warnings']))->toContain('por fora do DAS')
        ->and($inside['warnings'])->not->toContain('CBS e IBS recolhidos por fora do DAS (regime regular): o valor estimado não os inclui e a apuração deles é do contador.');
});

it('B7: o perfil com a opção por fora só muda a estimativa de 2027 em diante', function () {
    [$company, [$branch], $service] = relWorld();
    $profile = $service->ensureProfiles($company)->first();
    foreach (['2026-12-10', '2027-03-10'] as $date) {
        relOrder($company, $branch, 1000000, $date);
    }
    foreach (range(1, 12) as $i) {
        DB::table('tax_revenue_history')->insert(['company_id' => $company->id, 'cnpj_root' => $profile->cnpj_root, 'month' => Carbon::parse('2027-03-01')->subMonths($i)->toDateString(), 'amount' => 20000, 'created_at' => now(), 'updated_at' => now()]);
    }

    $dec = $service->estimate($company, $profile->fresh(), Carbon::parse('2026-12-01'))->estimated_amount;
    $mar = $service->estimate($company, $profile->fresh(), Carbon::parse('2027-03-01'))->estimated_amount;

    $profile->update(['ibs_cbs_mode' => ['regular' => true, 'from' => '2027-01']]);

    expect((float) $service->estimate($company, $profile->fresh(), Carbon::parse('2026-12-01'))->estimated_amount)->toBe((float) $dec)
        ->and((float) $service->estimate($company, $profile->fresh(), Carbon::parse('2027-03-01'))->estimated_amount)->toBeLessThan((float) $mar);
});

it('B7 e B2: a tela salva a opção por fora do DAS e a segregação de monofásico', function () {
    [$company] = relWorld();
    app()->instance('current.company', $company);
    $this->actingAs(relUser($company));

    $component = Livewire\Livewire::test(App\Livewire\Admin\Finance\Taxes::class);
    $profile = TaxProfile::withoutGlobalScopes()->where('company_id', $company->id)->sole();

    $component->set("profiles.{$profile->id}.ibs_outside", true)->call('saveProfile', $profile->id)->assertHasNoErrors()
        ->set('segregateMonophasic', true)->call('saveOptions')->assertHasNoErrors();

    expect($profile->fresh()->ibs_cbs_mode)->toBe(['regular' => true, 'from' => '2027-01'])
        ->and($company->fresh()->financeSetting('tax.segregate_monophasic'))->toBeTrue();

    $component->set("profiles.{$profile->id}.ibs_outside", false)->call('saveProfile', $profile->id);
    expect($profile->fresh()->ibs_cbs_mode)->toBeNull();
});

it('B4: Presumido a partir de 2027 não gera título de imposto e a tela mostra o aviso', function () {
    [$company, [$branch], $service] = relWorld();
    $profile = $service->ensureProfiles($company)->first();
    $profile->update(['regime' => 'presumido']);
    relOrder($company, $branch, 10000000, '2027-02-10');

    $e = $service->estimate($company, $profile->fresh(), Carbon::parse('2027-02-01'), provision: true);

    expect((float) $e->estimated_amount)->toBe(0.0)
        ->and(FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'tax_estimate')->count())->toBe(0);

    Carbon::setTestNow('2027-02-15');
    app()->instance('current.company', $company);
    $this->actingAs(relUser($company));
    Livewire\Livewire::test(App\Livewire\Admin\Finance\Taxes::class)->assertSee('não são estimados a partir de 01/2027');
    Carbon::setTestNow();
});
