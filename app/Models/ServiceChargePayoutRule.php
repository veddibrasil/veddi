<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceChargePayoutRule extends Model
{
    use BelongsToCompany;

    public const MODE_BY_ATTENDANT = 'by_attendant';

    public const MODE_EQUAL_SHIFT = 'equal_shift';

    public const MODE_WEIGHTED_ROLE = 'weighted_role';

    public const MODES = [
        self::MODE_BY_ATTENDANT => 'Por atendente (quem lançou)',
        self::MODE_EQUAL_SHIFT => 'Igualitário no turno',
        self::MODE_WEIGHTED_ROLE => 'Ponderado por função',
    ];

    protected $fillable = [
        'company_id',
        'branch_id',
        'distribution_mode',
        'role_weights',
        'house_retention_pct',
    ];

    protected $casts = [
        'role_weights' => 'array',
        'house_retention_pct' => 'decimal:2',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
