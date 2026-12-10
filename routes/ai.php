<?php

use App\Mcp\Servers\VeddiOrdersServer;
use Laravel\Mcp\Facades\Mcp;

/*
|--------------------------------------------------------------------------
| Servidor MCP da API de pedidos (atendimento por WhatsApp)
|--------------------------------------------------------------------------
| Mesma chave Bearer, tenant e limite da API REST (/api/v1). Guia: docs/api-pedidos-whatsapp.md.
*/
Mcp::web('/mcp/v1', VeddiOrdersServer::class)
    ->middleware(['api.credential', 'throttle:external-api'])
    ->name('mcp.v1');
