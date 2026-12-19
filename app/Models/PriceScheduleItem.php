<?php

namespace App\Models;

use App\Services\Catalog\ProductPriceResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Produto de um Happy Hour: preço fixo (fixed) ou desconto percentual (percent_off). */
class PriceScheduleItem extends Model
{
    protected $fillable = ['price_schedule_id', 'product_id', 'promo_type', 'promo_value'];

    protected $casts = [
        'promo_value' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::saved(fn (self $model) => ProductPriceResolver::changed($model->schedule()->withoutGlobalScopes()->value('company_id')));
        static::deleted(fn (self $model) => ProductPriceResolver::changed($model->schedule()->withoutGlobalScopes()->value('company_id')));
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(PriceSchedule::class, 'price_schedule_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
