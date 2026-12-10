<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('guia-integracao')]
#[Uri('veddi://docs/guide')]
#[MimeType('text/markdown')]
#[Description('Guia de integração: fluxo do atendimento por WhatsApp, regras de preço, opções, pagamento, Pix, cancelamento e erros.')]
class IntegrationGuide extends Resource
{
    public function handle(Request $request): Response
    {
        return Response::text((string) file_get_contents(resource_path('mcp/guia-api-pedidos.md')));
    }
}
