<?php

$app = require __DIR__.'/../../Support/isolated-console.php';
foreach (config('operations.queues') as $queue) {
    \Illuminate\Support\Facades\Cache::forget('operations:worker:'.$queue);
}
\Illuminate\Support\Facades\Artisan::call('operations:heartbeat');
