<?php

namespace App\Jobs;

use App\Services\SuperAdmin\CompanyHealthScorer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ComputeCompanyHealthJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(CompanyHealthScorer $scorer): void
    {
        if (! config('platform.health_enabled', true)) {
            return;
        }

        $scorer->scoreAll();
    }
}
