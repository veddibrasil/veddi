<?php

namespace App\Support;

class StockUnit
{
    // Unidades base aceitas no banco
    const BASE_UNITS = ['un', 'g', 'ml'];

    // Unidades de entrada que se convertem para a base
    const DISPLAY_MAP = [
        'kg' => ['base' => 'g',  'factor' => 1000],
        'l' => ['base' => 'ml', 'factor' => 1000],
    ];

    /**
     * Converte uma quantidade na unidade de entrada para a unidade base.
     * Ex.: convert(1.5, 'kg') → 1500.0 (g)
     */
    public static function toBase(float $quantity, string $unit): float
    {
        $unit = strtolower(trim($unit));

        if (isset(self::DISPLAY_MAP[$unit])) {
            return round($quantity * self::DISPLAY_MAP[$unit]['factor'], 3);
        }

        return round($quantity, 3);
    }

    /**
     * Retorna a unidade base correspondente.
     * Ex.: baseUnit('kg') → 'g'
     */
    public static function baseUnit(string $unit): string
    {
        $unit = strtolower(trim($unit));

        return self::DISPLAY_MAP[$unit]['base'] ?? $unit;
    }

    /**
     * Converte da unidade base para a unidade de exibição.
     * Ex.: toDisplay(1500.0, 'g') → [1.5, 'kg']
     */
    public static function toDisplay(float $quantity, string $baseUnit): array
    {
        $baseUnit = strtolower(trim($baseUnit));

        if ($baseUnit === 'g' && abs($quantity) >= 1000) {
            return [round($quantity / 1000, 3), 'kg'];
        }

        if ($baseUnit === 'ml' && abs($quantity) >= 1000) {
            return [round($quantity / 1000, 3), 'l'];
        }

        return [round($quantity, 3), $baseUnit];
    }

    /**
     * Formata a quantidade com unidade no padrão brasileiro.
     * Ex.: format(1500.0, 'g') → '1,5 kg'
     */
    public static function format(float $quantity, string $baseUnit): string
    {
        [$value, $unit] = self::toDisplay($quantity, $baseUnit);

        $formatted = number_format($value, $value == floor($value) ? 0 : 3, ',', '.');
        // Remove zeros à direita apenas quando há parte decimal (vírgula)
        if (str_contains($formatted, ',')) {
            $formatted = rtrim(rtrim($formatted, '0'), ',');
        }

        return "{$formatted} {$unit}";
    }

    /**
     * Verifica se duas unidades são compatíveis (mesma unidade base).
     */
    public static function compatible(string $unitA, string $unitB): bool
    {
        return self::baseUnit($unitA) === self::baseUnit($unitB);
    }

    /**
     * Converte quantidade na unidade de compra para a unidade base do item.
     * Ex.: fromPurchaseUnit(2.0, 'pacote', 24.0, 'un') → 48.0 un
     */
    public static function fromPurchaseUnit(float $purchaseQty, float $factor, string $baseUnit): float
    {
        return self::toBase($purchaseQty * $factor, $baseUnit);
    }

    /**
     * Verifica se a unidade é uma das unidades base válidas.
     */
    public static function isBase(string $unit): bool
    {
        return in_array(strtolower(trim($unit)), self::BASE_UNITS, true);
    }
}
