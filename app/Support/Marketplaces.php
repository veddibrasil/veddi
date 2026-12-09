<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Support\Arr;

/** Nomes dos marketplaces ligados neste ambiente, para os textos não prometerem o que está desligado. */
class Marketplaces
{
    /** @return array<int, string> */
    public static function names(?Company $company = null): array
    {
        $enabled = fn (string $key) => config("{$key}.enabled")
            && (config("{$key}.company_ids", []) === [] || ($company && in_array($company->id, config("{$key}.company_ids"), true)));

        return array_values(array_filter([
            'iFood',
            $enabled('food99') ? '99Food' : null,
            $enabled('keeta') ? 'Keeta' : null,
        ]));
    }

    public static function label(?Company $company = null): string
    {
        return Arr::join(self::names($company), ', ', ' e ');
    }
}
