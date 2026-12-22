<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FocusReceivedNfeError extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'company_fiscal_config_id',
        'access_key',
        'error_message',
        'payload',
        'attempts',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'resolved_at' => 'datetime',
        ];
    }

    public function fiscalConfig(): BelongsTo
    {
        return $this->belongsTo(CompanyFiscalConfig::class, 'company_fiscal_config_id');
    }
}
