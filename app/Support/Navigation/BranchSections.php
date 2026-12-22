<?php

namespace App\Support\Navigation;

use App\Models\Branch;

/**
 * Seções de configuração de uma filial (abas da tela da filial e busca do painel).
 * A sidebar não lista mais cada filial: ela leva a "Filiais" e as seções ficam dentro da tela.
 */
class BranchSections
{
    /**
     * A chave é o sufixo da rota `admin.branches.{chave}`.
     *
     * @return array<string, array{label: string, icon: string}>
     */
    public static function items(Branch $branch): array
    {
        $items = [
            'edit' => ['label' => 'Dados e horários', 'icon' => 'pencil-square'],
            'delivery' => ['label' => 'Entrega', 'icon' => 'truck'],
            'payments' => ['label' => 'Pagamentos', 'icon' => 'credit-card'],
            'pauses' => ['label' => 'Pausas e feriados', 'icon' => 'calendar-days'],
            'printer' => ['label' => 'Impressoras', 'icon' => 'printer'],
        ];

        // Maquininha, taxa de serviço e mesas só têm efeito no PDV; a impressora também imprime o pedido aceito.
        if ($branch->hasModule('pdv')) {
            if (auth()->user()?->isCompanyAdmin($branch->company)) {
                $items['card-terminals'] = ['label' => 'Maquininhas', 'icon' => 'credit-card'];
            }
            $items['service-charges'] = [
                'label' => config('pdv.service_charge_split_enabled', true) ? 'Taxa de serviço e gorjetas' : 'Taxa de serviço e couvert',
                'icon' => 'currency-dollar',
            ];
            $items['tables'] = ['label' => 'Mesas e comandas', 'icon' => 'table-cells'];
        }

        return $items;
    }
}
