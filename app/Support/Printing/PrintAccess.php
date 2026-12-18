<?php

namespace App\Support\Printing;

use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\User;

final class PrintAccess
{
    /** @return list<string> */
    public static function stations(User $user, Company $company): array
    {
        if ($user->isSuperAdmin()) {
            return BranchPrinter::STATIONS;
        }

        if (! $user->hasPermission('orders.view', $company) && ! $user->hasPermission('pdv.operate', $company)) {
            return [];
        }

        $role = $user->roleForCompany($company);

        return match ($role) {
            'cozinha', 'bar' => [$role],
            'entrega', 'garcom' => [],
            default => BranchPrinter::STATIONS,
        };
    }
}
