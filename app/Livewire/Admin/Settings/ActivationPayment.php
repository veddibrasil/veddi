<?php

namespace App\Livewire\Admin\Settings;

use App\Enums\Plan;
use App\Livewire\Concerns\PaysActivationByCard;
use App\Models\Branch;
use App\Models\Company;
use App\Services\Company\ActivationPaymentService;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\BranchModuleService;
use App\Services\Company\SetupProgress;
use App\Support\Modules\ModuleAccess;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Ativação inicial da conta (fim do teste, conta cancelada que volta, cadastro antigo sem pagar).
 * Permite adicionar filiais extras (uma de cada vez) e selecionar vários módulos/maquininhas por
 * filial; com `activation_billing_delay_days > 0` (padrão 7 dias), valida o cartão agora, libera
 * imediatamente e agenda a 1ª cobrança para D+7.
 */
class ActivationPayment extends Component
{
    use PaysActivationByCard;

    /** @var array<int|string, array<string, bool>> filial_id ou chave new_N => [modulo => bool] */
    public array $moduleGrid = [];

    /** @var array<int|string, int> filial_id ou chave new_N => quantidade de maquininhas */
    public array $terminalCounts = [];

    /** @var list<array{key: string, name: string, phone: string}> filiais novas adicionadas na ativação */
    public array $plannedBranches = [];

    #[Locked]
    public int $plannedBranchSeq = 0;

    public bool $addingBranch = false;

    public string $newBranchName = '';

    public string $newBranchPhone = '';

    public bool $newBranchCopyModules = true;

    public function mount(): void
    {
        $company = $this->activationCompany();
        $document = (string) $company?->owner_cpf_cnpj;
        $this->cardCpfCnpj = preg_replace(['/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/'], ['$1.$2.$3-$4', '$1.$2.$3/$4-$5'], $document);

        if ($company) {
            $this->loadModuleGrid($company);
        }
    }

    public function updatedModuleGrid(): void
    {
        foreach ($this->moduleGrid as $branchKey => $modules) {
            if (! ($modules['pdv'] ?? false)) {
                $this->moduleGrid[$branchKey]['waiter'] = false;
                $this->terminalCounts[$branchKey] = 0;
            }
        }
    }

    public function openAddBranch(): void
    {
        $this->resetValidation(['newBranchName', 'newBranchPhone']);
        $this->newBranchName = '';
        $this->newBranchPhone = '';
        $this->newBranchCopyModules = $this->primaryBranchHasAnyModuleSelected();
        $this->addingBranch = true;
    }

    public function cancelAddBranch(): void
    {
        $this->resetValidation(['newBranchName', 'newBranchPhone']);
        $this->newBranchName = '';
        $this->newBranchPhone = '';
        $this->addingBranch = false;
    }

    public function addPlannedBranch(): void
    {
        $company = $this->activationCompany();
        if (! $company) {
            return;
        }

        $maxNew = ActivationPaymentService::maxAdditionalBranchesOnActivation($company);
        if (count($this->plannedBranches) >= $maxNew) {
            $this->addError('newBranchName', $maxNew === 0
                ? 'Seu plano atual não permite adicionar mais filiais nesta tela.'
                : "É possível adicionar até {$maxNew} filiais extras na ativação.");

            return;
        }

        $this->validate([
            'newBranchName' => ['required', 'string', 'max:100'],
            'newBranchPhone' => ['nullable', 'regex:/^\(?\d{2}\)?[\s\-]?\d{4,5}[\-]?\d{4}$/'],
        ], [
            'newBranchName.required' => 'Informe o nome da nova filial.',
            'newBranchName.max' => 'O nome pode ter no máximo 100 caracteres.',
            'newBranchPhone.regex' => 'Telefone inválido. Use o formato (XX) XXXXX-XXXX.',
        ]);

        $key = 'new_'.(++$this->plannedBranchSeq);
        $this->plannedBranches[] = [
            'key' => $key,
            'name' => trim($this->newBranchName),
            'phone' => trim($this->newBranchPhone),
        ];

        $available = BranchModuleService::availableModulesFor($company);
        $sourceModules = $this->newBranchCopyModules ? $this->primaryBranchSelectedModules() : [];

        foreach ($available as $module) {
            $this->moduleGrid[$key][$module] = in_array($module, $sourceModules, true);
        }

        $this->terminalCounts[$key] = 0;
        $this->newBranchName = '';
        $this->newBranchPhone = '';
        $this->addingBranch = false;
    }

    public function removePlannedBranch(string $key): void
    {
        $this->plannedBranches = array_values(array_filter(
            $this->plannedBranches,
            fn (array $branch) => $branch['key'] !== $key,
        ));

        unset($this->moduleGrid[$key], $this->terminalCounts[$key]);
    }

    public function incrementBranchTerminals(int|string $branchKey): void
    {
        if (! ($this->moduleGrid[$branchKey]['pdv'] ?? false)) {
            return;
        }

        $current = (int) ($this->terminalCounts[$branchKey] ?? 0);
        $this->terminalCounts[$branchKey] = min(ActivationPaymentService::MAX_TERMINALS_PER_BRANCH, $current + 1);
    }

    public function decrementBranchTerminals(int|string $branchKey): void
    {
        $current = (int) ($this->terminalCounts[$branchKey] ?? 0);
        $this->terminalCounts[$branchKey] = max(0, $current - 1);
    }

    protected function activationCompany(): ?Company
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $company || ! auth()->user()?->isCompanyAdmin($company)) {
            return null;
        }

        $company = Company::query()->find($company->id);

        return $company && ActivationPaymentService::isAwaitingActivation($company) ? $company : null;
    }

    protected function activationModuleGrid(): ?array
    {
        return $this->moduleGrid !== [] ? $this->moduleGrid : null;
    }

    protected function activationTerminalCounts(): ?array
    {
        return $this->terminalCounts !== [] ? $this->terminalCounts : null;
    }

    protected function activationPlannedBranches(): ?array
    {
        return $this->plannedBranches !== [] ? $this->plannedBranches : null;
    }

    protected function afterActivation(Company $company): void
    {
        $company->refresh();
        $deferred = $company->setup_fee_due_at !== null
            || ($company->setup_fee_paid_at === null && ActivationPaymentService::billingDelayDays() > 0 && isset($company->billing_notices['deferred_activation_used']));
        $hasModules = array_filter(AddonModulePricing::enabledModules($company)) !== [];
        $addedCount = count($this->plannedBranches);

        if ($deferred) {
            $billingDate = ($company->setup_fee_due_at ?? now()->addDays(ActivationPaymentService::billingDelayDays()))->format('d/m/Y');
            $branchNote = $addedCount > 0 ? ' Suas novas filiais já estão prontas para configurar.' : '';
            session()->flash('status', "Conta ativada!{$branchNote} Seus módulos já estão liberados e a 1ª cobrança será em {$billingDate}.");
        } else {
            $branchNote = $addedCount > 0 ? ' Configure suas novas filiais nos Primeiros Passos.' : '';
            session()->flash('status', "Pagamento confirmado. Sua conta está ativa.{$branchNote}");
        }

        $progress = app(SetupProgress::class);

        if ($addedCount > 0) {
            $incomplete = $progress->incompleteBranches($company);

            if ($incomplete !== []) {
                $target = $incomplete[0];
                $this->redirect(route('admin.setup', array_filter([
                    'passo' => $target['firstPendingStep'] ?? 'filial',
                    'filial' => $target['id'],
                ])));

                return;
            }
        }

        if ($hasModules && $progress->hasPendingModuleSteps($company)) {
            $this->redirectRoute('admin.setup');

            return;
        }

        $this->redirectRoute('admin.dashboard');
    }

    public function render(): View
    {
        $branchModules = app(BranchModuleService::class);
        $activationService = app(ActivationPaymentService::class);
        $access = app(ModuleAccess::class);
        $company = $this->activationCompany() ?? app('current.company');
        $plan = $company->plan ?? Plan::Veddi;
        $branches = $access->activeBranches($company);
        $availableKeys = BranchModuleService::availableModulesFor($company);

        $selection = $this->moduleGrid !== []
            ? $branchModules->normalizeActivationSelection($company, $this->moduleGrid)
            : ['grid' => [], 'overrides' => []];

        $terminals = $this->terminalCounts !== []
            ? $activationService->normalizeTerminalCounts($company, $this->terminalCounts, $selection['grid'])
            : ['by_branch' => [], 'total' => null];

        $planned = $this->plannedBranches !== []
            ? $activationService->normalizePlannedBranches($company, $this->plannedBranches, $this->moduleGrid, $this->terminalCounts)
            : [
                'branches' => [],
                'grid' => [],
                'billable_modules' => [],
                'terminals' => [],
                'terminals_total' => 0,
                'total_active_branches' => $branches->count(),
            ];

        $combinedTerminalsTotal = $planned['terminals_total'] > 0
            ? ($terminals['total'] ?? AddonModulePricing::billableTerminalCount($company)) + $planned['terminals_total']
            : $terminals['total'];

        $overrides = $selection['overrides'];
        $totalActiveBranches = $planned['branches'] !== [] ? $planned['total_active_branches'] : null;
        $total = ActivationPaymentService::amountFor(
            $company,
            $overrides,
            $combinedTerminalsTotal,
            $totalActiveBranches,
            $planned['billable_modules'],
        );
        $setupFee = $company->setup_fee_paid_at === null ? $plan->setupFee() : 0.0;
        $monthly = round($total - $setupFee, 2);
        $delayDays = ActivationPaymentService::canUseDeferredActivation($company)
            ? ActivationPaymentService::billingDelayDays()
            : 0;
        $billingDate = $delayDays > 0 ? now()->addDays($delayDays)->format('d/m/Y') : null;

        $extraBranchesCount = AddonModulePricing::extraBranches($company, $plan, $planned['total_active_branches']);
        $extraBranchPrice = $plan->extraBranchPrice();
        $maxAdditionalBranches = ActivationPaymentService::maxAdditionalBranchesOnActivation($company);
        $canAddMoreBranches = $maxAdditionalBranches > count($planned['branches']);

        $descriptions = [
            'pdv' => 'Terminal de balcão, caixa, mesas e comandas.',
            'fiscal' => 'Emissão de NFC-e direto do painel.',
            'waiter' => 'Acesso de garçom às mesas e comandas (requer PDV).',
            'kiosk' => 'Totem de autoatendimento com senha de retirada.',
            'stock' => 'Insumos, fichas técnicas, XML/NF-e e CMV (grátis com PDV + Fiscal).',
            'delivery' => 'Despacho, rotas e acerto de entregadores próprios.',
            'finance' => 'Contas a pagar/receber, conciliação, DRE e impostos.',
        ];

        $availableModules = [];
        foreach ($availableKeys as $key) {
            $availableModules[$key] = [
                'label' => AddonModulePricing::MODULES[$key]['label'],
                'price' => AddonModulePricing::price($key),
                'description' => $descriptions[$key] ?? '',
                'requires' => $key === 'waiter' ? 'pdv' : null,
            ];
        }

        $branchCards = [];
        foreach ($branches as $index => $branch) {
            $branchCards[] = [
                'key' => $branch->id,
                'name' => $branch->name,
                'phone' => (string) ($branch->phone ?? ''),
                'is_planned' => false,
                'included_in_plan' => ($index + 1) <= $plan->includedBranches(),
                'states' => $selection['grid'][$branch->id] ?? [],
                'terminals' => (int) ($terminals['by_branch'][$branch->id] ?? 0),
            ];
        }

        foreach ($planned['branches'] as $offset => $plannedBranch) {
            $position = $branches->count() + $offset + 1;
            $branchCards[] = [
                'key' => $plannedBranch['key'],
                'name' => $plannedBranch['name'],
                'phone' => $plannedBranch['phone'],
                'is_planned' => true,
                'included_in_plan' => $position <= $plan->includedBranches(),
                'states' => $planned['grid'][$plannedBranch['key']] ?? [],
                'terminals' => (int) ($planned['terminals'][$plannedBranch['key']] ?? 0),
            ];
        }

        return view('livewire.admin.settings.activation-payment', [
            'total' => $total,
            'setupFee' => $setupFee,
            'monthly' => $monthly,
            'planMonthly' => $plan->monthlyPrice(),
            'includedBranches' => $plan->includedBranches(),
            'extraBranchesCount' => $extraBranchesCount,
            'extraBranchPrice' => $extraBranchPrice,
            'canAddMoreBranches' => $canAddMoreBranches,
            'maxAdditionalBranches' => $maxAdditionalBranches,
            'primaryBranchName' => $branches->first()?->name ?? 'Matriz',
            'primaryHasModules' => $this->primaryBranchHasAnyModuleSelected(),
            'delayDays' => $delayDays,
            'billingDate' => $billingDate,
            'trialDaysLeft' => $company->trialDaysLeft(),
            'branchCards' => $branchCards,
            'availableModules' => $availableModules,
            'terminalPrice' => AddonModulePricing::terminalPrice(),
        ]);
    }

    private function loadModuleGrid(Company $company): void
    {
        $access = app(ModuleAccess::class);
        $access->flush();
        $available = BranchModuleService::availableModulesFor($company);

        $grid = [];
        $counts = [];

        /** @var Branch $branch */
        foreach ($access->activeBranches($company) as $branch) {
            $contracted = $access->modulesOf($branch->id);

            foreach ($available as $module) {
                $grid[$branch->id][$module] = array_key_exists($module, $contracted);
            }

            $counts[$branch->id] = AddonModulePricing::billableTerminalCount($company, $branch->id);
        }

        $this->moduleGrid = $grid;
        $this->terminalCounts = $counts;
    }

    /** @return list<string> */
    private function primaryBranchSelectedModules(): array
    {
        $firstKey = array_key_first($this->moduleGrid);
        if ($firstKey === null) {
            return [];
        }

        return array_keys(array_filter(
            (array) ($this->moduleGrid[$firstKey] ?? []),
            fn ($value) => (bool) $value,
        ));
    }

    private function primaryBranchHasAnyModuleSelected(): bool
    {
        return $this->primaryBranchSelectedModules() !== [];
    }
}
