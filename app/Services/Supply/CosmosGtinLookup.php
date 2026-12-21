<?php

namespace App\Services\Supply;

use Illuminate\Support\Facades\Http;

class CosmosGtinLookup
{
    public function find(string $gtin, int $timeoutSeconds = 2): ?array
    {
        $token = trim((string) config('stock.cosmos_token', ''));
        if ($token === '') {
            return null;
        }

        try {
            $response = Http::timeout($timeoutSeconds)
                ->acceptJson()
                ->withHeaders([
                    'X-Cosmos-Token' => $token,
                    'User-Agent' => 'VeddiStock/1.0',
                ])
                ->get("https://api.cosmos.bluesoft.com.br/gtins/{$gtin}.json");

            if (! $response->successful()) {
                return null;
            }

            $payload = $response->json();
            $name = trim((string) ($payload['description'] ?? ''));
            if ($name === '') {
                return null;
            }

            $brand = trim((string) ($payload['brand']['name'] ?? '')) ?: null;
            $parsed = GtinQuantityParser::parse($name);

            return [
                'gtin' => $gtin,
                'name' => mb_substr($name, 0, 150),
                'brand' => $brand ? mb_substr($brand, 0, 120) : null,
                'unit' => $parsed['unit'],
                'ncm' => preg_replace('/\D/', '', (string) data_get($payload, 'ncm.code')) ?: null,
                'cest' => preg_replace('/\D/', '', (string) data_get($payload, 'cest.code')) ?: null,
                'quantity_value' => $parsed['quantity_value'],
                'purchase_unit_name' => $parsed['purchase_unit_name'],
                'source' => 'cosmos',
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
