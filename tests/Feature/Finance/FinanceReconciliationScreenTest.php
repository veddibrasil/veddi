<?php

use App\Livewire\Admin\Finance\Reconciliation;
use App\Models\BankTransaction;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function recoWorld(string $role = 'company_admin'): array
{
    config(['finance.enabled' => true, 'finance.company_ids' => []]);
    Cache::flush();
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Reco '.uniqid(), 'slug' => 'reco-'.uniqid(), 'order_prefix' => 'RCO', 'email' => 'r'.uniqid().'@teste.com',
        'active' => true, 'plan' => 'pro', 'status' => 'ACTIVE', 'finance_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua 1', 'city' => 'SP', 'active' => true]);
    app()->instance('current.company', $company);
    app(FinanceSetupService::class)->ensure($company);

    $bank = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $company->id, 'type' => 'bank', 'name' => 'Itaú', 'bank_code' => '341', 'agency' => '1234', 'account_number' => '5678', 'active' => true]);
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return compact('company', 'branch', 'bank', 'user');
}

function recoOfx(string $bank = '0341', string $agency = '1234', string $acct = '5678'): string
{
    return "OFXHEADER:100\nCHARSET:1252\n\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKACCTFROM><BANKID>{$bank}<BRANCHID>{$agency}<ACCTID>{$acct}</BANKACCTFROM>"
        .'<BANKTRANLIST><DTSTART>20261201<DTEND>20261210<STMTTRN><DTPOSTED>20261204<TRNAMT>-250.00<FITID>Z1<MEMO>ALUGUEL</STMTTRN></BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>';
}

it('importa o OFX pela tela, concilia sozinho o 1:1 exato e mostra o resultado', function () {
    $w = recoWorld();
    $bill = app(FinanceLedger::class)->createEntry($w['company'], ['direction' => 'out', 'description' => 'Aluguel', 'amount' => 25000, 'competence_date' => '2026-12-04', 'due_date' => '2026-12-04']);
    $this->actingAs($w['user']);

    Livewire::test(Reconciliation::class)
        ->set('accountId', (string) $w['bank']->id)
        ->set('upload', UploadedFile::fake()->createWithContent('dez.ofx', recoOfx()))
        ->call('import')
        ->assertHasNoErrors();

    expect(BankTransaction::withoutGlobalScopes()->sole()->status)->toBe('matched')
        ->and($bill->fresh()->status)->toBe('settled');
});

it('OFX de outra conta pede confirmação e só importa depois dela', function () {
    $w = recoWorld();
    $this->actingAs($w['user']);

    $component = Livewire::test(Reconciliation::class)
        ->set('accountId', (string) $w['bank']->id)
        ->set('upload', UploadedFile::fake()->createWithContent('x.ofx', recoOfx('0237', '9999', '1')))
        ->call('import');

    expect($component->get('mismatch'))->toBeTrue()->and(BankTransaction::withoutGlobalScopes()->count())->toBe(0);

    $component->call('confirmMismatch');
    expect(BankTransaction::withoutGlobalScopes()->count())->toBe(1);
});

it('não mexe em lançamento de extrato de outra empresa', function () {
    $a = recoWorld();
    $b = recoWorld();
    $foreign = BankTransaction::withoutGlobalScopes()->create([
        'company_id' => $b['company']->id, 'account_id' => $b['bank']->id, 'external_id' => 'f1', 'posted_at' => '2026-12-04', 'amount' => '-10.00', 'status' => 'unmatched',
    ]);

    app()->instance('current.company', $a['company']);
    $this->actingAs($a['user']);

    $component = Livewire::test(Reconciliation::class)->set('accountId', (string) $a['bank']->id);
    expect(fn () => $component->call('ignore', $foreign->id))->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect($foreign->fresh()->status)->toBe('unmatched');
});

it('lançar rápido pela tela cria o título baixado e desfazer estorna', function () {
    $w = recoWorld();
    $tx = BankTransaction::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'account_id' => $w['bank']->id, 'external_id' => 'q1', 'posted_at' => '2026-12-04', 'amount' => '-15.00', 'memo' => 'TARIFA', 'status' => 'unmatched',
    ]);
    $this->actingAs($w['user']);

    $component = Livewire::test(Reconciliation::class)->set('accountId', (string) $w['bank']->id)
        ->call('openQuick', $tx->id)->set('quick_description', 'Tarifa bancária')->call('saveQuick')->assertHasNoErrors();

    expect($tx->fresh()->status)->toBe('matched')->and(FinanceEntry::withoutGlobalScopes()->where('source_type', 'bank_quick')->sole()->description)->toBe('Tarifa bancária');

    $component->call('unmatch', $tx->id);
    expect($tx->fresh()->status)->toBe('unmatched');
});

it('quem não tem finance.reconcile recebe 403', function () {
    $w = recoWorld('caixa');
    $this->actingAs($w['user']);

    Livewire::test(Reconciliation::class)->assertForbidden();
});

it('descarta a confirmação do extrato anterior ao cancelar ou trocar de arquivo', function () {
    $w = recoWorld();
    Livewire::actingAs($w['user'])->test(Reconciliation::class)
        ->set('accountId', (string) $w['bank']->id)
        ->set('upload', UploadedFile::fake()->createWithContent('x.ofx', recoOfx('0237', '9999', '1')))
        ->call('import')->assertSet('mismatch', true)
        ->set('upload', null)->assertSet('mismatch', false)
        ->set('upload', UploadedFile::fake()->createWithContent('y.ofx', recoOfx('0237', '9999', '2')))
        ->call('confirmMismatch');

    expect(BankTransaction::withoutGlobalScopes()->count())->toBe(0);
});

it('exige escolha para valores ambíguos, mostra linhas inválidas e impede duplicação', function () {
    $w = recoWorld();
    $csv = "Data;Histórico;Valor;Valor\n01/12/2026;Pix;10,23;20,00\n31/02/2026;Erro;10;11\n";
    $component = Livewire::actingAs($w['user'])->test(Reconciliation::class)
        ->set('accountId', (string) $w['bank']->id);
    foreach ([1, 2] as $round) {
        $component->set('upload', UploadedFile::fake()->createWithContent('extrato.csv', $csv))
            ->call('import')->assertSet('csvMap.date', '1')->assertSet('csvMap.description', '2')
            ->assertSet('csvMap.amount', '')->set('csvMap.amount', '3')
            ->assertSee('10,23')->assertSee('Linha inválida')->call('import')->assertHasNoErrors()
            ->assertSet('csvSample', []);
    }
    expect(BankTransaction::count())->toBe(1)
        ->and(BankTransaction::first()->amount)->toEqual('10.23');
});

it('descarta confirmação e prévia ao trocar de conta', function () {
    $w = recoWorld();
    $other = $w['bank']->replicate();
    $other->name = 'Banco B';
    $other->save();
    Livewire::actingAs($w['user'])->test(Reconciliation::class)
        ->set('accountId', (string) $w['bank']->id)
        ->set('upload', UploadedFile::fake()->createWithContent('extrato.ofx', recoOfx(acct: '9999')))
        ->call('import')->assertSet('mismatch', true)
        ->set('accountId', (string) $other->id)->assertSet('mismatch', false)->assertSet('upload', null)
        ->set('upload', UploadedFile::fake()->createWithContent('extrato.csv', "Data;Descrição;Valor\n01/12/2026;Teste;21,03"))
        ->call('import')->assertSee('21,03')
        ->set('accountId', (string) $w['bank']->id)->assertSet('csvSample', [])->assertSet('csvMap.amount', '')
        ->assertSet('needsCsvMap', false)->assertSet('upload', null);
});
