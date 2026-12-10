<?php

namespace App\Services\ExternalApi;

use App\Models\ApiCredential;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Chave da API de pedidos: uma ativa por filial. Token de 256 bits mostrado uma vez; no banco
 * só o sha256. Nunca logar token, hash nem segredo do webhook: só ids.
 */
class ApiCredentialService
{
    /**
     * Gera chave da filial, revogando a anterior (rotação). Mantém URL e segredo do webhook.
     *
     * @return array{credential: ApiCredential, token: string}
     */
    public function issue(Company $company, ?User $by = null, string $name = 'WhatsApp', ?Branch $branch = null): array
    {
        return DB::transaction(function () use ($company, $by, $name, $branch) {
            $previous = $this->activeFor($company, branch: $branch, lock: true);
            $this->revokeFor($company, $branch);

            $plain = $this->newToken();

            $credential = new ApiCredential([
                'company_id' => $company->id,
                'branch_id' => $branch?->id,
                'name' => $name,
                'key_prefix' => substr($plain, 0, 12),
                'webhook_url' => $previous?->webhook_url,
                'active' => true,
                'created_by' => $by?->id,
            ]);
            $credential->token_hash = self::hash($plain);
            $credential->webhook_secret = $previous?->webhook_secret;
            $credential->save();

            return ['credential' => $credential, 'token' => $plain];
        });
    }

    public function revokeFor(Company $company, ?Branch $branch = null): int
    {
        return ApiCredential::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->when($branch, fn ($q) => $q->where('branch_id', $branch->id), fn ($q) => $q->whereNull('branch_id'))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'active' => false]);
    }

    /** @deprecated use revokeFor */
    public function revokeAll(Company $company): int
    {
        return ApiCredential::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'active' => false]);
    }

    public function activeFor(Company $company, ?Branch $branch = null, bool $lock = false): ?ApiCredential
    {
        return ApiCredential::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->when($branch, fn ($q) => $q->where('branch_id', $branch->id), fn ($q) => $q->whereNull('branch_id'))
            ->whereNull('revoked_at')
            ->where('active', true)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->latest('id')
            ->first();
    }

    /** Todas as credenciais ativas da empresa, uma por filial (ou sem filial). */
    public function allActiveFor(Company $company): \Illuminate\Database\Eloquent\Collection
    {
        return ApiCredential::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('revoked_at')
            ->where('active', true)
            ->with('branch')
            ->latest('id')
            ->get();
    }

    public function findUsable(string $plain): ?ApiCredential
    {
        $prefix = preg_quote((string) config('external_api.token_prefix', 'vdk_'), '/');
        if (! preg_match('/^'.$prefix.'[0-9a-f]{64}$/', $plain)) {
            return null;
        }

        $credential = ApiCredential::withoutGlobalScopes()
            ->with('branch')
            ->where('token_hash', self::hash($plain))
            ->first();

        return $credential?->isUsable() ? $credential : null;
    }

    /**
     * Grava a URL do webhook. Sem segredo ainda, gera um e devolve (mostrado uma vez).
     */
    public function updateWebhookUrl(ApiCredential $credential, ?string $url): ?string
    {
        $credential->webhook_url = filled($url) ? trim((string) $url) : null;
        $secret = null;

        if ($credential->webhook_url !== null && blank($credential->webhook_secret)) {
            $secret = $this->newWebhookSecret();
            $credential->webhook_secret = $secret;
        }

        $credential->save();

        return $secret;
    }

    public function rotateWebhookSecret(ApiCredential $credential): string
    {
        $secret = $this->newWebhookSecret();
        $credential->webhook_secret = $secret;
        $credential->save();

        return $secret;
    }

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    private function newToken(): string
    {
        return config('external_api.token_prefix', 'vdk_').bin2hex(random_bytes(32));
    }

    private function newWebhookSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(24));
    }
}
