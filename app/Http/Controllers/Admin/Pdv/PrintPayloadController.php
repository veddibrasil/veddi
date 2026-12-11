<?php

namespace App\Http\Controllers\Admin\Pdv;

use App\Contracts\PrinterServiceInterface;
use App\Http\Controllers\Controller;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Order;
use App\Models\Scopes\CompanyScope;
use App\Services\Order\OrderClosingReportService;
use App\Support\Printing\ThermalWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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
        $itemsOverride = $this->resolveProductionBatchItems($order, $station, $request->query('batch'));

        $payload = app(PrinterServiceInterface::class)->buildOrderReceipt($order, $station, $company, $itemsOverride);

        return response()->json([
            'printer' => $this->printerPayload($printer),
            'payload' => base64_encode($payload),
        ]);
    }

    /**
     * Quando a comanda foi enviada incrementalmente para produção, o lote em cache traz apenas
     * os itens (e quantidades delta) novos daquela estação, evitando reimprimir pratos já feitos.
     */
    private function resolveProductionBatchItems(Order $order, string $station, mixed $batchId): ?Collection
    {
        if (! is_string($batchId) || $batchId === '' || ! in_array($station, ['cozinha', 'bar'], true)) {
            return null;
        }

        $batch = Cache::get("pdv:production-batch:{$order->id}:{$batchId}");

        if (! is_array($batch) || empty($batch[$station])) {
            return null;
        }

        $itemsById = $order->items->keyBy('id');
        $override = collect();

        foreach ($batch[$station] as $entry) {
            $item = $itemsById->get((int) ($entry['item_id'] ?? 0));
            $qty = (int) ($entry['qty'] ?? 0);

            if (! $item || $qty <= 0) {
                continue;
            }

            $clone = clone $item;
            $clone->quantity = $qty;
            $clone->subtotal = (float) $item->unit_price * $qty;
            $override->push($clone);
        }

        return $override->isNotEmpty() ? $override : null;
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

        $payload = app(PrinterServiceInterface::class)->buildClosingReceipt($report, $company, ThermalWriter::columnsFor($printer->paper_width));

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

        $payload = app(PrinterServiceInterface::class)->buildFiscalNoteReceipt($note, $order, $company, ThermalWriter::columnsFor($printer->paper_width));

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
     * @return array{connection_type: string, ip: ?string, port: ?int, name: ?string}
     */
    private function printerPayload(BranchPrinter $printer): array
    {
        return [
            'connection_type' => $printer->connection_type,
            'ip' => $printer->ip_address,
            'port' => $printer->port,
            'name' => $printer->printer_name,
        ];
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
