<?php

namespace App\Services\Finance\Tax;

use App\Models\TaxProfile;
use App\Models\TaxRevenueHistory;
use App\Services\Finance\Bank\AmountParser;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * Importa o histórico de receita bruta (RBT12) de um CSV: uma linha por mês, duas colunas (mês e valor),
 * com ou sem cabeçalho, separador `;`, `,` ou tabulação. Mês aceito: MM/AAAA, AAAA-MM ou AAAA-MM-DD.
 * Linha inválida vira erro com o número da linha; nenhuma linha boa é perdida por causa de outra ruim.
 * Reimportar o mesmo mês atualiza o valor (idempotente por perfil e mês).
 */
class RevenueHistoryCsvImporter
{
    public const MAX_ROWS = 240;

    /**
     * @return array{rows: array<string, int>, errors: array<int, string>} rows = [Y-m-01 => centavos]
     */
    public function parse(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $lines = preg_split('/\r\n|\r|\n/', trim($content)) ?: [];
        $delimiter = $this->delimiter($lines[0] ?? '');

        $rows = [];
        $errors = [];

        foreach ($lines as $index => $line) {
            $number = $index + 1;
            if (trim($line) === '') {
                continue;
            }
            if (count($rows) + count($errors) >= self::MAX_ROWS) {
                $errors[] = 'Limite de '.self::MAX_ROWS.' linhas por arquivo.';
                break;
            }

            $cells = str_getcsv($line, $delimiter, '"', '');
            $month = $this->month((string) ($cells[0] ?? ''));

            // Primeira linha sem mês válido é cabeçalho.
            if ($month === null && $number === 1) {
                continue;
            }
            if ($month === null) {
                $errors[] = "Linha {$number}: mês inválido.";

                continue;
            }

            $cents = AmountParser::toCents((string) ($cells[1] ?? ''));
            if ($cents === null || $cents < 0) {
                $errors[] = "Linha {$number}: valor inválido.";

                continue;
            }

            // Mês repetido no arquivo: vale a última linha.
            $rows[$month->toDateString()] = $cents;
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * Grava as linhas no perfil. Só o perfil recebido define empresa e CNPJ raiz.
     *
     * @param  array<string, int>  $rows
     * @return array{created: int, updated: int}
     */
    public function import(TaxProfile $profile, array $rows): array
    {
        $created = $updated = 0;

        foreach ($rows as $month => $cents) {
            $row = TaxRevenueHistory::withoutGlobalScopes()
                ->where('company_id', $profile->company_id)->where('cnpj_root', $profile->cnpj_root)
                ->whereDate('month', $month)->first();

            $data = ['amount' => Money::toDecimal($cents), 'source' => 'csv'];

            if ($row) {
                $row->update($data);
                $updated++;
            } else {
                TaxRevenueHistory::withoutGlobalScopes()->create($data + ['company_id' => $profile->company_id, 'cnpj_root' => $profile->cnpj_root, 'month' => $month]);
                $created++;
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }

    private function delimiter(string $firstLine): string
    {
        $best = ';';
        $max = -1;
        foreach ([';', "\t", ','] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $max) {
                $best = $candidate;
                $max = $count;
            }
        }

        // "2025-01,1000.50" tem uma vírgula e é válido; "01/2025;1.000,50" prefere o ponto e vírgula.
        return $max <= 0 ? ';' : $best;
    }

    private function month(string $raw): ?CarbonImmutable
    {
        $raw = trim($raw);

        foreach ([['#^(0[1-9]|1[0-2])/(\d{4})$#', 2, 1], ['#^(\d{4})-(0[1-9]|1[0-2])(?:-\d{2})?$#', 1, 2]] as [$pattern, $y, $m]) {
            if (preg_match($pattern, $raw, $hit)) {
                $date = CarbonImmutable::create((int) $hit[$y], (int) $hit[$m], 1);

                // Histórico no futuro não faz sentido; mês corrente também ainda não fechou.
                return $date->lessThan(CarbonImmutable::today()->startOfMonth()) ? $date : null;
            }
        }

        return null;
    }
}
