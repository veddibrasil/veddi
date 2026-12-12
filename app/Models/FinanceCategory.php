<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class FinanceCategory extends Model
{
    use BelongsToCompany;

    protected $table = 'finance_categories';

    protected $fillable = ['company_id', 'parent_id', 'name', 'direction', 'dre_group', 'system_key', 'is_system', 'active', 'sort', 'accounting_code'];

    protected $casts = [
        'is_system' => 'boolean',
        'active' => 'boolean',
        'sort' => 'integer',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
