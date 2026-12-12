<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class BankTransaction extends Model
{
    use BelongsToCompany;

    protected $table = 'bank_transactions';

    protected $fillable = ['company_id', 'account_id', 'import_id', 'external_id', 'posted_at', 'amount', 'memo', 'payee', 'check_number', 'status', 'matched_at', 'matched_by'];

    protected $casts = [
        'posted_at' => 'date',
        'amount' => 'decimal:2',
        'matched_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(BankTransactionMatch::class);
    }

    public function amountCents(): int
    {
        return Money::toCents($this->amount);
    }
}
