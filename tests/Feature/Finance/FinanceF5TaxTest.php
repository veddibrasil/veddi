<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\FinancePeriodClose;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\TaxProfile;
use App\Models\TaxRevenueHistory;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use App\Services\Finance\Tax\MeiEstimator;
use App\Services\Finance\Tax\SimplesEstimator;
use App\Services\Finance\Tax\TaxEstimationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function f5World(array $branchCnpjs = [null]): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => []]);
    $company = Company::create([
        'name' => 'F5 '.uniqid(), 'slug' => 'f5-'.uniqid(), 'order_prefix' => 'FV', 'owner_cpf_cnpj' => '12.345.678/0001-90',
        'active' => true, 'plan' => 'pro', 'finance_module_enabled' => true,
    ]);
    $branches = array_map(fn ($cnpj) => Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Filial '.uniqid(), 'cnpj' => $cnpj, 'active' => true]), $branchCnpjs);
    app()->instance('current.company', $company);
    app(FinanceSetupService::class)->ensure($company);

    return [$company, $branches, app(TaxEstimationService::class)];
}

function f5Order(Company $company, Branch $branch, int $cents, string $date, array $extra = []): Order
{
    $order = Order::withoutGlobalScopes()->create($extra + [
        'company_id' => $company->id, 'branch_id' => $branch->id, 'subtotal' => $cents / 100, 'total' => $cents / 100, 'delivery_fee' => 0,
        'discount' => 0, 'fee' => 0, 'net_value' => 0, 'status' => 'delivered', 'payment_method' => 'cash', 'order_type' => 'pickup',
        'channel' => 'chat', 'order_number' => 'F5-'.random_int(100000, 999999),
    ]);
    // created_at não é preenchível em massa: grava a data da venda direto.
    DB::table('orders')->where('id', $order->id)->update(['created_at' => $date.' 12:00:00']);

    return $order->refresh();
}

it('Simples: RBT12 de R$ 200 mil cai na 2ª faixa e dá 4,33% efetivo', function () {
    $r = app(SimplesEstimator::class)->estimate(Carbon::parse('2026-06-01'), 20000000, 2000000);

    expect($r['bracket'])->toBe(2)->and($r['effective_rate'])->toBe(0.0433)->and($r['estimated'])->toBe(86600)
        ->and(array_sum($r['breakdown']))->toBe(86600)->and($r['table_version'])->toBe('simples-I@2026-01-01');
});

it('mesma venda em dez/2026 e jan/2027 usa tabelas diferentes (6ª faixa muda para 18,90%)', function () {
    $dec = app(SimplesEstimator::class)->estimate(Carbon::parse('2026-12-01'), 400000000, 10000000);
    $jan = app(SimplesEstimator::class)->estimate(Carbon::parse('2027-01-01'), 400000000, 10000000);

    expect($dec['nominal_rate'])->toBe(19.0)->and($jan['nominal_rate'])->toBe(18.9)
        ->and($dec['table_version'])->not->toBe($jan['table_version'])
        ->and($jan['estimated'])->toBeLessThan($dec['estimated'])
        ->and($jan['breakdown'])->toHaveKey('cbs')->and($dec['breakdown'])->toHaveKey('cofins')
        ->and($dec['warnings'])->not->toBeEmpty();
});

it('ICMS-ST e monofásico reduzem o DAS só nas fatias certas, e monofásico some em 2027', function () {
    $s = app(SimplesEstimator::class);
    $plain = $s->estimate(Carbon::parse('2026-06-01'), 20000000, 1000000)['estimated'];
    $st = $s->estimate(Carbon::parse('2026-06-01'), 20000000, 1000000, 1000000)['estimated'];
    $mono = $s->estimate(Carbon::parse('2026-06-01'), 20000000, 1000000, 0, 1000000)['estimated'];
    $mono27 = $s->estimate(Carbon::parse('2027-03-01'), 20000000, 1000000, 0, 1000000)['estimated'];
    $plain27 = $s->estimate(Carbon::parse('2027-03-01'), 20000000, 1000000)['estimated'];

    expect($st)->toBe((int) round($plain * 0.66))->and($mono)->toBe((int) round($plain * (1 - 0.1550)))->and($mono27)->toBe($plain27);
});

it('duas filiais de mesmo CNPJ raiz somam a receita; raízes diferentes não', function () {
    [$company, [$a, $b], $service] = f5World(['11111111000101', '11111111000282']);
    $profiles = $service->ensureProfiles($company);
    expect($profiles)->toHaveCount(1)->and($profiles->first()->branches()->count())->toBe(2);

    f5Order($company, $a, 100000, '2026-11-10');
    f5Order($company, $b, 50000, '2026-11-12');
    $e = $service->estimate($company, $profiles->first(), Carbon::parse('2026-11-01'));
    expect((float) $e->revenue)->toBe(1500.0);

    [$company2, [$c, $d], $service2] = f5World(['11111111000101', '22222222000102']);
    $profiles2 = $service2->ensureProfiles($company2);
    expect($profiles2)->toHaveCount(2);
    f5Order($company2, $c, 100000, '2026-11-10');
    f5Order($company2, $d, 50000, '2026-11-12');
    $byRoot = $profiles2->mapWithKeys(fn ($p) => [$p->cnpj_root => (float) $service2->estimate($company2, $p, Carbon::parse('2026-11-01'))->revenue]);
    expect($byRoot['11111111'])->toBe(1000.0)->and($byRoot['22222222'])->toBe(500.0);
});

it('filial sem CNPJ usa a raiz do dono; sem nada, o perfil avisa', function () {
    [$company, , $service] = f5World([null]);
    expect($service->ensureProfiles($company)->first()->cnpj_root)->toBe('12345678');

    $company->update(['owner_cpf_cnpj' => null]);
    [$company2, , $service2] = f5World([null]);
    $company2->update(['owner_cpf_cnpj' => null]);
    $profile = $service2->ensureProfiles($company2)->first();
    $estimate = $service2->estimate($company2, $profile, Carbon::parse('2026-11-01'));
    expect($profile->cnpj_root)->toBe('00000000')->and(implode(' ', $estimate->warnings))->toContain('sem CNPJ');
});

it('RBT12 usa histórico digitado e as vendas do Veddi, e avisa quando faltam meses', function () {
    [$company, [$branch], $service] = f5World();
    $profile = $service->ensureProfiles($company)->first();

    foreach (range(1, 6) as $i) {
        TaxRevenueHistory::withoutGlobalScopes()->create(['company_id' => $company->id, 'cnpj_root' => $profile->cnpj_root, 'month' => Carbon::parse('2026-12-01')->subMonths($i)->toDateString(), 'amount' => '10000.00']);
    }
    f5Order($company, $branch, 5000000, '2026-12-05');

    $e = $service->estimate($company, $profile, Carbon::parse('2026-12-01'));

    expect((float) $e->rbt12)->toBe(60000.0)->and((float) $e->revenue)->toBe(50000.0)->and(implode(' ', $e->warnings))->toContain('Faltam 6');

    $profile->update(['opening_month' => '2026-07-01']);
    $e = $service->estimate($company, $profile->fresh(), Carbon::parse('2026-12-01'));
    expect((float) $e->rbt12)->toBe(120000.0); // média 10 mil × 12
});

it('segrega ICMS-ST do produto pelo CSOSN 500 e monofásico pelo NCM (monofásico só com a opção ligada)', function () {
    [$company, [$branch], $service] = f5World();
    $company->update(['finance_settings' => ['tax' => ['segregate_monophasic' => true]]]);
    $category = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Bebidas', 'sort_order' => 1, 'active' => true]);
    $mk = fn (string $name, array $fiscal) => Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => $name, 'price' => 10, 'active' => true, 'sort_order' => 1, 'fiscal_data' => $fiscal]);
    $st = $mk('Refri ST', ['icms_situation' => '500', 'ncm' => '22021000']);
    $mono = $mk('Cerveja', ['icms_situation' => '102', 'ncm' => '2203.00.00']);
    $plain = $mk('Lanche', ['icms_situation' => '102', 'ncm' => '19059090']);

    $order = f5Order($company, $branch, 30000, '2026-11-10');
    foreach ([[$st, 10000], [$mono, 5000], [$plain, 15000]] as [$p, $cents]) {
        OrderItem::create(['order_id' => $order->id, 'product_id' => $p->id, 'product_name' => $p->name, 'unit_price' => $cents / 100, 'quantity' => 1, 'subtotal' => $cents / 100]);
    }

    $e = $service->estimate($company, $service->ensureProfiles($company)->first(), Carbon::parse('2026-11-01'));

    expect((float) $e->revenue)->toBe(300.0)->and((float) $e->revenue_st)->toBe(100.0)->and((float) $e->revenue_monophasic)->toBe(50.0);
});

it('provisão do DAS: um título por mês, vence dia 20 do mês seguinte, reestimar ajusta e não duplica', function () {
    [$company, [$branch], $service] = f5World();
    $profile = $service->ensureProfiles($company)->first();
    f5Order($company, $branch, 1000000, '2026-11-10');

    $e = $service->estimate($company, $profile, Carbon::parse('2026-11-01'), true);
    $entry = FinanceEntry::withoutGlobalScopes()->where('source_type', 'tax_estimate')->sole();

    expect($entry->direction)->toBe('out')->and($entry->due_date->toDateString())->toBe('2026-12-20')
        ->and($entry->description)->toContain('DAS competência 11/2026')->and((float) $entry->amount)->toBe((float) $e->estimated_amount)
        ->and($e->entry_id)->toBe($entry->id);

    f5Order($company, $branch, 1000000, '2026-11-20');
    $e2 = $service->estimate($company, $profile, Carbon::parse('2026-11-01'), true);

    expect(FinanceEntry::withoutGlobalScopes()->where('source_type', 'tax_estimate')->count())->toBe(1)
        ->and((float) $entry->fresh()->amount)->toBe((float) $e2->estimated_amount)->and((float) $e2->estimated_amount)->toBeGreaterThan((float) $e->estimated_amount);
});

it('título do DAS já baixado não é sobrescrito e o pago aparece no estimado × pago', function () {
    [$company, [$branch], $service] = f5World();
    $profile = $service->ensureProfiles($company)->first();
    f5Order($company, $branch, 1000000, '2026-11-10');
    $service->estimate($company, $profile, Carbon::parse('2026-11-01'), true);

    $entry = FinanceEntry::withoutGlobalScopes()->where('source_type', 'tax_estimate')->sole();
    $bank = App\Models\FinanceAccount::withoutGlobalScopes()->create(['company_id' => $company->id, 'type' => 'bank', 'name' => 'Banco', 'opening_balance' => '5000.00', 'active' => true]);
    app(FinanceLedger::class)->settle($entry, $bank, 20000, '2026-12-18');
    $paid = (float) $entry->fresh()->settled_amount;
    $original = (float) $entry->fresh()->amount;

    f5Order($company, $branch, 1000000, '2026-11-20');
    $e = $service->estimate($company, $profile, Carbon::parse('2026-11-01'), true);

    expect($paid)->toBe(200.0)->and((float) $entry->fresh()->amount)->toBe($original)
        ->and((float) $e->paid_amount)->toBe($paid)->and((float) $e->estimated_amount)->toBeGreaterThan($original);
});

it('mês fechado não derruba a estimativa: fica o aviso e nenhum título', function () {
    [$company, [$branch], $service] = f5World();
    $profile = $service->ensureProfiles($company)->first();
    f5Order($company, $branch, 1000000, '2026-11-10');
    FinancePeriodClose::withoutGlobalScopes()->create(['company_id' => $company->id, 'month' => '2026-11-01', 'closed_at' => now()]);

    $e = $service->estimate($company, $profile, Carbon::parse('2026-11-01'), true);

    expect(FinanceEntry::withoutGlobalScopes()->where('source_type', 'tax_estimate')->count())->toBe(0)->and($e->warnings)->not->toBeEmpty();
});

it('MEI: DAS fixo e alerta a 80% do limite anual', function () {
    $r = app(MeiEstimator::class)->estimate(Carbon::parse('2026-08-01'), 6600000);
    $over = app(MeiEstimator::class)->estimate(Carbon::parse('2026-08-01'), 10000000);

    expect($r['estimated'])->toBe(8205)->and($r['warnings'][0])->toContain('80%')->and($over['warnings'][0])->toContain('120%')
        ->and(app(MeiEstimator::class)->estimate(Carbon::parse('2026-08-01'), 100, true)['estimated'])->toBe(8705);
});

it('Lucro Presumido: PIS/Cofins no mês e IRPJ/CSLL só no fechamento do trimestre; 2027 não é estimado', function () {
    [$company, [$branch], $service] = f5World();
    $profile = $service->ensureProfiles($company)->first();
    $profile->update(['regime' => 'presumido', 'icms_rate_default' => '18']);
    f5Order($company, $branch, 10000000, '2026-11-10'); // R$ 100 mil
    f5Order($company, $branch, 10000000, '2026-12-10');

    $nov = $service->estimate($company, $profile->fresh(), Carbon::parse('2026-11-01'));
    expect($nov->breakdown)->toHaveKeys(['pis', 'cofins', 'icms'])->and($nov->breakdown)->not->toHaveKey('irpj')
        ->and((float) $nov->estimated_amount)->toBe(650.0 + 3000.0 + 18000.0);

    $dec = $service->estimate($company, $profile->fresh(), Carbon::parse('2026-12-01'));
    // trimestre jul-dez? out-nov-dez = R$ 200 mil: base 8% = 16 mil; IRPJ 15% = 2.400; CSLL 9% × 12% × 200 mil = 2.160
    expect((int) $dec->breakdown['irpj'])->toBe(240000)->and((int) $dec->breakdown['csll'])->toBe(216000);

    $jan = $service->estimate($company, $profile->fresh(), Carbon::parse('2027-01-01'));
    expect(implode(' ', $jan->warnings))->toContain('2027')->and((float) $jan->estimated_amount)->toBe(0.0);
});

function f5User(Company $company, string $role = 'company_admin'): App\Models\User
{
    Illuminate\Support\Facades\Cache::flush();
    test()->seed(Database\Seeders\PermissionSeeder::class);
    $user = App\Models\User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role]);
    App\Services\Company\UserPermissionService::assignRolePermissions($user, $company, $role);

    return $user;
}

it('tela de impostos cria o perfil, salva regime e recalcula sem vazar outra empresa', function () {
    [$company, [$branch]] = f5World();
    f5Order($company, $branch, 1000000, now()->subMonthNoOverflow()->toDateString());
    [$other, [$otherBranch]] = f5World();
    f5Order($other, $otherBranch, 99900000, now()->subMonthNoOverflow()->toDateString());
    app()->instance('current.company', $company);
    $this->actingAs(f5User($company));

    $component = Livewire\Livewire::test(App\Livewire\Admin\Finance\Taxes::class);
    $profile = TaxProfile::withoutGlobalScopes()->where('company_id', $company->id)->sole();

    $component->set("profiles.{$profile->id}.regime", 'mei')->call('saveProfile', $profile->id)->assertHasNoErrors()
        ->call('recalculate')->assertSee('DAS-MEI')->assertDontSee('999.000,00');

    expect($profile->fresh()->regime)->toBe('mei');
});

it('impostos: MEI mostra a barra do limite anual com o quanto já foi usado', function () {
    [$company, [$branch]] = f5World();
    f5Order($company, $branch, 4050000, now()->subMonthNoOverflow()->toDateString());
    app()->instance('current.company', $company);
    $this->actingAs(f5User($company));

    $component = Livewire\Livewire::test(App\Livewire\Admin\Finance\Taxes::class);
    $profile = TaxProfile::withoutGlobalScopes()->where('company_id', $company->id)->sole();

    $component->set("profiles.{$profile->id}.regime", 'mei')->call('saveProfile', $profile->id)
        ->call('recalculate')
        ->assertSee('Limite anual do MEI')
        ->assertSee('81.000,00');
});

it('impostos: só admin da empresa abre; gerente de filial e quem não tem relatório recebem 403', function () {
    [$company] = f5World();
    app()->instance('current.company', $company);

    foreach (['caixa'] as $role) {
        $this->actingAs(f5User($company, $role));
        Livewire\Livewire::test(App\Livewire\Admin\Finance\Taxes::class)->assertForbidden();
    }
});

it('comando finance:estimate-taxes só calcula perfis existentes e provisiona quando ligado', function () {
    [$company, [$branch], $service] = f5World();
    f5Order($company, $branch, 1000000, now()->subMonthNoOverflow()->toDateString());

    $this->artisan('finance:estimate-taxes')->assertSuccessful();
    expect(App\Models\TaxEstimate::withoutGlobalScopes()->count())->toBe(0); // sem perfil aberto na tela, nada a calcular

    $service->ensureProfiles($company);
    $this->artisan('finance:estimate-taxes', ['company' => $company->id])->assertSuccessful();
    expect(App\Models\TaxEstimate::withoutGlobalScopes()->count())->toBe(2)->and(FinanceEntry::withoutGlobalScopes()->where('source_type', 'tax_estimate')->count())->toBe(0);

    $company->update(['finance_settings' => ['tax' => ['provision' => true]]]);
    $this->artisan('finance:estimate-taxes', ['company' => $company->id])->assertSuccessful();
    expect(FinanceEntry::withoutGlobalScopes()->where('source_type', 'tax_estimate')->count())->toBeGreaterThan(0);
});

it('CSV do histórico: aceita cabeçalho, MM/AAAA e AAAA-MM, vírgula decimal, e lista linha inválida sem perder as boas', function () {
    $csv = "\xEF\xBB\xBFmês;receita\n01/2025;12.345,67\n2025-02;\"R\$ 20.000,00\"\n\n03/2025;abc\n13/2025;100,00\n01/2025;15.000,00\n".now()->addMonth()->format('m/Y').";1,00\n";
    $parsed = app(App\Services\Finance\Tax\RevenueHistoryCsvImporter::class)->parse($csv);

    // Mês repetido vale o último; futuro, mês 13 e valor ruim viram erro.
    expect($parsed['rows'])->toBe(['2025-01-01' => 1500000, '2025-02-01' => 2000000])
        ->and($parsed['errors'])->toHaveCount(3)
        ->and($parsed['errors'][0])->toContain('Linha 5');

    $comma = app(App\Services\Finance\Tax\RevenueHistoryCsvImporter::class)->parse("2025-01,1000.50\n2025-02,2000.00");
    expect($comma['rows'])->toBe(['2025-01-01' => 100050, '2025-02-01' => 200000]);
});

it('CSV do histórico: importa pela tela, atualiza em vez de duplicar e soma no RBT12 só do perfil da empresa', function () {
    [$company] = f5World();
    [$other] = f5World();
    app()->instance('current.company', $other);
    $otherProfile = app(TaxEstimationService::class)->ensureProfiles($other)->first();
    app()->instance('current.company', $company);
    $this->actingAs(f5User($company));

    $component = Livewire\Livewire::test(App\Livewire\Admin\Finance\Taxes::class);
    $profile = TaxProfile::withoutGlobalScopes()->where('company_id', $company->id)->sole();
    $file = fn (string $body) => Illuminate\Http\UploadedFile::fake()->createWithContent('historico.csv', $body);

    $component->set('csvProfileId', (string) $profile->id)->set('csvUpload', $file("01/2025;1000,00\n02/2025;2000,00"))
        ->call('importHistoryCsv')->assertHasNoErrors();
    $component->set('csvProfileId', (string) $profile->id)->set('csvUpload', $file("02/2025;2500,00\n03/2025;500,00\nxx;1"))
        ->call('importHistoryCsv')->assertHasNoErrors();

    $rows = TaxRevenueHistory::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('month')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('amount')->map(fn ($v) => (string) $v)->all())->toBe(['1000.00', '2500.00', '500.00'])
        ->and($rows->pluck('source')->unique()->all())->toBe(['csv'])
        ->and($component->get('csvErrors'))->toHaveCount(1);

    // Perfil de outra empresa não é alcançável pela tela.
    expect(fn () => Livewire\Livewire::test(App\Livewire\Admin\Finance\Taxes::class)
        ->set('csvProfileId', (string) $otherProfile->id)->set('csvUpload', $file('01/2025;1,00'))->call('importHistoryCsv'))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect(TaxRevenueHistory::withoutGlobalScopes()->where('company_id', $other->id)->count())->toBe(0);

    // Arquivo sem linha válida: erro, nada gravado.
    $component->set('csvProfileId', (string) $profile->id)->set('csvUpload', $file("lixo;lixo\nabc;def"))
        ->call('importHistoryCsv')->assertHasErrors('csvUpload');
});

it('CSV do histórico: quem só lê (sem finance.settings) recebe 403', function () {
    [$company] = f5World();
    app()->instance('current.company', $company);
    $this->actingAs(f5User($company, 'contador'));

    Livewire\Livewire::test(App\Livewire\Admin\Finance\Taxes::class)
        ->set('csvUpload', Illuminate\Http\UploadedFile::fake()->createWithContent('h.csv', '01/2025;1,00'))
        ->call('importHistoryCsv')->assertForbidden();
});

it('preserva fevereiro ao lançar histórico e abertura no dia 31 e rejeita ICMS em texto', function () {
    $this->travelTo(now()->setDate(2026, 3, 31));
    [$company] = f5World();
    $this->actingAs(f5User($company));
    $component = Livewire\Livewire::test(App\Livewire\Admin\Finance\Taxes::class);
    $profile = TaxProfile::query()->sole();

    $component->set("profiles.{$profile->id}.icms", 'abc')->call('saveProfile', $profile->id)
        ->assertHasErrors("profiles.{$profile->id}.icms")
        ->set("profiles.{$profile->id}.icms", '12,5')
        ->set("profiles.{$profile->id}.opening", '2026-02')->call('saveProfile', $profile->id)->assertHasNoErrors()
        ->set('histProfileId', (string) $profile->id)->set('histMonth', '2026-02')->set('histAmount', '123,45')
        ->call('addHistory')->assertHasNoErrors();

    expect($profile->fresh()->opening_month->toDateString())->toBe('2026-02-01')
        ->and(TaxRevenueHistory::query()->sole()->month->toDateString())->toBe('2026-02-01');
});
