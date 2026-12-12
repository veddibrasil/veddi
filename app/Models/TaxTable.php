<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class TaxTable extends Model
{
    protected $table = 'tax_tables';

    protected $fillable = ['regime', 'annex', 'valid_from', 'valid_to', 'brackets', 'notes'];

    protected $casts = [
        'valid_from' => 'date',
        'valid_to' => 'date',
        'brackets' => 'array',
    ];
}
