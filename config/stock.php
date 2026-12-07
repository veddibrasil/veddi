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
];
