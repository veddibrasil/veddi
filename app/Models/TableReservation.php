<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TableReservation extends Model
{
    use BelongsToCompany;

    public const ACTIVE_STATUSES = ['pending', 'confirmed', 'seated'];

    protected $fillable = [
        'company_id',
        'branch_id',
        'customer_id',
        'restaurant_table_id',
        'code',
        'guest_name',
        'guest_phone',
        'party_size',
        'reserved_for',
        'status',
        'notes',
        'confirmed_at',
        'reminder_sent_at',
        'seated_at',
    ];

    protected $casts = [
        'party_size' => 'integer',
        'reserved_for' => 'datetime',
        'confirmed_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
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

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
