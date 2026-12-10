<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('integrar_api')]
#[Description('Passo a passo para um desenvolvedor integrar o sistema de WhatsApp com a API REST de pedidos da VEDDI.')]
class IntegrateApi extends Prompt
{
    public function arguments(): array
    {
        return [
            new Argument('linguagem', 'Linguagem/stack do sistema do desenvolvedor (ex.: Node.js, PHP, Python).'),
        ];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate(['linguagem' => ['nullable', 'string', 'max:40']]);
        $language = $validated['linguagem'] ?? 'a linguagem do projeto';
        $base = url('/api/v1');

        return Response::text(<<<TXT
        Ajude-me a integrar meu sistema de atendimento por WhatsApp com a API de pedidos da VEDDI, escrevendo código em {$language}.

        Contexto: base {$base}, autenticação "Authorization: Bearer vdk_..." (chave gerada pelo restaurante no painel). Leia os recursos veddi://docs/guide, veddi://docs/openapi e veddi://webhooks antes de escrever código.

        Passos:
        1. Cliente HTTP com a chave, tratando o formato de erro {"error": {code, message, details}}, 429 com Retry-After e timeouts.
        2. GET /branches e GET /branches/{branch}/status para saber se dá para vender.
        3. GET /branches/{branch}/catalog com cache por ETag (If-None-Match → 304) e invalidação no webhook catalog.updated.
        4. POST /branches/{branch}/quote com o carrinho montado na conversa.
        5. POST /orders com Idempotency-Key único por pedido e expected_total = total da cotação; tratar 409 price_changed reconfirmando com o cliente.
        6. Endpoint de webhook: verificar X-Veddi-Signature (HMAC-SHA256 de "{timestamp}.{corpo bruto}"), descartar X-Veddi-Delivery repetido, responder 2xx rápido e processar em fila; mapear cada evento para a mensagem ao cliente.
        7. Fallback sem webhook: GET /orders?updated_since=... a cada 30–60 s.
        8. Um pedido de teste (retirada, dinheiro) e conferência no painel da loja, onde ele aparece aguardando aceite.

        Use as ferramentas deste servidor MCP (get_menu, quote_cart, get_order...) para ver respostas reais da loja enquanto escreve o código. Não crie pedido de teste sem combinar com o restaurante.
        TXT);
    }
}
