<?php

namespace App\Services\Kiosk;

use App\Models\Company;
use App\Models\Kiosk;

/**
 * Tema do totem a partir das cores da empresa (white label). O totem nunca renderiza ilegível:
 * texto sobre a cor primária usa branco ou preto, o que atingir 4,5:1 (WCAG 1.4.3), e a borda dos
 * controles é clareada/escurecida até 3:1 contra o fundo (WCAG 1.4.11). Só hex #RRGGBB entra no CSS.
 */
class KioskTheme
{
    private const HEX = '/^#[0-9A-Fa-f]{6}$/';

    private const FALLBACK = ['primary' => '#5c347f', 'dark' => '#19273c', 'secondary' => '#e36831', 'accent' => '#cad1d8'];

    /** @return array<string, string> variáveis CSS (nome => valor), prontas para o :root */
    public function variables(Company $company, Kiosk $kiosk): array
    {
        $primary = $this->color($company->primary_color, self::FALLBACK['primary']);
        $dark = $this->color($company->primary_color_dark, self::FALLBACK['dark']);
        $secondary = $this->color($company->secondary_color, self::FALLBACK['secondary']);
        $accent = $this->color($company->accent_color, self::FALLBACK['accent']);

        $bg = $this->mix($accent, '#ffffff', 0.9);

        return [
            '--k-primary' => $primary,
            '--k-on-primary' => $this->readableOn($primary),
            '--k-ink' => $this->ensureContrast($dark, $bg, 4.5),
            '--k-ink-soft' => $this->ensureContrast($this->mix($dark, '#ffffff', 0.22), $bg, 4.5),
            '--k-hi' => $secondary,
            '--k-hi-on' => $this->readableOn($secondary),
            '--k-bg' => $bg,
            '--k-rail' => $this->mix($accent, '#ffffff', 0.45),
            '--k-line' => $this->mix($accent, '#000000', 0.12),
            '--k-edge' => $this->ensureContrast($dark, $bg, 3.3),
            // Raio dos cartões (--k-r) e dos botões (--k-rb) por estilo de canto.
            '--k-r' => match ($kiosk->corner_style) {
                'sharp' => '8px',
                'round' => '36px',
                default => '22px',
            },
            '--k-rb' => match ($kiosk->corner_style) {
                'sharp' => '8px',
                'round' => '44px',
                default => '20px',
            },
            '--k-scale' => (string) max(0.8, min(1.4, (float) $kiosk->ui_scale)),
            // Grade de produtos: colunas fixas (2 a 5) ou automática; com 2 colunas a foto fica mais baixa (16:9).
            '--k-cols' => $this->columns($kiosk) === null
                ? 'repeat(auto-fill, minmax(300px, 1fr))'
                : 'repeat('.$this->columns($kiosk).', minmax(0, 1fr))',
            '--k-par' => $this->columns($kiosk) === 2 ? '16 / 9' : '4 / 3',
        ];
    }

    /** Colunas fixas da grade (2 a 5) ou null para automático. */
    private function columns(Kiosk $kiosk): ?int
    {
        $columns = (int) $kiosk->columns;

        return $columns >= 2 && $columns <= 5 ? $columns : null;
    }

    /** Pares exibidos no painel ao salvar o tema: [rótulo, contraste, mínimo]. */
    public function checks(Company $company): array
    {
        $vars = $this->variables($company, new Kiosk);

        return [
            ['Texto sobre a cor primária', $this->contrast($vars['--k-on-primary'], $vars['--k-primary']), 4.5],
            ['Texto sobre o fundo', $this->contrast($vars['--k-ink'], $vars['--k-bg']), 4.5],
            ['Texto secundário', $this->contrast($vars['--k-ink-soft'], $vars['--k-bg']), 4.5],
            ['Contador do carrinho', $this->contrast($vars['--k-hi-on'], $vars['--k-hi']), 4.5],
            ['Borda dos campos', $this->contrast($vars['--k-edge'], $vars['--k-bg']), 3.0],
        ];
    }

    public function color(?string $value, string $fallback): string
    {
        return $value !== null && preg_match(self::HEX, $value) ? strtolower($value) : $fallback;
    }

    /** Branco ou preto, o de maior contraste. */
    public function readableOn(string $background): string
    {
        return $this->contrast('#ffffff', $background) >= $this->contrast('#111111', $background) ? '#ffffff' : '#111111';
    }

    /** Escurece (ou clareia, em fundo escuro) a cor até atingir o contraste mínimo contra o fundo. */
    public function ensureContrast(string $color, string $background, float $minimum): string
    {
        if ($this->contrast($color, $background) >= $minimum) {
            return $color;
        }

        $target = $this->luminance($background) > 0.5 ? '#000000' : '#ffffff';

        for ($step = 1; $step <= 20; $step++) {
            $candidate = $this->mix($color, $target, $step * 0.05);

            if ($this->contrast($candidate, $background) >= $minimum) {
                return $candidate;
            }
        }

        return $target;
    }

    public function contrast(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    public function mix(string $a, string $b, float $weightOfB): string
    {
        [$ar, $ag, $ab] = $this->rgb($a);
        [$br, $bg, $bb] = $this->rgb($b);

        return sprintf('#%02x%02x%02x',
            (int) round($ar + ($br - $ar) * $weightOfB),
            (int) round($ag + ($bg - $ag) * $weightOfB),
            (int) round($ab + ($bb - $ab) * $weightOfB),
        );
    }

    private function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(function (int $channel) {
            $c = $channel / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $this->rgb($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }
}
