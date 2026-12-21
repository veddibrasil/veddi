<?php

namespace App\Services\Supply;

use App\Contracts\GtinLookupInterface;
use App\Models\GtinLookup;
use Illuminate\Support\Facades\RateLimiter;

class CompositeGtinLookup implements GtinLookupInterface
{
    public function __construct(
        private readonly CosmosGtinLookup $cosmos,
        private readonly OpenFoodFactsGtinLookup $openFoodFacts,
    ) {}

    public function find(string $gtin, ?int $companyId = null): ?array
    {
        if (! config('stock.gtin_lookup_enabled', true)) {
            return null;
        }

        $digits = preg_replace('/\D/', '', trim($gtin)) ?? '';
        if (strlen($digits) < 8 || strlen($digits) > 14 || preg_match('/^0+$/', $digits)) {
            return null;
        }

        // 1. Cache local compartilhado (30 dias, apenas catálogo público).
        $cached = GtinLookup::where('gtin', $digits)
            ->where('fetched_at', '>=', now()->subDays(30))
            ->first();

        if ($cached) {
            return [
                'ncm' => $cached->ncm, 'cest' => $cached->cest,
                'gtin' => $cached->gtin,
                'name' => $cached->name,
                'brand' => $cached->brand,
                'unit' => $cached->unit,
                'quantity_value' => $cached->quantity_value !== null ? (float) $cached->quantity_value : null,
                'purchase_unit_name' => $cached->purchase_unit_name,
                'source' => $cached->source,
            ];
        }

        // Rate-limit por empresa (30 req/min) para consultas externas.
        $rateKey = 'stock-gtin-lookup:'.($companyId ?? 'global');
        if (RateLimiter::tooManyAttempts($rateKey, 30)) {
            return null;
        }
        RateLimiter::hit($rateKey, 60);

        $timeout = max(1, (int) config('stock.gtin_timeout_seconds', 2));

        // 2. Cosmos (opcional via COSMOS_API_TOKEN) -> 3. Open Food Facts BR (gratuito).
        $result = $this->cosmos->find($digits, $timeout)
            ?? $this->openFoodFacts->find($digits, $timeout);

        if (! $result) {
            return null;
        }

        GtinLookup::updateOrCreate(
            ['gtin' => $digits],
            [
                'name' => $result['name'],
                'brand' => $result['brand'],
                'unit' => $result['unit'],
                'ncm' => preg_match('/^\d{8}$/', $result['ncm'] ?? '') ? $result['ncm'] : null,
                'cest' => preg_match('/^\d{7}$/', $result['cest'] ?? '') ? $result['cest'] : null,
                'quantity_value' => $result['quantity_value'],
                'purchase_unit_name' => $result['purchase_unit_name'],
                'source' => $result['source'],
                'fetched_at' => now(),
            ]
        );

        return $result;
    }
}
