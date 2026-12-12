<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class FinanceEntry extends Model
{
    use BelongsToCompany;

    protected $table = 'finance_entries';

    public const STATUS_OPEN = 'open';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = ['open' => 'Em aberto', 'partial' => 'Parcial', 'settled' => 'Quitado', 'cancelled' => 'Cancelado'];

    protected $fillable = ['company_id', 'branch_id', 'direction', 'category_id', 'account_id', 'supplier_id', 'counterparty_name', 'description', 'document_number', 'notes', 'amount', 'settled_amount', 'competence_date', 'due_date', 'status', 'source_type', 'source_id', 'source_key', 'recurrence_id', 'installment', 'installments_total', 'expected_fee', 'expected_net', 'attachment_path', 'meta', 'created_by', 'cancelled_by', 'cancelled_at', 'cancel_reason'];

    protected $casts = [
        'amount' => 'decimal:2',
        'settled_amount' => 'decimal:2',
        'expected_fee' => 'decimal:2',
        'expected_net' => 'decimal:2',
        'competence_date' => 'date',
        'due_date' => 'date',
        'cancelled_at' => 'datetime',
        'meta' => 'array',
        'installment' => 'integer',
        'installments_total' => 'integer',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinanceCategory::class, 'category_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function recurrence(): BelongsTo
    {
        return $this->belongsTo(FinanceRecurrence::class, 'recurrence_id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(FinanceSettlement::class, 'entry_id');
    }

    public function amountCents(): int
    {
        return Money::toCents($this->amount);
    }

    public function openCents(): int
    {
        return Money::toCents($this->amount) - Money::toCents($this->settled_amount);
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, [self::STATUS_OPEN, self::STATUS_PARTIAL], true) && $this->due_date?->lt(today());
    }

    public function scopeOpen($query)
    {
        return $query->whereIn('status', [self::STATUS_OPEN, self::STATUS_PARTIAL]);
    }
}
