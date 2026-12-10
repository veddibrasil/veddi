<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('openapi')]
#[Uri('veddi://docs/openapi')]
#[MimeType('application/yaml')]
#[Description('Especificação OpenAPI 3.1 da API REST /api/v1: endpoints, schemas, erros e payloads de webhook.')]
class OpenApiSpec extends Resource
{
    public function handle(Request $request): Response
    {
        return Response::text((string) file_get_contents(base_path('docs/openapi/api-v1.yaml')));
    }
}
