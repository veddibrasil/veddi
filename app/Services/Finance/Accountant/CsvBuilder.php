<?php

namespace App\Services\Finance\Accountant;

/** CSV para planilha brasileira: BOM UTF-8, `;` e proteção contra fórmula (texto que começa com = + - @). */
final class CsvBuilder
{
    /** @var list<string> */
    private array $lines = [];

    public function __construct(array $header)
    {
        $this->add($header);
    }

    public function add(array $values): void
    {
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, array_map([self::class, 'cell'], $values), ';', '"', '');
        rewind($stream);
        $this->lines[] = rtrim((string) stream_get_contents($stream), "\n");
        fclose($stream);
    }

    public function count(): int
    {
        return count($this->lines) - 1;
    }

    public function toString(): string
    {
        return "\xEF\xBB\xBF".implode("\r\n", $this->lines)."\r\n";
    }

    /** Centavos → "1234,56" (sem milhar, para a planilha ler como número). */
    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).','.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function cell(mixed $value): string
    {
        $text = (string) $value;

        // Número com sinal não é fórmula.
        if (preg_match('/^-?\d+(,\d+)?$/', $text)) {
            return $text;
        }

        return preg_match('/^\s*[=+\-@]/u', $text) ? "'".$text : $text;
    }
}
