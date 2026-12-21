<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceChargeSettlementLine extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'settlement_id',
        'user_id',
        'role',
        'orders_count',
        'weight',
        'amount_cents',
        'adjusted_cents',
        'adjustment_reason',
        'paid_at',
        'finance_entry_id',
    ];

    protected $casts = [
        'orders_count' => 'integer',
        'weight' => 'decimal:2',
        'amount_cents' => 'integer',
        'adjusted_cents' => 'integer',
        'paid_at' => 'datetime',
    ];

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(ServiceChargeSettlement::class, 'settlement_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function finalAmountCents(): int
    {
        return max(0, (int) $this->amount_cents + (int) $this->adjusted_cents);
    }
}
