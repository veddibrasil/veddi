<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\CardTerminal\Acquirers;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Maquininha do PDV. Na camada 2 (ConnectTEF) `external_terminal_id` é o smartposId; o vínculo
 * acontece pelo QR de identificação (identification_reference).
 */
class PaymentTerminal extends Model
{
    use BelongsToCompany;

    public const MODE_CONNECTTEF = 'connecttef';

    public const STATUS_PENDING = 'pending_identification';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    /** Status que ocupam licença do módulo. */
    public const LICENSED_STATUSES = [self::STATUS_PENDING, self::STATUS_ACTIVE];

    protected $fillable = [
        'company_id',
        'branch_id',
        'card_terminal_customer_id',
        'name',
        'mode',
        'status',
        'billing_exempt',
        'acquirer_name',
        'acquirer_cnpj',
        'external_terminal_id',
        'serial_number',
        'identification_reference',
        'print_customer_receipt',
        'print_store_receipt',
        'pix_nfc_enabled',
        'last_operation_at',
    ];

    protected $casts = [
        'billing_exempt' => 'boolean',
        'print_customer_receipt' => 'boolean',
        'print_store_receipt' => 'boolean',
        'pix_nfc_enabled' => 'boolean',
        'last_operation_at' => 'datetime',
    ];

    /** Maquininha vinculada antes de a credenciadora entrar na lista ganha o CNPJ sem refazer o vínculo. */
    protected function acquirerCnpj(): Attribute
    {
        return Attribute::get(fn (?string $value) => $value ?: (Acquirers::find($this->acquirer_name)['cnpj'] ?? null));
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(CardTerminalCustomer::class, 'card_terminal_customer_id');
    }

    /** Maquininha que entra na fatura: vinculada (ou aguardando vínculo), sem isenção, em filial ativa. */
    public function scopeBillable($query)
    {
        return $query->licensed()
            ->where('billing_exempt', false)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhereIn(
                'branch_id',
                Branch::withoutGlobalScopes()->select('id')->where('active', true),
            ));
    }

    public function scopeLicensed($query)
    {
        return $query->where('mode', self::MODE_CONNECTTEF)->whereIn('status', self::LICENSED_STATUSES);
    }
}
