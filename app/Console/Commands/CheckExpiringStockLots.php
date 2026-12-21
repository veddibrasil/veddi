<?php

namespace App\Console\Commands;

use App\Services\Supply\StockLotService;
use Illuminate\Console\Command;

class CheckExpiringStockLots extends Command
{
    protected $signature = 'stock:check-expiring-lots';

    protected $description = 'Marca lotes vencidos e gera alertas de validade no estoque (M-Est-1).';

    public function handle(StockLotService $service): int
    {
        if (! config('stock.fefo_enabled', true)) {
            return self::SUCCESS;
        }

        $stats = $service->checkExpiringLots();
        $this->info("Lotes vencidos: {$stats['expired']} | Empresas avisadas: {$stats['alerted_companies']}");

        return self::SUCCESS;
    }
}
