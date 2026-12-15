<?php

namespace App\Services\Finance;

use App\Models\Branch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use Illuminate\Support\Facades\DB;

/**
 * Deixa a empresa pronta para o financeiro: plano de contas padrão e contas de sistema (Vindi,
 * caixa de cada filial, marketplaces). Idempotente: pode rodar a cada ativação, job ou request.
 * Consultas fora do tenant usam company_id explícito.
 */
class FinanceSetupService
{
    /** @var array<int, bool> empresas já conferidas neste processo */
    private array $ready = [];

    public function ensure(Company $company): void
    {
        if (isset($this->ready[$company->id])) {
            return;
        }

        DB::transaction(function () use ($company) {
            $this->seedCategories($company);
            $this->seedSystemAccounts($company);
        });

        $this->ready[$company->id] = true;
    }

    public function flush(): void
    {
        $this->ready = [];
    }

    public function seedCategories(Company $company): void
    {
        $existing = FinanceCategory::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNotNull('system_key')
            ->pluck('id', 'system_key');

        $sort = 0;

        foreach (DefaultChartOfAccounts::tree() as $group) {
            $parentId = $existing[$group['key']] ?? FinanceCategory::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'name' => $group['name'],
                'direction' => $group['direction'],
                'dre_group' => $group['group'],
                'system_key' => $group['key'],
                'is_system' => true,
                'sort' => $sort,
            ])->id;
            $sort += 10;

            foreach ($group['children'] ?? [] as $child) {
                if (isset($existing[$child['key']])) {
                    continue;
                }

                FinanceCategory::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'parent_id' => $parentId,
                    'name' => $child['name'],
                    'direction' => $group['direction'],
                    'dre_group' => $group['group'],
                    'system_key' => $child['key'],
                    'is_system' => true,
                    'sort' => $sort++,
                ]);
            }
        }
    }

    public function seedSystemAccounts(Company $company): void
    {
        $this->systemAccount($company, 'vindi', ['type' => 'vindi', 'name' => 'Vindi (Pix e cartão online)', 'provider' => 'vindi']);

        $branches = Branch::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('id')->get(['id', 'name']);

        foreach ($branches as $branch) {
            $this->cashAccount($company, $branch->id, $branch->name);
        }
    }

    /** Caixa físico da filial (dinheiro do PDV). */
    public function cashAccount(Company $company, int $branchId, ?string $branchName = null): FinanceAccount
    {
        $branchName ??= Branch::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($branchId)->value('name');

        return $this->systemAccount($company, "cash:{$branchId}", [
            'type' => 'cash',
            'name' => 'Caixa '.($branchName ?: "filial {$branchId}"),
            'branch_id' => $branchId,
        ]);
    }

    /** Cofre da filial: destino padrão da sangria. */
    public function safeAccount(Company $company, int $branchId): FinanceAccount
    {
        $branchName = Branch::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($branchId)->value('name');

        return $this->systemAccount($company, "safe:{$branchId}", [
            'type' => 'cash',
            'name' => 'Cofre '.($branchName ?: "filial {$branchId}"),
            'branch_id' => $branchId,
        ]);
    }

    /** Conta do marketplace (iFood, 99Food, Keeta): o repasse cai aqui antes do banco. */
    public function marketplaceAccount(Company $company, string $provider): FinanceAccount
    {
        $names = ['ifood' => 'iFood', '99food' => '99Food', 'keeta' => 'Keeta'];

        return $this->systemAccount($company, "marketplace:{$provider}", [
            'type' => 'marketplace',
            'name' => $names[$provider] ?? ucfirst($provider),
            'provider' => $provider,
        ]);
    }

    /** Conta da adquirente (Stone, Cielo...). Sem adquirente conhecida: "Maquininha". */
    public function acquirerAccount(Company $company, ?string $provider): FinanceAccount
    {
        $provider = $provider ? rtrim(substr(strtolower(trim($provider)), 0, 40), '-') : 'maquininha';
        $provider = $provider !== '' ? $provider : 'maquininha';
        $name = $provider === 'maquininha' ? 'Maquininha' : 'Maquininha '.ucfirst($provider);

        return $this->systemAccount($company, "acquirer:{$provider}", [
            'type' => 'acquirer',
            'name' => $name,
            'provider' => $provider,
        ]);
    }

    public function systemAccount(Company $company, string $key, array $attributes): FinanceAccount
    {
        $account = FinanceAccount::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('system_key', $key)
            ->first();

        if ($account) {
            return $account;
        }

        return FinanceAccount::withoutGlobalScopes()->create($attributes + [
            'company_id' => $company->id,
            'system_key' => $key,
            'opening_balance' => 0,
            'active' => true,
        ]);
    }

    public function category(int $companyId, string $systemKey): ?FinanceCategory
    {
        return FinanceCategory::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('system_key', $systemKey)
            ->first();
    }

    public function categoryId(int $companyId, string $systemKey): ?int
    {
        return $this->category($companyId, $systemKey)?->id;
    }
}
