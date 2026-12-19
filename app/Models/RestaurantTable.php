<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RestaurantTable extends Model
{
    protected $fillable = [
        'company_id',
        'branch_id',
        'number',
        'active',
    ];

    /** O token do QR abre o cardápio da mesa sem login: só sai pela tela de Mesas e comandas. */
    protected $hidden = ['qr_token'];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function qrRequests(): HasMany
    {
        return $this->hasMany(TableQrRequest::class);
    }
}
