<?php

$app = require __DIR__.'/../../Support/isolated-console.php';
$fixture = json_decode(file_get_contents(getenv('SC').'/fixtures.json'), true, flags: JSON_THROW_ON_ERROR);
$payments = \App\Models\Payment::withoutGlobalScopes();
$actual = [
    'stock' => (int) \Illuminate\Support\Facades\DB::table('branch_product')->value('quantity'),
    'stock_movements' => \App\Models\StockMovement::withoutGlobalScopes()->count(),
    'terminal_payments' => (clone $payments)->where('payment_gateway', 'connecttef')->count(),
    'balance_payments' => (clone $payments)->where('order_id', $fixture['orders'][4])->count(),
    'balance_paid' => (float) (clone $payments)->where('order_id', $fixture['orders'][4])->where('status', 'paid')->sum('amount'),
];
$expected = ['stock' => 0, 'stock_movements' => 1, 'terminal_payments' => 1, 'balance_payments' => 1, 'balance_paid' => 8.0];
if ($actual !== $expected) {
    throw new RuntimeException('Concurrency invariant failed: '.json_encode($actual));
}
echo json_encode($actual, JSON_THROW_ON_ERROR);
