<?php

namespace App\Services\Kiosk;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use RuntimeException;

/**
 * Transforma o texto do cupom em PNG para o print-jobs do ConnectTEF. A Smart POS decodifica o base64 como
 * imagem (Android Bitmap): texto puro volta como impressao.falhou "Bitmap.getWidth() on a null object".
 * Largura padrão de 384 pontos, a da bobina de 58 mm.
 */
class KioskTicketImage
{
    private const MARGIN_TOP = 12;

    /** Fração da largura ocupada pelo QR: em 384 pontos dá uns 35 mm (o mínimo do DANFE é 25 mm). */
    private const QR_WIDTH = 0.8;

    /** Folga lateral: a área de impressão de algumas térmicas é um pouco menor que a bobina. */
    private const MARGIN_X = 8;

    /** Folga para o fim do cupom passar da serrilha: sem ela as últimas linhas ficam dentro da máquina. */
    private const MARGIN_BOTTOM = 120;

    /**
     * @param  string  $text  Linhas de largura fixa (KioskTicketText).
     * @param  string|null  $code  Senha em fonte grande, no lugar da linha igual a $marker.
     * @param  string|null  $qr  Conteúdo do QR Code, no lugar da linha KioskTicketText::QR_MARKER.
     */
    public function render(string $text, ?string $code = null, ?string $marker = null, ?string $qr = null): string
    {
        $width = max(240, (int) config('connecttef.print_pixels', 384));
        $columns = max(24, (int) config('connecttef.print_width', 32));
        // Negrito em tudo: o traço fino sem suavização sai falhado na térmica.
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSansMono-Bold.ttf');

        // Tamanho em que $columns caracteres cabem na largura do papel.
        $size = 100 * ($width - 2 * self::MARGIN_X) / $this->textWidth(100, $font, str_repeat('M', $columns));
        $lineHeight = (int) ceil($size * 1.75);
        $codeSize = $code === null ? 0 : min($size * 6, 100 * $width * 0.9 / $this->textWidth(100, $font, $code));
        $codeHeight = (int) ceil($codeSize * 1.5);

        // Matriz do QR (correção M, como pede o manual do DANFE) com margem branca de 4 módulos de cada lado.
        $matrix = $qr === null ? null : Encoder::encode($qr, ErrorCorrectionLevel::M())->getMatrix();
        $module = $matrix === null ? 0 : max(2, intdiv((int) ($width * self::QR_WIDTH), $matrix->getWidth() + 8));
        $qrHeight = $matrix === null ? 0 : $module * ($matrix->getHeight() + 8);

        $lines = explode("\n", rtrim($text, "\n"));
        $height = self::MARGIN_TOP + self::MARGIN_BOTTOM;

        foreach ($lines as $line) {
            $height += match (true) {
                $code !== null && $line === $marker => $codeHeight,
                $matrix !== null && $line === KioskTicketText::QR_MARKER => $qrHeight,
                default => $lineHeight,
            };
        }

        $image = imagecreatetruecolor($width, $height);

        if ($image === false) {
            throw new RuntimeException('Não foi possível criar a imagem do cupom.');
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        // Quase preto (valor 1, não 0): cor negativa desliga a suavização, e não existe "-0".
        $black = imagecolorallocate($image, 0, 0, 1);
        imagefill($image, 0, 0, $white);

        $y = self::MARGIN_TOP;

        foreach ($lines as $line) {
            if ($code !== null && $line === $marker) {
                $x = (int) (($width - $this->textWidth($codeSize, $font, $code)) / 2);
                imagettftext($image, $codeSize, 0, max(0, $x), $y + (int) ($codeSize * 1.2), $black, $font, $code);
                $y += $codeHeight;

                continue;
            }

            if ($matrix !== null && $line === KioskTicketText::QR_MARKER) {
                $left = intdiv($width - $module * $matrix->getWidth(), 2);

                for ($row = 0; $row < $matrix->getHeight(); $row++) {
                    for ($column = 0; $column < $matrix->getWidth(); $column++) {
                        if ($matrix->get($column, $row) === 1) {
                            $px = $left + $column * $module;
                            $py = $y + ($row + 4) * $module;
                            imagefilledrectangle($image, $px, $py, $px + $module - 1, $py + $module - 1, $black);
                        }
                    }
                }

                $y += $qrHeight;

                continue;
            }

            // Sem suavização: a térmica só imprime preto ou branco.
            imagettftext($image, $size, 0, self::MARGIN_X, $y + (int) ceil($size * 1.3), -$black, $font, $line);
            $y += $lineHeight;
        }

        imagetruecolortopalette($image, false, 2);

        ob_start();
        imagepng($image, null, 9);

        return (string) ob_get_clean();
    }

    private function textWidth(float $size, string $font, string $text): int
    {
        $box = imagettfbbox($size, 0, $font, $text);

        if ($box === false) {
            throw new RuntimeException('Fonte do cupom indisponível.');
        }

        return max(1, $box[2] - $box[0]);
    }
}
