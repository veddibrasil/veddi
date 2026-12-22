<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuImportJob extends Model
{
    use BelongsToCompany;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_EXTRACTING = 'extracting';

    public const STATUS_READY_FOR_REVIEW = 'ready_for_review';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_FAILED = 'failed';

    public const RECIPE_STATUS_QUEUED = 'queued';

    public const RECIPE_STATUS_GENERATING = 'generating';

    public const RECIPE_STATUS_READY_FOR_REVIEW = 'ready_for_review';

    public const RECIPE_STATUS_APPLIED = 'applied';

    public const RECIPE_STATUS_FAILED = 'failed';

    protected $fillable = [
        'company_id',
        'user_id',
        'source_type',
        'source_ref',
        'status',
        'extracted_payload',
        'error_message',
        'ai_called_at',
        'applied_at',
        'imported_product_ids',
        'recipe_status',
        'recipe_payload',
        'recipe_error_message',
        'recipes_applied_at',
    ];

    protected $casts = [
        'extracted_payload' => 'array',
        'applied_at' => 'datetime',
        'ai_called_at' => 'datetime',
        'imported_product_ids' => 'array',
        'recipe_payload' => 'array',
        'recipes_applied_at' => 'datetime',
    ];

    /** Importações que contam na cota diária: as que não falharam ou que já chegaram à IA (têm custo). */
    public function scopeCountsTowardDailyLimit($query)
    {
        return $query->where(fn ($q) => $q->where('status', '!=', self::STATUS_FAILED)->orWhereNotNull('ai_called_at'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
