<?php

namespace App\Support;

class CompanyFeature
{
    public static function enabled(string $feature, int $companyId): bool
    {
        $ids = config("$feature.company_ids", []);

        return $companyId > 0 && config("$feature.enabled", false) && (! $ids || in_array($companyId, $ids, true));
    }
}
