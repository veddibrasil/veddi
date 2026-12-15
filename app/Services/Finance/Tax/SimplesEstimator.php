<?php

namespace App\Services\Finance\Tax;

use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Estimativa do DAS do Simples Nacional (Anexo I). Alíquota efetiva = (RBT12 × nominal − dedução) ÷ RBT12,
 * arredondada em 4 casas percentuais. ICMS-ST reduz a fatia do ICMS e o monofásico a de PIS/Cofins (só até 12/2026).
 *
 * Duas regras da Resolução CGSN 190/2026, válidas a partir de 01/2027:
 * - empresa no 1º e 2º mês de atividade usa a alíquota da 1ª faixa ($firstBracketOnly);
 * - quem optou por recolher CBS e IBS fora do DAS ($ibsCbsOutside) tem essas fatias retiradas do DAS.
 *
 * Provisão para planejamento, não apuração.
 */
class SimplesEstimator
{
    public function __construct(private readonly TaxTableRepository $tables) {}

    /**
     * @return array{table_version:?string, bracket:?int, nominal_rate:float, deduction:int, effective_rate:float, estimated:int, breakdown:array<string,int>, warnings:list<string>}
     */
    public function estimate(CarbonInterface $month, int $rbt12, int $revenue, int $revenueSt = 0, int $revenueMono = 0, string $annex = 'I', bool $firstBracketOnly = false, bool $ibsCbsOutside = false): array
    {
        $table = $this->tables->find('simples', $annex, $month);
        $empty = ['table_version' => null, 'bracket' => null, 'nominal_rate' => 0.0, 'deduction' => 0, 'effective_rate' => 0.0, 'estimated' => 0, 'breakdown' => [], 'warnings' => []];

        if (! $table) {
            $empty['warnings'][] = 'Não há tabela do Simples vigente para este mês.';

            return $empty;
        }

        $brackets = $table->brackets;
        $warnings = [];
        $index = count($brackets) - 1;
        foreach ($brackets as $i => $bracket) {
            if ($rbt12 <= $bracket['up_to']) {
                $index = $i;
                break;
            }
        }
        if ($firstBracketOnly) {
            $index = 0;
            $warnings[] = 'Início de atividade (1º e 2º mês): alíquota da 1ª faixa, regra da Resolução CGSN 190/2026.';
        }
        $row = $brackets[$index];
        $lastLimit = (int) end($brackets)['up_to'];

        $effective = $rbt12 > 0 && ! $firstBracketOnly
            ? round(($rbt12 * $row['nominal'] / 100 - $row['deduction']) / $rbt12, 6)
            : round($row['nominal'] / 100, 6);
        $effective = max(0.0, $effective);

        $revenueSt = min($revenueSt, $revenue);
        $revenueMono = min($revenueMono, $revenue - $revenueSt);
        $normal = $revenue - $revenueSt - $revenueMono;

        $shares = $row['shares'];
        if ($ibsCbsOutside && (isset($shares['cbs']) || isset($shares['ibs']))) {
            // CBS e IBS recolhidos pelo regime regular saem do DAS; a apuração deles não é deste módulo.
            $shares = array_diff_key($shares, ['cbs' => true, 'ibs' => true]);
            $warnings[] = 'CBS e IBS recolhidos por fora do DAS (regime regular): o valor estimado não os inclui e a apuração deles é do contador.';
        }
        $segments = [
            [$normal, $shares],
            [$revenueSt, array_diff_key($shares, ['icms' => true])],
            [$revenueMono, array_diff_key($shares, ['pis' => true, 'cofins' => true])],
        ];

        $total = 0;
        $breakdown = [];
        foreach ($segments as [$base, $segmentShares]) {
            $das = Money::percent($base, $effective * 100);
            if ($das <= 0 || array_sum($segmentShares) <= 0) {
                continue;
            }
            // A segregação tira a fatia do tributo da alíquota efetiva: o DAS do trecho é efetiva × (1 − fatia removida).
            $kept = array_sum($segmentShares) / 100;
            $das = (int) round($das * $kept);
            $total += $das;
            $weights = array_map(fn ($s) => (int) round($s * 100), $segmentShares);
            foreach (Money::allocate($das, array_filter($weights)) as $tax => $cents) {
                $breakdown[$tax] = ($breakdown[$tax] ?? 0) + $cents;
            }
        }

        if ($rbt12 > $lastLimit) {
            $warnings[] = 'Receita dos últimos 12 meses acima de R$ 4,8 milhões: fora do Simples. Fale com seu contador.';
        } elseif ($rbt12 > 360000000) {
            $warnings[] = 'Acima do sublimite de R$ 3,6 milhões: ICMS e ISS passam a ser recolhidos fora do DAS.';
        } elseif ($rbt12 >= 324000000) {
            $warnings[] = 'Perto do sublimite de R$ 3,6 milhões do Simples.';
        }

        if (! $firstBracketOnly && $index < count($brackets) - 1 && $rbt12 >= $row['up_to'] * 0.9) {
            $warnings[] = 'Receita dos últimos 12 meses a menos de 10% da próxima faixa.';
        }
        if ($rbt12 > 0 && $revenue > ($rbt12 / 12) * 1.5) {
            $warnings[] = 'Receita do mês bem acima da média: pode puxar a empresa para a próxima faixa.';
        }

        return [
            'table_version' => $this->tables->version($table), 'bracket' => $index + 1, 'nominal_rate' => (float) $row['nominal'],
            'deduction' => (int) $row['deduction'], 'effective_rate' => $effective, 'estimated' => $total, 'breakdown' => $breakdown, 'warnings' => $warnings,
        ];
    }
}
