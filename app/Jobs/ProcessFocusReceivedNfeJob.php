<?php

namespace App\Jobs;

use App\Models\CompanyFiscalConfig;
use App\Services\Supply\FocusReceivedNfeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessFocusReceivedNfeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly int $fiscalConfigId,
        public readonly array $payload,
    ) {}

    public function handle(FocusReceivedNfeService $service): void
    {
        $config = CompanyFiscalConfig::withoutGlobalScopes()->find($this->fiscalConfigId);

        if (! $config || ! $config->received_nfe_enabled) {
            return;
        }

        try {
            $service->processReceivedNote($config, $this->payload);
        } catch (\Throwable $e) {
            Log::channel('stock')->error('ProcessFocusReceivedNfeJob falhou', [
                'fiscal_config_id' => $this->fiscalConfigId,
                'company_id' => $config->company_id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
