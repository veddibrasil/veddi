<?php

namespace App\Services\Ai\Tools;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Crm\CrmAccess;
use Carbon\CarbonInterface as Carbon;

/** Recompra no período: só contagens, nunca nome ou telefone de cliente. */
class CustomerRetentionTool extends ReportTool
{
    protected function report(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        abort_unless(CrmAccess::enabledFor($company) && $user->hasPermission('crm.view', $company), 403);

        $counts = $this->orders($company, $branch, $from, $until)
            ->whereIn('status', Order::CONFIRMED_STATUSES)
            ->whereNotNull('customer_id')
            ->groupBy('customer_id')
            ->selectRaw('customer_id, count(*) as n')
            ->pluck('n', 'customer_id');

        $data = [
            'Clientes' => $counts->count(),
            'Compraram mais de uma vez' => $counts->filter(fn ($n) => $n > 1)->count(),
        ];

        // Segmento RFM é da empresa inteira: só para quem vê todas as filiais.
        if (! $user->lockedBranchId($company)) {
            $segments = Customer::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereKey($counts->keys())
                ->whereNotNull('rfm_segment')
                ->get(['rfm_segment'])
                ->countBy('rfm_segment');

            foreach ($segments as $segment => $n) {
                $label = \App\Services\Crm\CustomerProfileService::SEGMENTS[$segment]['label']
                    ?? (\App\Services\Crm\CustomerProfileService::SEGMENTS[$segment] ?? $segment);
                $data['RFM · '.(is_string($label) ? $label : $segment)] = $n;
            }
        }

        return $data;
    }
}
