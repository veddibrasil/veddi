<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Entregador próprio da filial (N3 fase 1). Sem `user_id`, é avulso e o despacho conclui as entregas. */
class DeliveryDriver extends Model
{
    use BelongsToCompany;

    public const VEHICLES = ['moto' => 'Moto', 'bike' => 'Bicicleta', 'car' => 'Carro'];

    public const PAYOUT_MODELS = [
        'per_delivery' => 'Por entrega',
        'per_km' => 'Por km',
        'shift_fixed' => 'Fixo por turno',
        'hybrid' => 'Fixo + entrega + km',
    ];

    protected $fillable = [
        'company_id', 'branch_id', 'user_id', 'name', 'phone', 'vehicle_type', 'payout_model',
        'payout_fixed_cents', 'payout_per_delivery_cents', 'payout_per_km_cents',
        'active', 'status', 'last_lat', 'last_lng', 'last_location_at',
    ];

    protected $casts = [
        'active' => 'boolean',
        'payout_fixed_cents' => 'integer',
        'payout_per_delivery_cents' => 'integer',
        'payout_per_km_cents' => 'integer',
        'last_location_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(DeliveryRun::class, 'driver_id');
    }

    public function statusLabel(): string
    {
        return match (true) {
            ! $this->active => 'Inativo',
            $this->status === 'on_route' => 'Em rota',
            default => 'Disponível',
        };
    }
}
