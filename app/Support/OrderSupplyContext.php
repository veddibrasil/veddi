<?php

namespace App\Support;

use App\Enums\SupplyContext;
use App\Models\Order;

class OrderSupplyContext
{
    /**
     * Determina o contexto de consumo de embalagens/insumos do pedido.
     *
     * Ordem de precedência (§5.4 do plano):
     * 1. Totem com consumption explícito
     * 2. Comanda aberta (is_open_tab, table_label, restaurant_table_id)
     * 3. Chat/marketplace: order_type delivery ou pickup → viagem
     * 4. PDV entrega ou retirada → viagem
     * 5. PDV balcão → configuração da filial (counter_supply_context)
     */
    public static function for(Order $order): SupplyContext
    {
        // 1. Totem com consumption explícito
        if ($order->consumption === 'to_go') {
            return SupplyContext::ToGo;
        }

        if ($order->consumption === 'here') {
            return SupplyContext::DineIn;
        }

        // 2. Comanda (mesa aberta)
        if ($order->is_open_tab || $order->table_label || $order->restaurant_table_id) {
            return SupplyContext::DineIn;
        }

        // 3. Chat e marketplaces: delivery ou pickup são viagem
        if (in_array($order->order_type, ['delivery', 'pickup'], true)) {
            return SupplyContext::ToGo;
        }

        // 4. PDV com entrega ou retirada
        if ($order->order_type === 'pdv') {
            if ($order->delivery_address_id !== null) {
                return SupplyContext::ToGo;
            }

            if (in_array($order->delivery_type, ['entrega', 'retirar'], true)) {
                return SupplyContext::ToGo;
            }

            // 5. PDV balcão: usa configuração da filial
            $counterContext = $order->branch?->counter_supply_context ?? 'to_go';

            return SupplyContext::from($counterContext) === SupplyContext::DineIn
                ? SupplyContext::DineIn
                : SupplyContext::ToGo;
        }

        return SupplyContext::ToGo;
    }
}
