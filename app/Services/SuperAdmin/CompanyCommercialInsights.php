<?php

namespace App\Services\SuperAdmin;

use App\Enums\Plan;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Order;
use App\Models\PaymentTerminal;
use App\Models\RecipeLine;
use App\Models\RestaurantTable;
use App\Models\Scopes\CompanyScope;
use App\Models\StockCount;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Services\Company\AddonModulePricing;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Facades\Cache;

class CompanyCommercialInsights
{
    public function forCompany(Company $company): array
    {
        $usage = Cache::remember("superadmin:company:{$company->id}:commercial:v3", now()->addMinutes(5), function () use ($company) {
            $orders = Order::withoutGlobalScope(CompanyScope::class)->where('company_id', $company->id);
            $confirmed = (clone $orders)->excludingStaffConsumption()->whereIn('status', Order::CONFIRMED_STATUSES);
            $month = (clone $confirmed)->whereBetween('created_at', [now()->startOfMonth(), now()]);
            $recent = (clone $confirmed)->whereBetween('created_at', [now()->subDays(30), now()]);
            $previous = (clone $confirmed)->where('created_at', '>=', now()->subDays(60))->where('created_at', '<', now()->subDays(30));

            return [
                'month_orders' => (clone $month)->count(),
                'month_fees' => (float) (clone $month)->sum('fee'),
                'recent_orders' => (clone $recent)->count(),
                'recent_revenue' => (float) (clone $recent)->sum('total'),
                'previous_orders' => (clone $previous)->count(),
                'last_order_at' => (clone $confirmed)->max('created_at'),
                'pdv_orders' => (clone $recent)->where('order_type', 'pdv')->count(),
                'ifood_orders' => (clone $recent)->where('channel', 'ifood')->count(),
                'food99_orders' => (clone $recent)->where('channel', '99food')->count(),
                'tables' => RestaurantTable::where('company_id', $company->id)->where('active', true)->count(),
                'branches' => $company->branches()->withoutGlobalScope(CompanyScope::class)->count(),
                'stock_items' => StockItem::withoutGlobalScopes()->where('company_id', $company->id)->count(),
                'stock_recipe_products' => RecipeLine::withoutGlobalScopes()->where('company_id', $company->id)->distinct('product_id')->count('product_id'),
                'stock_entries' => StockEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('status', 'posted')->count(),
                'stock_counts' => StockCount::withoutGlobalScopes()->where('company_id', $company->id)->where('status', 'closed')->count(),
                'updated_at' => now(),
            ];
        });

        $plan = $company->plan;
        $modules = collect(AddonModulePricing::MODULES)->map(fn (array $definition, string $key) => [
            'key' => $key,
            'label' => $definition['label'],
            'enabled' => AddonModulePricing::hasAccess($key, $company),
            'active_flag' => $key === 'stock' ? (bool) $company->stock_module_enabled : AddonModulePricing::hasAccess($key, $company),
            'included' => AddonModulePricing::isIncludedByBundle($key, $company),
            'price' => AddonModulePricing::effectivePrice($key, $company),
        ])->all();
        $monthlyTotal = ($plan?->monthlyPrice() ?? 0) + AddonModulePricing::extraFor($company)['amount'];
        $growth = $usage['previous_orders'] > 0
            ? round(($usage['recent_orders'] - $usage['previous_orders']) / $usage['previous_orders'] * 100, 1)
            : null;
        $opportunities = [];
        $add = function (string $title, string $priority, string $reason, string $message, ?float $monthlyIncrease = null) use (&$opportunities, $company) {
            $opportunities[] = compact('title', 'priority', 'reason', 'monthlyIncrease') + [
                'message' => "Olá, equipe {$company->name}! {$message}",
            ];
        };

        if (! $company->active || $company->status !== 'ACTIVE') {
            $add('Retomar a operação', 'Prioridade', 'Empresa inativa ou com pendência de ativação/cobrança. Resolver a situação antes de oferecer expansão.', 'Podemos ajudar a revisar a ativação e as pendências da sua conta para retomar a operação na VEDDI?');
        } elseif ($company->pending_plan) {
            $add('Concluir mudança de plano', 'Prioridade', "Existe uma mudança pendente para {$company->pending_plan->label()}.", "Sua mudança para o plano {$company->pending_plan->label()} está pendente. Posso ajudar a conferir o que falta para concluir?");
        } elseif ($company->isOnTrial()) {
            $days = $company->trialDaysLeft();
            $add('Converter o teste grátis', 'Prioridade', "Teste grátis termina em {$days} dia(s), com {$usage['recent_orders']} pedido(s) confirmado(s) nos últimos 30 dias.", "Como está o teste da VEDDI? Faltam {$days} dia(s). Posso ajudar com a assinatura e com o que ainda faltar na operação?");
        } elseif ($usage['recent_orders'] === 0) {
            $reason = $usage['last_order_at'] ? 'Nenhum pedido confirmado nos últimos 30 dias.' : 'A empresa ainda não registrou pedidos confirmados.';
            $add('Acompanhar ativação e uso', 'Prioridade', $reason.' Confirmar dificuldades e apoiar os primeiros resultados.', 'Como está o uso da VEDDI? Posso ajudar a revisar o cadastro, o cardápio e a operação para vocês começarem a receber pedidos?');
        } else {
            if ($plan?->isLegacy() && $usage['branches'] >= $plan->maxBranches()) {
                $total = Plan::Veddi->monthlyPrice() + $usage['branches'] * (float) Plan::Veddi->extraBranchPrice();
                $add('Explorar expansão de filiais', $usage['branches'] > $plan->maxBranches() ? 'Alta' : 'Explorar', "{$usage['branches']} de {$plan->maxBranches()} filial(is) do plano em uso. Confirmar se há intenção de abrir novas unidades.", 'Vocês estão planejando novas unidades? O plano VEDDI não limita filiais: '.$this->money(Plan::Veddi->monthlyPrice()).'/mês com 1 filial e '.$this->money((float) Plan::Veddi->extraBranchPrice()).' por filial a mais. Podemos conversar sobre essa expansão?', $total - $plan->monthlyPrice());
            }

            if ($growth !== null && $growth >= 25) {
                $add('Conversar sobre o crescimento', 'Alta', "Pedidos confirmados cresceram {$growth}%: {$usage['previous_orders']} nos 30 dias anteriores e {$usage['recent_orders']} nos últimos 30 dias.", "O volume passou de {$usage['previous_orders']} para {$usage['recent_orders']} pedidos nos períodos de 30 dias. Como a equipe está lidando com esse crescimento? Podemos revisar os recursos que ajudam nessa rotina?");
            }

            foreach ($modules as $key => $module) {
                // Financeiro só entra na conversa quando a plataforma liberou o módulo para a empresa.
                if ($key === 'delivery' && ! \App\Support\CompanyFeature::enabled('delivery', $company->id)) {
                    continue;
                }
                if ($module['enabled'] || ($key === 'waiter' && ! $company->pdv_module_enabled) || ($key === 'finance' && ! $company->canUseFinance())) {
                    continue;
                }

                [$reason, $benefit, $priority] = match ($key) {
                    'pdv' => ['PDV não contratado. Confirmar se também há vendas no balcão ou atendimento presencial.', 'centralizar vendas de balcão, caixa e comandas', 'Explorar'],
                    'fiscal' => ["{$usage['recent_orders']} pedidos confirmados nos últimos 30 dias e módulo Fiscal não contratado. Confirmar como a emissão é feita hoje.", 'emitir documentos fiscais na rotina de vendas', 'Explorar'],
                    'kiosk' => ["{$usage['recent_orders']} pedidos confirmados nos últimos 30 dias e módulo Totem não contratado. Confirmar se há fila no balcão nos horários de pico.", 'deixar o cliente pedir e pagar sozinho no totem, sem fila no caixa', 'Explorar'],
                    'stock' => ["{$usage['recent_orders']} pedidos confirmados nos últimos 30 dias e módulo Estoque Geral não contratado. Grátis ao contratar PDV + Nota Fiscal.", 'controlar insumos, fichas técnicas, perdas e custo real (CMV)', 'Explorar'],
                    'delivery' => ['Entregas próprias não contratadas.', 'agrupar pedidos e fechar turnos dos entregadores', 'Explorar'],
                    'finance' => ["{$usage['recent_orders']} pedidos confirmados nos últimos 30 dias e módulo Financeiro não contratado. Confirmar como contas a pagar, recebíveis e DRE são controlados hoje.", 'controlar contas a pagar e a receber, conciliação e resultado do mês', 'Explorar'],
                    'waiter' => ["PDV ativo, {$usage['tables']} mesa(s) ativa(s) e {$usage['pdv_orders']} pedido(s) de PDV nos últimos 30 dias. Confirmar a rotina do salão.", 'registrar pedidos pelo garçom e organizar o atendimento das mesas', $usage['tables'] > 0 ? 'Alta' : 'Explorar'],
                };
                $add('Apresentar '.$module['label'], $priority, $reason, "Como vocês fazem para {$benefit} hoje? O {$module['label']} custa ".$this->money($module['price']).'/mês adicional. Posso apresentar como funciona e avaliar com vocês?', $module['price']);
            }
        }

        $priorityOrder = ['Prioridade' => 0, 'Alta' => 1, 'Explorar' => 2];
        usort($opportunities, fn (array $a, array $b) => $priorityOrder[$a['priority']] <=> $priorityOrder[$b['priority']]);

        $access = app(ModuleAccess::class);
        $moduleBranches = $access->activeBranches($company)->map(fn (Branch $branch) => [
            'name' => $branch->name,
            'modules' => collect($access->modulesOf($branch->id))
                ->map(fn (bool $complimentary, string $module) => AddonModulePricing::MODULES[$module]['label'].($complimentary ? ' (cortesia)' : ''))
                ->values()
                ->all(),
        ])->all();

        $licensed = PaymentTerminal::withoutGlobalScopes()->where('company_id', $company->id)->licensed()->count();
        $billed = AddonModulePricing::billableTerminalCount($company);
        $terminals = [
            'linked' => $licensed,
            'billed' => $billed,
            'revenue' => $billed * AddonModulePricing::terminalPrice(),
            // O ConnectTEF cobra a plataforma por todas, inclusive as isentas.
            'cost' => $licensed * (float) config('connecttef.unit_cost', 30),
        ];

        return compact('usage', 'modules', 'moduleBranches', 'terminals', 'monthlyTotal', 'growth', 'opportunities');
    }

    private function money(float $value): string
    {
        return 'R$ '.number_format($value, 2, ',', '.');
    }
}
