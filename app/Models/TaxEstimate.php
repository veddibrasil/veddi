<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class TaxEstimate extends Model
{
    use BelongsToCompany;

    protected $table = 'tax_estimates';

    protected $fillable = ['company_id', 'tax_profile_id', 'month', 'rbt12', 'bracket', 'nominal_rate', 'deduction', 'effective_rate', 'revenue', 'revenue_st', 'revenue_monophasic', 'estimated_amount', 'breakdown', 'warnings', 'table_version', 'entry_id', 'paid_amount', 'computed_at'];

    protected $casts = [
        'month' => 'date',
        'rbt12' => 'decimal:2',
        'nominal_rate' => 'decimal:4',
        'deduction' => 'decimal:2',
        'effective_rate' => 'decimal:6',
        'revenue' => 'decimal:2',
        'revenue_st' => 'decimal:2',
        'revenue_monophasic' => 'decimal:2',
        'estimated_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'breakdown' => 'array',
        'warnings' => 'array',
        'computed_at' => 'datetime',
    ];

    public function profile(): BelongsTo
    {
        return $this->belongsTo(TaxProfile::class, 'tax_profile_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(FinanceEntry::class, 'entry_id');
    }
}
