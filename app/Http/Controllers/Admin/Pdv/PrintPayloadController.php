<?php

namespace App\Http\Controllers\Admin\Pdv;

use App\Contracts\PrinterServiceInterface;
use App\Http\Controllers\Controller;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Order;
use App\Models\Scopes\CompanyScope;
use App\Services\Order\OrderClosingReportService;
use App\Services\Printing\PrintQueue;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class PrintPayloadController extends Controller
{
    public function receipt(Request $request, Order $order, ?string $station = null)
    {
        $this->authorizeAccess();

        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        if (! $user->isSuperAdmin()) {
            abort_unless($company && $user->canAccessBranch($company, $order->branch_id), 403);
        }

        $station = $station ?? 'geral';

        abort_unless(in_array($station, BranchPrinter::STATIONS, true), 404);

        $order->load(['items.product.category', 'customer', 'branch.printers', 'payment', 'coupon', 'attendant', 'activeFiscalNote']);

        $printer = $order->branch->printerForStation($station);

        Log::channel('orders')->info('[auto-print] navegador pediu payload de impressão', [
            'order_id' => $order->id,
            'branch_id' => $order->branch_id,
            'station' => $station,
            'printer_found' => (bool) $printer,
            'printer_active' => $printer?->active,
            'user_id' => auth()->id(),
        ]);

        abort_unless($printer && $printer->active, 404);

        $company = app()->bound('current.company') ? app('current.company') : null;

        $payload = app(PrinterServiceInterface::class)->buildOrderReceipt($order, $station, $company);

        return response()->json([
            'printer' => $this->printerPayload($printer),
            'payload' => base64_encode($payload),
        ]);
    }

    /**
     * Página de teste de largura de uma impressora (tela Filiais > Impressoras): o navegador envia
     * os bytes pelo QZ Tray e a pessoa confere no papel se a régua cabe em uma linha.
     */
    public function test(BranchPrinter $printer)
    {
        $user = auth()->user();

        if (! $user->isSuperAdmin()) {
            $company = app()->bound('current.company') ? app('current.company') : null;

            abort_unless($company && (int) $printer->company_id === (int) $company->id, 404);
            abort_unless($user->hasPermission('branches.update', $company) && $user->canAccessBranch($company, $printer->branch_id), 403);
        }

        return response()->json([
            'printer' => $this->printerPayload($printer),
            'payload' => base64_encode(app(PrinterServiceInterface::class)->buildTestPage($printer)),
        ]);
    }

    /**
     * Fechamento do dia agrega pedidos da empresa inteira (todas as filiais),
     * então só há impressora inequívoca pra mandar sozinho quando a empresa
     * tem exatamente uma filial ativa — com mais de uma, cai no 404 e o
     * front abre a tela de impressão manual (fallback), igual ao cupom sem
     * impressora configurada.
     */
    public function closing(Request $request, OrderClosingReportService $service)
    {
        $this->authorizeAccess();

        $user = auth()->user();
        $isSuperAdmin = $user->isSuperAdmin();
        $companyId = $isSuperAdmin ? ($request->integer('company_id') ?: null) : null;

        if ($isSuperAdmin) {
            $company = $companyId ? Company::withoutGlobalScope(CompanyScope::class)->find($companyId) : null;
        } else {
            $company = app()->bound('current.company') ? app('current.company') : null;
        }

        abort_unless($company, 404);
        abort_unless($isSuperAdmin || $user->canManageClosing($company), 403);

        $branches = $company->branches()->where('active', true)->get();

        abort_unless($branches->count() === 1, 404);

        $printer = $branches->first()->printerForStation('geral');

        abort_unless($printer && $printer->active, 404);

        $date = $request->date ? Carbon::parse($request->date) : now();
        $report = $service->build($date, true, $company->id);

        $payload = app(PrinterServiceInterface::class)->buildClosingReceipt($report, $company, $printer->receiptColumns());

        return response()->json([
            'printer' => $this->printerPayload($printer),
            'payload' => base64_encode($payload),
        ]);
    }

    public function fiscalNote(Request $request, Order $order)
    {
        $this->authorizeAccess();
        abort_unless(auth()->user()->canAccessBranch($order->company, $order->branch_id), 403);

        $order->load('branch.printers', 'items', 'activeFiscalNote');

        $note = $order->activeFiscalNote;

        abort_unless($note && $note->status === 'authorized' && $note->model !== '55', 404);

        $printer = $order->branch->printers->firstWhere('print_fiscal_note', true);

        // Botão "Imprimir nota" (?manual=1): sem impressora marcada pra nota, usa a do
        // balcão — a marcação só decide a impressão automática ao autorizar.
        if (! $printer && $request->boolean('manual')) {
            $printer = $order->branch->printerForStation('geral');
        }

        abort_unless($printer && $printer->active, 404);

        $company = app()->bound('current.company') ? app('current.company') : null;

        $payload = app(PrinterServiceInterface::class)->buildFiscalNoteReceipt($note, $order, $company, $printer->receiptColumns());

        return response()->json([
            'printer' => $this->printerPayload($printer),
            'payload' => base64_encode($payload),
        ]);
    }

    /**
     * Situação atual da emissão — o PDV consulta uma vez logo depois de assinar o canal do
     * pedido, porque a emissão roda na fila e pode autorizar/falhar antes da inscrição ficar
     * pronta (aí o broadcast se perde). 'pending'/'none' = continua esperando o evento.
     */
    public function fiscalNoteStatus(Order $order)
    {
        $this->authorizeAccess();
        abort_unless(auth()->user()->canAccessBranch($order->company, $order->branch_id), 403);

        $note = $order->fiscalNotes()->latest('id')->first();

        $status = $note?->status ?? ($order->fiscal_error ? 'error' : 'none');

        return response()->json([
            'status' => $status,
            'model' => $note?->model ?? '65',
            'reason' => in_array($status, ['rejected', 'error'], true)
                ? mb_substr((string) ($note?->error_message ?? $order->fiscal_error), 0, 300)
                : null,
        ]);
    }

    /**
     * id: o registro de impressão acha a filial pela impressora (fechamento, teste).
     *
     * @return array{connection_type: string, ip: ?string, port: ?int, name: ?string, id: int}
     */
    private function printerPayload(BranchPrinter $printer): array
    {
        return [...PrintQueue::printerTarget($printer), 'id' => $printer->id];
    }

    private function authorizeAccess(): void
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            return;
        }

        abort_unless(app()->bound('current.company'), 403);

        $company = app('current.company');
        $canView = $user->hasPermission('orders.view', $company) || $user->hasPermission('pdv.operate', $company);

        abort_unless($canView, 403);
    }
}
