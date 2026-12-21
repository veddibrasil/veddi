<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchReservationSetting extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'branch_id',
        'reservations_enabled',
        'waitlist_enabled',
        'max_party_size',
        'slot_interval_minutes',
        'max_covers_per_slot',
        'hold_minutes',
        'advance_days_limit',
        'auto_confirm',
    ];

    protected $casts = [
        'reservations_enabled' => 'boolean',
        'waitlist_enabled' => 'boolean',
        'max_party_size' => 'integer',
        'slot_interval_minutes' => 'integer',
        'max_covers_per_slot' => 'integer',
        'hold_minutes' => 'integer',
        'advance_days_limit' => 'integer',
        'auto_confirm' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
