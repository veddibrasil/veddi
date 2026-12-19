<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Inscrição Web Push do app do gestor. Endpoint e chaves ficam criptografados; a busca é pelo hash. */
class PushSubscription extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'user_id', 'endpoint_hash', 'endpoint', 'public_key', 'auth_token', 'device_label', 'last_used_at'];

    protected $hidden = ['endpoint', 'public_key', 'auth_token'];

    protected $casts = [
        'endpoint' => 'encrypted',
        'public_key' => 'encrypted',
        'auth_token' => 'encrypted',
        'last_used_at' => 'datetime',
    ];
}
