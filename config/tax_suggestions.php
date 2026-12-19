<?php

/* Sugestão de tributação por NCM (M-Fiscal-2, onda 3). Desligado por padrão; `TAX_SUGGESTIONS_COMPANY_IDS` (vírgula) limita às empresas do piloto. */
return [
    'enabled' => (bool) env('TAX_SUGGESTIONS_ENABLED', false),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('TAX_SUGGESTIONS_COMPANY_IDS', ''))))),
];
