<?php

return [
    /*
     * Liga o módulo de estoque geral para toda a plataforma.
     * Mesmo com true, cada empresa precisa habilitar em Configurações (stock_module_enabled).
     * STOCK_COMPANY_IDS limita a quais empresas o menu aparece (vazio = todas).
     */
    'enabled' => (bool) env('STOCK_ENABLED', false),

    'company_ids' => array_filter(
        array_map('intval', explode(',', (string) env('STOCK_COMPANY_IDS', '')))
    ),
];
