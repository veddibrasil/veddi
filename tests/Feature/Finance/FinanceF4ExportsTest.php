<?php

use App\Livewire\Admin\Finance\CashFlow;
use App\Livewire\Admin\Finance\Dre;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\FinanceSetupService;
use App\Services\Supply\StockCostReport;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function f4xWorld(string $role = 'company_admin', array $companyExtra = []): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => [], 'stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);
    $company = Company::create($companyExtra + [
        'name' => 'F4X '.uniqid(), 'slug' => 'f4x-'.uniqid(), 'order_prefix' => 'FX',
        'active' => true, 'plan' => 'pro', 'finance_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);
    app()->instance('current.company', $company);
    $setup = app(FinanceSetupService::class);
    $setup->ensure($company);
    $bank = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $company->id, 'type' => 'bank', 'name' => 'Banco', 'opening_balance' => '1000.00', 'active' => true]);

    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => null]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return [$company, $branch, $bank, $user, app(FinanceLedger::class), $setup];
}

function f4xEntry(array $world, string $dir, string $key, int $cents, string $date): void
{
    [$company, $branch, , , $ledger, $setup] = $world;
    $ledger->createEntry($company, [
        'direction' => $dir, 'description' => $key, 'amount' => $cents, 'competence_date' => $date, 'due_date' => $date,
        'category_id' => $setup->categoryId($company->id, $key), 'branch_id' => $branch->id,
    ]);
}

it('DRE compara com o período anterior e com o mesmo período do ano passado', function () {
    $world = f4xWorld();
    f4xEntry($world, 'in', 'sales.pdv', 100000, '2026-12-10');
    f4xEntry($world, 'in', 'sales.pdv', 80000, '2026-11-10');
    f4xEntry($world, 'in', 'sales.pdv', 50000, '2025-12-10');

    $this->actingAs($world[3]);

    Livewire::test(Dre::class)
        ->set('from', '2026-12-01')->set('to', '2026-12-31')->set('compare', 'previous')
        ->assertSee('01/12/2026 a 31/12/2026')
        // período anterior de 31 dias termina em 30/11 e começa em 31/10
        ->assertSee('31/10/2026 a 30/11/2026')
        ->assertSee('25,0%')
        ->set('compare', 'year')
        ->assertSee('01/12/2025 a 31/12/2025')
        ->assertSee('100,0%');

    // Valor inválido na URL cai para "sem comparação".
    Livewire::withQueryParams(['comparar' => 'xpto'])->test(Dre::class)->assertSet('compare', '')->assertDontSee('Variação');
});

it('exporta o DRE em CSV com a coluna do comparativo', function () {
    $world = f4xWorld();
    f4xEntry($world, 'in', 'sales.pdv', 100000, '2026-12-10');
    f4xEntry($world, 'in', 'sales.pdv', 80000, '2026-11-10');
    f4xEntry($world, 'out', 'occupancy.rent', 10000, '2026-12-05');

    $this->actingAs($world[3]);

    $component = Livewire::test(Dre::class)->set('from', '2026-12-01')->set('to', '2026-12-30')->set('compare', 'previous')->call('exportCsv');
    $component->assertFileDownloaded('dre-2026-12-01-a-2026-12-30-competencia.csv');

    $csv = $component->effects['download']['content'] ?? null;
    $body = base64_decode((string) $csv);
    expect($body)->toContain('Seção;Linha;Valor;"Comparativo (')->toContain('1000,00')->toContain('Resultado líquido');
});

it('exporta o DRE em PDF com o período e a base escolhidos', function () {
    $world = f4xWorld();
    f4xEntry($world, 'in', 'sales.pdv', 100000, '2026-12-10');
    $this->actingAs($world[3]);

    $component = Livewire::test(Dre::class)->set('from', '2026-12-01')->set('to', '2026-12-30')->set('basis', 'cash')->call('exportPdf');
    $component->assertFileDownloaded('dre-2026-12-01-a-2026-12-30.pdf');

    expect(base64_decode((string) ($component->effects['download']['content'] ?? '')))->toStartWith('%PDF');
});

it('exporta o fluxo de caixa em CSV com saldo acumulado', function () {
    $world = f4xWorld();
    $from = now()->startOfDay();
    $due = $from->copy()->addDays(3);
    f4xEntry($world, 'out', 'occupancy.rent', 10000, $due->toDateString());

    $this->actingAs($world[3]);

    $component = Livewire::test(CashFlow::class)->set('from', $from->toDateString())->set('to', $from->copy()->addDays(6)->toDateString())->set('granularity', 'day')->call('exportCsv');
    $component->assertFileDownloaded('fluxo-de-caixa-'.$from->toDateString().'-a-'.$from->copy()->addDays(6)->toDateString().'.csv');

    $body = base64_decode((string) ($component->effects['download']['content'] ?? ''));
    expect($body)->toContain('Período;Início;Fim;Entrou;Saiu;"A entrar";"A sair";"Saldo do período";"Saldo acumulado"')
        ->toContain($due->toDateString().';'.$due->toDateString().';0,00;0,00;0,00;100,00;-100,00;900,00');
});

it('contador exporta DRE e fluxo (leitura) mas não recalcula impostos', function () {
    $world = f4xWorld('contador');
    $this->actingAs($world[3]);

    Livewire::test(Dre::class)->call('exportCsv')->assertFileDownloaded();
    Livewire::test(CashFlow::class)->call('exportCsv')->assertFileDownloaded();
    Livewire::test(\App\Livewire\Admin\Finance\Taxes::class)->call('recalculate')->assertForbidden();
});

it('CMV pelo consumo do Estoque Geral substitui as compras no DRE e avisa quando falta custo', function () {
    $world = f4xWorld('company_admin', ['stock_module_enabled' => true]);
    [$company] = $world;

    f4xEntry($world, 'out', 'cogs.purchases', 30000, '2026-12-10');     // compras: ficam fora no modo consumo
    f4xEntry($world, 'out', 'cogs.packaging', 2000, '2026-12-10');      // embalagem continua entrando

    $this->mock(StockCostReport::class, function ($mock) {
        $mock->shouldReceive('build')->andReturn([
            'consumption' => [['cost' => 120.50], ['cost' => null]],
            'losses' => [['cost' => 10.00]],
            'resaleCost' => 20.00,
        ]);
    });

    $dre = app(FinanceReportService::class)->dre($company, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

    $labels = collect($dre['sections'])->firstWhere('key', 'cogs');
    expect($dre['cmv_mode'])->toBe('consumption')
        ->and($dre['cmv_incomplete'])->toBeTrue()
        ->and($labels['total'])->toBe(2000 + 15050)      // embalagem + (120,50 + 10,00 + 20,00)
        ->and(collect($labels['lines'])->pluck('label')->implode('|'))->toContain('Consumo de estoque (Estoque Geral)')
        ->and(implode(' ', $dre['notes']))->toContain('sem custo cadastrado');

    // Forçar "compras" nas configurações volta ao modo aproximado.
    $company->update(['finance_settings' => ['cmv_mode' => 'purchases']]);
    $again = app(FinanceReportService::class)->dre($company->fresh(), Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
    expect($again['cmv_mode'])->toBe('purchases')
        ->and(collect($again['sections'])->firstWhere('key', 'cogs')['total'])->toBe(32000);
});

it('mantém no DRE e no CSV as categorias que zeraram no período atual', function () {
    $world = f4xWorld();
    f4xEntry($world, 'out', 'occupancy.rent', 12345, '2026-11-10');
    $this->actingAs($world[3]);

    $component = Livewire::test(Dre::class)->set('from', '2026-12-01')->set('to', '2026-12-30')
        ->set('compare', 'previous')->assertSee('Aluguel')->call('exportCsv');

    expect(base64_decode($component->effects['download']['content']))->toContain('Aluguel')->toContain(';0,00;123,45;');
});

it('impede baixar um relatório com período invertido ou inválido', function ($screen) {
    $world = f4xWorld();
    $this->actingAs($world[3]);

    Livewire::test($screen)->set('from', '2026-12-01')->set('to', '2026-11-30')
        ->assertSee('A data final deve ser igual ou posterior à inicial.')
        ->call('exportCsv')->assertNoFileDownloaded()
        ->set('to', '2026-02-30')->assertSee('Informe datas válidas')
        ->set('to', '2026-12-01')->assertSee('Exportar CSV');
})->with([[Dre::class], [CashFlow::class]]);

it('propaga período e apenas filial ativa entre os relatórios', function (string $screen) {
    [$company, $branch, , $user] = f4xWorld();
    $inactive = Branch::create(['company_id' => $company->id, 'name' => 'Fechada', 'active' => false]);
    $params = ['filial' => (string) $branch->id, 'de' => '2026-02-01', 'ate' => '2026-02-28'];
    $component = Livewire::actingAs($user)->withQueryParams($params)->test($screen);
    foreach (['dre', 'cash-flow', 'channel-results'] as $target) {
        $component->assertSeeHtml(e(route('admin.finance.'.$target, $params)));
    }
    $component->set('branchFilter', (string) $inactive->id)->assertSet('branchFilter', '')
        ->set('to', '2027-12-01')->assertDontSeeHtml('/cash-flow?de=')
        ->set('to', '2026-01-01')->assertDontSeeHtml('/dre?de=');
})->with([Dre::class, CashFlow::class, \App\Livewire\Admin\Finance\ChannelResults::class]);
