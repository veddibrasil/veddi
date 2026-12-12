<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class FinanceTransfer extends Model
{
    use BelongsToCompany;

    protected $table = 'finance_transfers';

    protected $fillable = ['company_id', 'from_account_id', 'to_account_id', 'amount', 'fee', 'transferred_at', 'description', 'source_type', 'source_id', 'source_key', 'fee_entry_id', 'from_bank_transaction_id', 'to_bank_transaction_id', 'reverses_id', 'user_id'];

    protected $casts = [
        'amount' => 'decimal:2',
        'fee' => 'decimal:2',
        'transferred_at' => 'date',
    ];

    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'from_account_id');
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'to_account_id');
    }
}
