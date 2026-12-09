<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockItemBarcode extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'stock_item_id',
        'barcode',
        'unit_label',
        'factor_override',
    ];

    protected $casts = [
        'factor_override' => 'decimal:3',
    ];

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }
}
