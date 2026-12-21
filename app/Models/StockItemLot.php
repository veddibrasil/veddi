<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockItemLot extends Model
{
    use BelongsToCompany;

    public const STATUS_OPEN = 'open';

    public const STATUS_DEPLETED = 'depleted';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_DISCARDED = 'discarded';

    protected $fillable = [
        'company_id',
        'branch_id',
        'stock_item_id',
        'stock_entry_line_id',
        'lot_code',
        'expires_at',
        'initial_quantity',
        'remaining_quantity',
        'unit_cost',
        'status',
    ];

    protected $casts = [
        'expires_at' => 'date',
        'initial_quantity' => 'decimal:3',
        'remaining_quantity' => 'decimal:3',
        'unit_cost' => 'decimal:4',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }

    public function entryLine(): BelongsTo
    {
        return $this->belongsTo(StockEntryLine::class, 'stock_entry_line_id');
    }
}
