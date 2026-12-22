<?php

namespace App\Support\Stock;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Gerador padronizado de CSV para o módulo de Estoque (M2.1).
 * BOM UTF-8, delimitador `;`, formatação decimal PT-BR e proteção contra formula injection.
 */
final class StockCsvBuilder
{
    /**
     * Escapa células que começam com caracteres de fórmula (=, +, -, @, \t, \r),
     * exceto números válidos (ex.: -12,50 ou -12.50).
     */
    public static function cell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        if ($text === '') {
            return '';
        }

        if (preg_match('/^-?\d+([.,]\d+)?$/', $text)) {
            return $text;
        }

        return preg_match('/^[=+\-@\t\r]/', $text) ? "'".$text : $text;
    }

    /** Formata número decimal no padrão PT-BR (vírgula, sem separador de milhar). */
    public static function decimal(?float $value, int $decimals = 3): string
    {
        if ($value === null) {
            return '';
        }

        return number_format($value, $decimals, ',', '');
    }

    /** Formata valor monetário em reais no padrão PT-BR (2 casas, vírgula). */
    public static function money(?float $value): string
    {
        return self::decimal($value, 2);
    }

    /** Escreve uma linha já sanitizada no handle aberto. */
    public static function writeRow($handle, array $values): void
    {
        fputcsv($handle, array_map([self::class, 'cell'], $values), ';');
    }

    /**
     * Faz streaming de CSV diretamente para download (ideal para `lazyById()` / `cursor()`, sem limite artificial).
     *
     * @param  list<string>  $header
     * @param  callable(callable(array): void): void  $writer
     */
    public static function streamDownload(string $filename, array $header, callable $writer): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $writer) {
            $handle = fopen('php://output', 'w');
            if (! $handle) {
                return;
            }
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $header, ';');

            $emit = static function (array $row) use ($handle): void {
                self::writeRow($handle, $row);
            };

            $writer($emit);
            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Atalho para coleções/arrays já em memória.
     *
     * @param  list<string>  $header
     * @param  iterable<int, array<int, mixed>>  $rows
     */
    public static function download(string $filename, array $header, iterable $rows): StreamedResponse
    {
        return self::streamDownload($filename, $header, static function (callable $emit) use ($rows): void {
            foreach ($rows as $row) {
                $emit($row);
            }
        });
    }
}
