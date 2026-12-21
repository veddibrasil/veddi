<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyModuleTrial extends Model
{
    use BelongsToCompany;

    public const OUTCOME_ACTIVE = 'active';

    public const OUTCOME_CONVERTED = 'converted';

    public const OUTCOME_CANCELLED = 'cancelled';

    public const OUTCOME_EXPIRED = 'expired';

    protected $fillable = [
        'company_id',
        'branch_id',
        'module',
        'started_at',
        'ends_at',
        'outcome',
        'converted_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ends_at' => 'datetime',
        'converted_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
