<?php

use App\Enums\OrderChannel;
use App\Exceptions\Finance\FinanceException;
use App\Livewire\Admin\Finance\MarketplaceSettlements;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\FinanceMarketplaceSettlement;
use App\Models\Order;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Finance\ChannelProfitabilityService;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\Marketplace\MarketplaceSettlementCsvParser;
use App\Services\Finance\Marketplace\MarketplaceSettlementService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('finance.enabled', true);
    config()->set('finance.company_ids', []);
});

function f7World(string $role = 'company_admin'): array
{
    test()->seed(PermissionSeeder::class);
    $company = Company::create([
        'name' => 'F7 '.uniqid(), 'slug' => 'f7-'.uniqid(), 'order_prefix' => 'F7', 'email' => 'f7@teste.com',
        'plan' => 'essencial', 'active' => true, 'status' => 'ACTIVE', 'finance_module_enabled' => true,
        'finance_settings' => ['marketplaces' => ['ifood' => ['commission_pct' => 12, 'payout_weekday' => 3]]],
    ]);
    app()->instance('current.company', $company);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua 1', 'city' => 'SP', 'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59']);
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => null]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return compact('company', 'branch', 'user');
}

function f7Order(array $w, string $ref, array $attributes = []): Order
{
    return Order::withoutGlobalScopes()->create(array_merge([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'subtotal' => 90.00, 'total' => 100.00,
        'delivery_fee' => 10.00, 'discount' => 0, 'fee' => 0, 'net_value' => 0, 'status' => 'preparing',
        'payment_method' => 'ifood', 'order_type' => 'delivery', 'channel' => 'ifood', 'external_order_id' => $ref,
        'order_number' => 'F7-'.random_int(100000, 999999),
    ], $attributes));
}

function f7Row(string $ref, string $order, int $commission, int $gross = 10000): array
{
    return ['ref' => $ref, 'order_ref' => $order, 'gross' => $gross, 'commission' => $commission, 'net' => $gross - $commission];
}

function f7Daily(Company $company)
{
    return FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'daily_receivable')->sole();
}

it('corrige a taxa prevista do recebível aberto e deixa quem bateu como está', function () {
    $w = f7World();
    f7Order($w, 'IF-1');
    f7Order($w, 'IF-2');
    expect((float) f7Daily($w['company'])->expected_fee)->toBe(24.0);

    $summary = app(MarketplaceSettlementService::class)->reconcile($w['company'], OrderChannel::Ifood, [
        f7Row('r1', 'IF-1', 1500), // previsto 12,00 → cobrou 3,00 a mais
        f7Row('r2', 'IF-2', 1200),
    ]);

    expect($summary)->toMatchArray(['matched' => 1, 'adjusted' => 1, 'unmatched' => 0, 'skipped' => 0, 'difference' => 300]);

    $entry = f7Daily($w['company']);
    expect((float) $entry->expected_fee)->toBe(27.0)
        ->and((float) $entry->expected_net)->toBe(173.0);

    $adjusted = FinanceMarketplaceSettlement::withoutGlobalScopes()->where('ref', 'r1')->sole();
    expect($adjusted->status)->toBe('adjusted')->and($adjusted->reason)->toContain('R$ 3,00 a mais')
        ->and((float) $adjusted->expected_fee)->toBe(12.0)->and((float) $adjusted->difference)->toBe(3.0)
        ->and($adjusted->adjustment_entry_id)->toBeNull();
});

it('reenviar o mesmo relatório não duplica nem reajusta', function () {
    $w = f7World();
    f7Order($w, 'IF-1');
    $service = app(MarketplaceSettlementService::class);

    $service->reconcile($w['company'], OrderChannel::Ifood, [f7Row('r1', 'IF-1', 1500)]);
    $again = $service->reconcile($w['company'], OrderChannel::Ifood, [f7Row('r1', 'IF-1', 1500)]);

    expect($again['skipped'])->toBe(1)->and($again['adjusted'])->toBe(0)
        ->and((float) f7Daily($w['company'])->expected_fee)->toBe(15.0)
        ->and(FinanceMarketplaceSettlement::withoutGlobalScopes()->count())->toBe(1);
});

it('recebível já baixado recebe um lançamento de ajuste com o motivo', function () {
    $w = f7World();
    f7Order($w, 'IF-1');
    f7Order($w, 'IF-2');
    $entry = f7Daily($w['company']);
    app(FinanceLedger::class)->settle($entry, $entry->account, 17600, now()->toDateString(), ['fee' => 2400]);

    app(MarketplaceSettlementService::class)->reconcile($w['company'], OrderChannel::Ifood, [
        f7Row('r1', 'IF-1', 1500),  // a mais
        f7Row('r2', 'IF-2', 1000),  // a menos
    ]);

    $report = app(ChannelProfitabilityService::class)->build($w['company'], now(), now());
    expect($report['totals']['fees_cents'])->toBe(2500);

    $adjustments = FinanceEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('source_type', 'marketplace_adjustment')->orderBy('id')->get();

    expect($adjustments)->toHaveCount(2)
        ->and($adjustments[0]->direction)->toBe('out')->and($adjustments[0]->amountCents())->toBe(300)
        ->and($adjustments[1]->direction)->toBe('in')->and($adjustments[1]->amountCents())->toBe(200)
        ->and($adjustments[0]->category->system_key)->toBe('fees.marketplace')
        ->and(FinanceMarketplaceSettlement::withoutGlobalScopes()->where('status', 'adjusted')->pluck('reason')->implode(' '))->toContain('ajuste lançado');
});

it('mês fechado cai no ajuste em vez de mexer no recebível', function () {
    $w = f7World();
    f7Order($w, 'IF-1');
    // Venda do mês passado, já fechado: o ajuste entra no mês aberto (hoje).
    $lastMonth = now()->subMonthNoOverflow()->startOfMonth();
    FinanceEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->update(['competence_date' => $lastMonth->copy()->addDays(4)->toDateString()]);

    \App\Models\FinancePeriodClose::query()->create(['company_id' => $w['company']->id, 'month' => $lastMonth->toDateString(), 'closed_at' => now(), 'closed_by' => $w['user']->id]);

    app(MarketplaceSettlementService::class)->reconcile($w['company'], OrderChannel::Ifood, [f7Row('r1', 'IF-1', 1500)]);

    expect((float) f7Daily($w['company'])->expected_fee)->toBe(12.0)
        ->and(FinanceEntry::withoutGlobalScopes()->where('source_type', 'marketplace_adjustment')->count())->toBe(1);
});

it('pedido desconhecido ou de outra empresa fica sem pedido e não toca nada', function () {
    $w = f7World();
    $other = f7World();
    f7Order($other, 'IF-9');
    app()->instance('current.company', $w['company']);

    $summary = app(MarketplaceSettlementService::class)->reconcile($w['company'], OrderChannel::Ifood, [f7Row('r1', 'IF-9', 1500), f7Row('r2', 'NAO-EXISTE', 100)]);

    expect($summary['unmatched'])->toBe(2)
        ->and(FinanceMarketplaceSettlement::withoutGlobalScopes()->where('company_id', $other['company']->id)->count())->toBe(0)
        ->and((float) f7Daily($other['company'])->expected_fee)->toBe(12.0);
});

it('recusa canal que não é marketplace e empresa sem o módulo', function () {
    $w = f7World();
    $service = app(MarketplaceSettlementService::class);

    expect(fn () => $service->reconcile($w['company'], OrderChannel::Chat, []))->toThrow(FinanceException::class);

    $w['company']->update(['finance_module_enabled' => false]);
    expect(fn () => $service->reconcile($w['company']->fresh(), OrderChannel::Ifood, []))->toThrow(FinanceException::class);
});

it('lê o CSV do portal com vírgula decimal e calcula comissão por bruto menos líquido', function () {
    $csv = "\xEF\xBB\xBFPedido;Valor bruto;Valor líquido;Repasse\nIF-1;\"R$ 100,00\";\"R$ 85,00\";R1\nIF-2;100,00;88,00;\nIF-2;100,00;88,00;\n;1,00;1,00;X\n";

    $rows = app(MarketplaceSettlementCsvParser::class)->parseSettlements($csv, ['order' => 0, 'gross' => 1, 'net' => 2, 'ref' => 3, 'has_header' => true]);

    expect($rows)->toHaveCount(3)
        ->and($rows[0])->toMatchArray(['ref' => 'R1', 'order_ref' => 'IF-1', 'gross' => 10000, 'commission' => 1500, 'net' => 8500])
        ->and($rows[1]['commission'])->toBe(1200)
        ->and($rows[2]['ref'])->toBe($rows[1]['ref'].'#2'); // linha repetida no arquivo ganha sufixo e não some
});

it('tela: lê o arquivo, pede as colunas e concilia; contador não abre', function () {
    $w = f7World();
    f7Order($w, 'IF-1');
    $this->actingAs($w['user']);

    $csv = "Pedido;Comissão\nIF-1;15,00\nZZ;1,00\n";
    $file = UploadedFile::fake()->createWithContent('repasse.csv', $csv);

    Livewire::test(MarketplaceSettlements::class)
        ->set('upload', $file)->call('import')
        ->assertSet('needsMap', true)
        ->assertSet('map.order', '1')->assertSet('map.commission', '2')
        ->assertSee('Pedido IF-1')->assertSee('15,00')
        ->set('map.order', '')->call('import')->assertHasErrors('map')
        ->set('map.order', '1')->set('map.commission', '2')
        ->call('import')
        ->assertSet('result.adjusted', 1)->assertSet('result.unmatched', 1)
        ->assertSee('cobrou R$ 3,00 a mais');

    $accountant = f7World('contador');
    $this->actingAs($accountant['user']);
    Livewire::test(MarketplaceSettlements::class)->assertForbidden();
});

it('limpa o arquivo e as colunas ao mudar de marketplace e volta à primeira página ao filtrar', function () {
    $w = f7World();
    Livewire::actingAs($w['user'])->test(MarketplaceSettlements::class)
        ->set('upload', UploadedFile::fake()->createWithContent('repasse.csv', "pedido;taxa\n123;3,90"))
        ->call('import')->assertSet('needsMap', true)
        ->set('map.order', '1')->set('channel', 'keeta')
        ->assertSet('upload', null)->assertSet('needsMap', false)->assertSet('map.order', '')
        ->call('gotoPage', 3)->set('statusFilter', 'matched')->assertSet('paginators.page', 1);
});

it('reconhece o mesmo CSV com outro mapeamento das colunas opcionais', function () {
    $w = f7World();
    f7Order($w, 'IF-1');
    $csv = "IF-1;15,00;100,00;85,00\nZZ;1,00;10,00;9,00\nZZ;1,00;10,00;9,00\n";
    $parser = app(MarketplaceSettlementCsvParser::class);
    $service = app(MarketplaceSettlementService::class);
    $map = ['order' => 0, 'commission' => 1];
    $first = $parser->parseSettlements($csv, $map + ['gross' => 2, 'net' => 3]);
    $again = $parser->parseSettlements($csv, $map);

    expect($service->reconcile($w['company'], OrderChannel::Ifood, $first))->toMatchArray(['adjusted' => 1, 'unmatched' => 2])
        ->and($service->reconcile($w['company'], OrderChannel::Ifood, $again)['skipped'])->toBe(3)
        ->and(FinanceMarketplaceSettlement::withoutGlobalScopes()->count())->toBe(3);
});

it('confere centavos e reimportação por canal com CSV sintético', function () {
    $w = f7World();
    $parser = app(MarketplaceSettlementCsvParser::class);
    $service = app(MarketplaceSettlementService::class);
    $csv = "Pedido;Valor bruto;Valor líquido\nA-1;1.234,56;1.112,11\n";
    $rows = $parser->parseSettlements($csv, ['order' => 0, 'gross' => 1, 'net' => 2, 'has_header' => true]);
    foreach ([OrderChannel::Ifood, OrderChannel::Food99, OrderChannel::Keeta] as $channel) {
        expect($service->reconcile($w['company'], $channel, $rows)['unmatched'])->toBe(1)
            ->and($service->reconcile($w['company'], $channel, $rows)['skipped'])->toBe(1);
        $record = FinanceMarketplaceSettlement::where('channel', $channel->value)->sole();
        expect($record->commission)->toEqual('122.45')->and($record->net)->toEqual('1112.11');
    }
});

it('não infere comissão quando o arquivo possui duas candidatas', function () {
    $w = f7World();
    $csv = "Pedido;Bruto;Líquido;Comissão;Comissão\nA;100,00;88,00;8,00;12,00\n;2;1;1;1\n";
    Livewire::actingAs($w['user'])->test(MarketplaceSettlements::class)
        ->set('upload', UploadedFile::fake()->createWithContent('ambiguo.csv', $csv))
        ->call('import')->assertSet('map.commission', '')->assertSee('Linha inválida')
        ->call('import')->assertHasErrors('map')
        ->set('map.commission', '5')->assertSee('12,00')
        ->set('channel', 'keeta')->assertSet('csvSample', [])->assertSet('needsMap', false);
    expect(FinanceMarketplaceSettlement::count())->toBe(0);
});
