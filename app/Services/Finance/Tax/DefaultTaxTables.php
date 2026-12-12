<?php

namespace App\Services\Finance\Tax;

/**
 * Tabelas tributárias versionadas por vigência (docs/plano-modulo-financeiro.md §10). Valores em centavos
 * (faixas, dedução, limites) e em % (alíquotas e repartição). A repartição do Simples entra só para
 * segregar ICMS-ST e PIS/Cofins monofásico; o total do DAS depende apenas de alíquota nominal e dedução.
 *
 * [A CONFIRMAR com o texto oficial antes do deploy]: repartição 2027–2028 das faixas 2 a 5 (aqui:
 * CBS 15,33 + IBS 0,17 no lugar de PIS 2,76 + Cofins 12,74, o que mantém a soma de 15,50) e a lista de NCM monofásico.
 */
final class DefaultTaxTables
{
    private const LIMITS = [18000000, 36000000, 72000000, 180000000, 360000000, 480000000];

    private const NOMINAL = [4.00, 7.30, 9.50, 10.70, 14.30, 19.00];

    private const DEDUCTION = [0, 594000, 1386000, 2250000, 8730000, 37800000];

    /** Repartição do Anexo I até 12/2026 (LC 123/2006, % do DAS). */
    private const SHARES_2026 = [
        ['irpj' => 5.50, 'csll' => 3.50, 'cofins' => 12.74, 'pis' => 2.76, 'cpp' => 41.50, 'icms' => 34.00],
        ['irpj' => 5.50, 'csll' => 3.50, 'cofins' => 12.74, 'pis' => 2.76, 'cpp' => 41.50, 'icms' => 34.00],
        ['irpj' => 5.50, 'csll' => 3.50, 'cofins' => 12.74, 'pis' => 2.76, 'cpp' => 42.00, 'icms' => 33.50],
        ['irpj' => 5.50, 'csll' => 3.50, 'cofins' => 12.74, 'pis' => 2.76, 'cpp' => 42.00, 'icms' => 33.50],
        ['irpj' => 5.50, 'csll' => 3.50, 'cofins' => 12.74, 'pis' => 2.76, 'cpp' => 42.00, 'icms' => 33.50],
        ['irpj' => 13.50, 'csll' => 10.00, 'cofins' => 28.27, 'pis' => 6.13, 'cpp' => 42.10, 'icms' => 0.00],
    ];

    /** @return list<array{regime:string, annex:?string, valid_from:string, valid_to:?string, brackets:array, notes:string}> */
    public static function all(): array
    {
        return [
            ['regime' => 'simples', 'annex' => 'I', 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'brackets' => self::simples(false), 'notes' => 'Anexo I, LC 123/2006 (até 12/2026).'],
            ['regime' => 'simples', 'annex' => 'I', 'valid_from' => '2027-01-01', 'valid_to' => null, 'brackets' => self::simples(true), 'notes' => '2027–2028: CBS/IBS no lugar de PIS/Cofins. [A CONFIRMAR] repartição das faixas 2 a 5.'],
            ['regime' => 'mei', 'annex' => null, 'valid_from' => '2026-01-01', 'valid_to' => null, 'brackets' => ['commerce' => 8205, 'commerce_services' => 8705, 'annual_limit' => 8100000], 'notes' => 'DAS-MEI fixo 2026 em centavos (INSS + ICMS/ISS) e limite anual R$ 81 mil. [A CONFIRMAR] valor a cada janeiro.'],
            ['regime' => 'presumido', 'annex' => null, 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'brackets' => [
                'pis' => 0.65, 'cofins' => 3.00, 'irpj_rate' => 15.0, 'irpj_base' => 8.0, 'irpj_extra_rate' => 10.0, 'irpj_extra_threshold_quarter' => 6000000, 'csll_rate' => 9.0, 'csll_base' => 12.0,
            ], 'notes' => 'Lucro Presumido até 12/2026. A partir de 2027 entra na F8.'],
        ];
    }

    /** Prefixos de NCM com PIS/Cofins monofásico em bebidas frias. [A CONFIRMAR] com a tabela 4.3.10 da EFD-Contribuições. */
    public static function monophasicNcm(): array
    {
        return [
            '2201' => 'Águas, inclusive minerais e gaseificadas',
            '2202' => 'Refrigerantes, sucos e demais bebidas não alcoólicas',
            '2203' => 'Cervejas de malte',
        ];
    }

    private static function simples(bool $reform): array
    {
        $rows = [];
        foreach (self::LIMITS as $i => $limit) {
            $shares = self::SHARES_2026[$i];
            $nominal = self::NOMINAL[$i];

            if ($reform) {
                unset($shares['pis'], $shares['cofins']);
                if ($i === 5) {
                    $shares = ['irpj' => 13.58, 'csll' => 10.06, 'cbs' => 34.02, 'cpp' => 42.34, 'icms' => 0.00];
                    $nominal = 18.90;
                } else {
                    $shares['cbs'] = 15.33;
                    $shares['ibs'] = 0.17;
                }
            }

            $rows[] = ['up_to' => $limit, 'nominal' => $nominal, 'deduction' => self::DEDUCTION[$i], 'shares' => $shares];
        }

        return $rows;
    }
}
