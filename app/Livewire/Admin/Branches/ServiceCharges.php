<?php

namespace App\Livewire\Admin\Branches;

use App\Models\Branch;
use App\Models\BranchServiceCharge;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ServiceCharges extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;

    public Branch $branch;

    #[Locked]
    public bool $canSave = false;

    public bool $service_fee_enabled = false;

    public string $service_fee_type = 'percent';

    public string $service_fee_value = '0';

    public bool $couvert_enabled = false;

    public string $couvert_type = 'fixed';

    public string $couvert_value = '0';

    protected function rules(): array
    {
        $serviceMax = $this->service_fee_type === 'percent' ? 100 : 100000;
        $couvertMax = $this->couvert_type === 'percent' ? 100 : 100000;

        return [
            'service_fee_enabled' => ['boolean'],
            'service_fee_type' => ['required', 'in:fixed,percent'],
            'service_fee_value' => ['required', 'numeric', 'min:0', "max:{$serviceMax}"],
            'couvert_enabled' => ['boolean'],
            'couvert_type' => ['required', 'in:fixed,percent'],
            'couvert_value' => ['required', 'numeric', 'min:0', "max:{$couvertMax}"],
        ];
    }

    protected function messages(): array
    {
        return [
            'service_fee_value.max' => $this->service_fee_type === 'percent' ? 'Percentual não pode exceder 100%.' : 'Valor muito alto.',
            'couvert_value.max' => $this->couvert_type === 'percent' ? 'Percentual não pode exceder 100%.' : 'Valor muito alto.',
        ];
    }

    public function mount(Branch $branch): void
    {
        $this->branch = $branch;

        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        if ($user->isSuperAdmin()) {
            $this->canSave = true;
        } elseif ($company) {
            abort_unless($company->pdv_module_enabled && $branch->hasModule('pdv'), 403, 'O módulo PDV não está ativo nesta filial.');
            $this->canSave = $user->hasPermission('branches.update', $company);
            // Sem ver filiais a tela nem abre (antes abria em modo leitura pela URL).
            abort_unless($this->canSave || $user->hasPermission('branches.view', $company), 403);

            if ($user->isBranchScoped($company) && $user->branchIdForCompany($company) !== $branch->id) {
                abort(403);
            }
        } else {
            abort(403);
        }

        $canOpenUnified = $user->isSuperAdmin()
            || ($company !== null && ($user->hasPermission('pdv.operate', $company) || $user->hasPermission('finance.manage', $company)));

        if ($this->setupStep === null && $canOpenUnified) {
            $params = array_filter([
                'branch' => $branch->id,
                'origem' => request()->query('origem'),
                'passo' => request()->query('passo'),
            ], static fn ($value) => $value !== null && $value !== '');

            $this->redirect(route('admin.pdv.service-charges', $params));

            return;
        }

        $charge = $branch->serviceCharge;

        if (! $charge) {
            return;
        }

        $this->service_fee_enabled = $charge->service_fee_enabled;
        $this->service_fee_type = $charge->service_fee_type;
        $this->service_fee_value = (string) $charge->service_fee_value;
        $this->couvert_enabled = $charge->couvert_enabled;
        $this->couvert_type = $charge->couvert_type;
        $this->couvert_value = (string) $charge->couvert_value;
    }

    public function save(): void
    {
        $this->authorizeSave();

        if (preg_match('/^\d+,\d+$/', trim($this->service_fee_value))) {
            $this->service_fee_value = str_replace(',', '.', trim($this->service_fee_value));
        }

        if (preg_match('/^\d+,\d+$/', trim($this->couvert_value))) {
            $this->couvert_value = str_replace(',', '.', trim($this->couvert_value));
        }

        $this->validate($this->rules(), $this->messages());

        BranchServiceCharge::updateOrCreate(
            ['branch_id' => $this->branch->id],
            [
                'company_id' => $this->branch->company_id,
                'service_fee_enabled' => $this->service_fee_enabled,
                'service_fee_type' => $this->service_fee_type,
                'service_fee_value' => (float) $this->service_fee_value,
                'couvert_enabled' => $this->couvert_enabled,
                'couvert_type' => $this->couvert_type,
                'couvert_value' => (float) $this->couvert_value,
            ]
        );

        Cache::forget("branches:company:{$this->branch->company_id}");

        session()->flash('status', 'Taxa de serviço e couvert salvos.');
        if (! $this->returnToSetup($this->branch->id)) {
            $this->redirect(route('admin.branches.service-charges', $this->branch));
        }
    }

    /**
     * canSave vem do mount e só desenha a tela; quem grava é reconferido aqui (permissão do
     * papel e filial do gerente), sem confiar no estado que volta do navegador.
     */
    private function authorizeSave(): void
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            return;
        }

        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless(
            $this->canSave
                && $company
                && (int) $this->branch->company_id === (int) $company->id
                && (bool) $company->pdv_module_enabled
                && $this->branch->hasModule('pdv')
                && $user->hasPermission('branches.update', $company)
                && $user->canAccessBranch($company, $this->branch->id),
            403
        );
    }

    public function render()
    {
        return view('livewire.admin.branches.service-charges')
            ->layout('layouts.app', ['title' => 'Taxa de serviço e couvert — '.$this->branch->name]);
    }
}
