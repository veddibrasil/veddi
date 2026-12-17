<?php

namespace Tests\Support;

/**
 * Decodificador mínimo de ESC/POS para auditar cupons: reconstrói as linhas como a bobina as
 * imprimiria, com a largura EFETIVA de cada uma (caracteres x multiplicador de largura) e os
 * QR Codes (tamanho do módulo e dados). Só entende os comandos que o sistema emite.
 */
class EscPosDecoder
{
    /**
     * @return array{lines: array<int, array<string, mixed>>, qrs: array<int, array<string, mixed>>, cuts: int}
     */
    public static function decode(string $bytes): array
    {
        $lines = [];
        $qrs = [];
        $cuts = 0;

        $width = 1;
        $height = 1;
        $bold = false;
        $reverse = false;
        $justify = 'left';
        $buffer = '';
        $bufferWidth = 1;
        $bufferHeight = 1;
        $qrModule = 3;
        $qrData = '';

        $flush = function () use (&$lines, &$buffer, &$bufferWidth, &$bufferHeight, &$bold, &$reverse, &$justify) {
            $lines[] = [
                'text' => $buffer,
                'cols' => strlen($buffer) * $bufferWidth,
                'width' => $bufferWidth,
                'height' => $bufferHeight,
                'bold' => $bold,
                'reverse' => $reverse,
                'justify' => $justify,
            ];
            $buffer = '';
        };

        $length = strlen($bytes);

        for ($i = 0; $i < $length; $i++) {
            $byte = ord($bytes[$i]);

            if ($byte === 0x0A) {
                $flush();

                continue;
            }

            if ($byte === 0x1B) {
                $command = $bytes[++$i] ?? '';

                switch ($command) {
                    case '@':
                        $width = $height = 1;
                        $bold = $reverse = false;
                        $justify = 'left';
                        break;
                    case 'a':
                        $justify = ['left', 'center', 'right'][ord($bytes[++$i]) & 3] ?? 'left';
                        break;
                    case 'E':
                        $bold = (ord($bytes[++$i]) & 1) === 1;
                        break;
                    case '!':
                        $mode = ord($bytes[++$i]);
                        $bold = ($mode & 0x08) !== 0;
                        $height = ($mode & 0x10) ? 2 : 1;
                        $width = ($mode & 0x20) ? 2 : 1;
                        break;
                    case 'd':
                        for ($n = ord($bytes[++$i]); $n > 0; $n--) {
                            $lines[] = ['text' => '', 'cols' => 0, 'width' => 1, 'height' => 1, 'bold' => false, 'reverse' => false, 'justify' => 'left'];
                        }
                        break;
                    case 't': case '-': case '3': case 'M': case 'R': case 'G': case '{': case 'J': case 'p':
                        $i++;
                        if ($command === 'p') {
                            $i += 2;
                        }
                        break;
                    case '2':
                        break;
                    default:
                        break;
                }

                continue;
            }

            if ($byte === 0x1D) {
                $command = $bytes[++$i] ?? '';

                switch ($command) {
                    case '!':
                        $size = ord($bytes[++$i]);
                        $width = (($size >> 4) & 0x0F) + 1;
                        $height = ($size & 0x0F) + 1;
                        break;
                    case 'B':
                        $reverse = (ord($bytes[++$i]) & 1) === 1;
                        break;
                    case 'V':
                        $mode = ord($bytes[++$i]);
                        if ($mode >= 65) {
                            $i++;
                        }
                        $cuts++;
                        break;
                    case '(':
                        $family = $bytes[++$i] ?? '';
                        $pL = ord($bytes[++$i]);
                        $pH = ord($bytes[++$i]);
                        $size = $pL + $pH * 256;
                        $payload = substr($bytes, $i + 1, $size);
                        $i += $size;

                        if ($family === 'k' && strlen($payload) >= 2 && ord($payload[0]) === 49) {
                            $function = ord($payload[1]);

                            if ($function === 67) {
                                $qrModule = ord($payload[2]);
                            } elseif ($function === 80) {
                                $qrData = substr($payload, 3);
                            } elseif ($function === 81) {
                                $qrs[] = ['module' => $qrModule, 'data' => $qrData, 'line' => count($lines)];
                            }
                        }
                        break;
                    case 'H': case 'h': case 'w': case 'f':
                        $i++;
                        break;
                    default:
                        break;
                }

                continue;
            }

            if ($buffer === '') {
                $bufferWidth = $width;
                $bufferHeight = $height;
            }

            $buffer .= $bytes[$i];
        }

        if ($buffer !== '') {
            $flush();
        }

        return ['lines' => $lines, 'qrs' => $qrs, 'cuts' => $cuts];
    }

    /** Linhas cuja largura efetiva passa das colunas da bobina. */
    public static function overflow(string $bytes, int $columns): array
    {
        return array_values(array_filter(
            self::decode($bytes)['lines'],
            fn (array $line) => $line['cols'] > $columns,
        ));
    }

    /** Pontos (dots) de um QR com a quantidade de bytes e o tamanho de módulo dados, nível L. */
    public static function qrDots(int $dataLength, int $module): int
    {
        // Capacidade em bytes no modo byte, correção L, versões 1..40.
        $capacity = [17, 32, 53, 78, 106, 134, 154, 192, 230, 271, 321, 367, 425, 458, 520, 586, 644, 718, 792, 858, 929, 1003, 1091, 1171, 1273, 1367, 1465, 1528, 1628, 1732, 1840, 1952, 2068, 2188, 2303, 2431, 2563, 2699, 2809, 2953];

        foreach ($capacity as $index => $max) {
            if ($dataLength <= $max) {
                $version = $index + 1;

                return (17 + 4 * $version + 8) * $module; // + zona silenciosa de 4 módulos de cada lado
            }
        }

        return PHP_INT_MAX;
    }
}
