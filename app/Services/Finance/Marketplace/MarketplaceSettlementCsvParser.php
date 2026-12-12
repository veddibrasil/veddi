<?php

namespace App\Services\Finance\Marketplace;

use App\Services\Finance\Bank\AmountParser;
use App\Services\Finance\Bank\CsvStatementParser;

/**
 * Relatório de repasse do marketplace (iFood, 99Food, Keeta) exportado do portal, em CSV.
 *
 * Mapeamento: ['order' => idx, 'gross' => idx|null, 'commission' => idx|null, 'net' => idx|null,
 *              'ref' => idx|null, 'has_header' => bool]. Comissão vem da coluna própria ou de bruto − líquido.
 */
class MarketplaceSettlementCsvParser extends CsvStatementParser
{
    /** @return list<array{ref:string, order_ref:string, gross:int, commission:int, net:int}> */
    public function parseSettlements(string $content, array $map): array
    {
        $rows = $this->rows($this->toUtf8($content))['rows'];
        if (! empty($map['has_header'])) {
            array_shift($rows);
        }

        $cell = fn (array $row, string $key) => isset($map[$key]) && $map[$key] !== '' && $map[$key] !== null ? trim((string) ($row[$map[$key]] ?? '')) : '';

        $lines = [];
        $seen = [];

        foreach ($rows as $row) {
            $order = $cell($row, 'order');
            $gross = AmountParser::toCents($cell($row, 'gross'));
            $commission = AmountParser::toCents($cell($row, 'commission'));
            $net = AmountParser::toCents($cell($row, 'net'));

            if ($order === '') {
                continue;
            }
            if ($commission === null && $gross !== null && $net !== null) {
                $commission = $gross - $net;
            }
            if ($commission === null) {
                continue;
            }
            $gross ??= 0;
            $net ??= $gross - abs($commission);

            $base = $cell($row, 'ref') !== '' ? mb_substr($cell($row, 'ref'), 0, 56) : 'm'.substr(sha1("{$order}|{$gross}|{$commission}|{$net}"), 0, 24);
            $seen[$base] = ($seen[$base] ?? 0) + 1;

            $lines[] = [
                'ref' => $seen[$base] > 1 ? "{$base}#{$seen[$base]}" : $base,
                'order_ref' => mb_substr($order, 0, 64),
                'gross' => abs($gross),
                'commission' => abs($commission),
                'net' => abs($net),
            ];
        }

        return $lines;
    }
}
