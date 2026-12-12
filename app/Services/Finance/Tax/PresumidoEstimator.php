<?php

namespace App\Services\Finance\Tax;

use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Lucro Presumido até 12/2026: PIS/Cofins e ICMS no mês; IRPJ/CSLL no trimestre (estimados no mês de
 * fechamento do trimestre). A partir de 2027 o regime muda (CBS/IBS) e fica para a F8.
 */
class PresumidoEstimator
{
    public function __construct(private readonly TaxTableRepository $tables) {}

    /**
     * @param  int  $quarterRevenue  receita do trimestre (só usada nos meses 3, 6, 9 e 12)
     * @return array{table_version:?string, monthly:int, quarterly:int, breakdown:array<string,int>, warnings:list<string>}
     */
    public function estimate(CarbonInterface $month, int $revenue, int $revenueMono, int $quarterRevenue, ?float $icmsRate): array
    {
        $table = $this->tables->find('presumido', null, $month);
        if (! $table) {
            return ['table_version' => null, 'monthly' => 0, 'quarterly' => 0, 'breakdown' => [], 'warnings' => ['Lucro Presumido só é estimado até 12/2026. A partir de 2027 o regime muda e a estimativa ainda não existe no sistema.']];
        }

        $c = $table->brackets;
        $warnings = [];
        $pisBase = max(0, $revenue - $revenueMono);
        $breakdown = [
            'pis' => Money::percent($pisBase, $c['pis']),
            'cofins' => Money::percent($pisBase, $c['cofins']),
        ];

        if ($icmsRate !== null) {
            $breakdown['icms'] = Money::percent($revenue, $icmsRate);
        } else {
            $warnings[] = 'Sem alíquota padrão de ICMS no perfil: o ICMS não entrou na estimativa.';
        }
        $monthly = array_sum($breakdown);

        $quarterly = 0;
        if ($month->month % 3 === 0) {
            $irpjBase = Money::percent($quarterRevenue, $c['irpj_base']);
            $irpj = Money::percent($irpjBase, $c['irpj_rate']) + Money::percent(max(0, $irpjBase - (int) $c['irpj_extra_threshold_quarter']), $c['irpj_extra_rate']);
            $csll = Money::percent(Money::percent($quarterRevenue, $c['csll_base']), $c['csll_rate']);
            $breakdown['irpj'] = $irpj;
            $breakdown['csll'] = $csll;
            $quarterly = $irpj + $csll;
        }

        return ['table_version' => $this->tables->version($table), 'monthly' => $monthly, 'quarterly' => $quarterly, 'breakdown' => $breakdown, 'warnings' => $warnings];
    }
}
