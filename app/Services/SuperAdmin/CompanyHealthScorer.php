<?php

namespace App\Services\SuperAdmin;

use App\Models\BranchModule;
use App\Models\Company;
use App\Models\CompanyHealthSnapshot;
use App\Models\DeliveryRun;
use App\Models\FinanceEntry;
use App\Models\FiscalNote;
use App\Models\Order;
use App\Models\StockEntry;
use App\Models\WhatsAppConnection;
use App\Support\Modules\ModuleAccess;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Calcula a saúde operacional e risco de churn de cada empresa (M-Plat-1, onda 4).
 * Consultas sempre sem escopo global e com company_id explícito.
 */
class CompanyHealthScorer
{
    public function scoreCompany(Company $company, ?CarbonInterface $date = null): CompanyHealthSnapshot
    {
        $day = $date ? Carbon::instance($date)->startOfDay() : now()->startOfDay();
        $now = $day->copy()->endOfDay();
        $last7Start = $day->copy()->subDays(6)->startOfDay();
        $prev7Start = $day->copy()->subDays(13)->startOfDay();
        $prev7End = $day->copy()->subDays(7)->endOfDay();

        $ordersLast7d = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereBetween('created_at', [$last7Start, $now])
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->count();

        $ordersPrev7d = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereBetween('created_at', [$prev7Start, $prev7End])
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->count();

        $volumeDeltaPct = null;
        if ($ordersPrev7d > 0) {
            $volumeDeltaPct = round((($ordersLast7d - $ordersPrev7d) / $ordersPrev7d) * 100, 2);
        }

        $lastOrderAt = Order::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->max('created_at');
        $lastOrderCarbon = $lastOrderAt ? Carbon::parse($lastOrderAt) : null;
        $daysSinceLastOrder = $lastOrderCarbon ? max(0, (int) $lastOrderCarbon->diffInDays($day)) : null;

        $unusedModules = $this->detectUnusedPaidModules($company, $day->copy()->subDays(14));

        $openFiscalErrors = FiscalNote::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('status', ['rejected', 'error'])
            ->where('created_at', '>=', $day->copy()->subDays(30))
            ->count();

        $fiscalPaused = DB::table('company_fiscal_configs')
            ->where('company_id', $company->id)
            ->whereNotNull('auto_issue_paused_at')
            ->exists();

        $overdueDays = $company->overdue_since
            ? max(0, (int) $company->overdue_since->diffInDays($day))
            : 0;

        $whatsappError = WhatsAppConnection::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('status', ['error', 'disconnected'])
            ->exists();

        $score = 100;
        $signals = [];

        if ($company->status === 'ACTIVE' && $company->active) {
            if ($volumeDeltaPct !== null && $volumeDeltaPct <= -30.0 && $ordersPrev7d >= 5) {
                $score -= 25;
                $signals[] = [
                    'code' => 'volume_drop',
                    'severity' => 'high',
                    'message' => sprintf('Queda de %.0f%% nos pedidos (7d: %d vs %d).', abs($volumeDeltaPct), $ordersLast7d, $ordersPrev7d),
                ];
            }

            if ($daysSinceLastOrder === null || $daysSinceLastOrder > 3) {
                $penalty = $daysSinceLastOrder === null || $daysSinceLastOrder >= 14 ? 35 : 20;
                $score -= $penalty;
                $signals[] = [
                    'code' => 'inactive_orders',
                    'severity' => $penalty >= 35 ? 'high' : 'medium',
                    'message' => $daysSinceLastOrder === null
                        ? 'Loja ativa ainda sem nenhum pedido registrado.'
                        : "Sem pedidos há {$daysSinceLastOrder} dias.",
                ];
            }
        }

        if ($unusedModules !== []) {
            $score -= min(20, count($unusedModules) * 10);
            $signals[] = [
                'code' => 'unused_modules',
                'severity' => 'medium',
                'message' => 'Módulos contratados sem uso nos últimos 14 dias: '.implode(', ', $unusedModules).'.',
            ];
        }

        if ($fiscalPaused || $openFiscalErrors > 0) {
            $score -= $fiscalPaused ? 15 : 8;
            $signals[] = [
                'code' => 'fiscal_issues',
                'severity' => $fiscalPaused ? 'high' : 'medium',
                'message' => $fiscalPaused
                    ? 'Emissão fiscal automática pausada.'
                    : "{$openFiscalErrors} nota(s) fiscal(is) com erro/rejeição nos últimos 30 dias.",
            ];
        }

        if ($overdueDays > 0) {
            $score -= $overdueDays >= 5 ? 30 : 15;
            $signals[] = [
                'code' => 'overdue',
                'severity' => 'high',
                'message' => "Fatura em atraso há {$overdueDays} dia(s).",
            ];
        }

        if ($whatsappError) {
            $score -= 10;
            $signals[] = [
                'code' => 'whatsapp_error',
                'severity' => 'low',
                'message' => 'WhatsApp com erro ou desconectado.',
            ];
        }

        $score = max(0, min(100, $score));
        $riskLevel = match (true) {
            $score >= 80 => CompanyHealthSnapshot::RISK_HEALTHY,
            $score >= 55 => CompanyHealthSnapshot::RISK_ATTENTION,
            $score >= 30 => CompanyHealthSnapshot::RISK_AT_RISK,
            default => CompanyHealthSnapshot::RISK_CHURNING,
        };

        return CompanyHealthSnapshot::updateOrCreate(
            [
                'company_id' => $company->id,
                'snapshot_date' => $day->toDateString(),
            ],
            [
                'score' => $score,
                'risk_level' => $riskLevel,
                'orders_last_7d' => $ordersLast7d,
                'orders_prev_7d' => $ordersPrev7d,
                'volume_delta_pct' => $volumeDeltaPct,
                'last_order_at' => $lastOrderCarbon,
                'days_since_last_order' => $daysSinceLastOrder,
                'unused_paid_modules' => $unusedModules,
                'open_fiscal_errors' => $openFiscalErrors,
                'overdue_days' => $overdueDays,
                'signals' => $signals,
            ]
        );
    }

    /** @return list<string> */
    private function detectUnusedPaidModules(Company $company, CarbonInterface $since): array
    {
        $paidModules = BranchModule::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('complimentary', false)
            ->where(function ($q) {
                $q->whereNull('trial_ends_at')->orWhereNotNull('trial_converted_at');
            })
            ->where('enabled_at', '<=', $since)
            ->pluck('module')
            ->unique()
            ->values();

        if ($paidModules->isEmpty()) {
            return [];
        }

        $unused = [];
        foreach ($paidModules as $module) {
            $used = match ($module) {
                'finance' => FinanceEntry::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('created_at', '>=', $since)
                    ->exists(),
                'stock' => StockEntry::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('created_at', '>=', $since)
                    ->exists(),
                'kiosk' => Order::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('channel', 'totem')
                    ->where('created_at', '>=', $since)
                    ->exists(),
                'delivery' => DeliveryRun::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('created_at', '>=', $since)
                    ->exists(),
                'pdv' => Order::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('order_type', 'pdv')
                    ->where('created_at', '>=', $since)
                    ->exists(),
                'fiscal' => FiscalNote::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('created_at', '>=', $since)
                    ->exists(),
                default => true,
            };

            if (! $used) {
                $unused[] = $module;
            }
        }

        return $unused;
    }

    public function scoreAll(?CarbonInterface $date = null): int
    {
        $count = 0;
        app(ModuleAccess::class)->flush();

        Company::query()
            ->whereNotIn('status', ['CANCELLED'])
            ->chunkById(100, function ($companies) use ($date, &$count) {
                foreach ($companies as $company) {
                    $this->scoreCompany($company, $date);
                    $count++;
                }
            });

        return $count;
    }
}
