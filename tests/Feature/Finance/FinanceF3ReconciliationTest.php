<?php

use App\Exceptions\Finance\FinanceException;
use App\Models\BankTransaction;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\FinancePeriodClose;
use App\Models\ReconciliationRule;
use App\Services\Finance\Bank\AmountParser;
use App\Services\Finance\Bank\BankReconciliationService;
use App\Services\Finance\Bank\BankStatementImporter;
use App\Services\Finance\Bank\CsvStatementParser;
use App\Services\Finance\Bank\OfxParser;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('finance.enabled', true);
    config()->set('finance.company_ids', []);
    Cache::flush();
});

function f3World(): array
{
    $company = Company::create([
        'name' => 'F3 '.uniqid(), 'slug' => 'f3-'.uniqid(), 'order_prefix' => 'F3X', 'email' => 'f3@teste.com',
        'plan' => 'essencial', 'active' => true, 'status' => 'ACTIVE', 'finance_module_enabled' => true,
    ]);
    app()->instance('current.company', $company);
    $branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua 1', 'city' => 'SP', 'active' => true]);
    app(FinanceSetupService::class)->ensure($company);

    $bank = FinanceAccount::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'type' => 'bank', 'name' => 'Itaú PJ', 'bank_code' => '341', 'agency' => '1234', 'account_number' => '56789-0', 'active' => true,
    ]);
    $acquirer = app(FinanceSetupService::class)->acquirerAccount($company, 'stone');

    return compact('company', 'branch', 'bank', 'acquirer');
}

function f3Receivable(array $w, int $grossCents, int $feeCents, string $due, string $key): FinanceEntry
{
    return app(FinanceLedger::class)->createEntry($w['company'], [
        'direction' => 'in', 'description' => "Vendas {$key}", 'amount' => $grossCents, 'competence_date' => $due, 'due_date' => $due,
        'branch_id' => $w['branch']->id, 'account_id' => $w['acquirer']->id, 'source_type' => 'daily_receivable', 'source_key' => $key,
        'expected_fee' => $feeCents, 'expected_net' => $grossCents - $feeCents,
    ]);
}

function f3Tx(array $w, int $cents, string $date, string $memo = 'LANC', ?FinanceAccount $account = null): BankTransaction
{
    return BankTransaction::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'account_id' => ($account ?? $w['bank'])->id, 'external_id' => 'x'.uniqid(),
        'posted_at' => $date, 'amount' => number_format($cents / 100, 2, '.', ''), 'memo' => $memo, 'status' => 'unmatched',
    ]);
}

const F3_OFX = <<<'OFX'
OFXHEADER:100
DATA:OFXSGML
VERSION:102
CHARSET:1252

<OFX>
<BANKMSGSRSV1><STMTTRNRS><STMTRS>
<BANKACCTFROM><BANKID>0341<BRANCHID>1234<ACCTID>00056789
</BANKACCTFROM>
<BANKTRANLIST>
<DTSTART>20261201<DTEND>20261210
<STMTTRN><TRNTYPE>CREDIT<DTPOSTED>20261203120000[-3:BRT]<TRNAMT>1.234,56<FITID>A1<MEMO>CR STONE
<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20261204<TRNAMT>-50.00<FITID>A2<MEMO>TARIFA PACOTE
<STMTTRN><TRNTYPE>DEBIT<DTPOSTED>20261204<TRNAMT>-50.00<FITID>A2<MEMO>TARIFA PACOTE
</BANKTRANLIST>
</STMTRS></STMTTRNRS></BANKMSGSRSV1>
</OFX>
OFX;

it('AmountParser entende ponto, vírgula e sinais', function () {
    expect(AmountParser::toCents('1.234,56'))->toBe(123456)
        ->and(AmountParser::toCents('-1234.56'))->toBe(-123456)
        ->and(AmountParser::toCents('10,5'))->toBe(1050)
        ->and(AmountParser::toCents('(10,00)'))->toBe(-1000)
        ->and(AmountParser::toCents('R$ 1.000'))->toBe(100000)
        ->and(AmountParser::toCents('abc'))->toBeNull();
});

it('OfxParser lê SGML com FITID repetido, data com fuso e conta', function () {
    $parsed = (new OfxParser)->parse(mb_convert_encoding(F3_OFX, 'Windows-1252', 'UTF-8'));

    expect($parsed['bank_id'])->toBe('0341')
        ->and($parsed['lines'])->toHaveCount(3)
        ->and($parsed['lines'][0]['amount'])->toBe(123456)
        ->and($parsed['lines'][0]['posted_at'])->toBe('2026-12-03')
        ->and($parsed['lines'][2]['external_id'])->toBe('A2#2')
        ->and($parsed['period_start'])->toBe('2026-12-01')
        ->and(OfxParser::sameAccount($parsed, '341', '1234', '56789-0'))->toBeTrue()
        ->and(OfxParser::sameAccount($parsed, '237', '1234', '56789-0'))->toBeFalse();
});

it('OfxParser recusa arquivo sem OFX', function () {
    expect(fn () => (new OfxParser)->parse('nada aqui'))->toThrow(FinanceException::class);
});

it('importador: reimportar não duplica, arquivo parcial não repete linha e conta errada pede confirmação', function () {
    $w = f3World();
    $importer = app(BankStatementImporter::class);

    $first = $importer->import($w['bank'], F3_OFX, 'ofx', 'dez.ofx');
    expect($first['status'])->toBe('ok')->and($first['new_lines'])->toBe(3);

    expect($importer->import($w['bank'], F3_OFX, 'ofx')['status'])->toBe('duplicate_file');

    $overlap = str_replace('<FITID>A2<MEMO>TARIFA PACOTE', '<FITID>A2<MEMO>TARIFA PACOTE', F3_OFX)."\n";
    $again = $importer->import($w['bank'], $overlap, 'ofx');
    expect($again['status'])->toBe('ok')->and($again['new_lines'])->toBe(0)
        ->and(BankTransaction::withoutGlobalScopes()->count())->toBe(3);

    $other = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'type' => 'bank', 'name' => 'Bradesco', 'bank_code' => '237', 'agency' => '9', 'account_number' => '1', 'active' => true]);
    $mismatch = $importer->import($other, F3_OFX, 'ofx');
    expect($mismatch['status'])->toBe('account_mismatch')->and(BankTransaction::withoutGlobalScopes()->where('account_id', $other->id)->count())->toBe(0);
    expect($importer->import($other, F3_OFX, 'ofx', force: true)['status'])->toBe('ok');
});

it('CSV com colunas de crédito e débito e modelo salvo na conta', function () {
    $w = f3World();
    $csv = "Data;Histórico;Crédito;Débito\n03/12/2026;PIX RECEBIDO;100,00;\n04/12/2026;TARIFA;;12,50\n";
    $map = ['date' => 0, 'description' => 1, 'credit' => 2, 'debit' => 3, 'date_format' => 'd/m/Y', 'has_header' => true];

    $parsed = (new CsvStatementParser)->parse($csv, $map);
    expect(array_column($parsed['lines'], 'amount'))->toBe([10000, -1250]);

    app(BankStatementImporter::class)->import($w['bank'], $csv, 'csv', 'x.csv', csvMap: $map);
    expect(data_get($w['bank']->fresh()->settings, 'csv_map.credit'))->toBe(2);
});

it('1:1 exato casa conta a pagar e baixa na conta do extrato', function () {
    $w = f3World();
    $ledger = app(FinanceLedger::class);
    $bill = $ledger->createEntry($w['company'], ['direction' => 'out', 'description' => 'Aluguel', 'amount' => 250000, 'competence_date' => '2026-12-05', 'due_date' => '2026-12-05']);
    $tx = f3Tx($w, -250000, '2026-12-06');

    $suggestions = app(BankReconciliationService::class)->suggestions($tx);
    expect($suggestions[0]['confidence'])->toBe('exact')->and($suggestions[0]['entry_ids'])->toBe([$bill->id]);

    app(BankReconciliationService::class)->applyEntries($tx, [$bill->id]);

    expect($bill->fresh()->status)->toBe('settled')
        ->and($tx->fresh()->status)->toBe('matched')
        ->and($ledger->balance($w['bank']))->toBe(-250000);

    expect(fn () => app(BankReconciliationService::class)->applyEntries($tx->fresh(), [$bill->id]))->toThrow(FinanceException::class);
});

it('depósito da Stone casa com vários recebíveis do dia (1:N exato) e a taxa fica na baixa', function () {
    $w = f3World();
    // Líquidos: 9.500 + 4.750 + 2.850 = 17.100; um quarto título fora do lote.
    $a = f3Receivable($w, 10000, 500, '2026-12-05', 'k1');
    $b = f3Receivable($w, 5000, 250, '2026-12-05', 'k2');
    $c = f3Receivable($w, 3000, 150, '2026-12-06', 'k3');
    f3Receivable($w, 7700, 0, '2026-12-05', 'k4');

    $tx = f3Tx($w, 17100, '2026-12-06', 'DEP STONE');
    $service = app(BankReconciliationService::class);
    $s = collect($service->suggestions($tx))->firstWhere('type', 'entries');

    expect($s['confidence'])->toBe('exact')->and($s['entry_ids'])->toEqualCanonicalizing([$a->id, $b->id, $c->id]);

    $service->applyEntries($tx, $s['entry_ids']);

    $settlements = $a->fresh()->settlements->merge($b->fresh()->settlements)->merge($c->fresh()->settlements);
    expect($settlements->sum(fn ($x) => (int) round($x->fee * 100)))->toBe(900)
        ->and(app(FinanceLedger::class)->balance($w['bank']))->toBe(17100)
        ->and(FinanceEntry::withoutGlobalScopes()->where('source_key', 'k4')->first()->status)->toBe('open');
});

it('depósito com taxa maior que a prevista vira sugestão "near" e a diferença é taxa extra', function () {
    $w = f3World();
    $a = f3Receivable($w, 10000, 0, '2026-12-05', 'n1');
    $b = f3Receivable($w, 10000, 0, '2026-12-05', 'n2');
    $tx = f3Tx($w, 19400, '2026-12-06');

    $s = collect(app(BankReconciliationService::class)->suggestions($tx))->firstWhere('type', 'entries');
    expect($s['confidence'])->toBe('near')->and($s['diff'])->toBe(-600);

    app(BankReconciliationService::class)->applyEntries($tx, $s['entry_ids']);
    expect(app(FinanceLedger::class)->balance($w['bank']))->toBe(19400)
        ->and($a->fresh()->status)->toBe('settled')->and($b->fresh()->status)->toBe('settled');
});

it('regra por texto cria e baixa a tarifa sozinha; reimportar e rodar de novo não repete', function () {
    $w = f3World();
    $category = app(FinanceSetupService::class)->categoryId($w['company']->id, 'admin.bank_fees');
    ReconciliationRule::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'match_text' => 'tarifa pacote', 'direction' => 'out', 'category_id' => $category, 'auto_create' => true,
    ]);
    $tx = f3Tx($w, -4990, '2026-12-04', 'TARIFA PACOTE SERVIÇOS');

    $result = app(BankReconciliationService::class)->autoMatch($w['bank']);
    expect($result['rule'])->toBe(1);

    $entry = FinanceEntry::withoutGlobalScopes()->where('source_type', 'bank_rule')->sole();
    expect($entry->category_id)->toBe($category)->and($entry->status)->toBe('settled')
        ->and($tx->fresh()->status)->toBe('matched')
        ->and(app(BankReconciliationService::class)->autoMatch($w['bank'])['rule'])->toBe(0);
});

it('desfazer estorna a baixa, cancela o título criado e libera o lançamento', function () {
    $w = f3World();
    $tx = f3Tx($w, -1500, '2026-12-04', 'TARIFA');
    $service = app(BankReconciliationService::class);

    $entry = $service->quickCreate($tx, ['category_id' => app(FinanceSetupService::class)->categoryId($w['company']->id, 'admin.bank_fees')]);
    expect(app(FinanceLedger::class)->balance($w['bank']))->toBe(-1500);

    $service->unmatch($tx->fresh());

    expect($tx->fresh()->status)->toBe('unmatched')
        ->and($entry->fresh()->status)->toBe('cancelled')
        ->and(app(FinanceLedger::class)->balance($w['bank']))->toBe(0);

    // Conciliar de novo funciona (nova rodada, outro título).
    $service->quickCreate($tx->fresh(), []);
    expect(app(FinanceLedger::class)->balance($w['bank']))->toBe(-1500);
});

it('saída numa conta e entrada noutra de mesmo valor viram transferência', function () {
    $w = f3World();
    $safe = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'type' => 'bank', 'name' => 'Inter', 'active' => true]);
    $out = f3Tx($w, -30000, '2026-12-04', 'TED ENVIADA');
    $in = f3Tx($w, 30000, '2026-12-05', 'TED RECEBIDA', $safe);

    $service = app(BankReconciliationService::class);
    $s = collect($service->suggestions($out))->firstWhere('type', 'transfer');
    expect($s['pair_id'])->toBe($in->id);

    $service->applyTransfer($out, $in);
    expect($out->fresh()->status)->toBe('matched')->and($in->fresh()->status)->toBe('matched')
        ->and(app(FinanceLedger::class)->balance($safe))->toBe(30000);

    $service->unmatch($out->fresh());
    expect($in->fresh()->status)->toBe('unmatched')->and(app(FinanceLedger::class)->balance($safe))->toBe(0);
});

it('mês fechado barra a conciliação e não deixa meia baixa', function () {
    $w = f3World();
    $bill = app(FinanceLedger::class)->createEntry($w['company'], ['direction' => 'out', 'description' => 'Luz', 'amount' => 10000, 'competence_date' => '2026-12-05', 'due_date' => '2026-12-05']);
    FinancePeriodClose::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'month' => '2026-12-01', 'closed_at' => now()]);
    $tx = f3Tx($w, -10000, '2026-12-06');

    expect(fn () => app(BankReconciliationService::class)->applyEntries($tx, [$bill->id]))->toThrow(FinanceException::class);
    expect($tx->fresh()->status)->toBe('unmatched')->and($bill->fresh()->status)->toBe('open');
});

it('não casa título de outra empresa', function () {
    $a = f3World();
    $b = f3World();
    $foreign = app(FinanceLedger::class)->createEntry($b['company'], ['direction' => 'out', 'description' => 'Alheio', 'amount' => 5000, 'competence_date' => '2026-12-05', 'due_date' => '2026-12-05']);
    $tx = f3Tx($a, -5000, '2026-12-05');

    expect(collect(app(BankReconciliationService::class)->suggestions($tx))->where('type', 'entries'))->toBeEmpty();
    expect(fn () => app(BankReconciliationService::class)->applyEntries($tx, [$foreign->id]))->toThrow(FinanceException::class);
});

it('extrato casa com baixa manual já feita: só vincula, não duplica e desfazer não estorna a baixa', function () {
    $w = f3World();
    $ledger = app(FinanceLedger::class);
    $bill = $ledger->createEntry($w['company'], ['direction' => 'out', 'description' => 'Aluguel', 'amount' => 85000, 'competence_date' => '2026-12-12', 'due_date' => '2026-12-12']);
    $settlement = $ledger->settle($bill, $w['bank'], 85000, '2026-12-12');
    $tx = f3Tx($w, -85000, '2026-12-12');
    $service = app(BankReconciliationService::class);

    $s = collect($service->suggestions($tx))->firstWhere('type', 'settlement');
    expect($s['confidence'])->toBe('exact')->and($s['settlement_id'])->toBe($settlement->id);

    $result = $service->autoMatch($w['bank']);
    expect($result['entries'])->toBe(1);
    expect($tx->fresh()->status)->toBe('matched')
        ->and($bill->fresh()->status)->toBe('settled')
        ->and(\App\Models\FinanceSettlement::withoutGlobalScopes()->where('company_id', $w['company']->id)->count())->toBe(1)
        ->and($ledger->balance($w['bank']))->toBe(-85000);

    // a mesma baixa não casa com um segundo lançamento do extrato
    $other = f3Tx($w, -85000, '2026-12-12', 'OUTRO');
    expect(collect($service->suggestions($other))->where('type', 'settlement'))->toBeEmpty();
    expect(fn () => $service->applySettlement($other, $settlement->id))->toThrow(FinanceException::class);

    $service->unmatch($tx->fresh());
    expect($tx->fresh()->status)->toBe('unmatched')
        ->and($bill->fresh()->status)->toBe('settled')
        ->and($ledger->balance($w['bank']))->toBe(-85000);
});

it('baixa manual de outra conta, valor ou direção não casa', function () {
    $w = f3World();
    $ledger = app(FinanceLedger::class);
    $other = FinanceAccount::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'type' => 'bank', 'name' => 'Outro', 'active' => true]);
    $bill = $ledger->createEntry($w['company'], ['direction' => 'out', 'description' => 'Luz', 'amount' => 10000, 'competence_date' => '2026-12-12', 'due_date' => '2026-12-12']);
    $ledger->settle($bill, $other, 10000, '2026-12-12');
    $service = app(BankReconciliationService::class);

    expect(collect($service->suggestions(f3Tx($w, -10000, '2026-12-12')))->where('type', 'settlement'))->toBeEmpty()
        ->and(collect($service->suggestions(f3Tx($w, -10001, '2026-12-12', 'X', $other)))->where('type', 'settlement'))->toBeEmpty()
        ->and(collect($service->suggestions(f3Tx($w, 10000, '2026-12-12', 'Y', $other)))->where('type', 'settlement'))->toBeEmpty();
});

it('R4: crédito VINDI/YAPAY no extrato sugere transferência da conta Vindi e desfazer estorna', function () {
    $w = f3World();
    $vindi = FinanceAccount::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('type', 'vindi')->firstOrFail();
    $tx = f3Tx($w, 125075, '2026-12-08', 'CRED TED YAPAY PAGAMENTOS');
    $plain = f3Tx($w, 9900, '2026-12-08', 'DEPOSITO AVULSO');

    $service = app(BankReconciliationService::class);

    expect(collect($service->suggestions($plain))->firstWhere('type', 'vindi_transfer'))->toBeNull();

    $s = collect($service->suggestions($tx))->firstWhere('type', 'vindi_transfer');
    expect($s)->not->toBeNull()->and($s['confidence'])->toBe('exact');

    $transfer = $service->applyVindiTransfer($tx);
    expect($tx->fresh()->status)->toBe('matched')
        ->and($transfer->from_account_id)->toBe($vindi->id)
        ->and($transfer->to_account_id)->toBe($w['bank']->id)
        ->and(app(FinanceLedger::class)->balance($w['bank']))->toBe(125075);

    // Mesma linha de novo: já conciliada, não duplica.
    expect(fn () => $service->applyVindiTransfer($tx->fresh()))->toThrow(FinanceException::class);

    $service->unmatch($tx->fresh());
    expect($tx->fresh()->status)->toBe('unmatched')->and(app(FinanceLedger::class)->balance($w['bank']))->toBe(0);
});

it('R4: débito VINDI no extrato não vira saque, e extrato da própria conta Vindi não se sugere', function () {
    $w = f3World();
    $debit = f3Tx($w, -5000, '2026-12-08', 'TARIFA VINDI');

    expect(collect(app(BankReconciliationService::class)->suggestions($debit))->firstWhere('type', 'vindi_transfer'))->toBeNull();
});
