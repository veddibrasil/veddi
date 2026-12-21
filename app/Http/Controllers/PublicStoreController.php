<?php

namespace App\Http\Controllers;

use App\Models\BranchReservationSetting;
use App\Models\Company;
use App\Services\PublicStore\PublicStoreViewModel;
use App\Support\CompanyFeature;
use Illuminate\Http\Response;
use Illuminate\View\View;

class PublicStoreController extends Controller
{
    public function show(string $company, PublicStoreViewModel $viewModel): View
    {
        $resolved = Company::query()
            ->where('slug', $company)
            ->where('active', true)
            ->where('status', 'ACTIVE')
            ->where('public_store_enabled', true)
            ->first();

        abort_unless($resolved && CompanyFeature::enabled('public_store', $resolved->id), 404);

        // Fora do cache da vitrine: ligar/desligar reservas na filial reflete na hora.
        $reservationsOpen = CompanyFeature::enabled('reservations', $resolved->id)
            && BranchReservationSetting::withoutGlobalScopes()
                ->where('company_id', $resolved->id)
                ->where(fn ($q) => $q->where('reservations_enabled', true)->orWhere('waitlist_enabled', true))
                ->exists();

        return view('store.show', $viewModel->build($resolved) + [
            'reservationsUrl' => $reservationsOpen ? route('public.reservations', ['company' => $resolved->slug]) : null,
        ]);
    }

    public function sitemap(): Response
    {
        abort_unless(config('public_store.enabled', true), 404);

        $companies = Company::query()
            ->where('active', true)
            ->where('status', 'ACTIVE')
            ->where('public_store_enabled', true)
            ->orderBy('id')
            ->get(['id', 'slug', 'updated_at'])
            ->filter(fn (Company $c) => CompanyFeature::enabled('public_store', $c->id));

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];

        foreach ($companies as $company) {
            $loc = htmlspecialchars(route('public.store', ['company' => $company->slug]), ENT_XML1);
            $lastmod = ($company->updated_at ?? now())->toAtomString();
            $lines[] = "  <url><loc>{$loc}</loc><lastmod>{$lastmod}</lastmod></url>";
        }

        $lines[] = '</urlset>';

        return response(implode("\n", $lines), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
