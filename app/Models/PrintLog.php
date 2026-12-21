<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um envio ao QZ Tray, de qualquer origem. Ver App\Services\Printing\PrintMonitor.
 */
class PrintLog extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    public const SOURCES = ['queue', 'manual', 'fiscal_auto', 'fiscal_manual', 'closing', 'test'];

    public const SOURCE_LABELS = [
        'queue' => 'Automática (fila)',
        'manual' => 'Botão imprimir',
        'fiscal_auto' => 'Nota fiscal (auto)',
        'fiscal_manual' => 'Nota fiscal (botão)',
        'closing' => 'Fechamento de caixa',
        'test' => 'Teste',
    ];

    protected $fillable = [
        'company_id',
        'branch_id',
        'print_job_id',
        'order_id',
        'source',
        'station',
        'printer',
        'outcome',
        'error',
        'agent_id',
        'user_id',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sourceLabel(): string
    {
        return self::SOURCE_LABELS[$this->source] ?? $this->source;
    }
}
