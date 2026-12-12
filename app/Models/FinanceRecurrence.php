<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class FinanceRecurrence extends Model
{
    use BelongsToCompany;

    protected $table = 'finance_recurrences';

    public const FREQUENCIES = ['monthly' => 'Mensal', 'weekly' => 'Semanal', 'yearly' => 'Anual'];

    protected $fillable = ['company_id', 'branch_id', 'direction', 'category_id', 'account_id', 'supplier_id', 'counterparty_name', 'description', 'amount', 'frequency', 'day', 'starts_on', 'ends_on', 'last_generated_on', 'source_key', 'active', 'created_by'];

    protected $casts = [
        'amount' => 'decimal:2',
        'day' => 'integer',
        'starts_on' => 'date',
        'ends_on' => 'date',
        'last_generated_on' => 'date',
        'active' => 'boolean',
    ];

    public function entries(): HasMany
    {
        return $this->hasMany(FinanceEntry::class, 'recurrence_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinanceCategory::class, 'category_id');
    }
}
