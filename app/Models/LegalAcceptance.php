<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aceite (kind=contract) ou ciência (kind=notice) de uma versão de documento legal.
 * Sem escopo de tenant: é registro de auditoria, lido sempre com a empresa explícita.
 */
class LegalAcceptance extends Model
{
    protected $fillable = [
        'company_id',
        'user_id',
        'document',
        'kind',
        'version',
        'context',
        'accepted_at',
    ];

    protected function casts(): array
    {
        return ['accepted_at' => 'datetime'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
