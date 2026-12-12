<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §6.2): o que cada Payment pago somou no agregado do dia. */
class FinancePaymentPosting extends Model
{
    use BelongsToCompany;

    protected $table = 'finance_payment_postings';

    protected $fillable = ['company_id', 'ref', 'payment_id', 'order_id', 'entry_id', 'gross', 'fee', 'reversed_at', 'refund_entry_id'];

    protected $casts = [
        'gross' => 'decimal:2',
        'fee' => 'decimal:2',
        'reversed_at' => 'datetime',
    ];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(FinanceEntry::class, 'entry_id');
    }
}
