<?php

namespace App\Services\Finance\Bank;

/** Valor de extrato em texto → centavos com sinal, aceitando ponto ou vírgula decimal e "R$", "(10,00)", "10,00-". */
final class AmountParser
{
    public static function toCents(string $raw): ?int
    {
        $s = trim(str_replace(['R$', ' ', "\u{00A0}"], '', $raw));
        if ($s === '') {
            return null;
        }

        $negative = false;
        if (str_starts_with($s, '(') && str_ends_with($s, ')')) {
            $negative = true;
            $s = substr($s, 1, -1);
        }
        if (str_ends_with($s, '-')) {
            $negative = true;
            $s = substr($s, 0, -1);
        }
        if (str_starts_with($s, '-')) {
            $negative = true;
            $s = substr($s, 1);
        } elseif (str_starts_with($s, '+')) {
            $s = substr($s, 1);
        }

        if (! preg_match('/^[\d.,]+$/', $s)) {
            return null;
        }

        $comma = strrpos($s, ',');
        $dot = strrpos($s, '.');

        if ($comma !== false && $dot !== false) {
            $decimalPos = max($comma, $dot);
        } elseif ($comma !== false) {
            $decimalPos = strlen($s) - $comma - 1 <= 2 ? $comma : false;
        } elseif ($dot !== false) {
            // "1.234" = mil duzentos e trinta e quatro; "1234.5" e "1234.56" = decimal.
            $decimalPos = strlen($s) - $dot - 1 === 3 ? false : $dot;
        } else {
            $decimalPos = false;
        }

        if ($decimalPos === false) {
            $int = preg_replace('/\D/', '', $s);
            $dec = '';
        } else {
            $int = preg_replace('/\D/', '', substr($s, 0, $decimalPos));
            $dec = preg_replace('/\D/', '', substr($s, $decimalPos + 1));
        }

        if ($int === '' && $dec === '') {
            return null;
        }

        $cents = ((int) ($int === '' ? '0' : $int)) * 100 + (int) str_pad(substr($dec, 0, 2), 2, '0');
        if (strlen($dec) > 2 && (int) $dec[2] >= 5) {
            $cents++;
        }

        return $negative ? -$cents : $cents;
    }
}
