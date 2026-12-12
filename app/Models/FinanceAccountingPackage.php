<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pacote mensal do contador (docs/plano-modulo-financeiro.md §11.1). */
class FinanceAccountingPackage extends Model
{
    use BelongsToCompany;

    protected $table = 'finance_accounting_packages';

    public const STATUS_PENDING = 'pending';

    public const STATUS_BUILDING = 'building';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    protected $fillable = ['company_id', 'month', 'status', 'path', 'files_count', 'size_bytes', 'warnings', 'error', 'requested_by', 'built_at'];

    protected $casts = [
        'month' => 'date',
        'warnings' => 'array',
        'built_at' => 'datetime',
        'files_count' => 'integer',
        'size_bytes' => 'integer',
    ];

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY && $this->path !== null;
    }

    public function filename(): string
    {
        return 'pacote-contador-'.$this->month->format('Y-m').'-'.$this->id.'.zip';
    }
}
