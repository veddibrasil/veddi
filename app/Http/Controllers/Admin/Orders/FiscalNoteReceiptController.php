<?php

namespace App\Http\Controllers\Admin\Orders;

use App\Http\Controllers\Controller;
use App\Models\BranchPrinter;
use App\Models\Order;
use App\Support\Printing\ThermalReceiptPaper;

/**
 * DANFE da NFC-e em PDF de bobina (mesmo esquema do cupom) — é o que o botão "Imprimir"
 * manda pra impressão do navegador quando a filial não tem térmica pelo QZ Tray.
 */
class FiscalNoteReceiptController extends Controller
{
    public function __invoke(Order $order)
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            $canView = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            $canView = ($user->hasPermission('orders.view', $company)
                || $user->hasPermission('pdv.operate', $company))
                && $user->canAccessBranch($company, $order->branch_id);
        } else {
            $canView = false;
        }

        abort_unless($canView, 403);

        $order->load(['items', 'branch.printers', 'activeFiscalNote']);

        $note = $order->activeFiscalNote;

        abort_unless($note && $note->status === 'authorized' && $note->model !== '55', 404);

        $company = app()->bound('current.company') ? app('current.company') : null;

        $qrCode = $note->qrCodeDataUri();

        $printer = BranchPrinter::fiscalNotePrinter($order->branch->printers);
        $paperWidth = (int) ($printer?->paper_width ?: $order->branch->receiptPaperWidth('geral'));

        $columns = $printer ? $printer->receiptColumns() : $order->branch->receiptColumns('geral');

        $pdf = ThermalReceiptPaper::pdf('livewire.admin.orders.receipt-fiscal-note', compact('order', 'note', 'company', 'qrCode'), $paperWidth, $columns);

        return $pdf->stream('nfce-'.$order->order_number.'.pdf');
    }
}
