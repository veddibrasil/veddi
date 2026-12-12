<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Módulo financeiro (docs/plano-modulo-financeiro.md §5). */
class TaxProfile extends Model
{
    use BelongsToCompany;

    protected $table = 'tax_profiles';

    public const REGIMES = ['mei' => 'MEI', 'simples' => 'Simples Nacional', 'presumido' => 'Lucro Presumido', 'real' => 'Lucro Real'];

    protected $fillable = ['company_id', 'cnpj_root', 'name', 'regime', 'simples_annex', 'ibs_cbs_mode', 'state', 'icms_rate_default', 'starts_on', 'opening_month'];

    protected $casts = [
        'ibs_cbs_mode' => 'array',
        'icms_rate_default' => 'decimal:4',
        'starts_on' => 'date',
        'opening_month' => 'date',
    ];

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'tax_profile_branches');
    }

    public function estimates(): HasMany
    {
        return $this->hasMany(TaxEstimate::class);
    }
}
