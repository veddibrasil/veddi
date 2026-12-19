<?php

namespace App\Livewire\Admin\Crm\Concerns;

use App\Models\Company;
use App\Services\Crm\CrmAccess;

/** Permissão (403) antes do recurso liberado para a empresa (404), em toda ação das telas do CRM. */
trait AuthorizesCrm
{
    protected function crmCompany(string $permission): Company
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        abort_unless($company && $user && ($user->isSuperAdmin() || $user->hasPermission($permission, $company)), 403);
        abort_unless(CrmAccess::enabledFor($company), 404);

        return $company;
    }

    protected function canCrm(string $permission, Company $company): bool
    {
        $user = auth()->user();

        return $user && ($user->isSuperAdmin() || $user->hasPermission($permission, $company));
    }
}
