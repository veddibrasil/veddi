<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class AcquirerFeeRule extends Model
{
    use BelongsToCompany;

    protected $table = 'acquirer_fee_rules';

    protected $fillable = ['company_id', 'account_id', 'method', 'brand', 'installments_from', 'installments_to', 'fee_rate', 'fee_fixed', 'settlement_days', 'business_days', 'monthly_installments', 'valid_from'];

    protected $casts = [
        'fee_rate' => 'decimal:4',
        'fee_fixed' => 'decimal:2',
        'installments_from' => 'integer',
        'installments_to' => 'integer',
        'settlement_days' => 'integer',
        'business_days' => 'boolean',
        'monthly_installments' => 'boolean',
        'valid_from' => 'date',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }
}
