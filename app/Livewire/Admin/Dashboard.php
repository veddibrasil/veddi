<?php

namespace App\Livewire\Admin;

use App\Models\Branch;
use App\Models\Order;
use App\Services\Finance\BalanceService;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

class Dashboard extends Component
{
    #[\Livewire\Attributes\Url]
    public string $branchFilter = '';

    public float $availableBalance = 0.0;

    public int $companyId = 0;

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        // A rota deixa passar o tipo criado pela empresa; papel operacional nunca entra.
        abort_unless($user?->isSuperAdmin() || ($company && $user?->canAccessDashboard($company)), 403);

        $this->companyId = $company?->id ?? 0;

        if ($company && ! $user?->isSuperAdmin() && $user?->isCompanyAdmin($company) && $user?->hasPermission('company.settings', $company)) {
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

        if ($company && ! $user?->isSuperAdmin() && $user?->isCompanyAdmin($company) && $user?->hasPermission('company.settings', $company)) {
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

        $shift = null;
        $units = collect();
        $alerts = [];
        $branchId = null;
        if ($canViewOrders) {
            $branchId = $company && $user?->isBranchScoped($company)
                ? $user->branchIdForCompany($company)
                : null;

            if ($company) {
                $units = Branch::where('company_id', $company->id)->where('active', true)
                    ->when($branchId, fn ($q) => $q->whereKey($branchId))->get();
                if (! $branchId && $units->contains('id', (int) $this->branchFilter)) {
                    $branchId = (int) $this->branchFilter;
                }
            }
            $todayDate = today()->toDateString();
            $cacheKey = match (true) {
                $branchId !== null => "dashboard:branch:{$branchId}:{$todayDate}",
                $company !== null => "dashboard:company:{$company->id}:{$todayDate}",
                default => "dashboard:global:{$todayDate}",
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

                    $todayOrders = (clone $query)
                        ->with('customer:id,name')
                        ->excludingStaffConsumption()
                        ->whereDate('created_at', today())
                        ->get();

                    return [
                        $todayOrders,
                        $todayOrders->whereIn('status', ['paid', 'preparing', 'ready', 'out_for_delivery', 'delivered'])->sum('total'),
                        (clone $query)->excludingStaffConsumption()->whereIn('status', ['paid', 'preparing'])->count(),
                        $query->excludingStaffConsumption()->count(),
                    ];
                }
            );
        }

        if ($company && $canViewOrders) {
            $service = app(\App\Services\Admin\OperationalAlertsService::class);
            $shift = Cache::remember($cacheKey.':shift:'.today()->toDateString(), 60, fn () => $service->shift($company, $branchId, $todayOrders));
            $alerts = $service->alerts($company, $user, $branchId, $shift);
            if (\App\Support\CompanyFeature::enabled('reviews', $company->id) && $can('orders.view')) {
                $negative = \App\Models\OrderReview::where('company_id', $company->id)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->where('rating', '<=', 2)->whereNull('replied_at')->count();
                if ($negative) {
                    $alerts[] = ["$negative avaliações negativas sem resposta", 'admin.reviews.index'];
                }
            }
        }

        // Comparativo de filiais: só com 2+ filiais ativas e para quem enxerga a rede inteira.
        $canCompareBranches = $canViewOrders
            && BranchComparison::canView($user, $company)
            && Branch::withoutGlobalScopes()->where('company_id', $company->id)->where('active', true)->count() > 1;

        // Teste grátis: prazo à vista de quem administra a assinatura.
        $trialDaysLeft = $company && ! $isSuperAdmin && $canSettings && $company->isOnTrial()
            ? $company->trialDaysLeft()
            : null;

        // Estoque geral: resumo de alertas (abaixo do mínimo, saldo negativo e atalhos)
        $stockAlerts = null;
        $canViewStock = $company && $company->canUseSupplyStock() && $company->stock_module_enabled
            && ($isSuperAdmin || $user?->hasPermission('supplies.view', $company) || $user?->hasPermission('supplies.manage', $company));
        $canViewCostReports = \App\Support\Stock\StockNavigation::canViewCostReports($user, $company);

        if ($canViewStock) {
            $lockedBranchId = $company && $user?->isBranchScoped($company)
                ? $user->branchIdForCompany($company)
                : null;

            $lockedBranchId ??= $branchId;
            $stockCacheKey = $lockedBranchId
                ? "dashboard:stock:branch:{$lockedBranchId}"
                : "dashboard:stock:company:{$company->id}";

            $stockAlerts = Cache::remember($stockCacheKey, now()->addMinutes(2), function () use ($company, $lockedBranchId) {
                $base = \App\Models\BranchStockItem::withoutGlobalScopes()
                    ->join('stock_items', 'stock_items.id', '=', 'branch_stock_item.stock_item_id')
                    ->where('branch_stock_item.company_id', $company->id)
                    ->where('stock_items.active', true)
                    ->whereNull('stock_items.deleted_at')
                    ->when($lockedBranchId !== null, fn ($q) => $q->where('branch_stock_item.branch_id', $lockedBranchId));

                $negative = (clone $base)->where('branch_stock_item.quantity', '<', 0)->count();
                $low = (clone $base)
                    ->where('branch_stock_item.quantity', '>=', 0)
                    ->where('branch_stock_item.min_quantity', '>', 0)
                    ->whereColumn('branch_stock_item.quantity', '<=', 'branch_stock_item.min_quantity')
                    ->count();

                return ['negative' => $negative, 'low' => $low];
            });
        }

        $canViewStockShopping = $canViewStock && ($isSuperAdmin || $user?->hasPermission('supplies.view', $company));
        $canViewStockCounts = $canViewStock && ($isSuperAdmin || $user?->hasPermission('supplies.view', $company) || $user?->hasPermission('supplies.count', $company));
        if ($canViewStockCounts && ($stockAlerts['negative'] ?? 0) > 0) {
            $alerts[] = [$stockAlerts['negative'].' itens com estoque negativo', 'admin.stock.counts'];
        }
        if ($canViewStockShopping && ($stockAlerts['low'] ?? 0) > 0) {
            $alerts[] = [$stockAlerts['low'].' itens no mínimo ou abaixo dele', 'admin.stock.shopping'];
        }

        return view('livewire.admin.dashboard', compact(
            'branchId', 'units', 'shift', 'alerts', 'todayOrders', 'todayRevenue', 'pendingOrders', 'totalOrders', 'isCaixa',
            'canViewOrders', 'canViewBranches', 'canViewProducts', 'canSettings',
            'trialDaysLeft', 'canCompareBranches',
            'canViewStock', 'canViewStockShopping', 'canViewStockCounts', 'canViewCostReports', 'stockAlerts'
        ) + ['currentCompany' => $company])->layout('layouts.app', ['title' => 'Dashboard']);
    }
}
