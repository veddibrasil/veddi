<?php

namespace App\Services\Admin;

use App\Models\FiscalNote;
use App\Models\Kiosk;
use App\Models\Order;
use App\Models\WhatsAppConnection;
use App\Support\CardTerminal\PendingReconciliationCount;

class OperationalAlertsService
{
    public function shift($company, ?int $branch, $today): array
    {
        $orders = Order::where('company_id', $company->id)->excludingStaffConsumption()
            ->when($branch, fn ($q) => $q->where('branch_id', $branch));
        $last = (clone $orders)->whereDate('created_at', today()->subWeek())->whereIn('status', Order::CONFIRMED_STATUSES)->get(['created_at', 'total']);
        $sales = $today->whereIn('status', Order::CONFIRMED_STATUSES);
        $channel = fn ($o) => $o->order_type === 'pdv' ? 'PDV' : (\App\Enums\OrderChannel::tryFrom((string) $o->channel)?->label() ?? 'Chat');
        $pending = (clone $orders)->whereAwaitingAcceptance()->get()->countBy($channel);
        $delayed = (clone $orders)->where(fn ($q) => $q
            ->where(fn ($q) => $q->where('status', 'preparing')->where('estimated_ready_at', '<', now()))
            ->orWhere(fn ($q) => $q->where('status', 'out_for_delivery')->where('estimated_delivery_at', '<', now())))->count();
        $hourly = fn ($rows) => $rows->groupBy(fn ($o) => (int) $o->created_at->format('H'))->map->sum('total');
        $revenue = $sales->sum('total');
        $cutoffLastWeek = now()->subWeek();
        $previous = $last->filter(fn ($o) => $o->created_at <= $cutoffLastWeek)->sum('total');
        $mix = $sales->groupBy($channel)->map->sum('total')->sortDesc();
        $hours = $hourly($sales);
        $comparison = $hourly($last);
        $ticket = $sales->avg('total') ?? 0;
        $minutes = $sales->filter(fn ($o) => $o->preparing_started_at && $o->ready_at && $o->ready_at >= $o->preparing_started_at)
            ->avg(fn ($o) => $o->preparing_started_at->diffInMinutes($o->ready_at));

        $travel = $sales->filter(fn ($o) => $o->dispatched_at && $o->delivered_at && $o->delivered_at >= $o->dispatched_at)
            ->avg(fn ($o) => $o->dispatched_at->diffInMinutes($o->delivered_at));

        return compact('travel', 'revenue', 'previous', 'pending', 'delayed', 'ticket', 'minutes', 'mix', 'hours', 'comparison');
    }

    public function alerts($company, $user, ?int $branch, array $shift): array
    {
        $alerts = [];
        foreach ($shift['pending'] as $channel => $n) {
            $alerts[] = ["$n aguardando aceite · $channel", 'admin.orders.index', ['status' => 'awaiting_acceptance']];
        }
        $scope = fn ($query) => $query->where('company_id', $company->id)->when($branch, fn ($q) => $q->where('branch_id', $branch));
        if ($company->canUseFiscalNotes() && $user->hasPermission('fiscal.view', $company)) {
            if ($scope(\App\Models\CompanyFiscalConfig::query())->where('enabled', true)->where('auto_issue_enabled', true)->whereNotNull('auto_issue_paused_at')->exists()) {
                $alerts[] = ['Emissão fiscal automática pausada', 'admin.fiscal.control'];
            }
            $n = $scope(FiscalNote::query())->whereIn('status', ['rejected', 'error'])->where('created_at', '>=', now()->subDays(30))->count();
            if ($n) {
                $alerts[] = [$n === 1 ? '1 nota com rejeição ou erro' : "$n notas com rejeição ou erro", 'admin.fiscal.control'];
            }
        }
        if ($company->canUseKiosk() && $user->isCompanyAdmin($company)) {
            $offline = $scope(Kiosk::query())->where('status', Kiosk::STATUS_ACTIVE)->get()->reject->isOnline()->count();
            if ($offline) {
                $alerts[] = [$offline === 1 ? '1 totem sem conexão' : "$offline totens sem conexão", 'admin.kiosks.index'];
            }
        }
        if ($user->isCompanyAdmin($company) && ! app()->environment('production') && WhatsAppConnection::where('company_id', $company->id)->where('status', 'error')->exists()) {
            $alerts[] = ['WhatsApp com erro', 'admin.settings.whatsapp'];
        }
        if ($company->pdv_module_enabled && (! $branch || $branch === $user->lockedBranchId($company)) && ($user->isCompanyAdmin($company) || $user->hasPermission('pdv.card_terminal_reconcile', $company))) {
            if ($pending = PendingReconciliationCount::for($company, $user)) {
                $alerts[] = [$pending === 1 ? '1 cobrança de maquininha para conciliar' : "$pending cobranças de maquininha para conciliar", 'admin.pdv.card-reconcile'];
            }
        }

        return $alerts;
    }
}
