<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GtinLookup extends Model
{
    protected $fillable = [
        'ncm', 'cest',
        'gtin',
        'name',
        'brand',
        'unit',
        'quantity_value',
        'purchase_unit_name',
        'source',
        'fetched_at',
    ];

    protected $casts = [
        'quantity_value' => 'decimal:3',
        'fetched_at' => 'datetime',
    ];
}
