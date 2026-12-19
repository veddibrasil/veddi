<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Services\Catalog\ProductPriceResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Regra padrão de um canal ("+18% no iFood, arredonda para ,90"). branch_id nulo = todas as filiais. */
class ChannelPriceRule extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'branch_id', 'channel', 'markup_pct', 'round_to', 'active'];

    protected $casts = [
        'markup_pct' => 'decimal:2',
        'active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saved(fn (self $model) => ProductPriceResolver::changed($model->company_id));
        static::deleted(fn (self $model) => ProductPriceResolver::changed($model->company_id));
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
