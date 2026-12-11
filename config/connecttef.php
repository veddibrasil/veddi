<?php

return [
    // API Smart POS do ConnectTEF. A chave só fica no servidor.
    'base_url' => env('CONNECTTEF_BASE_URL', 'https://api.connecttef.com.br'),
    'api_key' => env('CONNECTTEF_API_KEY'),
    // Um webhook por parceiro, com token Bearer. Sem token configurado, o endpoint recusa tudo.
    'webhook_token' => env('CONNECTTEF_WEBHOOK_TOKEN'),
    // Mensalidade cobrada da empresa por maquininha vinculada, na mesma fatura do plano.
    'monthly_price' => (float) env('CARD_TERMINAL_MONTHLY_PRICE', 60),
    // Quanto o ConnectTEF cobra da plataforma por maquininha (só para a margem no super admin).
    'unit_cost' => (float) env('CONNECTTEF_UNIT_COST', 30),
    // Só fora de produção: documento (CPF/CNPJ) de um cliente de teste do ConnectTEF, usado no vínculo
    // no lugar do documento da empresa. Não altera o cadastro nem os dados fiscais. Ignorado em produção.
    'test_document' => env('CONNECTTEF_TEST_DOCUMENT'),
    'timeout' => (int) env('CONNECTTEF_TIMEOUT', 10),
    // Cobrança sem resultado depois disso vira pendência (needs_review), sem cancelamento automático.
    // Cupom enviado a /v1/print-jobs: PNG (a Smart POS decodifica o base64 como imagem).
    // Colunas de texto e largura da imagem em pontos (384 = bobina de 58 mm).
    'print_width' => (int) env('CONNECTTEF_PRINT_WIDTH', 32),
    'print_pixels' => (int) env('CONNECTTEF_PRINT_PIXELS', 384),
    'stale_after_minutes' => (int) env('CONNECTTEF_STALE_AFTER_MINUTES', 10),
    // Cobrança parada em "sending" (processo morto entre gravar e enviar) vai para revisão depois disso.
    'stale_sending_minutes' => (int) env('CONNECTTEF_STALE_SENDING_MINUTES', 2),
    // Estorno sem resultado depois disso: a tela do pedido para de consultar e o operador confere e marca o resultado.
    'refund_stale_after_minutes' => (int) env('CONNECTTEF_REFUND_STALE_AFTER_MINUTES', 7),
];
