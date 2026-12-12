<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Trilha de fechamento e reabertura de mês (docs/plano-modulo-financeiro.md §11.4). */
class FinancePeriodCloseLog extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $table = 'finance_period_close_logs';

    protected $fillable = ['company_id', 'month', 'action', 'user_id', 'reason', 'pending'];

    protected $casts = ['month' => 'date', 'pending' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
