<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class BankTransactionMatch extends Model
{
    use BelongsToCompany;

    protected $table = 'bank_transaction_matches';

    protected $fillable = ['company_id', 'bank_transaction_id', 'settlement_id', 'transfer_id', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];

    public function bankTransaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class);
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(FinanceSettlement::class, 'settlement_id');
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(FinanceTransfer::class, 'transfer_id');
    }
}
