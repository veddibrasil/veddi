<?php

namespace App\Services\Crm;

use App\Models\Company;

/** CRM liberado para a empresa: flag da plataforma + allowlist do piloto. */
class CrmAccess
{
    public static function enabledFor(?Company $company): bool
    {
        if (! $company || ! config('crm.enabled')) {
            return false;
        }

        $allowed = array_map('intval', (array) config('crm.company_ids', []));

        return $allowed === [] || in_array((int) $company->id, $allowed, true);
    }
}
