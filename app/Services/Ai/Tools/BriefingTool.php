<?php

namespace App\Services\Ai\Tools;

use App\Models\Company;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonInterface as Carbon;

/** Retrato do dia com pendências ainda abertas, inclusive as de dias anteriores. */
final class BriefingTool extends SalesSummaryTool
{
    protected function report(User $user, Company $company, int $branch, Carbon $from, Carbon $until): array
    {
        ['data' => $sales, 'previous' => $previous] = $this->summary($company, $branch, $from, $until);
        $orders = Order::withoutGlobalScopes()->where('company_id', $company->id)
            ->where('branch_id', $branch)->excludingStaffConsumption();
        $pending = (clone $orders)->whereAwaitingAcceptance()->count();
        $late = (clone $orders)->whereStatus('preparing')->where('estimated_ready_at', '<', $until)->count();
        $delivery = (clone $orders)->whereStatus('out_for_delivery')->where('estimated_delivery_at', '<', $until)->count();

        $revenue = $sales['Vendas (centavos)'];
        $next = match (true) {
            $pending > 0 => 'Confira primeiro os pedidos que aguardam aceite.',
            $late > 0 => 'Confira com a cozinha o prazo dos pedidos em atraso.',
            $delivery > 0 => 'Confirme a previsão com os entregadores e avise os clientes.',
            $sales['Pedidos cancelados'] > 0 => 'Revise os motivos dos cancelamentos de hoje.',
            $revenue < $previous => 'As vendas estão abaixo de ontem. Compare os canais e confira a disponibilidade dos produtos.',
            $sales['Pedidos'] === 0 => 'Ainda não há vendas confirmadas. Confira o horário da loja e os produtos disponíveis.',
            default => 'Sem atrasos ou pedidos aguardando aceite. Confira quais canais lideram as vendas.',
        };

        return [
            'Próximo passo' => $next,
            'Faturamento hoje (centavos)' => $revenue,
            'Ontem até este horário (centavos)' => $previous,
            'Pedidos confirmados' => $sales['Pedidos'],
            'Ticket médio (centavos)' => $sales['Ticket médio (centavos)'],
            'Cancelados hoje' => $sales['Pedidos cancelados'],
            'Aguardando aceite' => $pending,
            'Preparo atrasado' => $late,
            'Entrega atrasada' => $delivery,
        ];
    }
}
