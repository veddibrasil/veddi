<?php

namespace App\Listeners;

use App\Events\NewOrderPlaced;
use App\Events\OrderAcceptedForProduction;
use App\Services\Printing\PrintQueue;

/**
 * Pedido de fora do PDV pronto pra produção vira via da cozinha/bar na fila de impressão:
 * na chegada quando entra já confirmado (NewOrderPlaced::$printOnArrival), senão no aceite.
 * Antes cada tela aberta imprimia ao receber o broadcast; agora uma só pega a via.
 */
class QueueProductionPrintJobs
{
    public function __construct(private readonly PrintQueue $queue) {}

    public function handleNewOrderPlaced(NewOrderPlaced $event): void
    {
        if ($event->printOnArrival) {
            $this->queue->queueProduction($event->order);
        }
    }

    public function handleOrderAccepted(OrderAcceptedForProduction $event): void
    {
        $this->queue->queueProduction($event->order);
    }
}
