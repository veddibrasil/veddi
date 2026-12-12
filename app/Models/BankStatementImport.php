<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class BankStatementImport extends Model
{
    use BelongsToCompany;

    protected $table = 'bank_statement_imports';

    protected $fillable = ['company_id', 'account_id', 'format', 'file_hash', 'file_name', 'period_start', 'period_end', 'lines', 'new_lines', 'user_id'];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'lines' => 'integer',
        'new_lines' => 'integer',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }
}
