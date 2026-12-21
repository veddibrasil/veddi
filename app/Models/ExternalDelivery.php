<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExternalDelivery extends Model
{
    use BelongsToCompany;

    public const STATUS_QUOTED = 'quoted';

    public const STATUS_REQUESTED = 'requested';

    public const STATUS_DRIVER_ASSIGNED = 'driver_assigned';

    public const STATUS_PICKED_UP = 'picked_up';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public const ACTIVE_STATUSES = [
        self::STATUS_REQUESTED,
        self::STATUS_DRIVER_ASSIGNED,
        self::STATUS_PICKED_UP,
    ];

    protected $fillable = [
        'company_id',
        'branch_id',
        'order_id',
        'provider',
        'external_id',
        'quote_id',
        'quoted_fee_cents',
        'final_fee_cents',
        'status',
        'driver_name',
        'driver_phone_masked',
        'tracking_url',
        'finance_entry_id',
        'last_event_key',
        'raw_meta',
    ];

    protected $casts = [
        'quoted_fee_cents' => 'integer',
        'final_fee_cents' => 'integer',
        'raw_meta' => 'array',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
