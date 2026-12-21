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

    // Onda 4: mapa do salão (M-PDV-1), rateio de taxa de serviço (M-PDV-2), Pix NFC (M-PDV-3).
    'floor_map_enabled' => (bool) env('PDV_FLOOR_MAP_ENABLED', true),
    'service_charge_split_enabled' => (bool) env('PDV_SERVICE_CHARGE_SPLIT_ENABLED', true),
    'pix_nfc_enabled' => (bool) env('PDV_PIX_NFC_ENABLED', true),

];
