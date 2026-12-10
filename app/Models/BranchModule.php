<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\Modules\ModuleAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Módulo contratado numa filial. `complimentary` = cortesia: libera o acesso sem cobrar.
 * A escrita passa pelo BranchModuleService, que mantém o agregado em `companies`.
 */
class BranchModule extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'branch_id', 'module', 'complimentary', 'enabled_at'];

    protected $casts = [
        'complimentary' => 'boolean',
        'enabled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => app(ModuleAccess::class)->flush());
        static::deleted(fn () => app(ModuleAccess::class)->flush());
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
