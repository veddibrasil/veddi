<?php

namespace App\Services\Pdv;

use App\Models\Order;
use App\Services\Printing\PrintQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Envio da comanda para a produção ("Finalizar Pedido"), compartilhado pelo PDV/garçom e pelo
 * pedido do QR Code da mesa. Na 1ª vez manda a comanda inteira; nos envios seguintes só os
 * itens/quantidades novos de cada estação (cozinha/bar). Com $reprintAll reimprime tudo.
 */
class TabProductionService
{
    public const RESULT_EMPTY = 'empty';

    public const RESULT_NOTHING_PENDING = 'nothing_pending';

    public const RESULT_SENT = 'sent';

    /**
     * @return array{result: string, incremental: bool, stations: list<string>}
     */
    public function send(Order $order, bool $reprintAll = false): array
    {
        $order->load('items.product.category');

        if ($order->items->isEmpty()) {
            return ['result' => self::RESULT_EMPTY, 'incremental' => false, 'stations' => []];
        }

        $alreadySentBefore = $order->production_sent_at !== null;
        $pendingByStation = ['cozinha' => [], 'bar' => []];

        foreach ($order->items as $item) {
            foreach (['cozinha', 'bar'] as $station) {
                $pendingQty = $item->pendingQuantityForStation($station);
                if ($pendingQty > 0) {
                    $pendingByStation[$station][] = [
                        'item_id' => $item->id,
                        'qty' => $pendingQty,
                    ];
                }
            }
        }

        $hasAnyPending = $pendingByStation['cozinha'] !== [] || $pendingByStation['bar'] !== [];

        if (! $reprintAll && ! $hasAnyPending) {
            return ['result' => self::RESULT_NOTHING_PENDING, 'incremental' => false, 'stations' => []];
        }

        // Registra envio à produção (timestamp geral + contadores por item/estação) atomicamente.
        DB::transaction(function () use ($order) {
            if ($order->production_sent_at === null) {
                $order->update(['production_sent_at' => now()]);
            }

            foreach ($order->items as $item) {
                $updates = [];

                if ($item->matchesStation('cozinha') && (int) $item->kitchen_sent_quantity < $item->quantity) {
                    $updates['kitchen_sent_quantity'] = $item->quantity;
                }
                if ($item->matchesStation('bar') && (int) $item->bar_sent_quantity < $item->quantity) {
                    $updates['bar_sent_quantity'] = $item->quantity;
                }

                if ($updates !== []) {
                    $item->update($updates);
                }
            }
        });

        $incremental = ! $reprintAll && $alreadySentBefore;

        $activePrinters = $order->branch->printers()
            ->where('active', true)
            ->whereIn('station', ['cozinha', 'bar'])
            ->get(['station'])
            ->pluck('station');

        $stations = $activePrinters
            ->filter(fn (string $station) => $reprintAll
                ? $order->hasItemsForStation($station)
                : ($pendingByStation[$station] !== [])
            )
            ->values();

        // Fila de impressão em vez de broadcast pras telas: quem clica pode ser o garçom no
        // celular (ou o cliente, no QR da mesa), sem QZ Tray, e com várias telas abertas cada uma
        // imprimia a sua via. A via fica na fila da filial e só a tela com a impressora da estação
        // neste computador pega. A via guarda os itens e quantidades deste envio: se sair
        // atrasada, depois de outro envio, não repete o que entrou depois. "Reimprimir tudo" leva
        // a comanda inteira.
        if ($stations->isNotEmpty()) {
            $jobs = app(PrintQueue::class)->queueTab(
                $order,
                $stations->mapWithKeys(fn (string $station) => [$station => $reprintAll ? null : $pendingByStation[$station]])->all(),
                incremental: $incremental,
            );

            Log::channel('orders')->info('[print-queue] Finalizar Pedido: vias de produção na fila', [
                'order_id' => $order->id,
                'branch_id' => $order->branch_id,
                'stations' => $stations->all(),
                'print_job_ids' => $jobs->pluck('id')->all(),
                'incremental' => $incremental,
                'reprint' => $reprintAll,
            ]);
        } else {
            Log::channel('orders')->info('[print-queue] Finalizar Pedido: nenhuma impressora ativa de cozinha/bar com item, nada na fila', [
                'order_id' => $order->id,
                'branch_id' => $order->branch_id,
            ]);
        }

        return ['result' => self::RESULT_SENT, 'incremental' => $incremental, 'stations' => $stations->all()];
    }
}
