<?php

namespace App\Livewire\SuperAdmin;

use App\Enums\Plan;
use App\Livewire\SuperAdmin\Concerns\RequiresSuperAdmin;
use App\Models\Company;
use App\Models\Order;
use App\Support\LegacyPixMargin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class Dashboard extends Component
{
    use RequiresSuperAdmin;

    public function render()
    {
        $data = Cache::remember('superadmin:dashboard', now()->addMinutes(5), function () {
            $totalCompanies = Company::count();
            $activeCompanies = Company::where('active', true)->count();
            $pendingPaymentCompanies = Company::where('status', 'PENDING_PAYMENT')->count();
            $blockedCompanies = Company::where('status', 'BLOCKED')->count();

            $newCompaniesThisMonth = Company::whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count();

            $companiesByPlan = Company::selectRaw('plan, count(*) as total')
                ->groupBy('plan')
                ->pluck('total', 'plan');

            $mrrPlans = 0.0;
            foreach (Plan::cases() as $plan) {
                if (! $plan->hasMonthlySubscription()) {
                    continue;
                }
                $activeOnPlan = Company::where('plan', $plan->value)->where('active', true)->count();
                $mrrPlans += $activeOnPlan * $plan->monthlyPrice();

                if ($plan->extraBranchPrice() !== null) {
                    $mrrPlans += Company::where('plan', $plan->value)->where('active', true)
                        ->withCount(['branches as active_branches_count' => fn ($q) => $q->withoutGlobalScopes()->where('active', true)])
                        ->get()
                        ->sum(fn (Company $company) => max(0, $company->active_branches_count - $plan->includedBranches()) * $plan->extraBranchPrice());
                }
            }

            $activeWithFiscal = Company::where('active', true)->where('fiscal_notes_enabled', true)->count();
            $mrrFiscalAddon = $activeWithFiscal * (float) config('fiscal.addon_monthly_price');

            $activeWithPdv = Company::where('active', true)->where('pdv_module_enabled', true)->count();
            $mrrPdvAddon = $activeWithPdv * (float) config('pdv.addon_monthly_price');

            $activeWithWaiter = Company::where('active', true)->where('waiter_module_enabled', true)->count();
            $mrrWaiterAddon = $activeWithWaiter * (float) config('waiter.addon_monthly_price');

            // Estoque Geral é cobrado apenas avulso (empresas com PDV + Fiscal ganham gratuitamente).
            $activeWithPaidStock = Company::where('active', true)
                ->where('stock_module_enabled', true)
                ->where(fn ($q) => $q
                    ->where('pdv_module_enabled', false)
                    ->orWhereNull('pdv_module_enabled')
                    ->orWhere('fiscal_notes_enabled', false)
                    ->orWhereNull('fiscal_notes_enabled'))
                ->count();
            $mrrStockAddon = $activeWithPaidStock * (float) config('stock.addon_monthly_price', 49.00);

            $mrr = $mrrPlans + $mrrFiscalAddon + $mrrPdvAddon + $mrrWaiterAddon + $mrrStockAddon;

            $paidStatuses = ['paid', 'preparing', 'ready', 'out_for_delivery', 'delivered'];

            $totalOrders = Order::count();
            $ordersToday = Order::whereDate('created_at', today())->count();
            $ordersThisMonth = Order::whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count();

            $totalRevenue = (float) Order::whereIn('status', $paidStatuses)->sum('total');
            $revenueThisMonth = (float) Order::whereIn('status', $paidStatuses)
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->sum('total');
            $planFeeThisMonth = (float) Order::whereIn('status', $paidStatuses)
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->sum('fee');
            $totalPlanFee = (float) Order::whereIn('status', $paidStatuses)->sum('fee');

            // Margem sobre PIX via Vindi retida em pagamentos antigos (ver LegacyPixMargin).
            // Identifica-se um PIX real via Vindi pelo gateway 'vindi' + original_amount nulo
            // (cartão sempre grava original_amount).
            $vindiPixPayments = fn () => DB::table('payments')
                ->join('orders', 'orders.id', '=', 'payments.order_id')
                ->whereIn('orders.status', $paidStatuses)
                ->where('payments.status', 'paid')
                ->where('payments.payment_gateway', 'vindi')
                ->whereNull('payments.original_amount');

            $pixPlatformFeeThisMonth = LegacyPixMargin::sum($vindiPixPayments()
                ->whereMonth('orders.created_at', now()->month)
                ->whereYear('orders.created_at', now()->year));
            $totalPixPlatformFee = LegacyPixMargin::sum($vindiPixPayments());

            $platformFeeThisMonth = $planFeeThisMonth + $pixPlatformFeeThisMonth;
            $totalPlatformFee = $totalPlanFee + $totalPixPlatformFee;

            $topCompanies = Company::query()
                ->withSum(['orders as revenue_this_month' => function ($query) use ($paidStatuses) {
                    $query->whereIn('status', $paidStatuses)
                        ->whereMonth('created_at', now()->month)
                        ->whereYear('created_at', now()->year);
                }], 'total')
                ->orderByDesc('revenue_this_month')
                ->take(5)
                ->get(['id', 'name', 'slug', 'plan'])
                ->filter(fn ($company) => $company->revenue_this_month > 0)
                ->values();

            return compact(
                'totalCompanies', 'activeCompanies', 'pendingPaymentCompanies', 'blockedCompanies',
                'newCompaniesThisMonth', 'companiesByPlan', 'mrr', 'mrrPlans', 'mrrFiscalAddon', 'mrrPdvAddon', 'mrrWaiterAddon', 'mrrStockAddon',
                'totalOrders', 'ordersToday', 'ordersThisMonth',
                'totalRevenue', 'revenueThisMonth', 'platformFeeThisMonth', 'totalPlatformFee',
                'planFeeThisMonth', 'totalPlanFee', 'pixPlatformFeeThisMonth', 'totalPixPlatformFee',
                'topCompanies'
            );
        });

        return view('livewire.super-admin.dashboard', $data)
            ->layout('layouts.app', ['title' => 'Super Admin — Dashboard']);
    }
}
