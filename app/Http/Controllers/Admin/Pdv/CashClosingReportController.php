<?php

namespace App\Http\Controllers\Admin\Pdv;

use App\Http\Controllers\Controller;
use App\Models\PdvCashSession;
use App\Services\Pdv\CashClosingReportService;
use App\Support\Printing\ThermalReceiptPaper;

class CashClosingReportController extends Controller
{
    public function __invoke(PdvCashSession $cashSession, CashClosingReportService $service)
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless($company, 403);
        abort_unless($company->pdv_module_enabled, 403, 'Módulo PDV não está habilitado para esta empresa.');
        abort_unless($user?->hasPermission('pdv.operate', $company), 403);
        abort_unless($user->roleForCompany($company) !== 'caixa', 403);
        abort_unless($user->canAccessBranch($company, $cashSession->branch_id), 403);
        abort_unless($cashSession->closed_at, 404);

        $cashSession->loadMissing('branch.printers');

        $report = $service->build($cashSession);

        $paperWidth = $cashSession->branch->receiptPaperWidth('geral');

        $pdf = ThermalReceiptPaper::pdf('livewire.admin.pdv.cash-closing-receipt', [
            'report' => $report,
            'company' => $company,
        ], $paperWidth, $cashSession->branch->receiptColumns('geral'));

        return $pdf->stream('fechamento-caixa-'.$cashSession->id.'.pdf');
    }
}
