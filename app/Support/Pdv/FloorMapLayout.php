<?php

namespace App\Support\Pdv;

use Illuminate\Support\Collection;

/**
 * Posições das mesas no mapa do salão (M-PDV-1). Mesa sem posição salva entra numa grade automática,
 * então o mapa nunca fica vazio nem sobrepõe mesas recém-criadas.
 */
class FloorMapLayout
{
    public const GRID = 8;

    public const MARGIN = 16;

    public const GAP = 16;

    public const MAX = 2000;

    /** @return array{0: int, 1: int} largura e altura da mesa no mapa, por formato */
    public static function size(?string $shape): array
    {
        return match ($shape) {
            'round' => [104, 104],
            'rect' => [168, 88],
            default => [104, 88],
        };
    }

    /**
     * @param  Collection<int, \App\Models\RestaurantTable>  $tables
     * @return array{items: list<array<string, mixed>>, width: int, height: int, positioned: bool}
     */
    public static function arrange(Collection $tables): array
    {
        $items = [];
        $positioned = $tables->contains(fn ($t) => $t->pos_x !== null && $t->pos_y !== null);
        $maxBottom = 0;

        foreach ($tables->filter(fn ($t) => $t->pos_x !== null && $t->pos_y !== null) as $t) {
            [$w, $h] = self::size($t->shape);
            $x = max(0, min(self::MAX, (int) $t->pos_x));
            $y = max(0, min(self::MAX, (int) $t->pos_y));
            $items[$t->id] = ['id' => $t->id, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'auto' => false];
            $maxBottom = max($maxBottom, $y + $h);
        }

        // Sem posição: grade automática (6 colunas) começando abaixo do que já foi posicionado.
        $startY = $positioned ? $maxBottom + self::GAP : self::MARGIN;
        $col = 0;
        $rowTop = $startY;
        $rowHeight = 0;
        foreach ($tables->filter(fn ($t) => $t->pos_x === null || $t->pos_y === null) as $t) {
            [$w, $h] = self::size($t->shape);
            if ($col === 6) {
                $col = 0;
                $rowTop += $rowHeight + self::GAP;
                $rowHeight = 0;
            }
            $x = self::MARGIN + $col * (168 + self::GAP);
            $items[$t->id] = ['id' => $t->id, 'x' => $x, 'y' => $rowTop, 'w' => $w, 'h' => $h, 'auto' => true];
            $rowHeight = max($rowHeight, $h);
            $col++;
        }

        $width = 0;
        $height = 0;
        foreach ($items as $i) {
            $width = max($width, $i['x'] + $i['w']);
            $height = max($height, $i['y'] + $i['h']);
        }

        return [
            'items' => array_values($items),
            'width' => $width + self::MARGIN,
            'height' => $height + self::MARGIN,
            'positioned' => $positioned,
        ];
    }

    /** Limita e alinha à grade uma coordenada vinda do navegador. */
    public static function clamp(int|float|string|null $value): int
    {
        $v = (int) round(((float) $value) / self::GRID) * self::GRID;

        return max(0, min(self::MAX, $v));
    }
}
