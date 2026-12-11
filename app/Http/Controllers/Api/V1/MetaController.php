<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\ExternalApi\ApiMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class MetaController extends ApiController
{
    public function meta(): JsonResponse
    {
        return $this->data(ApiMeta::all());
    }

    /** Especificação OpenAPI 3.1, pública (para importar no Postman/Insomnia ou gerar cliente). */
    public function openapi(): Response
    {
        $path = base_path('docs/openapi/api-v1.yaml');
        abort_unless(is_file($path), 404);

        return response((string) file_get_contents($path), 200, [
            'Content-Type' => 'application/yaml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
