<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class FinancePeriodClose extends Model
{
    use BelongsToCompany;

    protected $table = 'finance_period_closes';

    protected $fillable = ['company_id', 'month', 'closed_by', 'closed_at', 'reopened_by', 'reopened_at', 'reason'];

    protected $casts = [
        'month' => 'date',
        'closed_at' => 'datetime',
        'reopened_at' => 'datetime',
    ];

    public function isClosed(): bool
    {
        return $this->closed_at !== null && ($this->reopened_at === null || $this->reopened_at->lt($this->closed_at));
    }
}
