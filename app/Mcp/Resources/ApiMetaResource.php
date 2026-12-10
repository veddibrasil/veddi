<?php

namespace App\Mcp\Resources;

use App\Services\ExternalApi\ApiMeta;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('meta')]
#[Uri('veddi://meta')]
#[MimeType('application/json')]
#[Description('Listas fixas: status do pedido (rótulo e se é final), formas de pagamento, modalidades, tipos de cupom e de taxa, códigos de erro e eventos de webhook.')]
class ApiMetaResource extends Resource
{
    public function handle(Request $request): Response
    {
        return Response::json(ApiMeta::all());
    }
}
