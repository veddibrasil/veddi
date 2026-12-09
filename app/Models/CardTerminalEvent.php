<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Caixa de entrada dos webhooks do ConnectTEF. Sem company_id: a empresa é descoberta pela
 * referência (pagamento ou identificação) e conferida pelo documento do cliente.
 */
class CardTerminalEvent extends Model
{
    protected $fillable = [
        'provider',
        'event_id',
        'type',
        'reference',
        'document',
        'payload',
        'received_at',
        'processed_at',
        'error',
    ];

    protected $casts = [
        'payload' => 'array',
        'received_at' => 'datetime',
        'processed_at' => 'datetime',
    ];
}
