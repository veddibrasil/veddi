<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockItemMovement extends Model
{
    // Tipos de entrada
    const TYPE_SALE = 'sale';

    const TYPE_SALE_RESTORE = 'sale_restore';

    const TYPE_PURCHASE = 'purchase';

    const TYPE_PURCHASE_REVERSAL = 'purchase_reversal';

    const TYPE_COUNT = 'count';

    const TYPE_LOSS = 'loss';

    const TYPE_LOSS_REVERSAL = 'loss_reversal';

    const TYPE_ADJUST = 'adjust';

    const TYPE_TRANSFER_IN = 'transfer_in';

    const TYPE_TRANSFER_OUT = 'transfer_out';

    protected $fillable = [
        'company_id',
        'branch_id',
        'stock_item_id',
        'type',
        'quantity',
        'quantity_after',
        'unit_cost',
        'order_id',
        'stock_entry_id',
        'stock_count_id',
        'stock_item_lot_id',
        'user_id',
        'reason',
        'notes',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'quantity_after' => 'decimal:3',
        'unit_cost' => 'decimal:6',
    ];

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
