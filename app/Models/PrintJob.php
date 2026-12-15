<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma via de impressão automática na fila da filial. Ver App\Services\Printing\PrintQueue.
 */
class PrintJob extends Model
{
    use BelongsToCompany;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PRINTING = 'printing';

    public const STATUS_PRINTED = 'printed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_EXPIRED = 'expired';

    public const REASON_PAID = 'paid';

    public const REASON_PRODUCTION = 'production';

    /** Primeiro envio da comanda à produção. */
    public const REASON_TAB = 'tab';

    /** Comanda que já tinha ido pra produção: a via leva só os itens novos. */
    public const REASON_TAB_MORE = 'tab_more';

    public const REASON_REPRINT = 'reprint';

    protected $fillable = [
        'company_id',
        'branch_id',
        'order_id',
        'station',
        'reason',
        'items',
        'dedupe_key',
        'status',
        'attempts',
        'available_at',
        'claimed_by',
        'claimed_at',
        'printed_at',
        'printer_label',
        'last_error',
        'created_by',
    ];

    protected $casts = [
        'items' => 'array',
        'attempts' => 'integer',
        'available_at' => 'datetime',
        'claimed_at' => 'datetime',
        'printed_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isNotPrinted(): bool
    {
        return in_array($this->status, [self::STATUS_FAILED, self::STATUS_EXPIRED], true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Na fila',
            self::STATUS_PRINTING => 'Imprimindo',
            self::STATUS_PRINTED => 'Impressa',
            self::STATUS_FAILED => 'Falhou',
            self::STATUS_EXPIRED => 'Não impressa',
            default => $this->status,
        };
    }

    public function reasonLabel(): string
    {
        return match ($this->reason) {
            'paid' => 'Venda no PDV',
            'production' => 'Pedido aceito',
            'tab' => 'Comanda',
            'tab_more' => 'Comanda (itens novos)',
            'reprint' => 'Reimpressão',
            default => $this->reason,
        };
    }
}
