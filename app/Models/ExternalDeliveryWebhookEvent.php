<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExternalDeliveryWebhookEvent extends Model
{
    protected $fillable = [
        'provider',
        'event_key',
        'external_id',
        'payload',
        'processed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'processed_at' => 'datetime',
    ];
}
