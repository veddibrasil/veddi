<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseQuoteInvite extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'purchase_quote_id',
        'supplier_id',
        'token_hash',
        'token_encrypted',
        'sent_via',
        'sent_at',
        'responded_at',
        'notes',
        'freight_cents',
        'delivery_days',
    ];

    protected $hidden = ['token_hash', 'token_encrypted'];

    protected $casts = [
        'token_encrypted' => 'encrypted',
        'sent_at' => 'datetime',
        'responded_at' => 'datetime',
        'freight_cents' => 'integer',
        'delivery_days' => 'integer',
    ];

    public function quote(): BelongsTo
    {
        return $this->belongsTo(PurchaseQuote::class, 'purchase_quote_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(PurchaseQuoteResponse::class, 'invite_id');
    }

    public function publicUrl(): ?string
    {
        if (! $this->token_encrypted) {
            return null;
        }

        return route('purchase-quotes.public', ['token' => $this->token_encrypted]);
    }
}
