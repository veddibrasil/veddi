<?php

/* KDS modo TV da cozinha (M-Ped-3, onda 3). Desligado por padrão; `KDS_COMPANY_IDS` (vírgula) limita às empresas do piloto. */
return [
    'enabled' => (bool) env('KDS_ENABLED', false),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('KDS_COMPANY_IDS', ''))))),
];
