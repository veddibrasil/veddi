<?php

namespace App\Services\Catalog;

use App\Models\StockItem;
use Illuminate\Support\Collection;

final class MenuRecipeReview
{
    public const KINDS = [
        'ingredient' => 'Ingrediente',
        'packaging' => 'Embalagem',
        'disposable' => 'Descartável',
        'cleaning' => 'Limpeza',
        'other' => 'Outro',
    ];

    public const UNITS = [
        'g' => 'g',
        'ml' => 'ml',
        'un' => 'un',
    ];

    public const CONTEXTS = [
        'always' => 'Sempre',
        'to_go' => 'Entrega / Retirada',
        'dine_in' => 'Salão',
    ];

    public static function normalizeName(string $name): string
    {
        $clean = preg_replace('/\s+/u', ' ', trim(strip_tags($name))) ?? '';

        return mb_strtolower($clean);
    }

    public static function cleanName(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        $clean = preg_replace('/\s+/u', ' ', trim(strip_tags((string) $value))) ?? '';

        return mb_substr($clean, 0, 150);
    }

    public static function quantity(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite($value) && $value >= 0.001 && $value <= 999999.999
                ? round((float) $value, 3)
                : null;
        }

        if (! is_scalar($value)) {
            return null;
        }

        $normalized = str_replace(',', '.', trim((string) $value));
        if (! preg_match('/^\d+(?:\.\d{1,3})?$/D', $normalized)) {
            return null;
        }

        $qty = round((float) $normalized, 3);

        return $qty >= 0.001 && $qty <= 999999.999 ? $qty : null;
    }

    /**
     * Sanitiza a saída da IA mantendo apenas produtos esperados, valores válidos e linhas sem duplicidade.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<int>  $allowedProductIds
     * @return array{products: list<array{product_id: int, lines: list<array{name: string, kind: string, unit: string, quantity: float, context: string}>}>}
     */
    public static function sanitizePayload(array $payload, array $allowedProductIds): array
    {
        $allowed = array_flip($allowedProductIds);
        $byProduct = [];

        foreach ((array) ($payload['products'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $productId = isset($entry['product_id']) && is_numeric($entry['product_id']) ? (int) $entry['product_id'] : 0;
            if (! isset($allowed[$productId])) {
                continue;
            }

            $lines = [];
            $seen = [];
            foreach ((array) ($entry['lines'] ?? []) as $rawLine) {
                if (! is_array($rawLine)) {
                    continue;
                }
                $name = self::cleanName($rawLine['name'] ?? '');
                $qty = self::quantity($rawLine['quantity'] ?? null);
                if ($name === '' || $qty === null) {
                    continue;
                }

                $kind = is_string($rawLine['kind'] ?? null) && isset(self::KINDS[$rawLine['kind']])
                    ? $rawLine['kind']
                    : 'ingredient';
                $unit = is_string($rawLine['unit'] ?? null) && isset(self::UNITS[$rawLine['unit']])
                    ? $rawLine['unit']
                    : 'g';
                $context = is_string($rawLine['context'] ?? null) && isset(self::CONTEXTS[$rawLine['context']])
                    ? $rawLine['context']
                    : 'always';

                $dedupeKey = self::normalizeName($name).'|'.$context;
                if (isset($seen[$dedupeKey])) {
                    continue;
                }
                $seen[$dedupeKey] = true;

                $lines[] = [
                    'name' => $name,
                    'kind' => $kind,
                    'unit' => $unit,
                    'quantity' => $qty,
                    'context' => $context,
                ];
            }

            $byProduct[$productId] = [
                'product_id' => $productId,
                'lines' => $lines,
            ];
        }

        $ordered = [];
        foreach ($allowedProductIds as $id) {
            if (isset($byProduct[$id])) {
                $ordered[] = $byProduct[$id];
            }
        }

        return ['products' => $ordered];
    }

    /**
     * Monta as linhas de revisão para o Livewire, casando sugestões com insumos já existentes na empresa.
     *
     * @param  array<string, mixed>  $payload
     * @param  Collection<int, \App\Models\Product>  $productsById
     * @param  Collection<int, StockItem>  $stockItems
     * @return list<array<string, mixed>>
     */
    public static function buildReviewRows(array $payload, Collection $productsById, Collection $stockItems): array
    {
        $activeByName = [];
        $archivedByName = [];
        foreach ($stockItems as $item) {
            $key = self::normalizeName($item->name);
            if ($key === '') {
                continue;
            }
            if ($item->trashed()) {
                $archivedByName[$key] = $item;
            } else {
                $activeByName[$key] = $item;
            }
        }

        $rows = [];
        foreach ((array) ($payload['products'] ?? []) as $entry) {
            $productId = (int) ($entry['product_id'] ?? 0);
            $product = $productsById->get($productId);
            if (! $product) {
                continue;
            }

            $lines = [];
            foreach ((array) ($entry['lines'] ?? []) as $line) {
                $name = self::cleanName($line['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $key = self::normalizeName($name);
                $matched = $activeByName[$key] ?? null;
                $archived = ! $matched && isset($archivedByName[$key]);

                $lines[] = [
                    'stock_item_id' => $matched ? (string) $matched->id : '',
                    'name' => $matched ? $matched->name : $name,
                    'kind' => $matched ? $matched->kind : ($line['kind'] ?? 'ingredient'),
                    'unit' => $matched ? $matched->unit : ($line['unit'] ?? 'g'),
                    'quantity' => (string) ($line['quantity'] ?? ''),
                    'context' => $line['context'] ?? 'always',
                    'archived_match' => $archived,
                ];
            }

            $rows[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'category_name' => $product->category?->name ?? 'Geral',
                'description' => (string) ($product->description ?? ''),
                'selected' => $lines !== [],
                'lines' => $lines,
            ];
        }

        return $rows;
    }
}
