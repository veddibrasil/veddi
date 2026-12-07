<?php

namespace App\Services\Supply;

use App\Models\Product;
use App\Models\StockItem;
use App\Models\StockItemBarcode;

readonly class BarcodeResolution
{
    public function __construct(
        public bool $found,
        public string $normalizedCode,
        public ?string $type = null, // 'stock_item' | 'stock_item_barcode' | 'product'
        public ?StockItem $stockItem = null,
        public ?StockItemBarcode $stockItemBarcode = null,
        public ?Product $product = null,
        public ?float $factorOverride = null,
        public ?string $unitLabel = null,
        public bool $tracksProductStock = false,
    ) {}

    public function label(): string
    {
        if ($this->stockItem) {
            return $this->unitLabel
                ? "{$this->stockItem->name} ({$this->unitLabel})"
                : $this->stockItem->name;
        }

        if ($this->product) {
            return $this->product->name;
        }

        return $this->normalizedCode;
    }
}
