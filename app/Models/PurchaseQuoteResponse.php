<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseQuoteResponse extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'invite_id',
        'quote_item_id',
        'unit_price_cents',
        'available',
        'brand_note',
    ];

    protected $casts = [
        'unit_price_cents' => 'integer',
        'available' => 'boolean',
    ];

    public function invite(): BelongsTo
    {
        return $this->belongsTo(PurchaseQuoteInvite::class, 'invite_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PurchaseQuoteItem::class, 'quote_item_id');
    }
}
