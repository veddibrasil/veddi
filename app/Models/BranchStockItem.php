<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchStockItem extends Model
{
    protected $table = 'branch_stock_item';

    protected $fillable = [
        'company_id',
        'branch_id',
        'stock_item_id',
        'quantity',
        'min_quantity',
        'par_quantity',
        'avg_cost',
        'location',
        'pause_products_when_empty',
        'last_counted_at',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'min_quantity' => 'decimal:3',
        'par_quantity' => 'decimal:3',
        'avg_cost' => 'decimal:6',
        'pause_products_when_empty' => 'boolean',
        'last_counted_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }
}
