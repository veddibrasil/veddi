<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockEntry extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    protected $fillable = [
        'company_id',
        'branch_id',
        'supplier_id',
        'reference_number',
        'access_key',
        'original_access_key',
        'entry_date',
        'total',
        'status',
        'source',
        'notes',
        'payment_installments',
        'finance_entry_generated_at',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'total' => 'decimal:2',
        'payment_installments' => 'array',
        'finance_entry_generated_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockEntryLine::class);
    }
}
