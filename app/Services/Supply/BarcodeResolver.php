<?php

namespace App\Services\Supply;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\StockItem;
use App\Models\StockItemBarcode;
use Illuminate\Support\Facades\DB;

class BarcodeResolver
{
    /**
     * Normaliza um código lido pelo leitor físico/câmera ou digitado.
     */
    public static function normalize(string $raw): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F\s]+/', '', trim($raw));

        return (string) ($clean ?? '');
    }

    /**
     * Extrai um GTIN/EAN válido dos campos cEAN / cEANTrib da NF-e.
     * Ignora "SEM GTIN", vazios, zeros repetidos e strings não numéricas.
     */
    public static function extractValidEan(?string $cEan, ?string $cEanTrib = null): ?string
    {
        foreach ([$cEan, $cEanTrib] as $candidate) {
            if ($candidate === null) {
                continue;
            }

            $normalized = strtoupper(trim($candidate));
            if ($normalized === '' || $normalized === 'SEM GTIN') {
                continue;
            }

            $digits = preg_replace('/\D/', '', $normalized);
            if ($digits === null || strlen($digits) < 8 || strlen($digits) > 14) {
                continue;
            }

            if (preg_match('/^0+$/', $digits)) {
                continue;
            }

            return $digits;
        }

        return null;
    }

    /**
     * Resolve um código de barras estritamente dentro do escopo da empresa.
     * Ordem: stock_items -> stock_item_barcodes -> products.
     */
    public function resolve(Company $company, string $rawCode, ?Branch $branch = null): BarcodeResolution
    {
        $code = self::normalize($rawCode);

        if ($code === '') {
            return new BarcodeResolution(found: false, normalizedCode: '');
        }

        $candidates = self::equivalentCodes($code);

        // 1. Insumo pelo código principal
        $stockItem = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('active', true)
            ->whereIn('barcode', $candidates)
            ->first();

        if ($stockItem) {
            return new BarcodeResolution(
                found: true,
                normalizedCode: $code,
                type: 'stock_item',
                stockItem: $stockItem,
            );
        }

        // 2. Código adicional de insumo (ex.: caixa/fardo ITF-14 com factor_override)
        $extra = StockItemBarcode::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereIn('barcode', $candidates)
            ->with('stockItem')
            ->first();

        if ($extra && $extra->stockItem && ! $extra->stockItem->trashed() && $extra->stockItem->active) {
            return new BarcodeResolution(
                found: true,
                normalizedCode: $code,
                type: 'stock_item_barcode',
                stockItem: $extra->stockItem,
                stockItemBarcode: $extra,
                factorOverride: $extra->factor_override !== null ? (float) $extra->factor_override : null,
                unitLabel: $extra->unit_label,
            );
        }

        // 3. Produto de revenda da empresa
        $product = Product::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('active', true)
            ->whereIn('barcode', $candidates)
            ->first();

        if ($product) {
            $tracksStock = DB::table('branch_product')
                ->where('product_id', $product->id)
                ->where('track_stock', true)
                ->when($branch !== null, fn ($q) => $q->where('branch_id', $branch->id))
                ->when($branch === null, function ($q) use ($company) {
                    $branchIds = Branch::withoutGlobalScopes()
                        ->where('company_id', $company->id)
                        ->where('active', true)
                        ->pluck('id');
                    $q->whereIn('branch_id', $branchIds);
                })
                ->exists();

            return new BarcodeResolution(
                found: true,
                normalizedCode: $code,
                type: 'product',
                product: $product,
                tracksProductStock: $tracksStock,
            );
        }

        return new BarcodeResolution(
            found: false,
            normalizedCode: $code,
        );
    }

    /**
     * Retorna o código normalizado e seu equivalente EAN-13/UPC-A (zero à esquerda em 12/13 dígitos).
     *
     * @return list<string>
     */
    private static function equivalentCodes(string $code): array
    {
        return array_values(array_unique(array_filter([
            $code,
            // EAN-13 com zero à esquerda vs UPC-A (12 dígitos)
            strlen($code) === 13 && ctype_digit($code) && str_starts_with($code, '0') ? substr($code, 1) : null,
            strlen($code) === 12 && ctype_digit($code) ? '0'.$code : null,
        ])));
    }

    /**
     * Verifica se um código (ou equivalente EAN-13/UPC-A) já está em uso em stock_items,
     * stock_item_barcodes ou products da empresa.
     */
    public function isBarcodeTakenInCompany(
        int $companyId,
        string $rawCode,
        ?int $ignoreStockItemId = null,
        ?int $ignoreStockItemBarcodeId = null,
        ?int $ignoreProductId = null
    ): bool {
        $code = self::normalize($rawCode);
        if ($code === '') {
            return false;
        }

        $candidates = self::equivalentCodes($code);

        $inItems = StockItem::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereIn('barcode', $candidates)
            ->when($ignoreStockItemId !== null, fn ($q) => $q->where('id', '!=', $ignoreStockItemId))
            ->exists();

        if ($inItems) {
            return true;
        }

        $inExtra = StockItemBarcode::withoutGlobalScopes()
            ->join('stock_items', 'stock_items.id', '=', 'stock_item_barcodes.stock_item_id')
            ->where('stock_item_barcodes.company_id', $companyId)
            ->whereNull('stock_items.deleted_at')
            ->whereIn('stock_item_barcodes.barcode', $candidates)
            ->when($ignoreStockItemBarcodeId !== null, fn ($q) => $q->where('stock_item_barcodes.id', '!=', $ignoreStockItemBarcodeId))
            ->exists();

        if ($inExtra) {
            return true;
        }

        return Product::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereIn('barcode', $candidates)
            ->when($ignoreProductId !== null, fn ($q) => $q->where('id', '!=', $ignoreProductId))
            ->exists();
    }

    /**
     * Verifica se um código (ou equivalente EAN-13/UPC-A) já está em uso em produtos ou insumos da empresa.
     */
    public function isProductBarcodeTakenInCompany(int $companyId, string $rawCode, ?int $ignoreProductId = null): bool
    {
        return $this->isBarcodeTakenInCompany($companyId, $rawCode, ignoreProductId: $ignoreProductId);
    }
}
