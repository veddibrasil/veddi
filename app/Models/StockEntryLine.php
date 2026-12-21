<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockEntryLine extends Model
{
    protected $fillable = [
        'company_id',
        'stock_entry_id',
        'stock_item_id',
        'product_id',
        'supplier_code',
        'supplier_name',
        'supplier_ean',
        'purchase_unit_name',
        'purchase_unit_factor',
        'quantity',
        'checked_quantity',
        'unit_cost',
        'lot_code',
        'expires_at',
    ];

    protected $casts = [
        'purchase_unit_factor' => 'decimal:3',
        'quantity' => 'decimal:3',
        'checked_quantity' => 'decimal:3',
        'unit_cost' => 'decimal:6',
        'expires_at' => 'date',
    ];

    public function stockEntry(): BelongsTo
    {
        return $this->belongsTo(StockEntry::class);
    }

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
