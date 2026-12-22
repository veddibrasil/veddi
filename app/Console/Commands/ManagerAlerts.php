<?php

namespace App\Console\Commands;

use App\Jobs\SendManagerPushJob;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\FiscalNote;
use App\Models\ManagerAlert;
use App\Models\ManagerAlertPreference;
use App\Models\Order;
use App\Models\PdvCashSession;
use App\Support\CompanyFeature;
use App\Support\Modules\ModuleAccess;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * Alertas do app do gestor (N8), a cada 5 minutos: confere os limites de cada gestor e grava um
 * alerta por assunto por hora (dedupe por `alert_key + window`). O push sai pelo job, que respeita
 * o horário de silêncio.
 */
class ManagerAlerts extends Command
{
    protected $signature = 'manager:alerts';

    protected $description = 'Verifica os limites de alerta de cada gestor e envia o Web Push';

    /** Abaixo disso a comparação com a semana passada é ruído (madrugada, loja abrindo). */
    public const SALES_DROP_MIN_CENTS = 20000;

    public function handle(): int
    {
        if (! config('manager.enabled')) {
            return self::SUCCESS;
        }

        foreach (Company::withoutGlobalScopes()->where('active', true)->lazyById() as $company) {
            if (! CompanyFeature::enabled('manager', $company->id)) {
                continue;
            }

            foreach (ManagerAlertPreference::withoutGlobalScopes()->where('company_id', $company->id)->lazyById() as $prefs) {
                $this->checkUser($company, $prefs);
            }
        }

        return self::SUCCESS;
    }

    private function checkUser(Company $company, ManagerAlertPreference $prefs): void
    {
        $user = $company->users()->find($prefs->user_id);
        if (! $user || ! $user->canAccessDashboard($company) || ! $user->hasPermission('orders.view', $company)) {
            return;
        }

        $branch = $user->lockedBranchId($company);
        // Fora de request: empresa (e filial do gestor) sempre explícitas.
        $scope = fn (string $model) => $model::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->when($branch, fn ($q) => $q->where('branch_id', $branch));

        $notify = function (string $key, string $title, string $route, array $params = []) use ($company, $user, $branch) {
            $alert = ManagerAlert::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'user_id' => $user->id, 'alert_key' => $key.'-'.($branch ?? 0), 'window' => now()->format('YmdH')],
                ['branch_id' => $branch, 'title' => $title, 'url' => route($route, $params, false)],
            );

            if ($alert->wasRecentlyCreated) {
                SendManagerPushJob::dispatch($company->id, $alert->id);
            }
        };

        $waiting = $scope(Order::class)
            ->whereAwaitingAcceptance()
            ->where('created_at', '<=', now()->subMinutes($prefs->order_waiting_minutes))
            ->exists();
        if ($waiting) {
            $notify('waiting', 'Pedido aguardando aceite', 'admin.orders.index', ['status' => 'awaiting_acceptance']);
        }

        if ($prefs->fiscal_rejected_enabled && $company->canUseFiscalNotes() && $user->hasPermission('fiscal.view', $company)
            && $scope(FiscalNote::class)->whereIn('status', ['rejected', 'error'])->where('created_at', '>=', today())->exists()) {
            $notify('fiscal', 'Nota fiscal com rejeição', 'admin.fiscal.control');
        }

        if ($prefs->critical_stock_enabled && $company->canUseSupplyStock() && $company->stock_module_enabled && $user->hasPermission('supplies.view', $company)) {
            $access = app(ModuleAccess::class);
            $stockBranchIds = $branch !== null
                ? ($access->has($branch, 'stock') ? [$branch] : [])
                : $access->branchesWith($company, 'stock')->pluck('id')->all();

            $hasCriticalSupply = $stockBranchIds !== []
                && BranchStockItem::withoutGlobalScopes()
                    ->join('stock_items', 'stock_items.id', '=', 'branch_stock_item.stock_item_id')
                    ->where('branch_stock_item.company_id', $company->id)
                    ->whereIn('branch_stock_item.branch_id', $stockBranchIds)
                    ->where('stock_items.active', true)
                    ->whereNull('stock_items.deleted_at')
                    ->where(fn ($q) => $q->where('branch_stock_item.quantity', '<', 0)
                        ->orWhere(fn ($q) => $q->where('branch_stock_item.min_quantity', '>', 0)->whereColumn('branch_stock_item.quantity', '<=', 'branch_stock_item.min_quantity')))
                    ->exists();

            $hasCriticalResale = $stockBranchIds !== []
                && \Illuminate\Support\Facades\DB::table('branch_product')
                    ->join('products', 'products.id', '=', 'branch_product.product_id')
                    ->where('products.company_id', $company->id)
                    ->where('products.active', true)
                    ->whereIn('branch_product.branch_id', $stockBranchIds)
                    ->where('branch_product.track_stock', true)
                    ->where('branch_product.min_quantity', '>', 0)
                    ->whereColumn('branch_product.quantity', '<=', 'branch_product.min_quantity')
                    ->exists();

            if ($hasCriticalSupply || $hasCriticalResale) {
                $notify('stock', 'Estoque em nível crítico', 'admin.stock.shopping');
            }
        }

        if ($user->canManageClosing($company)) {
            $cashDiff = $scope(PdvCashSession::class)
                ->where('closed_at', '>=', today())
                ->whereNotNull('closing_amount')
                ->whereNotNull('expected_amount')
                ->get(['closing_amount', 'expected_amount'])
                ->contains(fn ($session) => abs(Money::toCents($session->closing_amount) - Money::toCents($session->expected_amount)) >= $prefs->cash_discrepancy_cents);
            if ($cashDiff) {
                $notify('cash', 'Divergência no fechamento de caixa', 'admin.pdv.report');
            }
        }

        // Hoje até agora contra o mesmo dia da semana passada até a mesma hora.
        $sales = fn ($until) => $scope(Order::class)
            ->excludingStaffConsumption()
            ->whereIn('status', Order::CONFIRMED_STATUSES)
            ->whereBetween('created_at', [$until->copy()->startOfDay(), $until])
            ->pluck('total')
            ->sum(fn ($total) => Money::toCents($total));

        $lastWeek = $sales(now()->subWeek());
        if ($lastWeek >= self::SALES_DROP_MIN_CENTS && $sales(now()) * 100 <= $lastWeek * (100 - $prefs->sales_drop_pct)) {
            $notify('sales', 'Queda nas vendas frente à semana passada', 'admin.dashboard');
        }
    }
}
