<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderSupplyRule extends Model
{
    protected $fillable = [
        'company_id',
        'branch_id',
        'stock_item_id',
        'quantity',
        'context',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
    ];

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
