<?php

namespace App\Support\Printing;

/**
 * Tamanho de um QR Code (correção L, modo byte): a versão cresce com os dados e define quantos módulos
 * o desenho ocupa. A bobina de 58 mm tem 384 pontos; com módulo grande demais a URL da NFC-e passa
 * da borda e o QR não lê.
 */
final class QrCodeFit
{
    /** Capacidade em bytes de cada versão (1 a 40), nível L, modo byte. */
    private const CAPACITY = [
        17, 32, 53, 78, 106, 134, 154, 192, 230, 271, 321, 367, 425, 458, 520, 586, 644, 718, 792, 858,
        929, 1003, 1091, 1171, 1273, 1367, 1465, 1528, 1628, 1732, 1840, 1952, 2068, 2188, 2303, 2431,
        2563, 2699, 2809, 2953,
    ];

    public static function version(int $bytes): int
    {
        foreach (self::CAPACITY as $index => $capacity) {
            if ($bytes <= $capacity) {
                return $index + 1;
            }
        }

        return 40;
    }
}
