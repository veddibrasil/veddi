<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseQuoteItem extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'purchase_quote_id',
        'stock_item_id',
        'quantity',
        'unit_name',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
    ];

    public function quote(): BelongsTo
    {
        return $this->belongsTo(PurchaseQuote::class, 'purchase_quote_id');
    }

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(PurchaseQuoteResponse::class, 'quote_item_id');
    }
}
