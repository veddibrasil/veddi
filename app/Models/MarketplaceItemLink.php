<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Vínculo entre um nome de item avulso de marketplace (canal + nome externo)
 * e um item de estoque interno. Usado exclusivamente para baixar insumo —
 * não altera o pedido nem o produto.
 */
class MarketplaceItemLink extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'channel',
        'external_name',
        'stock_item_id',
        'quantity_per_unit',
    ];

    protected $casts = [
        'quantity_per_unit' => 'decimal:3',
    ];

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }
}
