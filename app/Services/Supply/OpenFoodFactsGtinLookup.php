<?php

namespace App\Services\Supply;

use Illuminate\Support\Facades\Http;

class OpenFoodFactsGtinLookup
{
    public function find(string $gtin, int $timeoutSeconds = 2): ?array
    {
        try {
            $response = Http::timeout($timeoutSeconds)
                ->acceptJson()
                ->withHeaders(['User-Agent' => 'VeddiStock/1.0'])
                ->get("https://br.openfoodfacts.org/api/v2/product/{$gtin}.json", [
                    'fields' => 'product_name,product_name_pt,brands,quantity',
                ]);

            if (! $response->successful()) {
                return null;
            }

            $payload = $response->json();
            if (($payload['status'] ?? 0) !== 1 || empty($payload['product'])) {
                return null;
            }

            $product = $payload['product'];
            $name = trim((string) ($product['product_name_pt'] ?? $product['product_name'] ?? ''));
            $brand = trim((string) ($product['brands'] ?? '')) ?: null;
            $quantity = trim((string) ($product['quantity'] ?? ''));

            if ($name === '') {
                return null;
            }

            $fullName = ($brand && ! str_contains(mb_strtolower($name), mb_strtolower($brand)))
                ? "{$name} {$brand}"
                : $name;

            $parsed = GtinQuantityParser::parse($quantity ?: $fullName);

            return [
                'gtin' => $gtin,
                'name' => mb_substr($fullName, 0, 150),
                'brand' => $brand ? mb_substr($brand, 0, 120) : null,
                'unit' => $parsed['unit'],
                'quantity_value' => $parsed['quantity_value'],
                'purchase_unit_name' => $parsed['purchase_unit_name'],
                'source' => 'openfoodfacts',
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
