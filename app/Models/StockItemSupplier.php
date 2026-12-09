<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lembra a correspondência entre o código do item no fornecedor (cProd do XML NF-e)
 * e o item de estoque (ou produto de revenda) interno.
 * Permite pré-preencher entradas XML quando o mesmo fornecedor volta.
 */
class StockItemSupplier extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'supplier_id',
        'supplier_code',
        'supplier_name',
        'stock_item_id',
        'product_id',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function stockItem(): BelongsTo
    {
        return $this->belongsTo(StockItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
