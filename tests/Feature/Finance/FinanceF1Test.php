<?php

use App\Livewire\Admin\Finance\Accounts;
use App\Livewire\Admin\Finance\Entries;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\FinanceRecurrence;
use App\Models\StockEntry;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\ManualEntryService;
use App\Services\Finance\RecurrenceService;
use App\Services\Supply\NfeXmlParser;
use App\Services\Supply\StockEntryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function f1World(bool $enabled = true): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'F1 '.uniqid(), 'slug' => 'f1-'.uniqid(), 'order_prefix' => 'F1X',
        'active' => true, 'plan' => 'pro', 'finance_module_enabled' => $enabled,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'cnpj' => '11222333000181', 'active' => true]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    return compact('company', 'branch', 'admin');
}

function f1Nfe(string $dups): string
{
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe"><NFe><infNFe Id="NFe35261299999999000199550010000012341000012340" versao="4.00">
<ide><nNF>1234</nNF><dhEmi>2026-12-10T10:00:00-03:00</dhEmi></ide>
<emit><CNPJ>99999999000199</CNPJ><xNome>Distribuidora X</xNome></emit>
<dest><CNPJ>11222333000181</CNPJ></dest>
<det nItem="1"><prod><cProd>1</cProd><cEAN>SEM GTIN</cEAN><xProd>Farinha</xProd><uCom>KG</uCom><qCom>10.0000</qCom><vUnCom>10.0000</vUnCom><vProd>100.00</vProd><cEANTrib>SEM GTIN</cEANTrib><uTrib>KG</uTrib><qTrib>10.0000</qTrib><vUnTrib>10.0000</vUnTrib></prod></det>
<total><ICMSTot><vNF>300.00</vNF></ICMSTot></total>
<cobr>{$dups}</cobr>
</infNFe></NFe></nfeProc>
XML;
}

function f1PostedEntry(array $w, array $installments = [], string $total = '300.00'): StockEntry
{
    $supplier = Supplier::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'name' => 'Forn '.uniqid()]);
    $entry = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'supplier_id' => $supplier->id,
        'reference_number' => '1234', 'entry_date' => '2026-12-10', 'total' => $total, 'status' => 'draft', 'source' => 'manual',
        'payment_installments' => $installments ?: null,
    ]);
    app(StockEntryService::class)->post($entry);

    return $entry->fresh();
}

it('parser lê as duplicatas da NF-e', function () {
    $w = f1World();
    $dups = '<dup><nDup>001</nDup><dVenc>2026-12-30</dVenc><vDup>100.00</vDup></dup><dup><nDup>002</nDup><dVenc>2027-01-29</dVenc><vDup>100.00</vDup></dup><dup><nDup>003</nDup><dVenc>2027-02-28</dVenc><vDup>100.00</vDup></dup>';

    $parsed = app(NfeXmlParser::class)->parse(f1Nfe($dups), $w['branch']);

    expect($parsed['installments'])->toHaveCount(3)
        ->and($parsed['installments'][1])->toBe(['number' => '002', 'due_date' => '2027-01-29', 'amount' => 100.0]);
    expect(app(NfeXmlParser::class)->parse(f1Nfe(''), $w['branch'])['installments'])->toBe([]);
});

it('entrada lançada com 3 duplicatas gera 3 contas a pagar e não duplica', function () {
    $w = f1World();
    $entry = f1PostedEntry($w, [
        ['number' => '001', 'due_date' => '2026-12-30', 'amount' => 100.0],
        ['number' => '002', 'due_date' => '2027-01-29', 'amount' => 100.0],
        ['number' => '003', 'due_date' => '2027-02-28', 'amount' => 100.0],
    ]);

    $titles = FinanceEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('source_type', 'stock_entry')->orderBy('due_date')->get();

    expect($titles)->toHaveCount(3)
        ->and($titles->pluck('installment')->all())->toBe([1, 2, 3])
        ->and($titles->first()->direction)->toBe('out')
        ->and($titles->first()->supplier_id)->toBe($entry->supplier_id)
        ->and($titles->first()->competence_date->toDateString())->toBe('2026-12-10')
        ->and($entry->finance_entry_generated_at)->not->toBeNull();

    // Reprocessar não duplica.
    $again = app(\App\Services\Finance\StockEntryFinanceService::class)->generate($entry);
    expect($again)->toBe([])
        ->and(FinanceEntry::withoutGlobalScopes()->where('source_type', 'stock_entry')->count())->toBe(3);
});

it('entrada sem duplicata gera um título com vencimento na data da entrada', function () {
    $w = f1World();
    f1PostedEntry($w);

    $title = FinanceEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('source_type', 'stock_entry')->sole();

    expect($title->due_date->toDateString())->toBe('2026-12-10')->and($title->openCents())->toBe(30000);
});

it('duplicatas que não somam o total da nota viram um título só', function () {
    $w = f1World();
    f1PostedEntry($w, [['number' => '1', 'due_date' => '2026-12-30', 'amount' => 50.0]]);

    $titles = FinanceEntry::withoutGlobalScopes()->where('source_type', 'stock_entry')->get();

    expect($titles)->toHaveCount(1)->and($titles->first()->openCents())->toBe(30000);
});

it('sem o módulo a entrada lança normalmente e não cria título', function () {
    $w = f1World(false);
    $entry = f1PostedEntry($w);

    expect($entry->status)->toBe('posted')->and(FinanceEntry::withoutGlobalScopes()->count())->toBe(0);
});

it('estorno da entrada cancela título em aberto e mantém o pago', function () {
    $w = f1World();
    $entry = f1PostedEntry($w, [
        ['number' => '1', 'due_date' => '2026-12-30', 'amount' => 100.0],
        ['number' => '2', 'due_date' => '2027-01-29', 'amount' => 200.0],
    ]);
    $account = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'type' => 'bank', 'name' => 'B', 'active' => true]);
    $first = FinanceEntry::withoutGlobalScopes()->where('source_type', 'stock_entry')->orderBy('due_date')->first();
    app(FinanceLedger::class)->settle($first, $account, 10000, '2026-12-11');

    app(StockEntryService::class)->reverse($entry);

    $statuses = FinanceEntry::withoutGlobalScopes()->where('source_type', 'stock_entry')->orderBy('due_date')->pluck('status')->all();
    expect($statuses)->toBe(['settled', 'cancelled']);
});

it('aluguel mensal gera os próximos dois meses e não duplica', function () {
    $w = f1World();
    $recurrence = FinanceRecurrence::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'direction' => 'out', 'description' => 'Aluguel', 'amount' => '2500.00',
        'frequency' => 'monthly', 'day' => 5, 'starts_on' => '2026-12-05', 'active' => true,
    ]);
    $service = app(RecurrenceService::class);

    $created = $service->generate($recurrence, Carbon::parse('2026-12-12'));
    $dates = FinanceEntry::withoutGlobalScopes()->where('recurrence_id', $recurrence->id)->orderBy('due_date')->pluck('due_date')->map->toDateString()->all();

    expect($created)->toBe(3)->and($dates)->toBe(['2026-12-05', '2027-01-05', '2027-02-05']);
    expect($service->generate($recurrence->fresh(), Carbon::parse('2026-12-12')))->toBe(0);
    // Dias depois, só entra o mês novo.
    expect($service->generate($recurrence->fresh(), Carbon::parse('2027-01-10')))->toBe(1);
});

it('recorrência no dia 31 cai no último dia do mês curto', function () {
    $w = f1World();
    $recurrence = FinanceRecurrence::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'direction' => 'out', 'description' => 'Energia', 'amount' => '300.00',
        'frequency' => 'monthly', 'day' => 31, 'starts_on' => '2027-01-31', 'ends_on' => '2027-03-31', 'active' => true,
    ]);

    app(RecurrenceService::class)->generate($recurrence, Carbon::parse('2027-01-31'));
    $dates = FinanceEntry::withoutGlobalScopes()->where('recurrence_id', $recurrence->id)->orderBy('due_date')->pluck('due_date')->map->toDateString()->all();

    expect($dates)->toBe(['2027-01-31', '2027-02-28', '2027-03-31']);
});

it('parcelamento manual divide o valor sem perder centavo', function () {
    $w = f1World();

    $entries = app(ManualEntryService::class)->create($w['company'], [
        'direction' => 'out', 'description' => 'Forno', 'amount' => 100000 + 1, 'due_date' => '2026-12-20', 'installments' => 3,
    ]);

    expect($entries)->toHaveCount(3)
        ->and(array_sum(array_map(fn ($e) => $e->amountCents(), $entries)))->toBe(100001)
        ->and($entries[1]->due_date->toDateString())->toBe('2027-01-20');
});

it('tela cria lançamento, baixa e estorna a baixa', function () {
    $w = f1World();
    $account = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'type' => 'bank', 'name' => 'Itaú', 'opening_balance' => '1000.00', 'active' => true]);

    $this->actingAs($w['admin']);
    app()->instance('current.company', $w['company']);

    $component = Livewire::test(Entries::class, ['direction' => 'out'])
        ->set('form_description', 'Aluguel')->set('form_amount', '1.500,00')->set('form_due_date', '2026-12-20')
        ->call('save')->assertHasNoErrors();

    $entry = FinanceEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->sole();
    expect($entry->amountCents())->toBe(150000)->and($entry->direction)->toBe('out');

    $component->call('openSettle', $entry->id)
        ->set('settle_account_id', (string) $account->id)->set('settle_date', '2026-12-20')->set('settle_amount', '1.500,00')
        ->call('settle')->assertHasNoErrors();

    expect($entry->fresh()->status)->toBe('settled')->and(app(FinanceLedger::class)->balance($account))->toBe(100000 - 150000);

    $component->call('openSettle', $entry->id);
    $settlement = $entry->settlements()->first();
    $component->call('reverseSettlement', $settlement->id)->assertHasNoErrors();
    expect($entry->fresh()->status)->toBe('open');
});

it('título parcial não mostra o menu ⋯ vazio; aberto mostra editar e cancelar', function () {
    $w = f1World();
    $account = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'type' => 'bank', 'name' => 'Itaú', 'opening_balance' => '1000.00', 'active' => true]);
    $this->actingAs($w['admin']);
    app()->instance('current.company', $w['company']);

    $entry = app(FinanceLedger::class)->createEntry($w['company'], ['direction' => 'out', 'description' => 'Conta de luz', 'amount' => 12000, 'competence_date' => '2026-12-20', 'due_date' => '2026-12-20']);

    Livewire::test(Entries::class, ['direction' => 'out'])->assertSeeHtml('Mais ações de Conta de luz');

    app(FinanceLedger::class)->settle($entry, $account, 7000, '2026-12-14');

    Livewire::test(Entries::class, ['direction' => 'out'])->assertDontSeeHtml('Mais ações de Conta de luz');
});

it('tela não mexe em título de outra empresa nem de direção trocada', function () {
    $a = f1World();
    $b = f1World();
    $foreign = app(FinanceLedger::class)->createEntry($b['company'], ['direction' => 'out', 'description' => 'X', 'amount' => 1000, 'competence_date' => '2026-12-01']);

    $this->actingAs($a['admin']);
    app()->instance('current.company', $a['company']);

    // Fora do tenant o global scope esconde o título: findOrFail → 404 em produção.
    expect(fn () => Livewire::test(Entries::class, ['direction' => 'out'])->call('openSettle', $foreign->id))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect($foreign->fresh()->status)->toBe('open');

    $own = app(FinanceLedger::class)->createEntry($a['company'], ['direction' => 'out', 'description' => 'Y', 'amount' => 1000, 'competence_date' => '2026-12-01']);
    Livewire::test(Entries::class, ['direction' => 'in'])->call('cancelEntry', $own->id)->assertNotFound();
    expect($own->fresh()->status)->toBe('open');
});

it('gerente de filial só vê e lança na própria filial', function () {
    $w = f1World();
    $other = Branch::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'name' => 'Outra', 'active' => true]);
    $ledger = app(FinanceLedger::class);
    $mine = $ledger->createEntry($w['company'], ['direction' => 'out', 'description' => 'Da matriz', 'amount' => 1000, 'competence_date' => '2026-12-01', 'branch_id' => $w['branch']->id]);
    $theirs = $ledger->createEntry($w['company'], ['direction' => 'out', 'description' => 'Da outra', 'amount' => 1000, 'competence_date' => '2026-12-01', 'branch_id' => $other->id]);

    $manager = User::factory()->create();
    $manager->companies()->attach($w['company']->id, ['role' => 'branch_manager', 'branch_id' => $w['branch']->id]);
    UserPermissionService::assignRolePermissions($manager, $w['company'], 'branch_manager');

    $this->actingAs($manager);
    app()->instance('current.company', $w['company']);

    Livewire::test(Entries::class, ['direction' => 'out'])
        ->assertSee('Da matriz')->assertDontSee('Da outra')
        ->call('cancelEntry', $theirs->id)->assertNotFound();
    expect($theirs->fresh()->status)->toBe('open');

    Livewire::test(Entries::class, ['direction' => 'out'])
        ->set('form_description', 'Lançada')->set('form_amount', '10,00')->set('form_due_date', '2026-12-20')->set('form_branch_id', (string) $other->id)
        ->call('save');

    expect(FinanceEntry::withoutGlobalScopes()->where('description', 'Lançada')->value('branch_id'))->toBe($w['branch']->id);
});

it('usuário sem permissão financeira não abre as telas', function () {
    $w = f1World();
    $caixa = User::factory()->create();
    $caixa->companies()->attach($w['company']->id, ['role' => 'caixa', 'branch_id' => $w['branch']->id]);
    UserPermissionService::assignRolePermissions($caixa, $w['company'], 'caixa');

    $this->actingAs($caixa);
    app()->instance('current.company', $w['company']);

    Livewire::test(Entries::class, ['direction' => 'out'])->assertForbidden();
    Livewire::test(Accounts::class)->assertForbidden();
});

it('tela de contas cria conta e mostra saldo inicial', function () {
    $w = f1World();
    $this->actingAs($w['admin']);
    app()->instance('current.company', $w['company']);

    Livewire::test(Accounts::class)
        ->set('form_name', 'Sicoob')->set('form_type', 'bank')->set('form_opening_balance', '2.000,50')
        ->call('save')->assertHasNoErrors();

    $account = FinanceAccount::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('name', 'Sicoob')->sole();
    expect(app(FinanceLedger::class)->balance($account))->toBe(200050)->and($account->system_key)->toBeNull();
});

it('fornecedor guarda Pix e categoria padrão só com o módulo e só de categoria da empresa', function () {
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    $w = f1World();
    $w['company']->forceFill(['stock_module_enabled' => true])->save();
    $other = f1World();
    app(\App\Services\Finance\FinanceSetupService::class)->ensure($w['company']);
    app(\App\Services\Finance\FinanceSetupService::class)->ensure($other['company']);
    $own = \App\Models\FinanceCategory::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('system_key', 'cogs.packaging')->value('id');
    $foreign = \App\Models\FinanceCategory::withoutGlobalScopes()->where('company_id', $other['company']->id)->where('system_key', 'cogs.packaging')->value('id');

    $this->actingAs($w['admin']);
    app()->instance('current.company', $w['company']);

    Livewire::test(\App\Livewire\Admin\Stock\Suppliers::class)
        ->set('form_name', 'Embalagens Ltda')->set('form_pix_key', 'pix@embalagens.com')->set('form_default_category_id', (string) $own)
        ->call('save')->assertHasNoErrors();
    $supplier = Supplier::withoutGlobalScopes()->where('name', 'Embalagens Ltda')->sole();
    expect($supplier->pix_key)->toBe('pix@embalagens.com')->and($supplier->default_category_id)->toBe($own);

    Livewire::test(\App\Livewire\Admin\Stock\Suppliers::class)
        ->set('form_name', 'Outra Ltda')->set('form_default_category_id', (string) $foreign)
        ->call('save');
    expect(Supplier::withoutGlobalScopes()->where('name', 'Outra Ltda')->value('default_category_id'))->toBeNull();
});

it('filtra vencimentos de hoje e limpa datas mantendo a filial selecionada', function () {
    $w = f1World();
    $this->actingAs($w['admin']);
    app()->instance('current.company', $w['company']);

    Livewire::test(Entries::class, ['direction' => 'out'])
        ->set('branchFilter', (string) $w['branch']->id)
        ->call('dueToday')
        ->assertSet('dueFrom', today()->toDateString())
        ->assertSet('dueTo', today()->toDateString())
        ->assertSet('statusFilter', 'open')
        ->call('resetFilters')
        ->assertSet('dueFrom', '')
        ->assertSet('dueTo', '')
        ->assertSet('branchFilter', (string) $w['branch']->id);
});
