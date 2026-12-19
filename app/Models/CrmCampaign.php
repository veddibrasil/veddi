<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Campanha (ou automação) do CRM do restaurante. Sem escopo global: as consultas fora de
 * request (jobs, comandos) passam company_id explícito; as telas filtram pela empresa atual.
 */
class CrmCampaign extends Model
{
    public const KIND_CAMPAIGN = 'campaign';

    public const KIND_AUTOMATION = 'automation';

    public const TRIGGER_WINBACK = 'winback';

    public const TRIGGER_POST_FIRST_ORDER = 'post_first_order';

    public const TRIGGERS = [
        self::TRIGGER_WINBACK => 'Reconquista (cliente em risco)',
        self::TRIGGER_POST_FIRST_ORDER => 'Depois do primeiro pedido',
    ];

    protected $fillable = [
        'company_id',
        'name',
        'channel',
        'kind',
        'automation_trigger',
        'segment_filter',
        'email_subject',
        'email_body',
        'status',
        'sent_at',
        'created_by',
    ];

    protected $casts = [
        'segment_filter' => 'array',
        'sent_at' => 'datetime',
        'recipients_count' => 'integer',
        'sent_count' => 'integer',
        'failed_count' => 'integer',
        'attributed_orders_count' => 'integer',
        'attributed_revenue_cents' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CrmCampaignRecipient::class, 'campaign_id');
    }

    public function isAutomation(): bool
    {
        return $this->kind === self::KIND_AUTOMATION;
    }
}
