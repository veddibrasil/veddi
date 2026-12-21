<?php

/* Reservas e fila de espera (N6, onda 4). Ligado por padrão; `RESERVATIONS_COMPANY_IDS` restringe se preenchida. */
return [
    'enabled' => (bool) env('RESERVATIONS_ENABLED', true),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('RESERVATIONS_COMPANY_IDS', ''))))),
];
