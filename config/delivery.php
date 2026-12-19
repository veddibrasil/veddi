<?php

/* Despacho, app do entregador e acerto (N3 fase 1, onda 3). Também exige o módulo pago Entregas na filial. Desligado por padrão; `DELIVERY_LOGISTICS_COMPANY_IDS` (vírgula) limita às empresas do piloto. */
return [
    'enabled' => (bool) env('DELIVERY_LOGISTICS_ENABLED', false),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('DELIVERY_LOGISTICS_COMPANY_IDS', ''))))),
    'addon_monthly_price' => env('DELIVERY_MONTHLY_PRICE', 49),
    // Raio (km, linha reta) para sugerir pedidos na mesma rota.
    'radius_km' => 2,
];
