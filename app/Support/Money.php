<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Dinheiro em centavos inteiros para o módulo financeiro. O banco guarda decimal(15,2) e os
 * services de pagamento antigos usam float: a conversão acontece só na entrada e na saída,
 * e toda conta no meio é feita com inteiros (sem perda em soma, rateio ou percentual).
 */
final class Money
{
    /** decimal do banco ("12.34"), float, int (reais) ou texto digitado ("1.234,56") → centavos. */
    public static function toCents(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_int($value)) {
            return $value * 100;
        }

        if (is_float($value)) {
            return (int) round($value * 100);
        }

        $string = trim((string) $value);

        // Formato do banco/decimal: dígitos com ponto opcional e até duas casas.
        if (preg_match('/^(-)?(\d+)(?:\.(\d{1,}))?$/', $string, $m)) {
            $fraction = str_pad(substr(($m[3] ?? '').'000', 0, 3), 3, '0');
            $cents = (int) $m[2] * 100 + intdiv((int) $fraction + 5, 10);

            return $m[1] === '-' ? -$cents : $cents;
        }

        $parsed = MoneyInput::parse($string);

        if ($parsed === null) {
            throw new InvalidArgumentException("Valor monetário inválido: {$string}");
        }

        return (int) round($parsed * 100);
    }

    /** Centavos → string decimal para gravar ("1234.50"). */
    public static function toDecimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Centavos → float (só para exibição ou integração legada). */
    public static function toFloat(int $cents): float
    {
        return $cents / 100;
    }

    /** "R$ 1.234,56" (ou "-R$ 1.234,56"). */
    public static function format(int $cents, bool $symbol = true): string
    {
        $sign = $cents < 0 ? '-' : '';
        $text = number_format(abs($cents) / 100, 2, ',', '.');

        return $sign.($symbol ? 'R$ ' : '').$text;
    }

    /** Percentual (ex.: 3.19 = 3,19%) de um valor, arredondado meio-para-cima. */
    public static function percent(int $cents, float|string $rate): int
    {
        // Taxa em décimos de milésimo (4 casas) para evitar float no produto.
        $rateUnits = (int) round(((float) $rate) * 10000);
        $product = $cents * $rateUnits; // centavos × (percentual × 10^4)
        $divisor = 100 * 10000;

        return self::roundDiv($product, $divisor);
    }

    /**
     * Divide um valor em partes proporcionais aos pesos sem perder centavo: a sobra vai para as
     * partes com maior resto (maior resto / método de Hamilton).
     *
     * @param  array<array-key, int|float>  $weights
     * @return array<array-key, int>
     */
    public static function allocate(int $cents, array $weights): array
    {
        if ($weights === []) {
            return [];
        }

        $total = array_sum($weights);

        if ($total <= 0) {
            throw new InvalidArgumentException('Pesos do rateio precisam somar mais que zero.');
        }

        $result = [];
        $remainders = [];
        $allocated = 0;

        foreach ($weights as $key => $weight) {
            $exact = $cents * $weight / $total;
            $part = (int) floor($exact);
            $result[$key] = $part;
            $remainders[$key] = $exact - $part;
            $allocated += $part;
        }

        $left = $cents - $allocated;
        arsort($remainders);

        foreach (array_keys($remainders) as $key) {
            if ($left <= 0) {
                break;
            }
            $result[$key]++;
            $left--;
        }

        return $result;
    }

    /** Divide em N parcelas iguais; centavos que sobram vão para as primeiras. */
    public static function split(int $cents, int $parts): array
    {
        if ($parts < 1) {
            throw new InvalidArgumentException('Número de parcelas inválido.');
        }

        $base = intdiv($cents, $parts);
        $rest = $cents - $base * $parts;

        return array_map(fn (int $i) => $base + ($i < $rest ? 1 : 0), range(0, $parts - 1));
    }

    /** @param  iterable<mixed>  $values  valores em qualquer formato aceito por toCents */
    public static function sum(iterable $values): int
    {
        $total = 0;

        foreach ($values as $value) {
            $total += is_int($value) ? $value : self::toCents($value);
        }

        return $total;
    }

    private static function roundDiv(int $numerator, int $denominator): int
    {
        $sign = ($numerator < 0) !== ($denominator < 0) ? -1 : 1;
        $n = abs($numerator);
        $d = abs($denominator);

        return $sign * intdiv($n + intdiv($d, 2), $d);
    }
}
