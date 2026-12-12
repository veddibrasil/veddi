<?php

namespace App\Services\Finance\Bank;

use App\Exceptions\Finance\FinanceException;
use Illuminate\Support\Carbon;

/**
 * Lê extrato OFX (SGML 1.x e XML 2.x) sem biblioteca e sem parser XML (não há entidade externa para explorar).
 * Bancos brasileiros costumam mandar `CHARSET:1252`; o texto é convertido para UTF-8.
 *
 * @phpstan-type Line array{external_id:string, posted_at:string, amount:int, memo:?string, payee:?string, check_number:?string}
 */
class OfxParser
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /**
     * @return array{bank_id:?string, branch_id:?string, account_id:?string, period_start:?string, period_end:?string, lines:list<array>}
     */
    public function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new FinanceException('O arquivo OFX passa de 5 MB.');
        }

        $content = $this->toUtf8($content);

        $start = stripos($content, '<OFX');
        if ($start === false) {
            throw new FinanceException('Arquivo OFX inválido: não encontrei o bloco <OFX>.');
        }
        $body = substr($content, $start);

        $lines = [];
        $seen = [];
        preg_match_all('/<STMTTRN>(.*?)(?=<\/STMTTRN>|<STMTTRN>|<\/BANKTRANLIST>|<\/CCSTMTRS>|<\/OFX>|$)/is', $body, $blocks);

        foreach ($blocks[1] as $block) {
            $tags = $this->tags($block);
            if (! isset($tags['DTPOSTED'], $tags['TRNAMT'])) {
                continue;
            }

            $date = $this->date($tags['DTPOSTED']);
            $amount = $this->amount($tags['TRNAMT']);
            if ($date === null || $amount === null) {
                continue;
            }

            $memo = $this->clean($tags['MEMO'] ?? null);
            $payee = $this->clean($tags['NAME'] ?? null);
            $check = $this->clean($tags['CHECKNUM'] ?? ($tags['REFNUM'] ?? null));

            // FITID repete em alguns bancos (ou falta): vira hash da linha com contador de ocorrência.
            $fitid = $this->clean($tags['FITID'] ?? null);
            $base = $fitid !== null && $fitid !== '' ? $fitid : 'h'.substr(sha1("{$date}|{$amount}|{$memo}|{$payee}"), 0, 24);
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            $externalId = mb_substr($seen[$base] > 1 ? "{$base}#{$seen[$base]}" : $base, 0, 120);

            $lines[] = [
                'external_id' => $externalId,
                'posted_at' => $date,
                'amount' => $amount,
                'memo' => $memo !== null ? mb_substr($memo, 0, 255) : null,
                'payee' => $payee !== null ? mb_substr($payee, 0, 160) : null,
                'check_number' => $check !== null ? mb_substr($check, 0, 40) : null,
            ];
        }

        $account = $this->tags($this->between($body, 'BANKACCTFROM') ?? $this->between($body, 'CCACCTFROM') ?? '');
        $period = $this->tags($this->between($body, 'BANKTRANLIST') ?? '');
        $dates = array_column($lines, 'posted_at');

        return [
            'bank_id' => $this->clean($account['BANKID'] ?? null),
            'branch_id' => $this->clean($account['BRANCHID'] ?? null),
            'account_id' => $this->clean($account['ACCTID'] ?? null),
            'period_start' => ($this->date($period['DTSTART'] ?? '') ?? ($dates ? min($dates) : null)),
            'period_end' => ($this->date($period['DTEND'] ?? '') ?? ($dates ? max($dates) : null)),
            'lines' => $lines,
        ];
    }

    /** O arquivo é da conta cadastrada? Compara só dígitos, sem zeros à esquerda e sem o dígito verificador. */
    public static function sameAccount(array $parsed, ?string $bankCode, ?string $agency, ?string $number): bool
    {
        $norm = fn (?string $v) => ltrim(preg_replace('/\D+/', '', (string) $v), '0');

        // Só compara o que os dois lados informaram; o número aceita o dígito verificador de um dos lados.
        if ($norm($bankCode) !== '' && $norm($parsed['bank_id']) !== '' && $norm($bankCode) !== $norm($parsed['bank_id'])) {
            return false;
        }
        if ($norm($agency) !== '' && $norm($parsed['branch_id']) !== '') {
            $a = $norm($agency);
            $b = $norm($parsed['branch_id']);
            if ($a !== $b && ! str_starts_with($a, $b) && ! str_starts_with($b, $a)) {
                return false;
            }
        }
        if ($norm($number) !== '' && $norm($parsed['account_id']) !== '') {
            $a = $norm($number);
            $b = $norm($parsed['account_id']);
            if ($a !== $b && ! str_starts_with($a, $b) && ! str_starts_with($b, $a)) {
                return false;
            }
        }

        return true;
    }

    private function toUtf8(string $content): string
    {
        $head = substr($content, 0, 600);
        $charset = preg_match('/CHARSET:\s*(\w+)/i', $head, $m) ? strtoupper($m[1]) : null;

        if ($charset === '1252' || $charset === 'WINDOWS-1252' || $charset === 'ISO-8859-1' || ! mb_check_encoding($content, 'UTF-8')) {
            return mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        return str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
    }

    private function between(string $body, string $tag): ?string
    {
        if (! preg_match('/<'.$tag.'>(.*?)(?:<\/'.$tag.'>|$)/is', $body, $m)) {
            return null;
        }

        // Em SGML não há fechamento: corta no começo da lista de transações para não ler o que vem depois.
        return $tag === 'BANKTRANLIST' ? preg_split('/<STMTTRN>/i', $m[1])[0] : $m[1];
    }

    /** @return array<string, string> */
    private function tags(string $block): array
    {
        preg_match_all('/<([A-Z0-9.]+)>([^<\r\n]*)/i', $block, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $tag, $value]) {
            $out[strtoupper($tag)] ??= trim($value);
        }

        return $out;
    }

    private function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8'));

        return $value === '' ? null : preg_replace('/\s+/', ' ', $value);
    }

    private function date(string $raw): ?string
    {
        if (! preg_match('/^(\d{4})(\d{2})(\d{2})/', trim($raw), $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3])->toDateString();
    }

    /** "-1234.56", "-1.234,56", "1234,56" → centavos com sinal. */
    private function amount(string $raw): ?int
    {
        return AmountParser::toCents($raw);
    }
}
