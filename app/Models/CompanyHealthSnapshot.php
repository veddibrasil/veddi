<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyHealthSnapshot extends Model
{
    public const RISK_HEALTHY = 'healthy';

    public const RISK_ATTENTION = 'attention';

    public const RISK_AT_RISK = 'at_risk';

    public const RISK_CHURNING = 'churning';

    protected $fillable = [
        'company_id',
        'snapshot_date',
        'score',
        'risk_level',
        'orders_last_7d',
        'orders_prev_7d',
        'volume_delta_pct',
        'last_order_at',
        'days_since_last_order',
        'unused_paid_modules',
        'open_fiscal_errors',
        'overdue_days',
        'signals',
    ];

    protected $casts = [
        'snapshot_date' => 'date',
        'score' => 'integer',
        'orders_last_7d' => 'integer',
        'orders_prev_7d' => 'integer',
        'volume_delta_pct' => 'decimal:2',
        'last_order_at' => 'datetime',
        'days_since_last_order' => 'integer',
        'unused_paid_modules' => 'array',
        'open_fiscal_errors' => 'integer',
        'overdue_days' => 'integer',
        'signals' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
