<?php

namespace App\Services\Supply;

class GtinQuantityParser
{
    /**
     * Interpreta textos de peso/volume de rótulos (ex.: "350 ml", "1,5 L", "500 g", "1 kg", "12 un")
     * para sugerir unidade base (un|g|ml) e fator de compra.
     *
     * @return array{unit: ?string, quantity_value: ?float, purchase_unit_name: ?string}
     */
    public static function parse(?string $raw): array
    {
        $text = trim((string) $raw);
        if ($text === '') {
            return ['unit' => null, 'quantity_value' => null, 'purchase_unit_name' => null];
        }

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(kg|g|gr|ml|l|lt|litro|litros|un|und|unid)\b/iu', $text, $m)) {
            $value = (float) str_replace(',', '.', $m[1]);
            $rawUnit = mb_strtolower($m[2]);

            if ($value <= 0) {
                return ['unit' => null, 'quantity_value' => null, 'purchase_unit_name' => null];
            }

            return match ($rawUnit) {
                'kg' => [
                    'unit' => 'g',
                    'quantity_value' => round($value * 1000, 3),
                    'purchase_unit_name' => $value === 1.0 ? 'kg' : "pacote {$m[1]}kg",
                ],
                'g', 'gr' => [
                    'unit' => 'g',
                    'quantity_value' => round($value, 3),
                    'purchase_unit_name' => "pacote {$m[1]}g",
                ],
                'l', 'lt', 'litro', 'litros' => [
                    'unit' => 'ml',
                    'quantity_value' => round($value * 1000, 3),
                    'purchase_unit_name' => $value === 1.0 ? 'L' : "garrafa {$m[1]}L",
                ],
                'ml' => [
                    'unit' => 'ml',
                    'quantity_value' => round($value, 3),
                    'purchase_unit_name' => "emb. {$m[1]}ml",
                ],
                default => [
                    'unit' => 'un',
                    'quantity_value' => round($value, 3),
                    'purchase_unit_name' => $value > 1 ? "pacote {$m[1]}" : 'un',
                ],
            };
        }

        return ['unit' => null, 'quantity_value' => null, 'purchase_unit_name' => null];
    }
}
