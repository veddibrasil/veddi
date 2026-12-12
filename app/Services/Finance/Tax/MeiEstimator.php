<?php

namespace App\Services\Finance\Tax;

use Carbon\CarbonInterface;

/** DAS-MEI fixo e acompanhamento do limite anual de R$ 81 mil. */
class MeiEstimator
{
    public function __construct(private readonly TaxTableRepository $tables) {}

    /**
     * @param  int  $yearRevenue  receita do ano até o fim do mês estimado, em centavos
     * @return array{table_version:?string, estimated:int, limit:int, used_pct:?float, warnings:list<string>}
     */
    public function estimate(CarbonInterface $month, int $yearRevenue, bool $withServices = false): array
    {
        $table = $this->tables->find('mei', null, $month);
        if (! $table) {
            return ['table_version' => null, 'estimated' => 0, 'limit' => 0, 'used_pct' => null, 'warnings' => ['Não há tabela do MEI vigente para este mês.']];
        }

        $config = $table->brackets;
        $limit = (int) $config['annual_limit'];
        $pct = $limit > 0 ? round($yearRevenue * 100 / $limit, 1) : null;
        $warnings = [];

        if ($pct !== null && $pct > 120) {
            $warnings[] = 'Receita do ano passou de 120% do limite do MEI: o excesso muda o enquadramento retroativamente. Fale com seu contador.';
        } elseif ($pct !== null && $pct > 100) {
            $warnings[] = 'Receita do ano passou do limite do MEI (até 20% de excesso tem regra própria). Fale com seu contador.';
        } elseif ($pct !== null && $pct >= 80) {
            $warnings[] = 'Receita do ano chegou a 80% do limite anual do MEI.';
        }

        return [
            'table_version' => $this->tables->version($table),
            'estimated' => (int) ($withServices ? $config['commerce_services'] : $config['commerce']), 'limit' => $limit, 'used_pct' => $pct, 'warnings' => $warnings,
        ];
    }
}
