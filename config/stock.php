<?php

return [
    /*
     * Liga o módulo de estoque geral para toda a plataforma.
     * Mesmo com true, cada empresa precisa contratar em Assinatura (ou ter PDV + Fiscal).
     * STOCK_COMPANY_IDS limita a quais empresas o menu aparece (vazio = todas).
     */
    'enabled' => (bool) env('STOCK_ENABLED', false),

    // Mensalidade do módulo Estoque Geral contratado avulso.
    // Empresas com Módulo PDV + Módulo Fiscal ativos ganham este módulo sem custo adicional.
    'addon_monthly_price' => (float) env('STOCK_ADDON_MONTHLY_PRICE', 49.00),

    'company_ids' => array_filter(
        array_map('intval', explode(',', (string) env('STOCK_COMPANY_IDS', '')))
    ),

    // Consulta opcional de GTIN/EAN para pré-preencher cadastro de itens industrializados.
    'gtin_lookup_enabled' => (bool) env('STOCK_GTIN_LOOKUP_ENABLED', true),
    'cosmos_token' => (string) env('COSMOS_API_TOKEN', ''),
    'gtin_timeout_seconds' => (int) env('STOCK_GTIN_TIMEOUT_SECONDS', 2),

    // Onda 4: validade/FEFO (M-Est-1), cotações (M-Est-2) e previsão de consumo (M-Est-3).
    'fefo_enabled' => (bool) env('STOCK_FEFO_ENABLED', true),
    'quotes_enabled' => (bool) env('STOCK_QUOTES_ENABLED', true),
    'forecast_enabled' => (bool) env('STOCK_FORECAST_ENABLED', true),
];
