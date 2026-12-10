<?php

namespace App\Services\ExternalApi;

use App\Exceptions\ExternalApiException;
use App\Models\ApiCredential;
use App\Models\Branch;
use App\Models\Company;

/**
 * Tenant da chamada da API/MCP: empresa, chave e filial fixadas pelo AuthenticateApiCredential.
 * Chave por filial: `current.branch` já está fixo; calls que passam {branch} na URL validam que
 * o id bate com o da credencial. Consultas fora de request usam withoutGlobalScopes() explícito.
 */
class ApiContext
{
    public function company(): Company
    {
        abort_unless(app()->bound('current.company') && app()->bound('current.api_credential'), 401);

        return app('current.company');
    }

    public function credential(): ApiCredential
    {
        abort_unless(app()->bound('current.api_credential'), 401);

        return app('current.api_credential');
    }

    /**
     * Retorna a filial da credencial. Se $branchId for passado, valida que bate.
     * Chave sem filial (legado por-empresa): busca pelo id normalmente.
     */
    public function branch(int|string|null $branchId = null): Branch
    {
        // Chave por filial — current.branch já está fixo pelo middleware.
        if (app()->bound('current.branch')) {
            $fixed = app('current.branch');

            if ($branchId !== null && (int) $branchId !== $fixed->id) {
                throw new ExternalApiException('branch_not_found', 'Filial não encontrada.', 404);
            }

            return $fixed;
        }

        // Chave legado por-empresa: resolve pelo id passado.
        $branch = is_numeric($branchId)
            ? Branch::withoutGlobalScopes()
                ->where('company_id', $this->company()->id)
                ->where('active', true)
                ->with(['pauses', 'deliverySetting'])
                ->find((int) $branchId)
            : null;

        if (! $branch) {
            throw new ExternalApiException('branch_not_found', 'Filial não encontrada.', 404);
        }

        return $branch;
    }

    public function optionalBranch(int|string|null $branchId): ?Branch
    {
        if (app()->bound('current.branch')) {
            return $this->branch($branchId);
        }

        return filled($branchId) ? $this->branch($branchId) : null;
    }
}
