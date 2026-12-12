<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class TaxRevenueHistory extends Model
{
    use BelongsToCompany;

    protected $table = 'tax_revenue_history';

    protected $fillable = ['company_id', 'cnpj_root', 'month', 'amount', 'source'];

    protected $casts = [
        'month' => 'date',
        'amount' => 'decimal:2',
    ];
}
