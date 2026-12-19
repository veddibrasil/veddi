<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pedido feito pelo QR Code da mesa. Fica "pending" quando a filial exige aprovação do garçom;
 * aprovado, os itens entram na comanda da mesa e vão para a produção.
 *
 * Sem escopo global de empresa: o cliente do QR não tem tenant de login, então toda consulta
 * passa company_id/branch_id explícitos.
 */
class TableQrRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'company_id',
        'branch_id',
        'restaurant_table_id',
        'order_id',
        'items',
        'customer_name',
        'status',
        'session_hash',
        'failure_reason',
        'decided_by',
        'decided_at',
    ];

    protected $casts = [
        'items' => 'array',
        'decided_at' => 'datetime',
    ];

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'restaurant_table_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
