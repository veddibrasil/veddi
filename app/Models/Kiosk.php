<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Totem de autoatendimento: um aparelho preso a uma filial e (opcionalmente) a uma maquininha
 * (que o PDV também usa). Cores e logo vêm da empresa; aqui só o que é do totem.
 */
class Kiosk extends Model
{
    use BelongsToCompany, SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    public const METHOD_CARD = 'card';

    public const METHOD_PIX = 'pix';

    public const METHOD_COUNTER = 'counter';

    public const METHODS = [self::METHOD_CARD, self::METHOD_PIX, self::METHOD_COUNTER];

    public const PRINTER_MODES = ['none', 'device', 'smartpos'];

    public const FISCAL_PRINT_MODES = ['ask', 'auto'];

    protected $fillable = [
        'company_id', 'branch_id', 'payment_terminal_id', 'name', 'status',
        'payment_methods', 'printer_mode', 'fiscal_print', 'idle_reset_seconds', 'payment_wait_seconds',
        'pix_wait_seconds', 'max_open_counter_orders', 'max_order_total',
        'ask_consumption', 'ask_name', 'ask_cpf', 'issue_fiscal_note', 'lock_screen', 'show_suggestions', 'show_coupon',
        'after_add', 'menu_layout', 'columns', 'corner_style', 'ui_scale', 'low_mode',
        'mount_bottom_cm', 'welcome_message', 'success_message', 'terminal_hint', 'theme',
    ];

    /** PIN, bloqueio e saúde do aparelho nunca entram em mass assignment nem em serialização. */
    protected $hidden = ['admin_pin_hash'];

    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
        'fiscal_print' => 'ask',
        'max_open_counter_orders' => 0,
    ];

    protected function casts(): array
    {
        return [
            'payment_methods' => 'array',
            'theme' => 'array',
            'max_order_total' => 'decimal:2',
            'ui_scale' => 'decimal:2',
            'ask_consumption' => 'boolean',
            'ask_name' => 'boolean',
            'ask_cpf' => 'boolean',
            'issue_fiscal_note' => 'boolean',
            'lock_screen' => 'boolean',
            'last_fullscreen' => 'boolean',
            'show_suggestions' => 'boolean',
            'show_coupon' => 'boolean',
            'low_mode' => 'boolean',
            'last_printer_ok' => 'boolean',
            'last_paper_ok' => 'boolean',
            'pin_locked_until' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Kiosk $kiosk) {
            // "Pagar no caixa" ligado por padrão (decisão de produto); cartão e Pix o admin liga.
            if ($kiosk->payment_methods === null) {
                $kiosk->payment_methods = [self::METHOD_COUNTER];
            }
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function paymentTerminal(): BelongsTo
    {
        return $this->belongsTo(PaymentTerminal::class);
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(KioskDeviceToken::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function acceptsMethod(string $method): bool
    {
        return in_array($method, $this->payment_methods ?? [], true);
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at?->gt(now()->subMinutes((int) config('kiosk.offline_after_minutes', 3))) ?? false;
    }

    /** Maquininha vinculada a um totem não aparece para o PDV nem para outro totem. */
    public function scopeUsingTerminal(Builder $query, int $terminalId): Builder
    {
        return $query->where('payment_terminal_id', $terminalId);
    }
}
