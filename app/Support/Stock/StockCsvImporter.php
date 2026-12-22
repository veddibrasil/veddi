<?php

namespace App\Support\Stock;

use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Models\Supplier;
use App\Services\Supply\BarcodeResolver;
use Illuminate\Support\Facades\DB;

/**
 * Importação e modelo de CSV de itens de estoque (M2.1).
 */
final class StockCsvImporter
{
    public const MAX_ROWS = 500;

    /** @var array<string, string> */
    private const KIND_MAP = [
        'ingrediente' => 'ingredient',
        'ingredient' => 'ingredient',
        'embalagem' => 'packaging',
        'packaging' => 'packaging',
        'limpeza' => 'cleaning',
        'cleaning' => 'cleaning',
        'descartavel' => 'disposable',
        'descartável' => 'disposable',
        'disposable' => 'disposable',
        'outro' => 'other',
        'other' => 'other',
    ];

    /** @var array<string, string> */
    private const UNIT_MAP = [
        'un' => 'un',
        'g' => 'g',
        'ml' => 'ml',
        'kg' => 'g',
        'l' => 'ml',
    ];

    public function __construct(private BarcodeResolver $barcodeResolver) {}

    /**
     * Importa insumos a partir do conteúdo bruto de um arquivo CSV.
     *
     * @return array{
     *     count: int,
     *     created: int,
     *     updated: int,
     *     skipped: int,
     *     skipped_rows: list<array{line: int, reason: string}>,
     *     errors: list<string>
     * }
     */
    public function import(Company $company, string $rawContent, ?int $targetBranchId = null): array
    {
        if (trim($rawContent) === '') {
            return [
                'count' => 0,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'skipped_rows' => [],
                'errors' => ['Arquivo CSV vazio.'],
            ];
        }

        if (! mb_check_encoding($rawContent, 'UTF-8')) {
            $rawContent = mb_convert_encoding($rawContent, 'UTF-8', 'Windows-1252, ISO-8859-1');
        }
        $rawContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent) ?? $rawContent;

        $handle = fopen('php://temp', 'r+');
        if (! $handle) {
            return [
                'count' => 0,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'skipped_rows' => [],
                'errors' => ['Não foi possível ler o arquivo.'],
            ];
        }

        fwrite($handle, $rawContent);
        rewind($handle);

        $firstLine = fgets($handle);
        if ($firstLine === false) {
            fclose($handle);

            return [
                'count' => 0,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'skipped_rows' => [],
                'errors' => ['Arquivo CSV vazio.'],
            ];
        }
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        rewind($handle);

        $suppliers = Supplier::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->pluck('id', 'name');

        $fallbackBranchId = $targetBranchId ?? Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('id')
            ->value('id');

        $header = null;
        $lineNumber = 0;
        $count = 0;
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $skippedRows = [];
        $errors = [];

        try {
            DB::transaction(function () use (
                $handle,
                $delimiter,
                $company,
                $suppliers,
                $fallbackBranchId,
                &$header,
                &$lineNumber,
                &$count,
                &$created,
                &$updated,
                &$skipped,
                &$skippedRows,
                &$errors,
            ) {
                while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                    $lineNumber++;

                    if ($header === null) {
                        $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($row[0] ?? '')) ?? (string) ($row[0] ?? '');
                        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $row);

                        continue;
                    }

                    if ($row === [null] || (count($row) === 1 && trim((string) $row[0]) === '')) {
                        continue;
                    }

                    if ($count >= self::MAX_ROWS) {
                        $errors[] = 'Limite de '.self::MAX_ROWS.' linhas atingido.';
                        break;
                    }

                    if (count($row) !== count($header)) {
                        $skipped++;
                        $skippedRows[] = [
                            'line' => $lineNumber,
                            'reason' => 'Número de colunas diferente do cabeçalho.',
                        ];

                        continue;
                    }

                    $r = array_combine($header, $row);
                    if (! $r) {
                        $skipped++;
                        $skippedRows[] = [
                            'line' => $lineNumber,
                            'reason' => 'Linha inválida.',
                        ];

                        continue;
                    }

                    $name = trim((string) ($r['nome'] ?? ''));
                    if ($name === '') {
                        $skipped++;
                        $skippedRows[] = [
                            'line' => $lineNumber,
                            'reason' => 'Nome do insumo em branco.',
                        ];

                        continue;
                    }

                    $kind = self::KIND_MAP[mb_strtolower(trim((string) ($r['tipo'] ?? 'ingrediente')))] ?? 'ingredient';
                    $rawUnit = mb_strtolower(trim((string) ($r['unidade'] ?? 'un')));
                    $unit = self::UNIT_MAP[$rawUnit] ?? 'un';

                    $rawFactor = str_replace(',', '.', trim((string) ($r['fator_compra'] ?? '')));
                    $parsedFactor = is_numeric($rawFactor) ? (float) $rawFactor : 0.0;
                    $factor = $parsedFactor > 0 ? $parsedFactor : 1.0;

                    $purchaseUnitName = trim((string) ($r['unidade_compra'] ?? ''));
                    if (in_array($rawUnit, ['kg', 'l'], true) && $factor <= 1.0) {
                        $factor = 1000.0;
                        if ($purchaseUnitName === '') {
                            $purchaseUnitName = $rawUnit === 'kg' ? 'kg' : 'L';
                        }
                    }

                    $supplierId = $suppliers[trim((string) ($r['fornecedor'] ?? ''))] ?? null;

                    $existingItem = StockItem::withoutGlobalScopes()
                        ->withTrashed()
                        ->where('company_id', $company->id)
                        ->where('name', $name)
                        ->first();

                    $rawBarcode = BarcodeResolver::normalize((string) ($r['codigo_barras'] ?? ''));

                    $payload = [
                        'kind' => $kind,
                        'unit' => $unit,
                        'purchase_unit_name' => $purchaseUnitName ?: null,
                        'purchase_unit_factor' => $factor,
                        'default_supplier_id' => $supplierId,
                        'active' => true,
                    ];

                    if ($rawBarcode !== '' && ! $this->barcodeResolver->isBarcodeTakenInCompany($company->id, $rawBarcode, $existingItem?->id)) {
                        $payload['barcode'] = $rawBarcode;
                    }

                    if ($existingItem) {
                        if ($existingItem->trashed()) {
                            $existingItem->restore();
                        }
                        if (StockItemMovement::withoutGlobalScopes()->where('stock_item_id', $existingItem->id)->exists()) {
                            unset($payload['unit']);
                        }
                        $existingItem->update($payload);
                        $savedItem = $existingItem;
                        $updated++;
                    } else {
                        $savedItem = StockItem::create(['company_id' => $company->id, 'name' => $name] + $payload);
                        $created++;
                    }

                    $csvMin = trim((string) ($r['estoque_minimo'] ?? ''));
                    $csvPar = trim((string) ($r['estoque_ideal'] ?? ''));
                    $csvLoc = trim((string) ($r['local'] ?? ''));
                    if (($csvMin !== '' || $csvPar !== '' || $csvLoc !== '') && $fallbackBranchId) {
                        $pivotUpdate = [];
                        if ($csvMin !== '') {
                            $pivotUpdate['min_quantity'] = max(0.0, (float) str_replace(',', '.', $csvMin));
                        }
                        if ($csvPar !== '') {
                            $pivotUpdate['par_quantity'] = max(0.0, (float) str_replace(',', '.', $csvPar));
                        }
                        if ($csvLoc !== '') {
                            $pivotUpdate['location'] = $csvLoc;
                        }
                        BranchStockItem::withoutGlobalScopes()->updateOrCreate(
                            ['branch_id' => $fallbackBranchId, 'stock_item_id' => $savedItem->id],
                            ['company_id' => $company->id] + $pivotUpdate
                        );
                    }

                    $count++;
                }
            });
        } finally {
            fclose($handle);
        }

        return [
            'count' => $count,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'skipped_rows' => $skippedRows,
            'errors' => $errors,
        ];
    }

    /** Cabeçalho e linhas de exemplo para download de modelo CSV. */
    public static function templateHeader(): array
    {
        return ['nome', 'tipo', 'unidade', 'unidade_compra', 'fator_compra', 'codigo_barras', 'fornecedor', 'estoque_minimo', 'estoque_ideal', 'local'];
    }

    /** @return list<list<string>> */
    public static function templateSampleRows(): array
    {
        return [
            ['Farinha de trigo', 'ingrediente', 'g', 'saco 25kg', '25000', '', '', '5000', '25000', 'Despensa'],
            ['Caixa delivery M', 'embalagem', 'un', 'fardo 50un', '50', '', '', '50', '200', 'Balcão'],
            ['Óleo de soja', 'ingrediente', 'ml', 'garrafa 900ml', '900', '', '', '1800', '5400', 'Cozinha'],
        ];
    }
}
