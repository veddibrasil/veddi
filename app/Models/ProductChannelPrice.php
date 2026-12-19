<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Services\Catalog\ProductPriceResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Preço de um produto num canal (M-Card-2). branch_id nulo = todas as filiais. */
class ProductChannelPrice extends Model
{
    use BelongsToCompany;

    public const MODES = ['fixed', 'markup_pct', 'markup_fixed'];

    protected $fillable = ['company_id', 'branch_id', 'product_id', 'channel', 'mode', 'value', 'round_to'];

    protected $casts = [
        'value' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::saved(fn (self $model) => ProductPriceResolver::changed($model->company_id));
        static::deleted(fn (self $model) => ProductPriceResolver::changed($model->company_id));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
