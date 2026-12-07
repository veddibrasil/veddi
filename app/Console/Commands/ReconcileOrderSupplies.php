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
        $hours = (int) $this->option('hours');
        $companyId = $this->option('company');

        $query = Order::withoutGlobalScopes()
            ->whereHas('company', fn ($q) => $q->where('stock_module_enabled', true))
            ->where('updated_at', '>=', now()->subHours($hours))
            ->whereNotIn('status', ['pending']); // pending sem itens não tem insumo para reconciliar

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
