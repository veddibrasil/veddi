<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class FinanceSettlement extends Model
{
    use BelongsToCompany;

    protected $table = 'finance_settlements';

    protected $fillable = ['company_id', 'entry_id', 'account_id', 'settled_at', 'amount', 'fee', 'interest', 'fine', 'discount', 'tax_withheld', 'bank_transaction_id', 'reverses_id', 'user_id', 'notes'];

    protected $casts = [
        'settled_at' => 'date',
        'amount' => 'decimal:2',
        'fee' => 'decimal:2',
        'interest' => 'decimal:2',
        'fine' => 'decimal:2',
        'discount' => 'decimal:2',
        'tax_withheld' => 'decimal:2',
    ];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(FinanceEntry::class, 'entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_id');
    }

    /**
     * Efeito no saldo da conta, em centavos: o que de fato entrou ou saiu
     * (valor do título + juros + multa − desconto − taxa − retenção).
     */
    public function cashCents(): int
    {
        return Money::toCents($this->amount) + Money::toCents($this->interest) + Money::toCents($this->fine)
            - Money::toCents($this->discount) - Money::toCents($this->fee) - Money::toCents($this->tax_withheld);
    }
}
