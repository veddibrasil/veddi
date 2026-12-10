<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Chave da API de pedidos (sistema externo de WhatsApp) de uma filial. Só o sha256 do token
 * fica aqui; token, hash e segredo do webhook nunca vão para log nem para a tela depois de gerados.
 */
class ApiCredential extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'token_hash', 'webhook_secret'];

    protected $hidden = ['token_hash', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'webhook_secret' => 'encrypted',
            'active' => 'boolean',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function isUsable(): bool
    {
        return $this->active && $this->revoked_at === null;
    }

    public function hasWebhook(): bool
    {
        return filled($this->webhook_url) && filled($this->webhook_secret);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(ApiWebhookDelivery::class)->withoutGlobalScopes();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
