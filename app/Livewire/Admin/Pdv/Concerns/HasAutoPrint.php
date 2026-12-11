<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\Models\BranchPrinter;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/** Compartilhado entre Terminal (HasPaymentFlow) e TabTerminal (HasOpenTabs) — os dois pagam um pedido. */
trait HasAutoPrint
{
    public function getListeners(): array
    {
        $companyId = app()->bound('current.company') ? app('current.company')->id : null;

        return $companyId
            ? [
                "echo-private:orders.{$companyId},NewOrderPlaced" => 'onOrderBroadcastReceived',
                "echo-private:orders.{$companyId},OrderAcceptedForProduction" => 'onOrderAcceptedBroadcast',
                "echo-private:orders.{$companyId},TabOrderSentToProduction" => 'onTabOrderSentToProductionBroadcast',
            ]
            : [];
    }

    /**
     * Pedido nascido fora do PDV (chat, iFood, 99Food, Keeta) chegou já aceito (sem passar pelo
     * aceite): imprime agora. Os que esperam aceite imprimem em {@see onOrderAcceptedBroadcast()}.
     */
    public function onOrderBroadcastReceived(array $event): void
    {
        if (! ($event['print_on_arrival'] ?? false)) {
            return;
        }

        $this->autoPrintProductionTicket($event);
    }

    /** Pedido de fora do PDV foi aceito (em qualquer tela, app da plataforma ou automático): imprime a via. */
    public function onOrderAcceptedBroadcast(array $event): void
    {
        $this->autoPrintProductionTicket($event);
    }

    /**
     * Se a filial aberta nesta tela tem impressora ativa com auto_print em cozinha/bar, dispara o
     * cupom sozinho, sem esperar o operador clicar em nada. Pedido com order_type 'pdv' é
     * ignorado aqui: ele já tem seu próprio gatilho de impressão local (pagamento no balcão ou
     * "Finalizar Pedido" na comanda) — reagir ao broadcast dele também duplicaria a via.
     *
     * Não há trava de "só a primeira tela imprime": se a empresa tiver mais de uma tela
     * de PDV aberta na filial, cada uma tenta imprimir com a impressora que tiver
     * pareada no próprio QZ Tray. Preferimos o risco raro de via duplicada (duas telas
     * realmente pareadas com a mesma impressora) a uma tela sem impressora nenhuma
     * "ganhar a corrida" e o pedido nunca sair impresso em lugar nenhum.
     */
    private function autoPrintProductionTicket(array $event): void
    {
        if (($event['order_type'] ?? null) === 'pdv') {
            return;
        }

        if ((int) ($event['branch_id'] ?? 0) !== (int) $this->selectedBranchId) {
            return;
        }

        $stations = collect([
            'cozinha' => $event['is_kitchen'] ?? false,
            'bar' => $event['is_bar'] ?? false,
        ])->filter()->keys()->values();

        if ($stations->isEmpty()) {
            return;
        }

        $printers = BranchPrinter::where('branch_id', $this->selectedBranchId)
            ->where('auto_print', true)
            ->where('active', true)
            ->whereIn('station', $stations)
            ->pluck('station')
            ->values();

        if ($printers->isEmpty()) {
            return;
        }

        $this->dispatch('order-paid', orderId: $event['order_id'], stations: $printers, printFiscalNote: false);
    }

    /**
     * Garçom mandou a comanda pra produção — pode ter clicado do celular, sem QZ Tray.
     * Toda tela de PDV aberta na filial recebe o broadcast e tenta imprimir com a
     * impressora que tiver pareada; mesma lógica de {@see onOrderBroadcastReceived()}
     * sobre não travar em "só a primeira imprime".
     */
    public function onTabOrderSentToProductionBroadcast(array $event): void
    {
        if ((int) ($event['branch_id'] ?? 0) !== (int) $this->selectedBranchId) {
            Log::channel('orders')->info('[auto-print] broadcast TabOrderSentToProduction recebido, mas filial não bate — ignorado nesta tela', [
                'order_id' => $event['order_id'] ?? null,
                'event_branch_id' => $event['branch_id'] ?? null,
                'this_branch_id' => $this->selectedBranchId,
            ]);

            return;
        }

        $stations = collect($event['stations'] ?? [])->values();

        if ($stations->isEmpty()) {
            Log::channel('orders')->info('[auto-print] broadcast TabOrderSentToProduction recebido sem estações — nada a imprimir', [
                'order_id' => $event['order_id'] ?? null,
                'branch_id' => $this->selectedBranchId,
            ]);

            return;
        }

        Log::channel('orders')->info('[auto-print] broadcast TabOrderSentToProduction recebido nesta tela, repassando pro JS imprimir', [
            'order_id' => $event['order_id'],
            'branch_id' => $this->selectedBranchId,
            'stations' => $stations->all(),
        ]);

        $this->dispatch(
            'tab-order-finalized',
            orderId: $event['order_id'],
            stations: $stations,
            batchId: $event['batch_id'] ?? null,
        );
    }

    /**
     * Manda pro JS quais impressoras da filial imprimem sozinhas — sem isso o
     * front teria que descobrir a config de auto_print com uma chamada extra
     * antes de poder imprimir o cupom assim que a tela de sucesso aparece.
     * $printFiscalNote = a emissão foi enfileirada agora (caixa marcou "Emitir e
     * imprimir nota fiscal", ver HasCheckoutFiscalNote); o JS espera a autorização
     * e imprime — por isso o evento dispara mesmo sem impressora com auto_print.
     *
     * $includeReceiptStations=false pro fechamento de comanda: a via de cozinha/bar
     * já saiu no botão "Finalizar Pedido", reimprimir no fechamento duplicaria a
     * via — só a nota fiscal (se marcada) importa nesse momento.
     */
    private function dispatchAutoPrintPayload(Order $order, bool $includeReceiptStations = true, bool $printFiscalNote = false): void
    {
        $printers = $includeReceiptStations
            ? $order->branch->printers()
                ->where('auto_print', true)
                ->where('active', true)
                ->get(['station'])
                ->pluck('station')
                ->values()
            : collect();

        if ($printers->isEmpty() && ! $printFiscalNote) {
            return;
        }

        $this->dispatch('order-paid', orderId: $order->id, stations: $printers, printFiscalNote: $printFiscalNote);
    }
}
