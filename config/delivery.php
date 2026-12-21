<?php

/* Despacho, app do entregador e acerto (N3 fase 1, onda 3). Também exige o módulo pago Entregas na filial. Desligado por padrão; `DELIVERY_LOGISTICS_COMPANY_IDS` (vírgula) limita às empresas do piloto. */
return [
    'enabled' => (bool) env('DELIVERY_LOGISTICS_ENABLED', false),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('DELIVERY_LOGISTICS_COMPANY_IDS', ''))))),
    'addon_monthly_price' => env('DELIVERY_MONTHLY_PRICE', 49),
    // Raio (km, linha reta) para sugerir pedidos na mesma rota.
    'radius_km' => 2,
    // Entrega terceirizada (N3 fase 2, onda 4): ligado por padrão.
    'external_enabled' => (bool) env('EXTERNAL_DELIVERY_ENABLED', true),
    'external_company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('EXTERNAL_DELIVERY_COMPANY_IDS', ''))))),
    'external_provider' => env('EXTERNAL_DELIVERY_PROVIDER', 'ifood_envios'),
    'external_webhook_secret' => (string) env('EXTERNAL_DELIVERY_WEBHOOK_SECRET', ''),
    'ifood_envios' => [
        'base_url' => (string) env('IFOOD_ENVIOS_BASE_URL', ''),
        'api_key' => (string) env('IFOOD_ENVIOS_API_KEY', ''),
        'base_fee_cents' => (int) env('IFOOD_ENVIOS_FALLBACK_FEE_CENTS', 990),
    ],
];
