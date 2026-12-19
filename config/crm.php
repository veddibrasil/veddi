<?php

/*
 * CRM do restaurante (N1 da Onda 2). Fidelidade/cashback ficou fora desta fase (decisão D1 do
 * plano). Ligado para todas as empresas por padrão; CRM_ENABLED=false desliga e CRM_COMPANY_IDS
 * restringe a algumas empresas.
 */

return [
    'enabled' => (bool) env('CRM_ENABLED', true),

    'company_ids' => array_values(array_filter(
        array_map('intval', explode(',', (string) env('CRM_COMPANY_IDS', '')))
    )),

    // Segmentos RFM (dias desde o último pedido próprio e número de pedidos).
    'rfm' => [
        'at_risk_after_days' => (int) env('CRM_AT_RISK_DAYS', 45),
        'lost_after_days' => (int) env('CRM_LOST_DAYS', 90),
        'champion_min_orders' => (int) env('CRM_CHAMPION_MIN_ORDERS', 5),
    ],

    // Pedido até N dias depois do envio conta para a campanha (último toque).
    'attribution_days' => 7,

    // Envio por e-mail (mesmo provedor do e-mail marketing da plataforma, remetente com o nome da loja).
    'queue' => env('CRM_QUEUE', env('MARKETING_QUEUE', 'marketing')),
    'max_recipients_per_campaign' => (int) env('CRM_MAX_RECIPIENTS', 5000),
];
