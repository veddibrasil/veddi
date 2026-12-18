<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\Livewire\Admin\Concerns\HasPrinterPanel;
use App\Models\Order;
use App\Services\Printing\PrintQueue;
use App\Support\Printing\PrintAccess;
use Livewire\Attributes\Computed;

/**
 * Compartilhado entre Terminal (HasPaymentFlow) e TabTerminal (HasOpenTabs) — os dois pagam um pedido.
 *
 * Cupom e via de produção não saem mais desta tela direto: viram vias na fila da filial
 * (App\Services\Printing\PrintQueue) e quem imprime é a tela que tiver a impressora da
 * estação no próprio computador (resources/js/admin/print-agent.js), uma vez só.
 */
trait HasAutoPrint
{
    use HasPrinterPanel;

    /**
     * Filial e estações que esta tela pode imprimir da fila (lido por print-agent.js no
     * atributo data-print-agent). Sem acesso à impressão (ex.: garçom), a tela não imprime.
     *
     * @return array{company: int, branches: array<int, int>, stations: array<int, string>}|null
     */
    #[Computed]
    public function printAgentConfig(): ?array
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        if (! $company || ! $user || ! $this->selectedBranchId) {
            return null;
        }

        $stations = PrintAccess::stations($user, $company);
        if (! $stations) {
            return null;
        }

        return ['company' => (int) $company->id, 'branches' => [(int) $this->selectedBranchId], 'stations' => $stations];
    }

    /**
     * Venda paga: cupom/vias das impressoras com impressão automática entram na fila.
     * $printFiscalNote = a emissão foi enfileirada agora (caixa marcou "Emitir e imprimir nota
     * fiscal", ver HasCheckoutFiscalNote); a nota continua sendo impressa por esta tela, que
     * espera a autorização — por isso o evento dispara mesmo sem impressora com auto_print.
     *
     * $includeReceiptStations=false pro fechamento de comanda: a via de cozinha/bar
     * já saiu no botão "Finalizar Pedido", reimprimir no fechamento duplicaria a
     * via — só a nota fiscal (se marcada) importa nesse momento.
     */
    private function dispatchAutoPrintPayload(Order $order, bool $includeReceiptStations = true, bool $printFiscalNote = false): void
    {
        if ($includeReceiptStations) {
            app(PrintQueue::class)->queuePaidOrder($order);
        }

        if ($printFiscalNote) {
            $this->dispatch('order-paid', orderId: $order->id, stations: [], printFiscalNote: true);
        }
    }
}
