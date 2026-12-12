<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class RecordOperationalHeartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $queueName)
    {
        $this->onQueue($queueName);
    }

    public function handle(): void
    {
        Cache::put('operations:worker:'.$this->queueName, now()->timestamp, now()->addDay());
    }
}
