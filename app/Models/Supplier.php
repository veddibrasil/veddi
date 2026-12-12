<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    protected $fillable = [
        'company_id',
        'name',
        'document',
        'phone',
        'email',
        'notes',
        'pix_key',
        'bank_code',
        'agency',
        'account_number',
        'default_category_id',
    ];

    public function stockItems(): HasMany
    {
        return $this->hasMany(StockItem::class, 'default_supplier_id');
    }

    public function stockEntries(): HasMany
    {
        return $this->hasMany(StockEntry::class);
    }
}
