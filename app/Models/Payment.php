<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    /** Gateways sem cobrança externa (PDV): cancelar não chama gateway nem gera estorno online. */
    public const OFFLINE_GATEWAYS = ['cash', 'card_machine', 'pix_manual', 'staff_account'];

    protected $fillable = [
        'order_id',
        'asaas_payment_id',
        'vindi_transaction_token',
        'vindi_transaction_id',
        'vindi_order_number',
        'payment_gateway',
        'pix_qr_code',
        'pix_copy_paste',
        'amount',
        'pix_fee',
        'original_amount',
        'card_fee',
        'card_fee_rate',
        // Split gravado na criação da cobrança (PaymentSplitCalculator) — fonte da carteira.
        'platform_fee',
        'company_net_amount',
        'installments',
        // Dados de conciliação da venda de cartão no PDV (CardPaymentDetails::toPaymentAttributes()).
        'card_type',
        'card_brand',
        'card_auth_code',
        'acquirer_transaction_id',
        'integration_type',
        'payment_terminal_id',
        'terminal_charge_id',
        'terminal_status',
        'terminal_message',
        'terminal_authorization',
        'terminal_requested_at',
        'terminal_resolved_at',
        'anticipation_days',
        'status',
        'paid_at',
        'webhook_payload',
        'expires_at',
        'payment_token',
        'idempotency_key',
    ];

    protected $casts = [
        'paid_at' => 'datetime',
        'expires_at' => 'datetime',
        'webhook_payload' => 'array',
        'amount' => 'decimal:2',
        'pix_fee' => 'decimal:2',
        'original_amount' => 'decimal:2',
        'card_fee' => 'decimal:2',
        'card_fee_rate' => 'float',
        'platform_fee' => 'decimal:2',
        'company_net_amount' => 'decimal:2',
        'vindi_transaction_id' => 'integer',
        'installments' => 'integer',
        'terminal_authorization' => 'array',
        'terminal_requested_at' => 'datetime',
        'terminal_resolved_at' => 'datetime',
        'anticipation_days' => 'integer',
    ];

    public function getExternalIdAttribute(): ?string
    {
        return $this->vindi_transaction_token
            ?? $this->asaas_payment_id;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(PaymentTerminal::class, 'payment_terminal_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }
}
