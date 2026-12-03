<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefund extends Model
{
    /** external_status: a maquininha avisou que recebeu o estorno, ainda sem resultado. */
    public const TERMINAL_RECEIVED = 'recebida_pos';

    /** external_status: o operador conferiu e informou a devolução, sem retorno da maquininha. */
    public const CONFIRMED_BY_OPERATOR = 'CONFERIDO_MANUAL';

    protected $fillable = [
        'company_id',
        'order_id',
        'payment_id',
        'gateway',
        'amount',
        'status',
        'reason',
        'requested_by_type',
        'requested_by_id',
        'external_refund_id',
        'external_status',
        'raw_request',
        'raw_response',
        'failure_code',
        'failure_message',
        'requested_at',
        'processed_at',
        'coverage_status',
        'coverage_meta',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'raw_request' => 'array',
        'raw_response' => 'array',
        'coverage_meta' => 'array',
        'requested_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function awaitsTerminal(): bool
    {
        return $this->gateway === 'connecttef' && in_array($this->status, ['requested', 'in_progress'], true);
    }

    /** Passou do prazo sem resultado: não há consulta na API do ConnectTEF, só o webhook ou a conferência do operador. */
    public function terminalReturnOverdue(): bool
    {
        $minutes = max(1, (int) config('connecttef.refund_stale_after_minutes', 7));

        return $this->awaitsTerminal() && (bool) $this->requested_at?->lte(now()->subMinutes($minutes));
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'requested' => 'Solicitado',
            'in_progress' => 'Em processamento',
            'succeeded' => 'Concluído',
            'failed' => 'Falhou',
            'canceled' => 'Cancelado',
            default => $this->status,
        };
    }
}
