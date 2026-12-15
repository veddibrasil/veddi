<?php

namespace App\Services\Finance\Tax;

/**
 * Tabelas tributárias versionadas por vigência (docs/plano-modulo-financeiro.md §10). Valores em centavos
 * (faixas, dedução, limites) e em % (alíquotas e repartição). A repartição do Simples entra só para
 * segregar ICMS-ST e PIS/Cofins monofásico; o total do DAS depende apenas de alíquota nominal e dedução.
 *
 * Anexo I (comércio, restaurantes): 2026 = LC 123/2006; 2027 em diante = LC 214/2025, Anexo XVIII (texto lido no Planalto
 * em 15/12/2026). Nominais e parcelas a deduzir são as mesmas de 2026, exceto a 6ª faixa (18,90% em 2027–2028; 19,00% de
 * 2029 em diante). A repartição muda todo ano de 2029 a 2033 (ICMS vai saindo e o IBS entrando). Em 2027 PIS e Cofins
 * saem do DAS (CBS 15,33 + IBS 0,17 até 2028; CBS 15,50 de 2029 em diante).
 *
 * Revisar contra o texto oficial antes de cada deploy fiscal (docs/financeiro-backlog-posterior.md §4).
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
            ['regime' => 'simples', 'annex' => 'I', 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'brackets' => self::simples(self::SHARES_2026), 'notes' => 'Anexo I, LC 123/2006 (até 12/2026).'],
            ['regime' => 'simples', 'annex' => 'I', 'valid_from' => '2027-01-01', 'valid_to' => '2028-12-31', 'brackets' => self::simples(self::SHARES_2027), 'notes' => 'Anexo I 2027–2028 (LC 214/2025, Anexo XVIII): CBS/IBS no lugar de PIS/Cofins; 6ª faixa a 18,90%.'],
            ...self::yearRows(),
            ['regime' => 'mei', 'annex' => null, 'valid_from' => '2026-01-01', 'valid_to' => null, 'brackets' => ['commerce' => 8205, 'commerce_services' => 8705, 'annual_limit' => 8100000], 'notes' => 'DAS-MEI fixo 2026 em centavos (INSS + ICMS/ISS) e limite anual R$ 81 mil. [A CONFIRMAR] valor a cada janeiro.'],
            ['regime' => 'presumido', 'annex' => null, 'valid_from' => '2026-01-01', 'valid_to' => '2026-12-31', 'brackets' => [
                'pis' => 0.65, 'cofins' => 3.00, 'irpj_rate' => 15.0, 'irpj_base' => 8.0, 'irpj_extra_rate' => 10.0, 'irpj_extra_threshold_quarter' => 6000000, 'csll_rate' => 9.0, 'csll_base' => 12.0,
            ], 'notes' => 'Lucro Presumido até 12/2026. A partir de 2027 entra na F8.'],
        ];
    }

    /**
     * NCM de bebidas frias com PIS/Cofins monofásico (Lei 13.097/2015, art. 14), só até a competência 12/2026. Códigos de 8
     * dígitos, de propósito: os prefixos 2201/2202/2203 pegariam suco, néctar e bebida láctea, que a lei exclui. Ficam de
     * fora, por não dar para decidir só pelo NCM: 2202.99.00 (chás, refrescos e energéticos, mas também suco e leite),
     * 2201.90.00 e 2106.90.10 Ex 02 (xarope). Os Ex de exceção do 2201.10.00 não são detectáveis.
     *
     * @return array<string, string>
     */
    public static function monophasicNcm(): array
    {
        return [
            '22011000' => 'Águas minerais e gaseificadas (exceto Ex 01 e 02)',
            '22021000' => 'Águas adicionadas de açúcar ou aromatizadas: refrigerantes e refrescos',
            '22029100' => 'Cerveja sem álcool',
            '22030000' => 'Cervejas de malte',
        ];
    }

    /** NCM do seed antigo (prefixos largos demais), removidos pela migration 2026_12_24_000001. */
    public const LEGACY_MONOPHASIC_PREFIXES = ['2201', '2202', '2203'];

    /** Repartição 2027–2028 (% do DAS): CBS 15,33 + IBS 0,17 no lugar de PIS 2,76 + Cofins 12,74. */
    private const SHARES_2027 = [
        ['irpj' => 5.50, 'csll' => 3.50, 'cbs' => 15.33, 'ibs' => 0.17, 'cpp' => 41.50, 'icms' => 34.00],
        ['irpj' => 5.50, 'csll' => 3.50, 'cbs' => 15.33, 'ibs' => 0.17, 'cpp' => 41.50, 'icms' => 34.00],
        ['irpj' => 5.50, 'csll' => 3.50, 'cbs' => 15.33, 'ibs' => 0.17, 'cpp' => 42.00, 'icms' => 33.50],
        ['irpj' => 5.50, 'csll' => 3.50, 'cbs' => 15.33, 'ibs' => 0.17, 'cpp' => 42.00, 'icms' => 33.50],
        ['irpj' => 5.50, 'csll' => 3.50, 'cbs' => 15.33, 'ibs' => 0.17, 'cpp' => 42.00, 'icms' => 33.50],
        ['irpj' => 13.58, 'csll' => 10.06, 'cbs' => 34.02, 'cpp' => 42.34],
    ];

    /** ICMS e IBS por ano, faixas 1–2 e 3–5 (LC 214/2025, Anexo XVIII). A CBS é 15,50 e o CPP o mesmo de 2026. */
    private const TRANSITION = [
        2029 => ['icms' => [30.60, 30.15], 'ibs' => [3.40, 3.35]],
        2030 => ['icms' => [27.20, 26.80], 'ibs' => [6.80, 6.70]],
        2031 => ['icms' => [23.80, 23.45], 'ibs' => [10.20, 10.05]],
        2032 => ['icms' => [20.40, 20.10], 'ibs' => [13.60, 13.40]],
        2033 => ['icms' => [0.0, 0.0], 'ibs' => [34.00, 33.50]],
    ];

    /** @return list<array{regime:string, annex:string, valid_from:string, valid_to:?string, brackets:array, notes:string}> */
    private static function yearRows(): array
    {
        $rows = [];
        foreach (self::TRANSITION as $year => $set) {
            $shares = [];
            foreach (self::LIMITS as $i => $limit) {
                if ($i === 5) {
                    $shares[] = ['irpj' => 13.50, 'csll' => 10.00, 'cbs' => 34.40, 'cpp' => 42.10];

                    continue;
                }
                $col = $i < 2 ? 0 : 1;
                $row = ['irpj' => 5.50, 'csll' => 3.50, 'cbs' => 15.50, 'cpp' => $i < 2 ? 41.50 : 42.00];
                if ($set['icms'][$col] > 0) {
                    $row['icms'] = $set['icms'][$col];
                }
                $row['ibs'] = $set['ibs'][$col];
                $shares[] = $row;
            }

            $rows[] = [
                'regime' => 'simples', 'annex' => 'I', 'valid_from' => "{$year}-01-01", 'valid_to' => $year === 2033 ? null : "{$year}-12-31",
                'brackets' => self::simples($shares, 19.00),
                'notes' => "Anexo I {$year} (LC 214/2025, Anexo XVIII): ".($year === 2033 ? 'ICMS substituído pelo IBS.' : 'ICMS saindo e IBS entrando.'),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string,float>>  $sharesByBracket  repartição de cada uma das 6 faixas
     * @param  float|null  $lastNominal  nominal da 6ª faixa (padrão 18,90, vigente em 2027–2028)
     */
    private static function simples(array $sharesByBracket, ?float $lastNominal = null): array
    {
        $rows = [];
        foreach (self::LIMITS as $i => $limit) {
            $nominal = self::NOMINAL[$i];
            if ($i === 5) {
                $nominal = $lastNominal ?? ($sharesByBracket === self::SHARES_2026 ? 19.00 : 18.90);
            }

            $rows[] = ['up_to' => $limit, 'nominal' => $nominal, 'deduction' => self::DEDUCTION[$i], 'shares' => $sharesByBracket[$i]];
        }

        return $rows;
    }
}
