<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Acerto do entregador: rotas concluídas sem acerto, menos os vales. */
class DeliveryDriverSettlement extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'branch_id', 'driver_id', 'period_start', 'period_end', 'runs_count', 'deliveries_count',
        'gross_cents', 'advances_cents', 'net_cents', 'status', 'paid_at', 'finance_entry_id',
    ];

    protected $casts = [
        'period_start' => 'datetime',
        'period_end' => 'datetime',
        'paid_at' => 'datetime',
        'gross_cents' => 'integer',
        'advances_cents' => 'integer',
        'net_cents' => 'integer',
    ];

    public function driver(): BelongsTo
    {
        return $this->belongsTo(DeliveryDriver::class, 'driver_id');
    }
}
