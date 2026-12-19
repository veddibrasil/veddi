<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Alerta do app do gestor; `(user, alert_key, window)` é único para não repetir o push. */
class ManagerAlert extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'user_id', 'branch_id', 'alert_key', 'window', 'title', 'url', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime'];
}
