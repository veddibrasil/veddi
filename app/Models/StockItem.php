<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockItem extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    protected $fillable = [
        'company_id',
        'name',
        'kind',
        'unit',
        'purchase_unit_name',
        'purchase_unit_factor',
        'barcode',
        'default_supplier_id',
        'active',
        'track_expiration',
        'expiration_alert_days',
    ];

    protected $casts = [
        'purchase_unit_factor' => 'decimal:3',
        'active' => 'boolean',
        'track_expiration' => 'boolean',
        'expiration_alert_days' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }

    public function defaultSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'default_supplier_id');
    }

    public function branchPivots(): HasMany
    {
        return $this->hasMany(BranchStockItem::class);
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(StockItemBarcode::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockItemMovement::class);
    }

    public function recipeLines(): HasMany
    {
        return $this->hasMany(RecipeLine::class);
    }

    public function supplyRules(): HasMany
    {
        return $this->hasMany(OrderSupplyRule::class);
    }

    /** Saldo na filial, ou null se não houver pivot. */
    public function quantityInBranch(int $branchId): ?float
    {
        return $this->branchPivots()
            ->where('branch_id', $branchId)
            ->value('quantity');
    }
}
