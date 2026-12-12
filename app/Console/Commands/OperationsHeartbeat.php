<?php

namespace App\Console\Commands;

use App\Jobs\RecordOperationalHeartbeat;
use App\Services\OperationalHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class OperationsHeartbeat extends Command
{
    protected $signature = 'operations:heartbeat';

    protected $description = 'Record scheduler activity and probe each operational queue';

    public function handle(OperationalHealth $health): int
    {
        Cache::put('operations:scheduler', now()->timestamp, now()->addDay());
        foreach (config('operations.queues', []) as $queue) {
            RecordOperationalHeartbeat::dispatch($queue);
        }
        $health->checks();

        return self::SUCCESS;
    }
}
