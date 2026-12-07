<?php

namespace App\Livewire\Admin\Stock;

use App\Models\Branch;
use App\Models\Company;
use App\Models\OrderSupplyRule;
use App\Models\StockItem;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Settings extends Component
{
    // Módulo ligado/desligado
    public bool $stockEnabled = false;

    // Form regra de embalagem
    #[Locked]
    public ?int $editingRuleId = null;

    public ?int $rule_stock_item_id = null;

    public string $rule_quantity = '1';

    public string $rule_context = 'to_go';

    public ?int $rule_branch_id = null;

    public function mount(): void
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        if (! $user->isSuperAdmin()) {
            abort_unless($company && $user->isCompanyAdmin($company), 403);
        }

        $this->stockEnabled = (bool) ($company?->stock_module_enabled ?? false);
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
        $company = $this->currentCompany();
        $newValue = ! $company->stock_module_enabled;

        $update = ['stock_module_enabled' => $newValue];
        if ($newValue && ! $company->stock_module_enabled_at) {
            $update['stock_module_enabled_at'] = now();
        }
        $company->update($update);
        $this->stockEnabled = $newValue;
        session()->flash('status', $newValue ? 'Estoque de insumos ligado.' : 'Estoque de insumos desligado.');
    }

    public function openCreateRule(): void
    {
        $this->editingRuleId = null;
        $this->rule_stock_item_id = null;
        $this->rule_quantity = '1';
        $this->rule_context = 'to_go';
        $this->rule_branch_id = null;
        $this->resetErrorBag();
    }

    public function editRule(int $id): void
    {
        $rule = $this->findRule($id);
        $this->editingRuleId = $rule->id;
        $this->rule_stock_item_id = $rule->stock_item_id;
        $this->rule_quantity = (string) $rule->quantity;
        $this->rule_context = $rule->context;
        $this->rule_branch_id = $rule->branch_id;
        $this->resetErrorBag();
    }

    public function saveRule(): void
    {
        $data = $this->validate($this->rules(), $this->messages());
        $company = $this->currentCompany();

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
        $this->dispatch('close-modal', name: 'rule-form');
    }

    public function deleteRule(int $id): void
    {
        $this->findRule($id)->delete();
        session()->flash('status', 'Regra removida.');
    }

    public function saveCounterContext(int $branchId, string $value): void
    {
        abort_unless(in_array($value, ['to_go', 'dine_in'], true), 422);
        $branch = Branch::withoutGlobalScopes()->findOrFail($branchId);
        abort_unless($branch->company_id === $this->currentCompany()->id, 404);
        $branch->update(['counter_supply_context' => $value]);
        session()->flash('status', 'Configuração de balcão salva.');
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

        $branches = Branch::withoutGlobalScopes()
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

        return view('livewire.admin.stock.settings', compact('branches', 'stockItems', 'rules', 'contexts'))
            ->layout('layouts.app', ['title' => 'Configurações de estoque']);
    }
}
