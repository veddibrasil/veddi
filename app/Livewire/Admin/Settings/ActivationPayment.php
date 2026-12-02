<?php

namespace App\Livewire\Admin\Settings;

use App\Livewire\Concerns\PaysActivationByCard;
use App\Models\Company;
use App\Services\Company\ActivationPaymentService;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Pagamento da ativação para quem saiu do /cadastro sem pagar. Fica dentro da tela de
 * Assinatura; a empresa vem sempre do contexto atual, nunca do navegador.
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
        $plan = $this->activationCompany()?->plan ?? app('current.company')->plan;

        return view('livewire.admin.settings.activation-payment', [
            'total' => ActivationPaymentService::amountFor($plan),
            'monthly' => $plan?->hasMonthlySubscription() ? $plan->monthlyPrice() : 0.0,
        ]);
    }
}
