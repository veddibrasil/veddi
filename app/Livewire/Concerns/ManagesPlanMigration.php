<?php

namespace App\Livewire\Concerns;

use App\Models\Branch;
use App\Models\Company;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\SubscriptionBillingService;
use App\Support\Modules\ModuleAccess;
use Livewire\Attributes\Locked;

// Grade filial × módulo da migração do plano antigo, usada pelo super admin e pela Assinatura.
// A tela só escolhe estados: preço, dependências e caminho no Asaas saem do servidor.
trait ManagesPlanMigration
{
    /** @var array<int|string, array<string, string>> filial => módulo => off|paid|complimentary */
    public array $migrationGrid = [];

    /** @var array{path: string, blocked_reason: ?string, current_amount: float, next_due_date: ?string}|null */
    #[Locked]
    public ?array $migrationTerms = null;

    /** Consulta o Asaas uma vez ao abrir; os recálculos da grade são só locais. */
    private function loadPlanMigration(Company $company, bool $allowComplimentary): void
    {
        $billing = app(SubscriptionBillingService::class);
        $terms = $billing->migrationTerms($company);

        $this->migrationTerms = [...$terms, 'next_due_date' => $terms['next_due_date']?->format('d/m/Y')];

        $grid = $billing->migrationPrice($company, $company->plan_migration_selection ?? [], true)['grid'];

        if (! $allowComplimentary) {
            $grid = array_map(fn (array $states) => array_map(fn (string $state) => $state === 'off' ? 'off' : 'paid', $states), $grid);
        }

        $this->migrationGrid = $grid;
    }

    /**
     * Escolha que vai para o serviço. O cliente só mantém ou remove; a cortesia que a plataforma
     * deixou salva na grade continua valendo para o que ele mantiver.
     *
     * @return array<int|string, array<string, string>>
     */
    private function migrationChoice(Company $company, bool $allowComplimentary): array
    {
        if ($allowComplimentary) {
            return $this->migrationGrid;
        }

        $saved = $company->plan_migration_selection ?? [];
        $choice = [];

        foreach ($this->migrationGrid as $branchId => $states) {
            foreach (is_array($states) ? $states : [] as $module => $state) {
                $choice[$branchId][$module] = match (true) {
                    $state === 'off' => 'off',
                    ($saved[$branchId][$module] ?? null) === 'complimentary' => 'complimentary',
                    default => 'paid',
                };
            }
        }

        return $choice;
    }

    /**
     * Linhas, resumo e total para a grade na tela.
     *
     * @return array{columns: array<string, array{label: string, price: float}>, branches: list<array{id: int, name: string, cells: array<string, ?array{state: string, complimentary: bool}>}>, lines: list<array{label: string, quantity: int, unit: float, total: float}>, total: float, error: ?string}
     */
    private function planMigrationView(Company $company, bool $allowComplimentary): array
    {
        $price = app(SubscriptionBillingService::class)
            ->migrationPrice($company, $this->migrationChoice($company, $allowComplimentary), true);

        $access = app(ModuleAccess::class);
        $access->flush();

        $branches = $access->activeBranches($company)->map(function (Branch $branch) use ($access, $price) {
            $contracted = $access->modulesOf($branch->id);
            $states = $price['grid'][$branch->id] ?? [];
            $combo = ModuleAccess::stockIncluded($contracted)
                && ($states['pdv'] ?? 'off') !== 'off'
                && ($states['fiscal'] ?? 'off') !== 'off';
            $cells = [];

            foreach (array_keys(AddonModulePricing::MODULES) as $module) {
                if (! array_key_exists($module, $contracted)) {
                    $cells[$module] = null;

                    continue;
                }

                $state = $states[$module];

                $cells[$module] = [
                    'state' => match (true) {
                        $module === 'waiter' && ($states['pdv'] ?? 'off') === 'off' => 'follows_pdv',
                        $module === 'stock' && $combo && $state !== 'off' => 'included',
                        // Estoque do combo que se desfez: sai junto, sem escolha.
                        $module === 'stock' && ModuleAccess::stockIncluded($contracted) && ! $combo && $state === 'off' => 'follows_combo',
                        default => $state,
                    },
                    'complimentary' => (bool) $contracted[$module],
                ];
            }

            return ['id' => $branch->id, 'name' => $branch->name, 'cells' => $cells];
        })->values()->all();

        $columns = [];

        foreach (AddonModulePricing::MODULES as $module => $info) {
            if ($module === 'stock' && ! $company->canUseSupplyStock()
                && ! collect($branches)->contains(fn (array $branch) => $branch['cells'][$module] !== null)) {
                continue;
            }

            $columns[$module] = ['label' => $info['label'], 'price' => AddonModulePricing::price($module)];
        }

        return [
            'columns' => $columns,
            'branches' => $branches,
            'lines' => $price['lines'],
            'total' => $price['total'],
            'error' => $price['error'],
        ];
    }
}
