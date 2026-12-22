<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\FocusReceivedNfeError;
use App\Models\OrderSupplyRule;
use App\Models\StockItem;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\BranchModuleService;
use App\Services\Supply\FocusReceivedNfeService;
use App\Support\Modules\ModuleAccess;
use Flux\Flux;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Settings extends Component
{
    // Módulo ligado/desligado
    #[Locked]
    public bool $stockEnabled = false;

    #[Locked]
    public bool $stockIncludedByBundle = false;

    #[Locked]
    public float $stockAddonAmount = 49.00;

    // Form regra de embalagem
    #[Locked]
    public ?int $editingRuleId = null;

    public ?int $rule_stock_item_id = null;

    public string $rule_quantity = '1';

    public string $rule_context = 'to_go';

    public ?int $rule_branch_id = null;

    // Bloco inline: criação rápida de insumo dentro do modal de regra
    public bool $showInlineItemForm = false;

    public string $quickItemName = '';

    public string $quickItemUnit = 'un';

    public function mount(): void
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $user->isSuperAdmin()) {
            abort_unless($company && $user->isCompanyAdmin($company), 403);
        }

        abort_unless($company && $company->canUseSupplyStock(), 403);

        $this->stockEnabled = (bool) ($company->stock_module_enabled ?? false);
        $this->stockIncludedByBundle = (bool) ($company->hasStockIncludedByBundle() ?? false);
        $this->stockAddonAmount = AddonModulePricing::price('stock');
    }

    protected function rules(): array
    {
        return [
            'rule_stock_item_id' => ['required', 'integer'],
            'rule_quantity' => ['required', 'numeric', 'min:0.001'],
            'rule_context' => ['required', 'in:always,to_go,dine_in'],
            'rule_branch_id' => ['nullable', 'integer'],
        ];
    }

    protected function messages(): array
    {
        return [
            'rule_stock_item_id.required' => 'Selecione o insumo.',
            'rule_quantity.required' => 'Informe a quantidade.',
        ];
    }

    public function toggleStockModule(): void
    {
        $company = $this->authorizeAdmin();
        $user = auth()->user();

        // Sem combo PDV + Fiscal, a ativação/cancelamento do módulo pago acontece em Assinatura.
        if (! $user->isSuperAdmin() && ! $company->hasStockIncludedByBundle()) {
            abort(403, 'A ativação ou cancelamento do módulo Estoque Geral deve ser feita em Assinatura.');
        }

        $newValue = ! $company->stock_module_enabled;

        // Contrato pago em alguma filial só se desfaz em Assinatura, onde o valor é recalculado.
        if (! $newValue && ! $user->isSuperAdmin() && AddonModulePricing::billableCounts($company)['stock'] > 0) {
            abort(403, 'A ativação ou cancelamento do módulo Estoque Geral deve ser feita em Assinatura.');
        }

        $this->toggleStockOnBranches($company, $newValue);
        $this->stockEnabled = $newValue;
        session()->flash('status', $newValue ? 'Estoque de insumos ligado.' : 'Estoque de insumos desligado.');
    }

    /** Liga o estoque de graça nas filiais do combo (super admin sem combo: cortesia em todas). */
    private function toggleStockOnBranches(Company $company, bool $enable): void
    {
        $modules = app(BranchModuleService::class);

        if (! $enable) {
            $modules->disableEverywhere($company, 'stock');

            return;
        }

        $branches = app(ModuleAccess::class)->activeBranches($company);
        // Combo: basta ligar uma filial; o serviço cobre as demais que também têm PDV + Fiscal.
        $combo = $branches->first(fn (Branch $branch) => $branch->hasModule('stock'));

        if ($combo) {
            $modules->enable($combo, 'stock');

            return;
        }

        $branches->each(fn (Branch $branch) => $modules->enable($branch, 'stock', complimentary: true));
    }

    public function openCreateRule(): void
    {
        $this->authorizeSupplyEnabled();
        $this->editingRuleId = null;
        $this->rule_stock_item_id = null;
        $this->rule_quantity = '1';
        $this->rule_context = 'to_go';
        $this->rule_branch_id = null;
        $this->showInlineItemForm = false;
        $this->quickItemName = '';
        $this->quickItemUnit = 'un';
        $this->resetErrorBag();
        Flux::modal('rule-form')->show();
    }

    public function toggleInlineItemForm(): void
    {
        $this->authorizeSupplyEnabled();
        $this->showInlineItemForm = ! $this->showInlineItemForm;
        $this->quickItemName = '';
        $this->quickItemUnit = 'un';
        $this->resetErrorBag(['quickItemName', 'quickItemUnit']);
    }

    public function saveInlineItem(): void
    {
        $company = $this->authorizeSupplyEnabled();

        $validated = $this->validate([
            'quickItemName' => ['required', 'string', 'max:150'],
            'quickItemUnit' => ['required', 'in:un,g,ml'],
        ], [
            'quickItemName.required' => 'Informe o nome da embalagem/insumo.',
        ]);

        $name = trim($validated['quickItemName']);
        $existing = StockItem::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $company->id)
            ->where('name', $name)
            ->first();

        if ($existing) {
            $this->addError(
                'quickItemName',
                $existing->trashed()
                    ? 'Já existe um insumo arquivado com este nome. Restaure-o na aba Itens.'
                    : 'Já existe um insumo cadastrado com este nome.'
            );

            return;
        }

        $item = StockItem::create([
            'company_id' => $company->id,
            'name' => $name,
            'kind' => 'packaging',
            'unit' => $validated['quickItemUnit'],
            'purchase_unit_factor' => 1,
            'active' => true,
        ]);

        $this->rule_stock_item_id = $item->id;
        $this->showInlineItemForm = false;
        $this->quickItemName = '';
        $this->quickItemUnit = 'un';
    }

    public function editRule(int $id): void
    {
        $this->authorizeSupplyEnabled();
        $rule = $this->findRule($id);
        $this->editingRuleId = $rule->id;
        $this->rule_stock_item_id = $rule->stock_item_id;
        $this->rule_quantity = (string) $rule->quantity;
        $this->rule_context = $rule->context;
        $this->rule_branch_id = $rule->branch_id;
        $this->showInlineItemForm = false;
        $this->quickItemName = '';
        $this->quickItemUnit = 'un';
        $this->resetErrorBag();
        Flux::modal('rule-form')->show();
    }

    public function saveRule(): void
    {
        $company = $this->authorizeSupplyEnabled();
        $data = $this->validate($this->rules(), $this->messages());

        $itemExists = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('id', $data['rule_stock_item_id'])
            ->exists();
        abort_unless($itemExists, 404);

        if ($data['rule_branch_id'] !== null) {
            $branchExists = Branch::withModule('stock')->withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('id', $data['rule_branch_id'])
                ->exists();
            abort_unless($branchExists, 404);
        }

        $fill = [
            'company_id' => $company->id,
            'stock_item_id' => $data['rule_stock_item_id'],
            'quantity' => $data['rule_quantity'],
            'context' => $data['rule_context'],
            'branch_id' => $data['rule_branch_id'],
        ];

        if ($this->editingRuleId) {
            $this->findRule($this->editingRuleId)->update($fill);
            session()->flash('status', 'Regra atualizada.');
        } else {
            OrderSupplyRule::create($fill);
            session()->flash('status', 'Regra criada.');
        }

        $this->editingRuleId = null;
        Flux::modal('rule-form')->close();
    }

    public function deleteRule(int $id): void
    {
        $this->authorizeSupplyEnabled();
        $this->findRule($id)->delete();
        session()->flash('status', 'Regra removida.');
    }

    public function saveCounterContext(int $branchId, string $value): void
    {
        $company = $this->authorizeSupplyEnabled();
        abort_unless(in_array($value, ['to_go', 'dine_in'], true), 422);
        $branch = Branch::withModule('stock')->withoutGlobalScopes()->findOrFail($branchId);
        abort_unless($branch->company_id === $company->id, 404);
        $branch->update(['counter_supply_context' => $value]);
        session()->flash('status', 'Configuração de balcão salva.');
    }

    public function toggleReceivedNfe(int $fiscalConfigId, FocusReceivedNfeService $service): void
    {
        $company = $this->authorizeSupplyEnabled();
        $config = CompanyFiscalConfig::withoutGlobalScopes()->findOrFail($fiscalConfigId);
        abort_unless($config->company_id === $company->id, 404);
        abort_unless($this->fiscalConfigHasStockModule($config), 403);

        try {
            if ($config->received_nfe_enabled) {
                $service->disableForConfig($config);
                session()->flash('status', 'Recebimento automático de NF-e (Focus NFe) desligado.');
            } else {
                $service->enableForConfig($config);
                session()->flash('status', 'Recebimento automático de NF-e (Focus NFe) ligado. Novas notas entrarão como rascunho.');
            }
        } catch (\Throwable $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function syncReceivedNfe(int $fiscalConfigId, FocusReceivedNfeService $service): void
    {
        $company = $this->authorizeSupplyEnabled();
        $config = CompanyFiscalConfig::withoutGlobalScopes()->findOrFail($fiscalConfigId);
        abort_unless($config->company_id === $company->id, 404);
        abort_unless($this->fiscalConfigHasStockModule($config), 403);

        try {
            $created = $service->syncForConfig($config);
            session()->flash('status', $created > 0
                ? "{$created} rascunho(s) de entrada importado(s) da Focus NFe."
                : 'Nenhuma nota nova completa encontrada na Focus NFe.');
        } catch (\Throwable $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function reprocessReceivedNfeError(int $errorId, FocusReceivedNfeService $service): void
    {
        $company = $this->authorizeSupplyEnabled();
        $error = FocusReceivedNfeError::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($errorId);

        try {
            $entry = $service->reprocessError($error);
            session()->flash('status', $entry
                ? "Nota reprocessada com sucesso! Rascunho #{$entry->id} disponível em Entradas."
                : 'Nota verificada, mas ainda não há XML completo ou ela já foi importada.');
        } catch (\Throwable $e) {
            session()->flash('error', 'Falha ao reprocessar nota: '.$e->getMessage());
        }
    }

    public function dismissReceivedNfeError(int $errorId): void
    {
        $company = $this->authorizeSupplyEnabled();
        $error = FocusReceivedNfeError::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($errorId);

        $error->update(['resolved_at' => now()]);
        session()->flash('status', 'Alerta de nota com erro dispensado.');
    }

    private function fiscalConfigHasStockModule(CompanyFiscalConfig $config): bool
    {
        $moduleAccess = app(ModuleAccess::class);

        if ($config->branch_id !== null) {
            return $moduleAccess->has((int) $config->branch_id, 'stock');
        }

        $cnpj = preg_replace('/\D/', '', (string) $config->issuer_cnpj);
        $branches = Branch::withoutGlobalScopes()
            ->where('company_id', $config->company_id)
            ->where('active', true)
            ->orderBy('id')
            ->get(['id', 'cnpj']);

        $target = null;
        if ($cnpj !== '') {
            $target = $branches->first(fn (Branch $b) => preg_replace('/\D/', '', (string) $b->cnpj) === $cnpj);
        }
        $target ??= $branches->first();

        return $target !== null && $moduleAccess->has((int) $target->id, 'stock');
    }

    private function authorizeAdmin(): Company
    {
        $user = auth()->user();
        $company = $this->currentCompany();

        if (! $user->isSuperAdmin()) {
            abort_unless($user->isCompanyAdmin($company), 403);
        }

        abort_unless($company->canUseSupplyStock(), 403);

        return $company;
    }

    private function authorizeSupplyEnabled(): Company
    {
        $company = $this->authorizeAdmin();
        abort_unless($company->stock_module_enabled, 403);

        return $company;
    }

    private function findRule(int $id): OrderSupplyRule
    {
        $rule = OrderSupplyRule::withoutGlobalScopes()->findOrFail($id);
        abort_unless($rule->company_id === $this->currentCompany()->id, 404);

        return $rule;
    }

    private function currentCompany(): Company
    {
        return app()->bound('current.company') ? app('current.company') : auth()->user()->companies()->firstOrFail();
    }

    public function render()
    {
        $company = $this->currentCompany();

        $branches = Branch::withModule('stock')->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('name')
            ->get();

        $stockItems = StockItem::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->orderBy('name')
            ->get();

        $rules = OrderSupplyRule::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->with(['stockItem', 'branch'])
            ->get();

        $contexts = ['always' => 'Sempre', 'to_go' => 'Viagem', 'dine_in' => 'Salão'];

        $fiscalConfigs = CompanyFiscalConfig::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->with('branch')
            ->orderBy('id')
            ->get()
            ->filter(fn (CompanyFiscalConfig $config) => $this->fiscalConfigHasStockModule($config))
            ->values();

        $receivedNfeErrors = FocusReceivedNfeError::withoutGlobalScopes()
            ->with('fiscalConfig.branch')
            ->where('company_id', $company->id)
            ->whereNull('resolved_at')
            ->latest('updated_at')
            ->limit(25)
            ->get();

        return view('livewire.admin.stock.settings', compact('branches', 'stockItems', 'rules', 'contexts', 'fiscalConfigs', 'receivedNfeErrors'))
            ->layout('layouts.app', ['title' => 'Ajustes de estoque']);
    }
}
