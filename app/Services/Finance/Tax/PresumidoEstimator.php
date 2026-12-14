<?php

namespace App\Services\Finance\Tax;

use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Lucro Presumido até 12/2026: PIS/Cofins e ICMS no mês; IRPJ/CSLL no trimestre (estimados no mês de
 * fechamento do trimestre). A partir de 2027 o regime muda (CBS/IBS) e fica para a F8.
 *
 * ICMS: o destacado nas notas autorizadas do mês (TaxRevenueService::icmsFromNotes); a venda sem nota e o item
 * tributado sem alíquota no envio usam a alíquota padrão do perfil. Sem nenhuma nota, tudo pela alíquota padrão.
 */
class PresumidoEstimator
{
    public function __construct(private readonly TaxTableRepository $tables) {}

    /**
     * @param  int  $quarterRevenue  receita do trimestre (só usada nos meses 3, 6, 9 e 12)
     * @param  array{icms:int, covered:int, unrated:int, notes:int}|null  $notes  ICMS das notas do mês
     * @return array{table_version:?string, monthly:int, quarterly:int, breakdown:array<string,int>, icms_from_notes:?int, warnings:list<string>}
     */
    public function estimate(CarbonInterface $month, int $revenue, int $revenueMono, int $quarterRevenue, ?float $icmsRate, ?array $notes = null): array
    {
        $table = $this->tables->find('presumido', null, $month);
        if (! $table) {
            return ['table_version' => null, 'monthly' => 0, 'quarterly' => 0, 'breakdown' => [], 'icms_from_notes' => null, 'warnings' => ['Lucro Presumido só é estimado até 12/2026. A partir de 2027 o regime muda e a estimativa ainda não existe no sistema.']];
        }

        $c = $table->brackets;
        $warnings = [];
        $pisBase = max(0, $revenue - $revenueMono);
        $breakdown = [
            'pis' => Money::percent($pisBase, $c['pis']),
            'cofins' => Money::percent($pisBase, $c['cofins']),
        ];

        $icmsFromNotes = null;

        if ($notes !== null && $notes['notes'] > 0) {
            $icmsFromNotes = $notes['icms'];
            $byRate = max(0, $revenue - $notes['covered']) + $notes['unrated'];
            $breakdown['icms'] = $notes['icms'] + ($icmsRate !== null ? Money::percent($byRate, $icmsRate) : 0);

            if ($byRate > 0) {
                $warnings[] = $icmsRate !== null
                    ? Money::format($byRate).' de vendas sem nota ou sem alíquota de ICMS na nota: o ICMS dessa parte usa a alíquota padrão do perfil.'
                    : Money::format($byRate).' de vendas sem nota ou sem alíquota de ICMS na nota e o perfil não tem alíquota padrão: o ICMS dessa parte não entrou.';
            }
        } elseif ($icmsRate !== null) {
            $breakdown['icms'] = Money::percent($revenue, $icmsRate);
            if ($revenue > 0) {
                $warnings[] = 'Nenhuma nota autorizada no mês: ICMS estimado pela alíquota padrão sobre toda a receita.';
            }
        } else {
            $warnings[] = 'Sem notas autorizadas no mês e sem alíquota padrão de ICMS no perfil: o ICMS não entrou na estimativa.';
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

        return ['table_version' => $this->tables->version($table), 'monthly' => $monthly, 'quarterly' => $quarterly, 'breakdown' => $breakdown, 'icms_from_notes' => $icmsFromNotes, 'warnings' => $warnings];
    }
}
