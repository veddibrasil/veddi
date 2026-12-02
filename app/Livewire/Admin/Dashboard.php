<?php

namespace App\Livewire\Admin;

use App\Models\Order;
use App\Services\Finance\BalanceService;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

class Dashboard extends Component
{
    public float $availableBalance = 0.0;

    public int $companyId = 0;

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        // A rota deixa passar o tipo criado pela empresa; papel operacional nunca entra.
        abort_unless($user?->isSuperAdmin() || ($company && $user?->canAccessDashboard($company)), 403);

        if ($company && ! $user?->isSuperAdmin() && $user?->hasPermission('company.settings', $company)) {
            $this->companyId = $company->id;
            $this->availableBalance = app(BalanceService::class)->calculateBalance($company)['available_balance'];

            // Primeiro acesso de empresa nova: leva ao guia uma única vez.
            if ($company->setup_state['redirect'] ?? false) {
                $company->forceFill(['setup_state' => [...$company->setup_state, 'redirect' => false]])->save();
                $this->redirectRoute('admin.setup');
            }
        }
    }

    public function refreshBalance(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        if ($company && ! $user?->isSuperAdmin() && $user?->hasPermission('company.settings', $company)) {
            $this->availableBalance = app(BalanceService::class)->calculateBalance($company)['available_balance'];
        }
    }

    public function render()
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();
        $isSuperAdmin = $user?->isSuperAdmin();

        $can = fn (string $perm) => $isSuperAdmin || ($company && $user?->hasPermission($perm, $company));

        $isCaixa = $company && $user?->roleForCompany($company) === 'caixa';

        $canViewOrders = $can('orders.view');
        $canViewBranches = $can('branches.view') && ! ($company && $user?->isBranchScoped($company));
        $canViewProducts = $can('products.view');
        // A rota de Configurações é só de company_admin: outro papel com company.settings levaria 403.
        $canSettings = $can('company.settings') && ($isSuperAdmin || ($company && $user?->isCompanyAdmin($company)));

        $todayOrders = collect();
        $todayRevenue = 0;
        $pendingOrders = 0;
        $totalOrders = 0;

        if ($canViewOrders) {
            $branchId = $company && $user?->isBranchScoped($company)
                ? $user->branchIdForCompany($company)
                : null;

            $cacheKey = match (true) {
                $branchId !== null => "dashboard:branch:{$branchId}",
                $company !== null => "dashboard:company:{$company->id}",
                default => 'dashboard:global',
            };

            [$todayOrders, $todayRevenue, $pendingOrders, $totalOrders] = Cache::remember(
                $cacheKey,
                now()->addMinute(),
                function () use ($company, $branchId) {
                    $query = Order::query();

                    if ($branchId) {
                        $query->where('branch_id', $branchId);
                    } elseif ($company) {
                        $query->where('company_id', $company->id);
                    }

                    $todayOrders = (clone $query)->excludingStaffConsumption()->whereDate('created_at', today())->get();

                    return [
                        $todayOrders,
                        $todayOrders->whereIn('status', ['paid', 'preparing', 'ready', 'out_for_delivery', 'delivered'])->sum('total'),
                        (clone $query)->excludingStaffConsumption()->whereIn('status', ['paid', 'preparing'])->count(),
                        $query->excludingStaffConsumption()->count(),
                    ];
                }
            );
        }

        // FREE plan: monthly order usage for limit indicator
        $monthlyOrderCount = null;
        $monthlyOrderLimit = null;
        if ($company && ! $isSuperAdmin && $company->isFree()) {
            $monthlyOrderLimit = $company->plan?->maxOrdersPerMonth();
            $monthlyOrderCount = Cache::remember(
                "dashboard:company:{$company->id}:monthly-order-count:".now()->format('Y-m'),
                now()->addMinute(),
                fn () => $company->orders()
                    ->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])
                    ->whereNotIn('status', ['cancelled'])
                    ->count()
            );
        }

        return view('livewire.admin.dashboard', compact(
            'todayOrders', 'todayRevenue', 'pendingOrders', 'totalOrders', 'isCaixa',
            'canViewOrders', 'canViewBranches', 'canViewProducts', 'canSettings',
            'monthlyOrderCount', 'monthlyOrderLimit'
        ) + ['currentCompany' => $company])->layout('layouts.app', ['title' => 'Dashboard Admin']);
    }
}
