<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Casts\Attribute;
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

    protected function document(): Attribute
    {
        return Attribute::make(
            set: static function (?string $value): ?string {
                if ($value === null) {
                    return null;
                }
                $digits = preg_replace('/\D/', '', $value) ?? '';

                return $digits !== '' ? $digits : null;
            },
        );
    }

    public function stockItems(): HasMany
    {
        return $this->hasMany(StockItem::class, 'default_supplier_id');
    }

    public function stockEntries(): HasMany
    {
        return $this->hasMany(StockEntry::class);
    }
}
