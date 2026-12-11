<?php

return [

    // Mensalidade do módulo PDV, cobrado por cima do plano atual da empresa.
    'addon_monthly_price' => (float) env('PDV_ADDON_PRICE', 99.00),

    'tab_payments' => [
        'enabled' => (bool) env('PDV_TAB_PAYMENTS_ENABLED', false),
        'company_ids' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('PDV_TAB_PAYMENTS_COMPANY_IDS', ''))
        ))),
    ],

];
