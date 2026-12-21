<?php

namespace App\Services\PublicStore;

use App\Models\Branch;
use App\Models\Company;
use App\Models\DeliveryNeighborhood;
use App\Models\OrderReview;
use App\Models\ProductCategory;
use Illuminate\Support\Facades\Cache;

/**
 * Monta dados e JSON-LD schema.org da página pública SSR da loja (M-Chat-6, onda 4).
 */
class PublicStoreViewModel
{
    private const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /** Chave do cache da vitrine; quem altera cardápio, filial ou avaliação chama forget() para a página não ficar velha. */
    public static function cacheKey(int $companyId): string
    {
        return "public_store:{$companyId}:v1";
    }

    public static function forget(int $companyId): void
    {
        Cache::forget(self::cacheKey($companyId));
    }

    /**
     * Horário de funcionamento por dia da semana (schema.org exige dayOfWeek). Dias com o mesmo horário
     * viram uma só especificação; dia fora de `available_days` ou sem horário não entra.
     *
     * @param  \Illuminate\Support\Collection<int, Branch>  $branches
     * @return list<array<string, mixed>>
     */
    private function openingHours($branches): array
    {
        $specs = [];

        foreach ($branches as $branch) {
            $days = $branch->available_days;
            $groups = [];

            foreach (range(0, 6) as $day) {
                if ($days !== null && ! in_array($day, array_map('intval', (array) $days), true)) {
                    continue;
                }

                $hours = $branch->hoursForDay($day);
                $opens = substr((string) ($hours['opens_at'] ?? ''), 0, 5);
                $closes = substr((string) ($hours['closes_at'] ?? ''), 0, 5);

                if ($opens === '' || $closes === '') {
                    continue;
                }

                $groups["{$opens}|{$closes}"][] = 'https://schema.org/'.self::DAYS[$day];
            }

            foreach ($groups as $range => $weekdays) {
                [$opens, $closes] = explode('|', $range);
                $specs[] = [
                    '@type' => 'OpeningHoursSpecification',
                    'dayOfWeek' => $weekdays,
                    'opens' => $opens,
                    'closes' => $closes,
                ];
            }
        }

        return $specs;
    }

    /** @return array<string, mixed> */
    public function build(Company $company): array
    {
        $ttl = max(30, (int) config('public_store.cache_seconds', 300));

        return Cache::remember(self::cacheKey($company->id), $ttl, function () use ($company) {
            $branches = Branch::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->orderBy('id')
                ->get();

            $branchIds = $branches->pluck('id')->all();

            $neighborhoods = $branchIds !== []
                ? DeliveryNeighborhood::withoutGlobalScopes()
                    ->whereIn('branch_id', $branchIds)
                    ->where('active', true)
                    ->orderBy('name')
                    ->pluck('name')
                    ->unique()
                    ->values()
                    ->all()
                : [];

            $categories = ProductCategory::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('active', true)
                ->orderBy('sort_order')
                ->with(['products' => function ($q) use ($company) {
                    // withoutGlobalScopes() também tira o SoftDeletes: produto excluído não pode aparecer na vitrine.
                    $q->withoutGlobalScopes()
                        ->whereNull('deleted_at')
                        ->where('company_id', $company->id)
                        ->where('active', true)
                        ->where('available_in_delivery', true)
                        ->orderBy('sort_order');
                }])
                ->get()
                ->filter(fn (ProductCategory $cat) => $cat->products->isNotEmpty())
                ->values();

            $reviewStats = OrderReview::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->selectRaw('COUNT(*) as total, AVG(rating) as avg_rating')
                ->first();

            $reviewsCount = (int) ($reviewStats?->total ?? 0);
            $reviewsAvg = $reviewsCount > 0 ? round((float) $reviewStats->avg_rating, 2) : null;

            $canonical = route('public.store', ['company' => $company->slug]);
            $orderUrl = route('chat.company', ['company' => $company->slug]);

            $menuSections = [];
            foreach ($categories as $cat) {
                $items = [];
                foreach ($cat->products as $product) {
                    $items[] = [
                        '@type' => 'MenuItem',
                        'name' => $product->name,
                        'description' => $product->description ?: null,
                        'offers' => [
                            '@type' => 'Offer',
                            'price' => number_format((float) $product->price, 2, '.', ''),
                            'priceCurrency' => 'BRL',
                            'availability' => 'https://schema.org/InStock',
                        ],
                    ];
                }
                $menuSections[] = [
                    '@type' => 'MenuSection',
                    'name' => $cat->name,
                    'hasMenuItem' => $items,
                ];
            }

            $firstBranch = $branches->first();
            $jsonLd = array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'Restaurant',
                'name' => $company->name,
                'description' => $company->tagline ?: "Peça online em {$company->name}",
                'url' => $canonical,
                'telephone' => $firstBranch?->phone ?: null,
                'address' => $firstBranch ? array_filter([
                    '@type' => 'PostalAddress',
                    'streetAddress' => $firstBranch->address,
                    'addressLocality' => $firstBranch->city,
                    'addressRegion' => $firstBranch->state,
                    'addressCountry' => 'BR',
                ]) : null,
                'openingHoursSpecification' => $this->openingHours($branches) ?: null,
                'areaServed' => $neighborhoods ?: null,
                'hasMenu' => [
                    '@type' => 'Menu',
                    'name' => "Cardápio {$company->name}",
                    'hasMenuSection' => $menuSections,
                ],
                'aggregateRating' => $reviewsCount > 0 ? [
                    '@type' => 'AggregateRating',
                    'ratingValue' => $reviewsAvg,
                    'reviewCount' => $reviewsCount,
                ] : null,
            ], fn ($v) => $v !== null);

            return [
                'company' => $company,
                'branches' => $branches,
                'neighborhoods' => $neighborhoods,
                'categories' => $categories,
                'reviewsCount' => $reviewsCount,
                'reviewsAvg' => $reviewsAvg,
                'canonical' => $canonical,
                'orderUrl' => $orderUrl,
                'jsonLd' => $jsonLd,
            ];
        });
    }
}
