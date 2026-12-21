<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankOpenFinanceConnection extends Model
{
    use BelongsToCompany;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_LOGIN_ERROR = 'login_error';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'company_id',
        'finance_account_id',
        'provider',
        'external_item_id',
        'external_account_id',
        'consent_expires_at',
        'expiry_notified_at',
        'last_synced_at',
        'status',
        'last_error',
    ];

    protected $casts = [
        'consent_expires_at' => 'datetime',
        'expiry_notified_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'finance_account_id');
    }
}
