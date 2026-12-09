<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Carrinho e passo do totem, guardados no servidor (um cliente por vez por aparelho). */
class KioskSession extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'state' => 'array',
            'expires_at' => 'datetime',
        ];
    }
}
