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
    protected const HEADERS = [
        'date' => ['data', 'data lancamento', 'data do lancamento'],
        'description' => ['descricao', 'historico', 'lancamento'],
        'amount' => ['valor', 'valor com sinal'],
        'credit' => ['credito', 'entrada'],
        'debit' => ['debito', 'saida'],
        'document' => ['documento', 'doc'],
    ];

    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Índices da interface começam em 1. Nunca escolher entre dois candidatos. */
    public function suggest(array $header): array
    {
        $columns = array_map($this->normalizeHeader(...), $header);
        $suggestions = [];
        foreach (static::HEADERS as $key => $names) {
            $matches = array_intersect($columns, $names);
            if (count($matches) === 1) {
                $suggestions[$key] = (string) (array_key_first($matches) + 1);
            }
        }
        if (isset($suggestions['amount']) && (isset($suggestions['credit']) || isset($suggestions['debit']))) {
            unset($suggestions['amount'], $suggestions['credit'], $suggestions['debit']);
        }

        return $suggestions;
    }

    public function ambiguous(array $header): array
    {
        $labels = array_map($this->normalizeHeader(...), $header);
        $ambiguous = [];
        foreach (static::HEADERS as $key => $names) {
            if (count(array_intersect($labels, $names)) > 1) {
                $ambiguous[] = $key;
            }
        }

        return $ambiguous;
    }

    private function normalizeHeader(string $label): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(\Illuminate\Support\Str::ascii($label))));
    }

    public function mappedSample(array $sample, array $map): array
    {
        if (! empty($map['has_header'])) {
            array_shift($sample);
        }

        return array_map(fn ($row) => $this->sampleLine($row, $map), array_slice($sample, 0, 5));
    }

    protected function sampleLine(array $row, array $map): ?array
    {
        return $this->parseRows([$row], $map)[0] ?? null;
    }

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

        $lines = $this->parseRows($rows, $map);
        $dates = array_column($lines, 'posted_at');

        return ['period_start' => $dates ? min($dates) : null, 'period_end' => $dates ? max($dates) : null, 'lines' => $lines];
    }

    protected function parseRows(array $rows, array $map): array
    {
        if (! isset($map['date'], $map['description'])) {
            return [];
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

        return $lines;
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
