<?php

namespace App\Http\Controllers\Admin\Orders;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Scopes\CompanyScope;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportPdfController extends Controller
{
    private const MAX_RANGE_DAYS = 92;

    public function __invoke(Request $request)
    {
        $user = auth()->user();

        $lockedBranchId = null;

        if ($user->isSuperAdmin()) {
            $canView = true;
        } elseif (app()->bound('current.company')) {
            // Mesma permissão da tela de relatório (orders.view deixava cozinha/caixa baixarem tudo).
            $canView = $user->hasPermission('orders.report', app('current.company'));
            $lockedBranchId = $user->lockedBranchId(app('current.company'));
        } else {
            $canView = false;
        }

        abort_unless($canView, 403);

        // Sem intervalo obrigatório e limitado, um super admin sem filtro de
        // data carregava TODOS os pedidos de TODAS as empresas da plataforma
        // de uma vez pra montar o PDF.
        $validated = $request->validate([
            'date_start' => ['required', 'date'],
            'date_end' => ['required', 'date', 'after_or_equal:date_start'],
        ]);

        $start = Carbon::parse($validated['date_start']);
        $end = Carbon::parse($validated['date_end']);

        abort_if(
            $start->diffInDays($end) > self::MAX_RANGE_DAYS,
            422,
            'Intervalo máximo para exportação é de '.self::MAX_RANGE_DAYS.' dias.'
        );

        $isSuperAdmin = $user->isSuperAdmin();

        $query = $isSuperAdmin
            ? Order::withoutGlobalScope(CompanyScope::class)->with(['customer', 'branch'])
            : Order::with(['customer', 'branch']);

        $orders = $query
            ->whereDate('created_at', '>=', $validated['date_start'])
            ->whereDate('created_at', '<=', $validated['date_end'])
            ->when($request->status, fn ($q) => $q->where('status', $request->status))
            ->when($lockedBranchId, fn ($q) => $q->where('branch_id', $lockedBranchId))
            ->when($request->branch_id, fn ($q) => $q->where('branch_id', $request->branch_id))
            ->when($request->payment_method, fn ($q) => $q->ofPaymentMethod($request->payment_method))
            ->when($request->order_type, fn ($q) => $q->ofFulfillment($request->order_type))
            ->latest()
            ->get();

        $company = app()->bound('current.company') ? app('current.company') : null;

        $statusLabels = [
            'awaiting_payment' => 'Aguardando Pagamento',
            'scheduled' => 'Agendado',
            'paid' => 'Pago',
            'preparing' => 'Preparando',
            'ready' => 'Pronto',
            'out_for_delivery' => 'Saiu para Entrega',
            'delivered' => 'Entregue',
            'cancelled' => 'Cancelado',
            'refunded' => 'Reembolsado',
        ];
        $typeLabels = [
            'delivery' => 'Entrega',
            'pickup' => 'Retirada',
            'pdv' => 'Balcão / PDV',
            'balcao' => 'Balcão',
            'table' => 'Mesa / Comanda',
            'totem' => 'Totem',
        ];

        $filterBadges = [];
        if ($request->status) {
            $filterBadges[] = 'Status: '.($statusLabels[$request->status] ?? $request->status);
        }
        if ($request->payment_method) {
            $filterBadges[] = 'Pagamento: '.\App\Support\Orders\OrderFulfillment::methodName((string) $request->payment_method);
        }
        if ($request->order_type) {
            $filterBadges[] = 'Tipo: '.($typeLabels[$request->order_type] ?? $request->order_type);
        }
        if ($lockedBranchId || $request->branch_id) {
            $branchId = $lockedBranchId ?: $request->integer('branch_id');
            $branchName = $orders->first()?->branch?->name
                ?? \App\Models\Branch::withoutGlobalScopes()->whereKey($branchId)->value('name');
            if ($branchName) {
                $filterBadges[] = 'Filial: '.$branchName;
            }
        }

        $filters = [
            'period' => $start->format('d/m/Y').' a '.$end->format('d/m/Y'),
            'badges' => $filterBadges,
        ];

        $pdf = Pdf::loadView('livewire.admin.orders.report-pdf', compact('orders', 'company', 'filters'))
            ->setPaper('a4', 'landscape');

        return $pdf->download('relatorio-pedidos-'.now()->format('Y-m-d').'.pdf');
    }
}
