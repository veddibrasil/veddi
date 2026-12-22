<?php

namespace App\Services\Catalog;

use App\Jobs\ImportMenuPhoto;
use App\Models\Company;
use App\Models\Food99Integration;
use App\Models\KeetaIntegration;

final class MenuImportReview
{
    public static function availability(Company $company): array
    {
        $channels = ['delivery' => 'Delivery'];
        if ($company->pdv_module_enabled) {
            $channels['pdv'] = 'PDV / Mesas';
        }
        if ($company->canUseKiosk()) {
            $channels['totem'] = 'Totem';
        }
        if ($company->canUseIfoodIntegration()) {
            $channels['ifood'] = 'iFood';
            if (config('food99.enabled') && Food99Integration::withoutGlobalScopes()->where('company_id', $company->id)->whereNotNull('shop_id')->exists()) {
                $channels['99food'] = '99Food';
            }
            if (config('keeta.enabled') && KeetaIntegration::withoutGlobalScopes()->where('company_id', $company->id)->whereNotNull('keeta_merchant_id')->exists()) {
                $channels['keeta'] = 'Keeta';
            }
        }

        return $channels;
    }

    public static function priceChannels(Company $company, array $availability): array
    {
        $user = auth()->user();
        if (! ProductPriceResolver::enabledForCompany($company) || ! $user ||
            (! $user->isSuperAdmin() && ! $user->hasPermission('products.update', $company))) {
            return [];
        }

        $labels = [];
        foreach (ProductPriceResolver::CHANNELS as $key) {
            if (isset($availability[$key]) || in_array($key, ['chat', 'whatsapp'], true)) {
                $labels[$key] = ProductPriceResolver::channelLabel($key);
            }
        }

        return $labels;
    }

    public static function clean(mixed $value, int $length): string
    {
        return is_scalar($value) ? mb_substr(trim(strip_tags((string) $value)), 0, $length) : '';
    }

    public static function amount(mixed $value): ?float
    {
        if (is_float($value) || is_int($value)) {
            return is_finite($value) ? round($value, 2) : null;
        }
        $number = preg_replace('/^R\$[\s\x{00a0}]*/iu', '', self::clean($value, 80));
        if (preg_match('/^\d{1,3}(?:\.\d{3})+,\d{1,2}$/D', $number)) {
            $number = str_replace('.', '', $number);
        }
        if (! preg_match('/^-?\d+(?:[.,]\d{1,2})?$/D', $number)) {
            return null;
        }

        return (float) str_replace(',', '.', $number);
    }

    /** Explica o preço sem transformar uma cobrança por unidade em preço fixo. */
    public static function comboPricing(array $row): ?array
    {
        $groups = $row['option_groups'] ?? [];
        if (! $groups || ! empty($row['is_variant'])) {
            return null;
        }
        $price = self::amount($row['price'] ?? null);
        $group = $groups[0] ?? [];
        $min = (int) ($group['min'] ?? 0);
        $max = (int) ($group['max'] ?? 0);
        $money = static fn (float $amount) => 'R$ '.number_format($amount, 2, ',', '.');
        if ($price > 0) {
            $fixed = collect($groups)->filter(fn ($g) => (int) $g['min'] > 0 && (int) $g['min'] === (int) $g['max']);
            if ($fixed->sum(fn ($g) => (int) $g['min']) <= 1
                || ! preg_match('/\b(?:combo|kit|'.$min.')\b/iu', $row['name'] ?? '')) {
                return null;
            }
            $note = 'Total do combo de '.$money($price).', antes de acréscimos.';
            if (count($groups) === 1 && preg_match('/\b'.$min.'\b/u', $row['name']) && (int) round($price * 100) % $min === 0) {
                $note = $min.' × '.$money($price / $min).' = '.$money($price).' antes de acréscimos.';
            }

            return ['variable' => false, 'note' => $note];
        }
        if (count($groups) !== 1 || $min < 1 || $max < $min) {
            return null;
        }
        $prices = collect($group['options'] ?? [])->filter(fn ($o) => ! empty($o['active']))
            ->map(fn ($o) => self::amount($o['price'] ?? null));
        if ($prices->isEmpty() || $prices->contains(fn ($p) => $p === null || $p <= 0)) {
            return null;
        }
        $range = $money($prices->min());
        if ($prices->max() > $prices->min()) {
            $range .= ' a '.$money($prices->max());
        }
        $qty = $min === $max ? (string) $min : "$min a $max";

        return ['variable' => true, 'note' => "$range por unidade · $qty escolhas. O total depende das opções. Não some o preço unitário ao preço base."];
    }

    public static function product(array $raw): array
    {
        $groups = [];
        foreach ((array) ($raw['option_groups'] ?? $raw['options'] ?? []) as $group) {
            if (! is_array($group)) {
                continue;
            }
            $options = [];
            foreach ((array) ($group['options'] ?? $group['items'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $options[] = [
                    'name' => self::clean($item['name'] ?? '', 150),
                    'description' => self::clean($item['description'] ?? '', 2000),
                    'active' => filter_var($item['active'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'price' => self::amount($item['price'] ?? $item['additional_price'] ?? 0),
                ];
            }
            $groups[] = [
                'name' => self::clean($group['name'] ?? '', 150),
                'min' => self::clean($group['min'] ?? $group['min_qty'] ?? (empty($group['required']) ? 0 : 1), 8),
                'max' => self::clean($group['max'] ?? $group['total_qty'] ?? 1, 8),
                'options' => $options,
            ];
        }
        $prices = [];
        foreach (ProductPriceResolver::CHANNELS as $channel) {
            if (isset($raw['channel_prices'][$channel])) {
                $prices[$channel] = self::amount($raw['channel_prices'][$channel]);
            }
        }

        return [
            'name' => self::clean($raw['name'] ?? '', 150),
            'description' => self::clean($raw['description'] ?? '', 5000),
            'barcode' => self::clean($raw['barcode'] ?? '', 60),
            'prep_time_minutes' => self::clean($raw['prep_time_minutes'] ?? '', 8),
            'active' => filter_var($raw['active'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'is_variant' => filter_var($raw['is_variant'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'price' => self::amount($raw['price'] ?? null),
            'promo_type' => ($raw['promo_type'] ?? '') === 'percentage' ? 'percentage' : 'fixed',
            'promo_price' => self::amount($raw['promo_price'] ?? null),
            'channel_prices' => $prices,
            'option_groups' => $groups,
            'photo_url' => is_string($raw['photo_url'] ?? null) && ImportMenuPhoto::allowed($raw['photo_url']) ? $raw['photo_url'] : null,
            'missing_groups' => ! empty($raw['missing_groups']),
            'selected' => (bool) ($raw['selected'] ?? true),
        ];
    }
}
