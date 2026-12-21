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
    /** @return array<string, mixed> */
    public function build(Company $company): array
    {
        $ttl = max(30, (int) config('public_store.cache_seconds', 300));

        return Cache::remember("public_store:{$company->id}:v1", $ttl, function () use ($company) {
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
                    $q->withoutGlobalScopes()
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
                'openingHoursSpecification' => $branches->map(fn (Branch $b) => [
                    '@type' => 'OpeningHoursSpecification',
                    'opens' => substr((string) ($b->opens_at ?? '08:00'), 0, 5),
                    'closes' => substr((string) ($b->closes_at ?? '22:00'), 0, 5),
                ])->values()->all(),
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
