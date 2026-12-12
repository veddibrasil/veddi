<?php

namespace App\Services\Finance\Bank;

use App\Exceptions\Finance\FinanceException;
use Illuminate\Support\Carbon;

/**
 * Extrato em CSV com mapeamento de colunas (o lojista aponta uma vez; o modelo fica salvo na conta).
 *
 * Mapeamento: ['date' => idx, 'description' => idx, 'amount' => idx | 'credit' => idx, 'debit' => idx,
 *              'document' => idx|null, 'date_format' => 'd/m/Y', 'has_header' => bool]
 */
class CsvStatementParser
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** @return array{delimiter:string, header:list<string>, sample:list<list<string>>} para montar o assistente de colunas */
    public function preview(string $content, int $rows = 5): array
    {
        $table = $this->rows($this->toUtf8($content));

        return ['delimiter' => $table['delimiter'], 'header' => $table['rows'][0] ?? [], 'sample' => array_slice($table['rows'], 1, $rows)];
    }

    /** @return array{period_start:?string, period_end:?string, lines:list<array>} */
    public function parse(string $content, array $map): array
    {
        $table = $this->rows($this->toUtf8($content));
        $rows = $table['rows'];
        if (! empty($map['has_header'])) {
            array_shift($rows);
        }

        $format = (string) ($map['date_format'] ?? 'd/m/Y');
        $lines = [];
        $seen = [];

        foreach ($rows as $row) {
            $date = $this->date($row[$map['date']] ?? '', $format);
            $amount = $this->value($row, $map);
            if ($date === null || $amount === null || $amount === 0) {
                continue;
            }

            $memo = trim((string) ($row[$map['description']] ?? ''));
            $doc = isset($map['document']) && $map['document'] !== '' && $map['document'] !== null ? trim((string) ($row[$map['document']] ?? '')) : '';

            $base = 'c'.substr(sha1("{$date}|{$amount}|{$memo}|{$doc}"), 0, 24);
            $seen[$base] = ($seen[$base] ?? 0) + 1;

            $lines[] = [
                'external_id' => $seen[$base] > 1 ? "{$base}#{$seen[$base]}" : $base,
                'posted_at' => $date,
                'amount' => $amount,
                'memo' => $memo !== '' ? mb_substr($memo, 0, 255) : null,
                'payee' => null,
                'check_number' => $doc !== '' ? mb_substr($doc, 0, 40) : null,
            ];
        }

        $dates = array_column($lines, 'posted_at');

        return ['period_start' => $dates ? min($dates) : null, 'period_end' => $dates ? max($dates) : null, 'lines' => $lines];
    }

    private function value(array $row, array $map): ?int
    {
        if (isset($map['amount']) && $map['amount'] !== '' && $map['amount'] !== null) {
            return AmountParser::toCents((string) ($row[$map['amount']] ?? ''));
        }

        $credit = AmountParser::toCents((string) ($row[$map['credit'] ?? -1] ?? ''));
        $debit = AmountParser::toCents((string) ($row[$map['debit'] ?? -1] ?? ''));
        if ($credit === null && $debit === null) {
            return null;
        }

        return abs($credit ?? 0) - abs($debit ?? 0);
    }

    private function date(string $raw, string $format): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!'.$format, mb_substr($raw, 0, 10));
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->format($format) === mb_substr($raw, 0, 10) ? $date->toDateString() : null;
    }

    /** @return array{delimiter:string, rows:list<list<string>>} */
    protected function rows(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new FinanceException('O arquivo CSV passa de 5 MB.');
        }

        $first = strtok($content, "\n") ?: '';
        $delimiter = collect([';', ',', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();

        $rows = [];
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($row === [null] || $row === []) {
                continue;
            }
            $rows[] = array_map(fn ($v) => (string) $v, $row);
        }
        fclose($handle);

        return ['delimiter' => $delimiter, 'rows' => $rows];
    }

    protected function toUtf8(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }
}
