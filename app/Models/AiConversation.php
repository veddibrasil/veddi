<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Histórico da Veddi IA por usuário (90 dias, expurgo no `ai:send-daily-digest`). */
class AiConversation extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'user_id'];

    public function messages(): HasMany
    {
        return $this->hasMany(AiMessage::class);
    }
}
