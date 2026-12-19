<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Parada de um romaneio. `failed` é problema na entrega à espera do despacho;
 * `resolved_at` marca que a loja já tratou (devolveu à fila ou resolveu no pedido).
 */
class DeliveryRunStop extends Model
{
    use BelongsToCompany;

    public const OPEN_STATUSES = ['pending', 'en_route'];

    protected $fillable = [
        'company_id', 'delivery_run_id', 'order_id', 'sequence', 'status', 'arrived_at', 'delivered_at',
        'failure_reason', 'resolved_at', 'proof_photo_path', 'confirmation_code', 'driver_fee_cents',
    ];

    protected $casts = [
        'arrived_at' => 'datetime',
        'delivered_at' => 'datetime',
        'resolved_at' => 'datetime',
        'driver_fee_cents' => 'integer',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(DeliveryRun::class, 'delivery_run_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
