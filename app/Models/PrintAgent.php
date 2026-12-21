<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um computador (navegador com o agente de impressão) visto numa filial. Ver
 * App\Services\Printing\PrintMonitor.
 */
class PrintAgent extends Model
{
    use BelongsToCompany;

    /** Aba em segundo plano consulta a fila no mínimo a cada minuto (o Chrome segura timers). */
    public const ONLINE_SECONDS = 120;

    protected $fillable = [
        'company_id',
        'branch_id',
        'agent_id',
        'user_id',
        'page',
        'stations',
        'printers',
        'qz_connected',
        'user_agent',
        'last_seen_at',
    ];

    protected $casts = [
        'stations' => 'array',
        'printers' => 'array',
        'qz_connected' => 'boolean',
        'last_seen_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::ONLINE_SECONDS));
    }

    /** Começo do id, o mesmo que aparece em "Últimas impressões" e no registro. */
    public function shortId(): string
    {
        return substr($this->agent_id, 0, 8);
    }
}
