<?php

return [
    /*
    |--------------------------------------------------------------------------
    | API de pedidos para sistema externo (atendimento por WhatsApp)
    |--------------------------------------------------------------------------
    | Um sistema de terceiro (bot/plataforma de WhatsApp) lê loja, cardápio e cupons, cota o
    | carrinho, cria pedidos e acompanha o status por /api/v1 e pelo servidor MCP (/mcp/v1).
    | Cada empresa gera a própria chave no painel (/admin/settings/api). Guia: docs/api-pedidos-whatsapp.md.
    |
    | Desligado (padrão), a tela some e toda chamada responde 403.
    */
    'enabled' => (bool) env('EXTERNAL_API_ENABLED', false),

    /* Empresas liberadas (ids separados por vírgula). Vazio = todas. */
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('EXTERNAL_API_COMPANY_IDS', ''))))),

    /* Requisições por minuto, por chave. */
    'rate_limit' => (int) env('EXTERNAL_API_RATE_LIMIT', 120),
    'order_rate_limit' => (int) env('EXTERNAL_API_ORDER_RATE_LIMIT', 30),

    /* Prefixo visível da chave (o resto só existe na tela, uma vez). */
    'token_prefix' => 'vdk_',

    'catalog_cache_seconds' => 60,

    'webhooks' => [
        'timeout' => (int) env('EXTERNAL_API_WEBHOOK_TIMEOUT', 10),
        'tries' => 8,
        'backoff' => [30, 120, 300, 900, 1800, 3600],
        /* Em produção só https e nunca IP privado/loopback (SSRF). Fora de produção, http local é aceito para teste. */
        'allow_private_hosts' => (bool) env('EXTERNAL_API_WEBHOOK_ALLOW_PRIVATE', env('APP_ENV') !== 'production'),
        /* Eventos de empresa (catálogo, cupom, filial) agrupados nesta janela. */
        'debounce_seconds' => 60,
        'keep_days' => 30,
    ],
];
