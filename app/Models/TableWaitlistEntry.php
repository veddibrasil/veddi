<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TableWaitlistEntry extends Model
{
    use BelongsToCompany;

    public const OPEN_STATUSES = ['waiting', 'notified'];

    protected $fillable = [
        'company_id',
        'branch_id',
        'restaurant_table_id',
        'guest_name',
        'guest_phone',
        'party_size',
        'position',
        'estimated_wait_minutes',
        'status',
        'notified_at',
        'seated_at',
    ];

    protected $casts = [
        'party_size' => 'integer',
        'position' => 'integer',
        'estimated_wait_minutes' => 'integer',
        'notified_at' => 'datetime',
        'seated_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'restaurant_table_id');
    }
}
