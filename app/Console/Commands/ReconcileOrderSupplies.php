<?php

namespace App\Console\Commands;

use App\Jobs\SyncOrderSuppliesJob;
use App\Models\Order;
use Illuminate\Console\Command;

class ReconcileOrderSupplies extends Command
{
    protected $signature = 'stock:reconcile-orders
                            {--hours=48 : Pedidos alterados nas últimas N horas}
                            {--company= : ID de uma empresa específica}';

    protected $description = 'Reprocessa o consumo de insumos dos pedidos recentes (rede de segurança).';

    public function handle(): int
    {
        if (! config('stock.enabled')) {
            return self::SUCCESS;
        }

        $hours = (int) $this->option('hours');
        $companyId = $this->option('company');

        // Inclui pedidos pending que já tenham itens (ex.: comandas abertas e pagamento na entrega).
        $query = Order::withoutGlobalScopes()
            ->whereHas('company', fn ($q) => $q->where('stock_module_enabled', true))
            ->whereHas('items')
            ->where('updated_at', '>=', now()->subHours($hours));

        if ($companyId) {
            $query->where('company_id', (int) $companyId);
        }

        $count = 0;
        $query->select('id')->chunkById(100, function ($orders) use (&$count) {
            foreach ($orders as $order) {
                SyncOrderSuppliesJob::dispatch($order->id);
                $count++;
            }
        });

        $this->info("Enfileirados {$count} pedidos para reconciliação.");

        return self::SUCCESS;
    }
}
