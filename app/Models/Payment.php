<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    /** Gateways sem cobrança externa (PDV): cancelar não chama gateway nem gera estorno online. */
    public const OFFLINE_GATEWAYS = ['cash', 'card_machine', 'pix_manual', 'staff_account'];

    /** terminal_status: a máquina aprovou um valor diferente do cobrado e o pedido está segurado para o gerente. */
    public const TERMINAL_AMOUNT_MISMATCH = 'amount_mismatch';

    /** terminal_status: a Smart POS avisou (RECEBIDA_POS) que a cobrança chegou na tela dela. */
    public const TERMINAL_RECEIVED = 'received_by_terminal';

    /** `terminal_message` da cobrança que o gerente conciliou à mão (sai da lista de aprovadas após cancelamento). */
    public const TERMINAL_RECONCILED_MANUALLY = 'Conciliada manualmente';

    /** Resposta do pedido de remoção da fila (`terminal_message` enquanto a cobrança está em `cancel_requested`). */
    public const TERMINAL_REMOVAL_REQUESTED = 'Remoção pedida. Isso não garante que a maquininha parou: confira nela.';

    public const TERMINAL_REMOVAL_FAILED = 'A maquininha não aceitou a remoção. Cancele a cobrança na própria máquina.';

    protected $fillable = [
        'order_id',
        'pdv_cash_session_id',
        'received_by',
        'tab_item_allocations',
        'tab_payer_name',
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
        'origin',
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
        'tab_item_allocations' => 'array',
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

    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(PdvCashSession::class, 'pdv_cash_session_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(PaymentTerminal::class, 'payment_terminal_id');
    }

    /**
     * Resumo do cartão para conferência na tela do pedido ("Crédito 3x · Visa · NSU 123 · Integrada").
     * Null quando o pagamento não é de cartão de maquininha.
     */
    public function cardSummary(): ?string
    {
        if (! in_array($this->payment_gateway, ['card_machine', 'connecttef'], true) || ! $this->card_type) {
            return null;
        }

        $type = match ($this->card_type) {
            'debit' => 'Débito',
            'credit' => 'Crédito'.((int) $this->installments > 1 ? ' '.$this->installments.'x' : ' à vista'),
            'pix' => 'PIX',
            'voucher' => 'Voucher',
            default => null,
        };

        return collect([
            $type,
            $this->card_brand ? (\App\DTOs\CardPaymentDetails::BRANDS[$this->card_brand] ?? $this->card_brand) : null,
            $this->acquirer_transaction_id ? 'NSU '.$this->acquirer_transaction_id : null,
            $this->integration_type === 'integrated' ? 'Integrada' : 'Registro manual',
        ])->filter()->implode(' · ');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    /**
     * O cliente cancelou na própria máquina. A Mercado Pago também usa este texto em algumas recusas (saldo), e outras
     * credenciadoras podem escrever diferente: aí a cobrança conta como recusa comum.
     */
    public function cancelledOnTerminal(): bool
    {
        return $this->terminal_status === 'declined' && str_contains($this->normalizedTerminalMessage(), 'OPERACAO CANCELADA');
    }

    /** A máquina recusou a cobrança porque ainda estava em outra operação. */
    public function terminalWasBusy(): bool
    {
        return $this->terminal_status === 'declined' && str_contains($this->normalizedTerminalMessage(), 'TERMINAL OCUPADO');
    }

    private function normalizedTerminalMessage(): string
    {
        return mb_strtoupper(\Illuminate\Support\Str::ascii((string) $this->terminal_message));
    }

    /** Cobranças pendentes que não tiveram a remoção aceita (as aceitas não travam nova cobrança no totem). */
    public function scopeNotRemovalRequested(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where(fn ($q) => $q->whereNull('terminal_message')->orWhere('terminal_message', '!=', self::TERMINAL_REMOVAL_REQUESTED));
    }
}
