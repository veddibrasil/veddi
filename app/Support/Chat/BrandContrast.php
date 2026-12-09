<?php

namespace App\Support\Chat;

/**
 * A cor da loja é livre. Daqui saem as cores de texto que continuam legíveis (WCAG AA, 4,5:1)
 * mesmo quando a loja escolhe um tom claro, como amarelo.
 */
final class BrandContrast
{
    private const DARK = '#111b21';

    private const MINIMUM = 4.5;

    /** Cor do texto escrito sobre a cor da loja. */
    public static function textOn(?string $color): string
    {
        $rgb = self::rgb($color);

        if ($rgb === null) {
            return '#ffffff';
        }

        $white = self::ratio($rgb, [255, 255, 255]);

        return $white >= self::MINIMUM || $white >= self::ratio($rgb, self::rgb(self::DARK))
            ? '#ffffff'
            : self::DARK;
    }

    /** A cor da loja, escurecida só o necessário para ser lida no branco e no tom claro dela. */
    public static function ink(?string $color): string
    {
        $rgb = self::rgb($color);

        if ($rgb === null) {
            return self::DARK;
        }

        // Pior fundo do chat: mc-bg-primary-light (18% da cor sobre branco).
        $tint = array_map(fn (int $channel) => (int) round($channel * 0.18 + 255 * 0.82), $rgb);

        while (self::ratio($rgb, $tint) < self::MINIMUM && max($rgb) > 0) {
            $rgb = array_map(fn (int $channel) => (int) floor($channel * 0.92), $rgb);
        }

        return sprintf('#%02x%02x%02x', ...$rgb);
    }

    /** @return array{0: int, 1: int, 2: int}|null */
    private static function rgb(?string $color): ?array
    {
        if (! preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', (string) $color, $parts)) {
            return null;
        }

        return [hexdec($parts[1]), hexdec($parts[2]), hexdec($parts[3])];
    }

    private static function ratio(array $first, array $second): float
    {
        $light = max(self::luminance($first), self::luminance($second));
        $shade = min(self::luminance($first), self::luminance($second));

        return ($light + 0.05) / ($shade + 0.05);
    }

    private static function luminance(array $rgb): float
    {
        [$r, $g, $b] = array_map(function (int $channel) {
            $value = $channel / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
