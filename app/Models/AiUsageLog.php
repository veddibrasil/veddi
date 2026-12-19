<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Uso e custo da Veddi IA: base da franquia mensal e da auditoria. Nunca guarda a pergunta. */
class AiUsageLog extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'user_id', 'feature', 'digest_date', 'model', 'input_tokens', 'output_tokens',
        'cost_usd_micros', 'tools_called', 'latency_ms',
    ];

    protected $casts = [
        'digest_date' => 'date',
        'tools_called' => 'array',
    ];
}
