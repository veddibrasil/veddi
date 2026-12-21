<?php

/* Página pública "Loja" com SEO e JSON-LD (M-Chat-6, onda 4). */
return [
    'enabled' => (bool) env('PUBLIC_STORE_ENABLED', true),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('PUBLIC_STORE_COMPANY_IDS', ''))))),
    'cache_seconds' => (int) env('PUBLIC_STORE_CACHE_SECONDS', 300),
];
