<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class ReconciliationRule extends Model
{
    use BelongsToCompany;

    protected $table = 'reconciliation_rules';

    protected $fillable = ['company_id', 'account_id', 'match_text', 'direction', 'amount_min', 'amount_max', 'category_id', 'supplier_id', 'auto_create', 'priority', 'hits', 'active'];

    protected $casts = [
        'amount_min' => 'decimal:2',
        'amount_max' => 'decimal:2',
        'auto_create' => 'boolean',
        'priority' => 'integer',
        'hits' => 'integer',
        'active' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinanceCategory::class, 'category_id');
    }
}
