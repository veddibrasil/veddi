<?php

namespace App\Services\Legal;

use App\Models\Company;
use App\Models\LegalAcceptance;

/**
 * Registra, por documento, a versão aceita e a operação em que o aceite aconteceu.
 * A versão vem de config/legal.php no momento do aceite; nunca é atribuída a aceites antigos.
 */
class LegalAcceptanceService
{
    public const CONTEXT_REGISTER = 'register';

    public const CONTEXT_SUBSCRIPTION = 'subscription';

    public const CONTEXT_MODULE = 'module';

    public const CONTEXT_PLAN_MIGRATION = 'plan_migration';

    /**
     * Grava um registro por documento e atualiza companies.terms_* (último aceite contratual).
     */
    public function record(Company $company, ?int $userId, string $context): void
    {
        $now = now();

        foreach ((array) config('legal.documents', []) as $key => $document) {
            LegalAcceptance::create([
                'company_id' => $company->id,
                'user_id' => $userId,
                'document' => $key,
                'kind' => $document['kind'],
                'version' => $document['version'],
                'context' => $context,
                'accepted_at' => $now,
            ]);
        }

        $company->forceFill([
            'terms_accepted_at' => $now,
            'terms_accepted_by_user_id' => $userId,
            'terms_version' => (string) config('legal.bundle_version'),
        ])->save();
    }
}
