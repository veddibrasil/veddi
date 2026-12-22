<?php

use App\Enums\OrderChannel;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Services\Finance\Bank\BankStatementImporter;
use App\Services\Finance\ChannelProfitabilityService;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\FinanceSetupService;
use App\Services\Finance\Marketplace\MarketplaceSettlementCsvParser;
use App\Services\Finance\Marketplace\MarketplaceSettlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../../Support/isolated-console.php';
if (! preg_match('/^veddi_test_[a-f0-9]+$/D', DB::getDatabaseName()) || DB::getDriverName() !== 'mysql') {
    throw new RuntimeException('Use o banco MySQL descartável.');
}
if (! Schema::hasIndex('finance_marketplace_settlements', 'finance_settlement_csv_row_unique', 'unique')) {
    throw new RuntimeException('Falta o índice único do repasse.');
}
ob_start();
require __DIR__.'/../../Browser/finance/seed.php';
ob_end_clean();
$company->forceFill(['finance_module_enabled' => true])->save();
app(FinanceSetupService::class)->ensure($company);
$bank = FinanceAccount::create(['company_id' => $company->id, 'type' => 'bank', 'name' => 'Banco', 'active' => true]);
$category = FinanceCategory::where('dre_group', 'gross_revenue')->firstOrFail();
$volume = max(1, (int) $argv[1]);
$batch = max(1, (int) $argv[2]);
$from = \Illuminate\Support\Carbon::today();
$to = $from->copy()->addDays(30);
$base = ['company_id' => $company->id, 'branch_id' => $branch->id, 'created_at' => now(), 'updated_at' => now()];
foreach (array_chunk(range(1, $volume), 500) as $ids) {
    DB::table('finance_entries')->insert(array_map(fn ($id) => $base + [
        'description' => 'Venda '.$id, 'direction' => 'in', 'amount' => '100.00', 'category_id' => $category->id,
        'competence_date' => $from, 'due_date' => $to, 'status' => 'open', 'source_type' => 'manual',
    ], $ids));
    DB::table('orders')->insert(array_map(fn ($id) => $base + [
        'order_number' => 'IF'.$id, 'external_order_id' => 'IF-'.$id, 'subtotal' => '100.00', 'total' => '100.00',
        'delivery_fee' => 0, 'discount' => 0, 'fee' => 0, 'net_value' => 0, 'status' => 'preparing',
        'payment_method' => 'ifood', 'order_type' => 'delivery', 'channel' => 'ifood',
    ], $ids));
}

// Associa cada pedido ao título correspondente no banco recém-criado.
DB::table('orders')->orderBy('id')->chunkById(500, function ($orders) use ($company) {
    $entries = DB::table('finance_entries')->whereIn('description', $orders->map(fn ($order) => 'Venda '.$order->id))
        ->pluck('id', 'description');
    DB::table('finance_payment_postings')->insert($orders->map(fn ($order) => [
        'company_id' => $company->id, 'order_id' => $order->id, 'ref' => "order:{$order->id}:mkt",
        'entry_id' => $entries['Venda '.$order->id], 'gross' => '100.00', 'fee' => '12.35',
    ])->all());
});

$reports = app(FinanceReportService::class);
$statement = $settlement = '';
foreach (range(1, $batch) as $id) {
    $statement .= "01/12/2026;Pix $id;87,65\n";
    $settlement .= "IF-$id;100,00;12,35;87,65\n";
}
$cases = [
    'dre' => fn () => $reports->dre($company, $from, $to)['subtotals']['net_result'],
    'fluxo' => fn () => $reports->cashFlow($company, $from, $to)['closing'],
    'canais' => fn () => app(ChannelProfitabilityService::class)->build($company, $from, $to)['totals']['gross_cents'],
    'extrato' => fn () => app(BankStatementImporter::class)->import($bank, $statement, 'csv', csvMap: ['date' => 0, 'description' => 1, 'amount' => 2])['new_lines'],
    'repasse' => fn () => app(MarketplaceSettlementService::class)->reconcile($company, OrderChannel::Ifood,
        app(MarketplaceSettlementCsvParser::class)->parseSettlements($settlement, ['order' => 0, 'gross' => 1, 'commission' => 2, 'net' => 3])),
];
$queries = 0;
DB::listen(function () use (&$queries) {
    $queries++;
});
$result = ['mysql' => DB::selectOne('SELECT VERSION() AS version')->version, 'volume' => $volume, 'batch' => $batch, 'samples' => 20];
foreach ($cases as $name => $run) {
    $times = $counts = [];
    for ($i = 0; $i <= 20; $i++) {
        DB::beginTransaction();
        try {
            $queries = 0;
            $start = hrtime(true);
            $total = $run();
            if ($i === 0) {
                $baseline = $total;

                continue;
            }
            $times[] = (hrtime(true) - $start) / 1e6;
            $counts[] = $queries;
            if ($baseline !== $total) {
                throw new RuntimeException("Total instável em $name");
            }
        } finally {
            DB::rollBack();
        }
    }
    if (($name === 'extrato' && $baseline !== $batch)
        || ($name === 'repasse' && $baseline['matched'] !== min($batch, $volume))) {
        throw new RuntimeException("Quantidade importada inesperada em $name");
    }
    sort($times);
    sort($counts);
    $result[$name] = ['p95_ms' => round($times[18], 2), 'p95_queries' => $counts[18], 'total' => $baseline];
}
$migration = require __DIR__.'/../../../database/migrations/2027_03_05_000001_add_csv_row_hash_to_finance_marketplace_settlements.php';
$migration->down();
if (Schema::hasColumn('finance_marketplace_settlements', 'csv_row_hash')) {
    throw new RuntimeException('Falha na reversão do índice.');
}
$migration->up();
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
