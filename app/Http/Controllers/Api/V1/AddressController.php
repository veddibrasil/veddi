<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Fiscal\FiscalPostalCodeLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AddressController extends ApiController
{
    public function __construct(private FiscalPostalCodeLookup $lookup) {}

    public function lookup(Request $request): JsonResponse
    {
        $request->validate(['cep' => 'required|string']);

        $cep = preg_replace('/\D/', '', $request->string('cep')->toString());

        if (strlen($cep) !== 8) {
            return response()->json([
                'error' => ['code' => 'validation_failed', 'message' => 'CEP deve ter 8 dígitos.'],
            ], 422, [], JSON_UNESCAPED_UNICODE);
        }

        $address = $this->lookup->find($cep);

        if (! $address) {
            return response()->json([
                'error' => ['code' => 'cep_not_found', 'message' => 'CEP não encontrado.'],
            ], 404, [], JSON_UNESCAPED_UNICODE);
        }

        return $this->data([
            'cep' => $cep,
            'street' => $address['street'] ?? null,
            'neighborhood' => $address['neighborhood'] ?? null,
            'city' => $address['city'] ?? null,
            'state' => $address['state'] ?? null,
        ]);
    }
}
