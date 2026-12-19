<?php

namespace App\Support\Fiscal;

/**
 * Classificação padrão sugerida de IBS/CBS (NT 2025.002 / LC 214/2025) por prefixo de NCM.
 *
 * Usada como ponto de partida no cadastro de produto, nos modelos fiscais, no backfill em lote
 * e como fallback opcional na emissão quando o produto ainda não tem CST/cClassTrib explícito.
 * Os códigos são sugestão operacional — a classificação definitiva cabe sempre à contabilidade.
 */
final class IbscbsNcmDefaults
{
    /**
     * Tabela por prefixo NCM (maior prefixo vence).
     *
     * @var array<string, array{ibs_cbs_cst: string, ibs_cbs_class_trib: string, label: string, legal_basis: string}>
     */
    private const PREFIX_RULES = [
        // Cesta Básica Nacional — alíquota zero (LC 214/2025, Anexo I)
        '0201' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (carnes bovinas)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '0202' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (carnes bovinas congeladas)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '0203' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (carnes suínas)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '0207' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (aves)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '0401' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (leite fluido)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '0402' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (leite em pó)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '0407' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (ovos)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '0713' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (feijão e leguminosas)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '0901' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (café)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '1006' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (arroz)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '1101' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (farinha de trigo)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '1102' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (farinhas de cereais)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '1701' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (açúcar)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '07' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (hortaliças)', 'legal_basis' => 'LC 214/2025, Anexo I'],
        '08' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200003', 'label' => 'Cesta básica (frutas)', 'legal_basis' => 'LC 214/2025, Anexo I'],

        // Alimentos destinados ao consumo humano — redução de 60% (LC 214/2025, Anexo VII)
        '0406' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200034', 'label' => 'Alimentos com redução de 60% (queijos)', 'legal_basis' => 'LC 214/2025, Anexo VII'],
        '1507' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200034', 'label' => 'Alimentos com redução de 60% (óleos)', 'legal_basis' => 'LC 214/2025, Anexo VII'],
        '2009' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200034', 'label' => 'Alimentos com redução de 60% (sucos naturais)', 'legal_basis' => 'LC 214/2025, Anexo VII'],

        // Bares e restaurantes — fornecimento de alimentação preparada (redução de 40%, LC 214/2025 art. 275)
        '1602' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200047', 'label' => 'Bares e restaurantes — alimentação preparada', 'legal_basis' => 'LC 214/2025, art. 275'],
        '1902' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200047', 'label' => 'Bares e restaurantes — massas alimentícias', 'legal_basis' => 'LC 214/2025, art. 275'],
        '1905' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200047', 'label' => 'Bares e restaurantes — padaria, salgados e pizzas', 'legal_basis' => 'LC 214/2025, art. 275'],
        '2005' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200047', 'label' => 'Bares e restaurantes — acompanhamentos preparados', 'legal_basis' => 'LC 214/2025, art. 275'],
        '2103' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200047', 'label' => 'Bares e restaurantes — molhos e condimentos', 'legal_basis' => 'LC 214/2025, art. 275'],
        '2106' => ['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200047', 'label' => 'Bares e restaurantes — preparações alimentícias', 'legal_basis' => 'LC 214/2025, art. 275'],

        // Bebidas e demais itens sujeitos à tributação integral
        '2201' => ['ibs_cbs_cst' => '000', 'ibs_cbs_class_trib' => '000001', 'label' => 'Tributação integral (águas)', 'legal_basis' => 'LC 214/2025, regra geral'],
        '2202' => ['ibs_cbs_cst' => '000', 'ibs_cbs_class_trib' => '000001', 'label' => 'Tributação integral (refrigerantes e bebidas)', 'legal_basis' => 'LC 214/2025, regra geral'],
        '2203' => ['ibs_cbs_cst' => '000', 'ibs_cbs_class_trib' => '000001', 'label' => 'Tributação integral (cervejas)', 'legal_basis' => 'LC 214/2025, regra geral'],
        '2204' => ['ibs_cbs_cst' => '000', 'ibs_cbs_class_trib' => '000001', 'label' => 'Tributação integral (vinhos)', 'legal_basis' => 'LC 214/2025, regra geral'],
        '2208' => ['ibs_cbs_cst' => '000', 'ibs_cbs_class_trib' => '000001', 'label' => 'Tributação integral (destilados)', 'legal_basis' => 'LC 214/2025, regra geral'],
    ];

    /**
     * @return array{ibs_cbs_cst: string, ibs_cbs_class_trib: string, label: string, legal_basis: string, matched_prefix: ?string}
     */
    public static function resolve(?string $ncm): array
    {
        $digits = preg_replace('/\D/', '', (string) $ncm);

        foreach ([8, 6, 4, 2] as $length) {
            if (strlen($digits) < $length) {
                continue;
            }
            $prefix = substr($digits, 0, $length);
            if (isset(self::PREFIX_RULES[$prefix])) {
                return [
                    ...self::PREFIX_RULES[$prefix],
                    'matched_prefix' => $prefix,
                ];
            }
        }

        return [
            'ibs_cbs_cst' => '000',
            'ibs_cbs_class_trib' => '000001',
            'label' => 'Tributação integral padrão (conferir com a contabilidade)',
            'legal_basis' => 'LC 214/2025, regra geral',
            'matched_prefix' => null,
        ];
    }

    public static function isValidCst(mixed $value): bool
    {
        return is_scalar($value) && preg_match('/^[0-9]{3}$/', trim((string) $value)) === 1;
    }

    public static function isValidClassTrib(mixed $value): bool
    {
        return is_scalar($value) && preg_match('/^[0-9]{6}$/', trim((string) $value)) === 1;
    }

    public static function isSimplesCrt(int $crt): bool
    {
        return in_array($crt, [1, 4], true);
    }
}
