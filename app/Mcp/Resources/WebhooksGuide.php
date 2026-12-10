<?php

namespace App\Mcp\Resources;

use App\Services\ExternalApi\WebhookDispatcher;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('webhooks')]
#[Uri('veddi://webhooks')]
#[MimeType('text/markdown')]
#[Description('Eventos de webhook, payload, retentativa e como verificar a assinatura X-Veddi-Signature.')]
class WebhooksGuide extends Resource
{
    public function handle(Request $request): Response
    {
        $events = collect(WebhookDispatcher::EVENTS)
            ->map(fn (string $description, string $event) => "| `{$event}` | {$description} |")
            ->implode("\n");

        return Response::text(<<<MD
        # Webhooks da API de pedidos VEDDI

        O restaurante cadastra a URL (https) no painel e recebe o segredo de assinatura. Cada evento é um POST JSON:

        ```json
        {"id": "uuid", "event": "order.accepted", "api_version": "v1", "company_id": 5, "created_at": "2026-12-10T19:42:10-03:00", "data": {"order": {}}}
        ```

        | Evento | Quando |
        |---|---|
        {$events}

        - Eventos de pedido trazem `data.order` no mesmo formato de `GET /orders/{order}` (ferramenta `get_order`).
        - Eventos da loja (cardápio, cupom, filial) são agrupados em janelas de 60 s e trazem `branch_id`: busque de novo o que mudou.
        - Responda 2xx em até 10 s. Sem 2xx (ou 408/429/5xx), reenviamos até 8 vezes em ~2 h; outro 4xx não é reenviado.
        - `X-Veddi-Delivery` é o mesmo nas retentativas: use para descartar repetidos.

        ## Assinatura

        Headers: `X-Veddi-Event`, `X-Veddi-Delivery`, `X-Veddi-Timestamp`, `X-Veddi-Signature: sha256=<hex>`.
        A assinatura é HMAC-SHA256 com o segredo sobre `"{timestamp}.{corpo bruto}"`. Compare em tempo constante e recuse timestamp com mais de 5 minutos.

        ```php
        \$expected = 'sha256='.hash_hmac('sha256', \$timestamp.'.'.\$rawBody, \$secret);
        \$ok = abs(time() - (int) \$timestamp) <= 300 && hash_equals(\$expected, \$signature);
        ```
        MD);
    }
}
