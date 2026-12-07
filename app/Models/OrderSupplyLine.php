<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderSupplyLine extends Model
{
    protected $fillable = [
        'company_id',
        'order_id',
        'order_item_id',
        'stock_item_id',
        'quantity_per_unit',
        'units',
        'supply_signature',
    ];

    protected $casts = [
        'quantity_per_unit' => 'decimal:3',
        'units' => 'decimal:3',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }
}
