<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Via nova na fila de impressão da filial. Só antecipa a consulta das telas (PDV e fila da
 * cozinha/bar): quem decide quem imprime é o claim em App\Services\Printing\PrintQueue.
 * Sem dado do pedido no payload, só ids.
 */
class PrintJobQueued implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public int $companyId,
        public int $branchId,
        public string $station,
        public int $printJobId,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('orders.'.$this->companyId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'PrintJobQueued';
    }

    public function broadcastWith(): array
    {
        return [
            'print_job_id' => $this->printJobId,
            'branch_id' => $this->branchId,
            'station' => $this->station,
        ];
    }
}
