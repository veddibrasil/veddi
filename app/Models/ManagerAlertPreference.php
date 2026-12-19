<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class ManagerAlertPreference extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'user_id', 'branch_id', 'order_waiting_minutes', 'cash_discrepancy_cents',
        'critical_stock_enabled', 'fiscal_rejected_enabled', 'sales_drop_pct', 'quiet_hours_start', 'quiet_hours_end',
    ];

    protected $attributes = [
        'order_waiting_minutes' => 5,
        'cash_discrepancy_cents' => 1000,
        'critical_stock_enabled' => true,
        'fiscal_rejected_enabled' => true,
        'sales_drop_pct' => 30,
    ];

    protected $casts = [
        'order_waiting_minutes' => 'integer',
        'cash_discrepancy_cents' => 'integer',
        'critical_stock_enabled' => 'boolean',
        'fiscal_rejected_enabled' => 'boolean',
        'sales_drop_pct' => 'integer',
    ];
}
