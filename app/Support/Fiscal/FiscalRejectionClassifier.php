<?php

namespace App\Support\Fiscal;

use App\Models\FiscalNote;

/**
 * Classifica rejeições/erros fiscais (SEFAZ ou pré-checagem) em grupos acionáveis
 * para o painel de rejeições agrupadas (M-Fiscal-3).
 */
final class FiscalRejectionClassifier
{
    /**
     * @return array{key: string, category: string, sefaz_code: ?string, title: string, action_type: string, action_label: string}
     */
    public static function classify(?string $message, ?array $rawResponse = null): array
    {
        $text = trim((string) $message);
        $lower = mb_strtolower($text);
        $code = self::extractSefazCode($text, $rawResponse);

        return match (true) {
            $code === '539' || str_contains($lower, 'duplicidade') => [
                'key' => 'duplicate_539',
                'category' => 'duplicate_539',
                'sefaz_code' => $code ?? '539',
                'title' => 'Duplicidade de nota na SEFAZ (539)',
                'action_type' => 'reconcile',
                'action_label' => 'Sincronizar status',
            ],
            $code === '778' || str_contains($lower, 'ncm') => [
                'key' => 'invalid_ncm',
                'category' => 'invalid_ncm',
                'sefaz_code' => $code,
                'title' => 'NCM inválido ou ausente',
                'action_type' => 'products_template',
                'action_label' => 'Corrigir produtos',
            ],
            $code === '806' || str_contains($lower, 'cest') => [
                'key' => 'missing_cest',
                'category' => 'missing_cest',
                'sefaz_code' => $code,
                'title' => 'CEST obrigatório ou inválido',
                'action_type' => 'products_template',
                'action_label' => 'Corrigir produtos',
            ],
            str_contains($lower, 'ibs') || str_contains($lower, 'cbs') || str_contains($lower, 'cclasstrib') => [
                'key' => 'invalid_ibscbs',
                'category' => 'invalid_ibscbs',
                'sefaz_code' => $code,
                'title' => 'Classificação IBS/CBS ausente ou inválida',
                'action_type' => 'products_template',
                'action_label' => 'Corrigir produtos',
            ],
            str_contains($lower, 'csosn') || str_contains($lower, 'cfop') || str_contains($lower, 'cst') || str_contains($lower, 'regime') => [
                'key' => 'invalid_tax_profile',
                'category' => 'invalid_tax_profile',
                'sefaz_code' => $code,
                'title' => 'CFOP ou CST/CSOSN incompatível',
                'action_type' => 'products_template',
                'action_label' => 'Corrigir produtos',
            ],
            str_contains($lower, 'certificado') || $code === '280' || $code === '281' => [
                'key' => 'certificate',
                'category' => 'certificate',
                'sefaz_code' => $code,
                'title' => 'Certificado digital vencido ou inválido',
                'action_type' => 'fiscal_config',
                'action_label' => 'Abrir configurações fiscais',
            ],
            str_contains($lower, 'csc') || str_contains($lower, 'token') || $code === '464' => [
                'key' => 'csc_token',
                'category' => 'csc_token',
                'sefaz_code' => $code,
                'title' => 'CSC ou token fiscal inválido',
                'action_type' => 'fiscal_config',
                'action_label' => 'Revisar CSC/token',
            ],
            str_contains($lower, 'cpf') || str_contains($lower, 'cnpj') || str_contains($lower, 'destinat') || $code === '788' => [
                'key' => 'recipient',
                'category' => 'recipient',
                'sefaz_code' => $code,
                'title' => 'Dados ou endereço do destinatário pendentes',
                'action_type' => 'select_orders',
                'action_label' => 'Selecionar pedidos',
            ],
            default => [
                'key' => $code ? 'sefaz_'.$code : 'other_'.substr(sha1($lower ?: 'unknown'), 0, 8),
                'category' => 'other',
                'sefaz_code' => $code,
                'title' => $text !== '' ? \Illuminate\Support\Str::limit($text, 90) : 'Rejeição fiscal sem detalhe',
                'action_type' => 'select_orders',
                'action_label' => 'Selecionar pedidos',
            ],
        };
    }

    public static function extractSefazCode(?string $message, ?array $rawResponse = null): ?string
    {
        $rawCode = $rawResponse['status_sefaz'] ?? null;
        if (is_scalar($rawCode) && preg_match('/^[0-9]{3,4}$/', trim((string) $rawCode)) === 1) {
            return trim((string) $rawCode);
        }

        if ($message !== null && preg_match('/(?:rejei[çc][ãa]o|c[óo]digo|sefaz)[^0-9]{0,12}([0-9]{3})\b/i', $message, $m)) {
            return $m[1];
        }

        return null;
    }

    public static function fromNote(FiscalNote $note): array
    {
        return self::classify($note->error_message, $note->raw_response);
    }
}
