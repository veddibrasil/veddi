<?php

/*
 * Onda 2 do plano de melhorias (cardápio, upsell, engenharia e QR da mesa). Ligado para todas
 * as empresas por padrão; a flag (false) desliga na plataforma e a allowlist (ids) restringe a
 * algumas empresas, se for preciso voltar atrás.
 */

$ids = fn (string $env) => array_values(array_filter(
    array_map('intval', explode(',', (string) env($env, '')))
));

return [
    // M-Card-2: preço por canal (override por produto, regra por canal) e por horário (Happy Hour).
    'channel_prices' => [
        'enabled' => (bool) env('CHANNEL_PRICES_ENABLED', true),
        'company_ids' => $ids('CHANNEL_PRICES_COMPANY_IDS'),
    ],

    // M-Chat-1: sugestão de complemento no carrinho do chat (co-ocorrência dos últimos 30 dias).
    'upsell' => [
        'enabled' => (bool) env('CHAT_UPSELL_ENABLED', true),
        'company_ids' => $ids('CHAT_UPSELL_COMPANY_IDS'),
        'lookback_days' => (int) env('CHAT_UPSELL_LOOKBACK_DAYS', 30),
        // Pedidos com o par para ele virar sugestão.
        'min_support' => (int) env('CHAT_UPSELL_MIN_SUPPORT', 3),
        'per_product' => 5,
        'max_suggestions' => 3,
    ],

    // M-Card-1: engenharia de cardápio (popularidade x margem). Relatório só leitura.
    'menu_engineering' => [
        'enabled' => (bool) env('MENU_ENGINEERING_ENABLED', true),
        'company_ids' => $ids('MENU_ENGINEERING_COMPANY_IDS'),
    ],

    // N2: pedido pelo QR Code da mesa (cai na comanda da mesa). Exige PDV + Garçom na empresa e a
    // opção ligada na filial (Mesas e comandas).
    'table_qr' => [
        'enabled' => (bool) env('TABLE_QR_ENABLED', true),
        'company_ids' => $ids('TABLE_QR_COMPANY_IDS'),
        // Itens por envio e quantidade máxima por item (evita pedido-trote gigante).
        'max_lines' => 30,
        'max_qty' => 20,
    ],
];
