<?php

namespace App\Services\Company;

use App\Models\Company;
use App\Models\Order;
use App\Models\PdvCashSession;
use App\Models\Product;
use App\Models\Scopes\CompanyScope;
use App\Services\Order\MenuCache;
use Illuminate\Support\Facades\Log;

/** Libera o cardápio no terminal quando uma empresa ativa o PDV pela primeira vez. */
class PdvCatalogActivation
{
    public function handle(Company $company): int
    {
        // Quem já usou o PDV escolheu o que fica fora dele: reativar o módulo não desfaz a escolha.
        if ($this->usedPdvBefore($company)) {
            return 0;
        }

        $enabled = Product::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->where('available_in_pdv', false)
            ->update(['available_in_pdv' => true]);

        if ($enabled > 0) {
            app(MenuCache::class)->forgetCompany($company->id);

            Log::channel('orders')->info('Produtos liberados no PDV na ativação do módulo', [
                'company_id' => $company->id,
                'products' => $enabled,
            ]);
        }

        return $enabled;
    }

    private function usedPdvBefore(Company $company): bool
    {
        return PdvCashSession::withoutGlobalScope(CompanyScope::class)->where('company_id', $company->id)->exists()
            || Order::withoutGlobalScope(CompanyScope::class)->where('company_id', $company->id)->where('order_type', 'pdv')->exists();
    }
}
