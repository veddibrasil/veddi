<?php

namespace App\Services\Supply;

use App\Models\Branch;
use App\Models\Supplier;
use DOMDocument;
use DOMXPath;
use RuntimeException;

/**
 * Parser de XML de NF-e para importação como rascunho de entrada de estoque.
 *
 * Segurança:
 * - Máximo de 2 MB
 * - LIBXML_NONET: sem requisições externas
 * - Sem LIBXML_NOENT: sem expansão de entidades
 * - DOCTYPE recusado
 */
class NfeXmlParser
{
    private const MAX_BYTES = 2 * 1024 * 1024; // 2 MB

    /**
     * Lê o XML e retorna um array estruturado pronto para criar o rascunho de entrada.
     *
     * @return array{
     *   access_key: string,
     *   number: string,
     *   issued_at: string,
     *   total: float,
     *   supplier: array{document: string, name: string},
     *   items: list<array{
     *     supplier_code: string,
     *     supplier_name: string,
     *     unit: string,
     *     quantity: float,
     *     unit_cost: float,
     *     line_total: float,
     *   }>
     * }
     *
     * @throws RuntimeException com mensagem amigável em caso de erro
     */
    public function parse(string $xmlContent, Branch $branch): array
    {
        if (strlen($xmlContent) > self::MAX_BYTES) {
            throw new RuntimeException('Arquivo XML maior que 2 MB.');
        }

        // Bloquear DOCTYPE para evitar XXE.
        if (preg_match('/<!DOCTYPE/i', $xmlContent)) {
            throw new RuntimeException('XML com DOCTYPE não é aceito por segurança.');
        }

        $dom = new DOMDocument;
        $loaded = @$dom->loadXML($xmlContent, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        if (! $loaded) {
            throw new RuntimeException('XML inválido ou malformado.');
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('nfe', 'http://www.portalfiscal.inf.br/nfe');

        // Aceita XML com e sem namespace.
        $root = $xpath->query('//nfe:infNFe');
        if (! $root || $root->length === 0) {
            $root = $xpath->query('//infNFe');
        }

        if (! $root || $root->length === 0) {
            throw new RuntimeException('Estrutura de NF-e não reconhecida (infNFe ausente).');
        }

        $accessKey = $this->text($xpath, '//nfe:infNFe/@Id') ?: $this->text($xpath, '//infNFe/@Id');
        $accessKey = preg_replace('/\D/', '', (string) $accessKey); // remove "NFe" prefix se houver
        if (strlen($accessKey) !== 44) {
            throw new RuntimeException('Chave de acesso inválida (esperado 44 dígitos).');
        }

        // Validar CNPJ do destinatário.
        $destCnpj = $this->text($xpath, '//nfe:dest/nfe:CNPJ') ?: $this->text($xpath, '//dest/CNPJ');
        $destCnpj = preg_replace('/\D/', '', (string) $destCnpj);
        $branchCnpj = preg_replace('/\D/', '', (string) $branch->cnpj);

        if ($branchCnpj && $destCnpj && $destCnpj !== $branchCnpj) {
            throw new RuntimeException(
                "CNPJ do destinatário ({$destCnpj}) não corresponde à filial ({$branchCnpj})."
            );
        }

        // Emitente (fornecedor — aceita CNPJ ou CPF de produtor rural).
        $emitDoc = $this->text($xpath, '//nfe:emit/nfe:CNPJ')
            ?: $this->text($xpath, '//emit/CNPJ')
            ?: $this->text($xpath, '//nfe:emit/nfe:CPF')
            ?: $this->text($xpath, '//emit/CPF');
        $emitCnpj = preg_replace('/\D/', '', (string) $emitDoc);
        $emitName = $this->text($xpath, '//nfe:emit/nfe:xNome') ?: $this->text($xpath, '//emit/xNome');

        if (empty($emitCnpj)) {
            throw new RuntimeException('CNPJ/CPF do emitente ausente no XML.');
        }

        // Número da nota.
        $number = $this->text($xpath, '//nfe:ide/nfe:nNF') ?: $this->text($xpath, '//ide/nNF');

        // Data de emissão (dhEmi na NF-e 3.10+/4.00, fallback dEmi em notas antigas).
        $issuedAt = $this->text($xpath, '//nfe:ide/nfe:dhEmi')
            ?: $this->text($xpath, '//ide/dhEmi')
            ?: $this->text($xpath, '//nfe:ide/nfe:dEmi')
            ?: $this->text($xpath, '//ide/dEmi');
        if ($issuedAt) {
            // Normaliza para Y-m-d
            $issuedAt = substr($issuedAt, 0, 10);
        }

        // Total da nota: vNF (valor total líquido da NF-e).
        $total = (float) ($this->text($xpath, '//nfe:ICMSTot/nfe:vNF') ?: $this->text($xpath, '//ICMSTot/vNF') ?: '0');

        // Itens.
        $items = $this->parseItems($xpath);

        return [
            'access_key' => $accessKey,
            'number' => (string) $number,
            'issued_at' => $issuedAt ?? now()->toDateString(),
            'total' => $total,
            'supplier' => [
                'document' => $emitCnpj,
                'name' => (string) $emitName,
            ],
            'items' => $items,
            'installments' => $this->parseInstallments($xpath),
        ];
    }

    /**
     * Duplicatas da cobrança (<cobr><dup>): vencimento e valor de cada parcela, em reais.
     *
     * @return list<array{number: string, due_date: string, amount: float}>
     */
    private function parseInstallments(DOMXPath $xpath): array
    {
        $nodes = $xpath->query('//nfe:cobr/nfe:dup');
        if (! $nodes || $nodes->length === 0) {
            $nodes = $xpath->query('//cobr/dup');
        }

        $installments = [];

        foreach ($nodes ?: [] as $node) {
            $due = substr($this->nodeText($xpath, $node, 'nfe:dVenc') ?: $this->nodeText($xpath, $node, 'dVenc'), 0, 10);
            $amount = (float) ($this->nodeText($xpath, $node, 'nfe:vDup') ?: $this->nodeText($xpath, $node, 'vDup') ?: '0');

            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || $amount <= 0) {
                continue;
            }

            $installments[] = [
                'number' => $this->nodeText($xpath, $node, 'nfe:nDup') ?: $this->nodeText($xpath, $node, 'nDup'),
                'due_date' => $due,
                'amount' => $amount,
            ];
        }

        return $installments;
    }

    /**
     * @return list<array{supplier_code: string, supplier_name: string, unit: string, quantity: float, unit_cost: float, line_total: float}>
     */
    private function parseItems(DOMXPath $xpath): array
    {
        $detNodes = $xpath->query('//nfe:det');
        if (! $detNodes || $detNodes->length === 0) {
            $detNodes = $xpath->query('//det');
        }
        if (! $detNodes || $detNodes->length === 0) {
            return [];
        }
        $items = [];

        foreach ($detNodes as $det) {
            $detXpath = new DOMXPath($det->ownerDocument);
            $detXpath->registerNamespace('nfe', 'http://www.portalfiscal.inf.br/nfe');

            $code = $this->nodeText($detXpath, $det, './/nfe:prod/nfe:cProd') ?: $this->nodeText($detXpath, $det, './/prod/cProd');
            $name = $this->nodeText($detXpath, $det, './/nfe:prod/nfe:xProd') ?: $this->nodeText($detXpath, $det, './/prod/xProd');
            $cEan = $this->nodeText($detXpath, $det, './/nfe:prod/nfe:cEAN') ?: $this->nodeText($detXpath, $det, './/prod/cEAN');
            $cEanTrib = $this->nodeText($detXpath, $det, './/nfe:prod/nfe:cEANTrib') ?: $this->nodeText($detXpath, $det, './/prod/cEANTrib');
            $ean = BarcodeResolver::extractValidEan($cEan, $cEanTrib);
            $unit = $this->nodeText($detXpath, $det, './/nfe:prod/nfe:uCom') ?: $this->nodeText($detXpath, $det, './/prod/uCom');
            $qty = (float) ($this->nodeText($detXpath, $det, './/nfe:prod/nfe:qCom') ?: $this->nodeText($detXpath, $det, './/prod/qCom') ?: '0');

            // Custo por unidade = (vProd − vDesc + vFrete + vSeg + vOutro + vIPI + vICMSST) / qCom
            $vProd = (float) ($this->nodeText($detXpath, $det, './/nfe:prod/nfe:vProd') ?: $this->nodeText($detXpath, $det, './/prod/vProd') ?: '0');
            $vDesc = (float) ($this->nodeText($detXpath, $det, './/nfe:prod/nfe:vDesc') ?: $this->nodeText($detXpath, $det, './/prod/vDesc') ?: '0');
            $vFrete = (float) ($this->nodeText($detXpath, $det, './/nfe:prod/nfe:vFrete') ?: $this->nodeText($detXpath, $det, './/prod/vFrete') ?: '0');
            $vSeg = (float) ($this->nodeText($detXpath, $det, './/nfe:prod/nfe:vSeg') ?: $this->nodeText($detXpath, $det, './/prod/vSeg') ?: '0');
            $vOutro = (float) ($this->nodeText($detXpath, $det, './/nfe:prod/nfe:vOutro') ?: $this->nodeText($detXpath, $det, './/prod/vOutro') ?: '0');
            $vIPI = (float) ($this->nodeText($detXpath, $det, './/nfe:imposto/nfe:IPI/nfe:IPITrib/nfe:vIPI') ?: $this->nodeText($detXpath, $det, './/imposto/IPI/IPITrib/vIPI') ?: '0');
            $vICMSST = (float) ($this->nodeText($detXpath, $det, './/nfe:imposto/nfe:ICMS//nfe:vICMSST') ?: $this->nodeText($detXpath, $det, './/imposto/ICMS//vICMSST') ?: '0');

            $vFCPST = (float) ($this->nodeText($detXpath, $det, './/nfe:imposto/nfe:ICMS//nfe:vFCPST') ?: $this->nodeText($detXpath, $det, './/imposto/ICMS//vFCPST') ?: '0');
            $vIPIDevol = (float) ($this->nodeText($detXpath, $det, './/nfe:impostoDevol/nfe:IPI/nfe:vIPIDevol') ?: $this->nodeText($detXpath, $det, './/impostoDevol/IPI/vIPIDevol') ?: '0');

            $lineTotal = $vProd - $vDesc + $vFrete + $vSeg + $vOutro + $vIPI + $vICMSST + $vFCPST + $vIPIDevol;
            $unitCost = $qty > 0 ? round($lineTotal / $qty, 6) : 0.0;

            // M-Est-1: lê rastreabilidade (<rastro>: nLote e dVal) quando presente no XML da NF-e.
            $lotCode = $this->nodeText($detXpath, $det, './/nfe:prod/nfe:rastro/nfe:nLote')
                ?: $this->nodeText($detXpath, $det, './/prod/rastro/nLote');
            $expiresAt = $this->nodeText($detXpath, $det, './/nfe:prod/nfe:rastro/nfe:dVal')
                ?: $this->nodeText($detXpath, $det, './/prod/rastro/dVal');
            $expiresAt = preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($expiresAt, 0, 10)) ? substr($expiresAt, 0, 10) : null;

            $items[] = [
                'supplier_code' => (string) $code,
                'supplier_name' => (string) $name,
                'ean' => $ean,
                'unit' => strtoupper((string) $unit),
                'quantity' => $qty,
                'unit_cost' => $unitCost,
                'line_total' => round($lineTotal, 2),
                'lot_code' => $lotCode !== '' ? mb_substr($lotCode, 0, 64) : null,
                'expires_at' => $expiresAt,
            ];
        }

        return $items;
    }

    private function text(DOMXPath $xpath, string $query): string
    {
        $nodes = $xpath->query($query);

        return $nodes && $nodes->length > 0 ? trim($nodes->item(0)->nodeValue ?? '') : '';
    }

    private function nodeText(DOMXPath $xpath, \DOMNode $context, string $query): string
    {
        $nodes = $xpath->query($query, $context);

        return $nodes && $nodes->length > 0 ? trim($nodes->item(0)->nodeValue ?? '') : '';
    }
}
