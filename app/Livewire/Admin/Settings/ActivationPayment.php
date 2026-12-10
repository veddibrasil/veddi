<?php

namespace App\Livewire\Admin\Settings;

use App\Livewire\Concerns\PaysActivationByCard;
use App\Models\Company;
use App\Services\Company\ActivationPaymentService;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Primeiro pagamento (fim do teste, conta cancelada que volta, cadastro antigo sem pagar). Fica
 * dentro da tela de Assinatura; a empresa vem sempre do contexto atual, nunca do navegador.
 */
class ActivationPayment extends Component
{
    use PaysActivationByCard;

    public function mount(): void
    {
        $document = (string) $this->activationCompany()?->owner_cpf_cnpj;
        $this->cardCpfCnpj = preg_replace(['/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/'], ['$1.$2.$3-$4', '$1.$2.$3/$4-$5'], $document);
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

    protected function afterActivation(Company $company): void
    {
        session()->flash('status', 'Pagamento confirmado. Sua conta está ativa.');
        $this->redirectRoute('admin.dashboard');
    }

    public function render(): View
    {
        $company = $this->activationCompany() ?? app('current.company');
        $total = ActivationPaymentService::amountFor($company);
        $setupFee = $company->setup_fee_paid_at === null ? $company->plan->setupFee() : 0.0;

        return view('livewire.admin.settings.activation-payment', [
            'total' => $total,
            'setupFee' => $setupFee,
            'monthly' => $total - $setupFee,
            'trialDaysLeft' => $company->trialDaysLeft(),
        ]);
    }
}
