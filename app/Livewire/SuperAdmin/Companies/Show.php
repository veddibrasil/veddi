<?php

namespace App\Livewire\SuperAdmin\Companies;

use App\Exceptions\SubscriptionBillingException;
use App\Livewire\Concerns\ManagesPlanMigration;
use App\Livewire\SuperAdmin\Concerns\RequiresSuperAdmin;
use App\Models\Company;
use App\Models\Order;
use App\Models\Scopes\CompanyScope;
use App\Services\Company\SubscriptionBillingService;
use App\Services\Finance\BalanceService;
use App\Services\SuperAdmin\CompanyCommercialInsights;
use App\Support\LegacyPixMargin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

class Show extends Component
{
    use ManagesPlanMigration, RequiresSuperAdmin;

    public Company $company;

    public ?string $migrationError = null;

    public function mount(Company $company): void
    {
        $this->company = $company;
    }

    public function openMigration(): void
    {
        $this->migrationError = null;

        try {
            $this->loadPlanMigration($this->company, allowComplimentary: true);
        } catch (\Throwable $e) {
            $this->logMigrationFailure($e);
            $this->migrationError = 'Não foi possível consultar a assinatura no Asaas. Tente novamente em alguns minutos.';
        }
    }

    public function migratePlan(SubscriptionBillingService $billing): void
    {
        $this->migrationError = null;
        $this->modal('confirm-plan-migration')->close();

        try {
            $result = $billing->migrateToCurrentPlan($this->company, $this->migrationGrid, allowComplimentary: true);
        } catch (SubscriptionBillingException $e) {
            $this->migrationError = $e->getMessage();

            return;
        } catch (\Throwable $e) {
            $this->logMigrationFailure($e);
            $this->migrationError = 'Não foi possível migrar agora. Nada foi alterado.';

            return;
        }

        $this->company->refresh();
        $this->migrationTerms = null;
        $this->migrationGrid = [];
        Cache::forget("superadmin:company:{$this->company->id}:show");

        $total = 'R$ '.number_format($result['monthly_total'], 2, ',', '.');

        session()->flash('status', $result['path'] === 'needs_card'
            ? "Cliente avisado para confirmar o cartão. O plano muda para {$total} quando confirmar."
            : "Empresa migrada para o plano VEDDI: {$total}/mês.");
    }

    private function logMigrationFailure(\Throwable $e): void
    {
        Log::channel('discord')->error('Migração de plano: falha inesperada', [
            'type' => 'payments',
            'company_id' => $this->company->id,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);
    }

    public function render()
    {
        $company = $this->company;
        $paidStatuses = ['paid', 'preparing', 'ready', 'out_for_delivery', 'delivered'];

        $metrics = Cache::remember(
            "superadmin:company:{$company->id}:show",
            now()->addMinutes(5),
            function () use ($company, $paidStatuses) {
                $ordersQuery = Order::withoutGlobalScope(CompanyScope::class)->where('company_id', $company->id);

                $totalOrders = (clone $ordersQuery)->count();

                $ordersByStatus = (clone $ordersQuery)
                    ->select('status', DB::raw('count(*) as total'))
                    ->groupBy('status')
                    ->pluck('total', 'status');

                $paidOrdersQuery = (clone $ordersQuery)->whereIn('status', $paidStatuses);
                $paidOrdersCount = (clone $paidOrdersQuery)->count();
                $totalRevenue = (float) (clone $paidOrdersQuery)->sum('total');
                $totalNetValue = (float) (clone $paidOrdersQuery)->sum('net_value');
                $totalPlanFee = (float) (clone $paidOrdersQuery)->sum('fee');
                $avgTicket = $paidOrdersCount > 0 ? $totalRevenue / $paidOrdersCount : 0.0;

                // Margem sobre PIX via Vindi retida em pagamentos antigos (ver LegacyPixMargin).
                $totalPixPlatformFee = LegacyPixMargin::sum(DB::table('payments')
                    ->join('orders', 'orders.id', '=', 'payments.order_id')
                    ->where('orders.company_id', $company->id)
                    ->whereIn('orders.status', $paidStatuses)
                    ->where('payments.status', 'paid')
                    ->where('payments.payment_gateway', 'vindi')
                    ->whereNull('payments.original_amount'));
                $totalPlatformFee = $totalPlanFee + $totalPixPlatformFee;

                $monthStart = now()->startOfMonth();
                $monthEnd = now()->endOfMonth();

                $ordersThisMonth = (clone $ordersQuery)
                    ->whereBetween('created_at', [$monthStart, $monthEnd])
                    ->count();

                $revenueThisMonth = (float) (clone $ordersQuery)
                    ->whereIn('status', $paidStatuses)
                    ->whereBetween('created_at', [$monthStart, $monthEnd])
                    ->sum('total');

                $monthlyHistory = (clone $ordersQuery)
                    ->whereIn('status', $paidStatuses)
                    ->where('created_at', '>=', now()->subMonths(5)->startOfMonth())
                    ->get(['created_at', 'total'])
                    ->groupBy(fn (Order $order) => $order->created_at->format('Y-m'))
                    ->map(fn ($group, $month) => (object) [
                        'month' => $month,
                        'orders_count' => $group->count(),
                        'revenue' => $group->sum('total'),
                    ])
                    ->sortKeys()
                    ->values();

                $branchesCount = $company->branches()->withoutGlobalScope(CompanyScope::class)->count();
                $productsCount = $company->products()->withoutGlobalScope(CompanyScope::class)->count();

                return compact(
                    'totalOrders', 'ordersByStatus', 'paidOrdersCount', 'totalRevenue', 'totalNetValue',
                    'totalPlanFee', 'totalPixPlatformFee', 'totalPlatformFee', 'avgTicket',
                    'ordersThisMonth', 'revenueThisMonth', 'monthlyHistory', 'branchesCount', 'productsCount',
                );
            }
        );

        extract($metrics);

        $users = $company->users()->orderBy('name')->get();

        $balance = app(BalanceService::class)->calculateBalance($company);

        $subscription = $company->subscriptions()
            ->when($company->asaas_subscription_id, fn ($query, $id) => $query->where('asaas_subscription_id', $id))
            ->latest('id')->first();
        $commercial = app(CompanyCommercialInsights::class)->forCompany($company);
        $contacts = $users->filter(fn ($user) => $user->pivot->role === 'company_admin');
        $branches = $company->branches()->withoutGlobalScope(CompanyScope::class)->orderBy('name')->get(['id', 'name', 'phone']);
        $healthSnapshots = \App\Models\CompanyHealthSnapshot::query()
            ->where('company_id', $company->id)
            ->latest('snapshot_date')
            ->limit(14)
            ->get();

        return view('livewire.super-admin.companies.show', [
            'company' => $company,
            'healthSnapshots' => $healthSnapshots,
            'totalOrders' => $totalOrders,
            'ordersByStatus' => $ordersByStatus,
            'paidOrdersCount' => $paidOrdersCount,
            'totalRevenue' => $totalRevenue,
            'totalNetValue' => $totalNetValue,
            'totalPlatformFee' => $totalPlatformFee,
            'totalPlanFee' => $totalPlanFee,
            'totalPixPlatformFee' => $totalPixPlatformFee,
            'avgTicket' => $avgTicket,
            'ordersThisMonth' => $ordersThisMonth,
            'revenueThisMonth' => $revenueThisMonth,
            'monthlyHistory' => $monthlyHistory,
            'branchesCount' => $branchesCount,
            'productsCount' => $productsCount,
            'users' => $users,
            'balance' => $balance,
            'subscription' => $subscription,
            'commercial' => $commercial,
            'contacts' => $contacts,
            'branches' => $branches,
            'migration' => $this->migrationTerms ? $this->planMigrationView($company, allowComplimentary: true) : null,
        ])->layout('layouts.app', ['title' => 'Super Admin — '.$company->name]);
    }
}
