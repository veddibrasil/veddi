<?php

return [
    // API Smart POS do ConnectTEF. A chave só fica no servidor.
    'base_url' => env('CONNECTTEF_BASE_URL', 'https://api.connecttef.com.br'),
    'api_key' => env('CONNECTTEF_API_KEY'),
    // Um webhook por parceiro, com token Bearer. Sem token configurado, o endpoint recusa tudo.
    'webhook_token' => env('CONNECTTEF_WEBHOOK_TOKEN'),
    'timeout' => (int) env('CONNECTTEF_TIMEOUT', 10),
    // Cobrança sem resultado depois disso vira pendência (needs_review), sem cancelamento automático.
    'stale_after_minutes' => (int) env('CONNECTTEF_STALE_AFTER_MINUTES', 10),
];
