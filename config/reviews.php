<?php

/* Avaliações pós-entrega e NPS (N5, onda 3). Desligado por padrão; `REVIEWS_COMPANY_IDS` (vírgula) limita às empresas do piloto. */
return [
    'enabled' => (bool) env('REVIEWS_ENABLED', false),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('REVIEWS_COMPANY_IDS', ''))))),
];
