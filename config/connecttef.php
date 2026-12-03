<?php

return [
    // API Smart POS do ConnectTEF. A chave só fica no servidor.
    'base_url' => env('CONNECTTEF_BASE_URL', 'https://api.connecttef.com.br'),
    'api_key' => env('CONNECTTEF_API_KEY'),
    // Um webhook por parceiro, com token Bearer. Sem token configurado, o endpoint recusa tudo.
    'webhook_token' => env('CONNECTTEF_WEBHOOK_TOKEN'),
    // Só fora de produção: documento (CPF/CNPJ) de um cliente de teste do ConnectTEF, usado no vínculo
    // no lugar do documento da empresa. Não altera o cadastro nem os dados fiscais. Ignorado em produção.
    'test_document' => env('CONNECTTEF_TEST_DOCUMENT'),
    'timeout' => (int) env('CONNECTTEF_TIMEOUT', 10),
    // Cobrança sem resultado depois disso vira pendência (needs_review), sem cancelamento automático.
    // Largura (colunas) do texto enviado a /v1/print-jobs. Formato do base64 ainda a confirmar com o ConnectTEF.
    'print_width' => (int) env('CONNECTTEF_PRINT_WIDTH', 32),
    'stale_after_minutes' => (int) env('CONNECTTEF_STALE_AFTER_MINUTES', 10),
    // Cobrança parada em "sending" (processo morto entre gravar e enviar) vai para revisão depois disso.
    'stale_sending_minutes' => (int) env('CONNECTTEF_STALE_SENDING_MINUTES', 2),
    // Estorno sem resultado depois disso: a tela do pedido para de consultar e o operador confere e marca o resultado.
    'refund_stale_after_minutes' => (int) env('CONNECTTEF_REFUND_STALE_AFTER_MINUTES', 7),
];
