<?php

$app = require __DIR__.'/../../Support/isolated-console.php';

echo json_encode([
    'payments' => \App\Models\Payment::withoutGlobalScopes()->orderBy('id')->get([
        'id', 'order_id', 'amount', 'status', 'payment_gateway', 'terminal_charge_id', 'card_type',
    ]),
    'orders' => \App\Models\Order::withoutGlobalScopes()->orderBy('id')->get(['id', 'total', 'status', 'is_open_tab']),
    'events' => \App\Models\CardTerminalEvent::count(),
    'stock' => \Illuminate\Support\Facades\DB::table('branch_product')->value('quantity'),
    'failed_jobs' => \Illuminate\Support\Facades\DB::table('failed_jobs')->count(),
    'queued_jobs' => \Illuminate\Support\Facades\DB::table('jobs')->count(),
    'workers' => collect(config('operations.queues'))->mapWithKeys(fn ($queue) => [
        $queue => \Illuminate\Support\Facades\Cache::get('operations:worker:'.$queue),
    ]),
], JSON_THROW_ON_ERROR);
