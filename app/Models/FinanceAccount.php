<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class FinanceAccount extends Model
{
    use BelongsToCompany;

    protected $table = 'finance_accounts';

    public const TYPES = ['bank' => 'Banco', 'cash' => 'Caixa / cofre', 'vindi' => 'Vindi', 'marketplace' => 'Marketplace', 'acquirer' => 'Adquirente (maquininha)', 'credit_card' => 'Cartão de crédito', 'other' => 'Outra'];

    protected $fillable = ['company_id', 'branch_id', 'type', 'name', 'provider', 'bank_code', 'agency', 'account_number', 'opening_balance', 'opening_date', 'cached_balance', 'balance_cached_at', 'system_key', 'accounting_code', 'settings', 'active'];

    protected $casts = [
        'opening_balance' => 'decimal:2',
        'opening_date' => 'date',
        'cached_balance' => 'decimal:2',
        'balance_cached_at' => 'datetime',
        'settings' => 'array',
        'active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(FinanceSettlement::class, 'account_id');
    }

    public function feeRules(): HasMany
    {
        return $this->hasMany(AcquirerFeeRule::class, 'account_id');
    }

    public function bankTransactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class, 'account_id');
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }
}
