<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrmCampaignRecipient extends Model
{
    protected $fillable = [
        'company_id',
        'campaign_id',
        'customer_id',
        'destination_hash',
        'status',
        'provider_message_id',
        'error',
        'sent_at',
        'converted_order_id',
        'converted_at',
        'attributed_revenue_cents',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'converted_at' => 'datetime',
        'attributed_revenue_cents' => 'integer',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(CrmCampaign::class, 'campaign_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScopes();
    }
}
