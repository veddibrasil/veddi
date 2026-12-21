<?php

namespace App\Services\Crm;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Público das campanhas do CRM. Sempre dentro de UMA empresa (company_id obrigatório) e só com
 * consentimento: e-mail preenchido, opt-in de e-mail marketing da empresa, sem opt-out e fora da
 * lista de descadastro da própria empresa. Nunca usa o AudienceResolver da plataforma (B2B).
 *
 * Filtro: segments (lista de segmentos RFM), min_orders, inactive_days (último pedido há mais de
 * N dias), active_days (último pedido nos últimos N dias).
 */
class CustomerAudienceResolver
{
    /** @param  array<string, mixed>  $filter */
    public function query(int $companyId, array $filter): Builder
    {
        $query = Customer::withoutGlobalScopes()
            ->where('customers.company_id', $companyId)
            ->where('customers.phone', '!=', 'pdv-guest')
            ->whereNotNull('customers.email')
            ->where('customers.email', '!=', '')
            ->whereNotNull('customers.email_marketing_opt_in_at')
            ->whereNull('customers.email_marketing_opt_out_at')
            ->whereNotExists(function ($sub) use ($companyId) {
                $sub->select(DB::raw(1))
                    ->from('customer_email_suppressions as ces')
                    ->where('ces.company_id', $companyId)
                    ->whereRaw('ces.email = LOWER(TRIM(customers.email))');
            });

        CustomerProfileService::excludeMarketplaceOnly($query, $companyId);

        $segments = array_values(array_intersect(
            array_map('strval', (array) ($filter['segments'] ?? [])),
            array_keys(CustomerProfileService::SEGMENTS),
        ));

        if ($segments !== []) {
            $query->whereIn('customers.rfm_segment', $segments);
        }

        if (($minOrders = (int) ($filter['min_orders'] ?? 0)) > 0) {
            $query->where('customers.orders_count_cached', '>=', $minOrders);
        }

        if (($inactive = (int) ($filter['inactive_days'] ?? 0)) > 0) {
            $query->where('customers.last_order_at', '<', now()->subDays($inactive));
        }

        if (($active = (int) ($filter['active_days'] ?? 0)) > 0) {
            $query->where('customers.last_order_at', '>=', now()->subDays($active));
        }

        return $query;
    }

    /** @param  array<string, mixed>  $filter */
    public function count(int $companyId, array $filter): int
    {
        return $this->query($companyId, $filter)->count();
    }

    /** Conferência de última hora, antes de cada envio (opt-out ou descadastro no meio do disparo). */
    public function stillEligible(Customer $customer): bool
    {
        return $customer->canReceiveEmailMarketing()
            && $customer->phone !== 'pdv-guest'
            && ! DB::table('customer_email_suppressions')
                ->where('company_id', $customer->company_id)
                ->where('email', mb_strtolower(trim((string) $customer->email)))
                ->exists();
    }
}
