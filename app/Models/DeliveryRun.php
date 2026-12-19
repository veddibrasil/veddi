<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Romaneio: um entregador, até quatro paradas em ordem. */
class DeliveryRun extends Model
{
    use BelongsToCompany;

    public const OPEN_STATUSES = ['assigned', 'in_progress'];

    protected $fillable = [
        'company_id', 'branch_id', 'driver_id', 'status', 'dispatched_at', 'completed_at',
        'total_distance_km', 'driver_fee_cents', 'settlement_id',
    ];

    protected $casts = [
        'dispatched_at' => 'datetime',
        'completed_at' => 'datetime',
        'total_distance_km' => 'float',
        'driver_fee_cents' => 'integer',
    ];

    public function driver(): BelongsTo
    {
        return $this->belongsTo(DeliveryDriver::class, 'driver_id');
    }

    public function stops(): HasMany
    {
        return $this->hasMany(DeliveryRunStop::class)->orderBy('sequence');
    }
}
