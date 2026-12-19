<?php

namespace App\Services\Ai\Tools;

use App\Models\Company;
use App\Models\FiscalNote;
use App\Models\User;
use Carbon\CarbonInterface as Carbon;

/** Tempo de preparo, atrasos, cancelamentos e (com permissão fiscal) notas rejeitadas. */
class OperationalHealthTool extends ReportTool
{
    protected function report(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        $orders = $this->orders($company, $branch, $from, $until)
            ->get(['status', 'ready_at', 'estimated_ready_at', 'preparing_started_at']);

        $avg = $orders->filter(fn ($o) => $o->ready_at && $o->preparing_started_at)
            ->avg(fn ($o) => $o->preparing_started_at->diffInMinutes($o->ready_at));

        $late = $orders->filter(fn ($o) => $o->estimated_ready_at
            && ($o->ready_at ?? now()) > $o->estimated_ready_at
            && ($o->ready_at || $o->status === 'preparing'))->count();

        $data = [
            'Pedidos' => $orders->count(),
            'Preparo médio (min)' => $avg === null ? 'Sem amostra' : round($avg, 1),
            'Atrasos' => $late,
            'Cancelamentos' => $orders->where('status', 'cancelled')->count(),
        ];

        if ($company->canUseFiscalNotes() && $user->hasPermission('fiscal.view', $company)) {
            $data['Rejeições fiscais'] = FiscalNote::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch)
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $until)
                ->whereIn('status', ['error', 'rejected'])
                ->count();
        }

        return $data;
    }
}
