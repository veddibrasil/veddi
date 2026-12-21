<?php

namespace App\Livewire\Admin\Crm;

use App\Livewire\Admin\Crm\Concerns\AuthorizesCrm;
use App\Models\Customer;
use App\Services\Crm\CustomerConsentService;
use App\Services\Crm\CustomerProfileService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

/**
 * Ficha 360 do cliente: números, segmento, preferidos, últimos pedidos e consentimento de
 * e-mail. Consentimento manual exige a confirmação de que o cliente autorizou (LGPD); quem saiu
 * pelo link só volta pelo próprio link.
 */
class CustomerProfile extends Component
{
    use AuthorizesCrm;

    #[Locked]
    public int $customerId;

    public string $email = '';

    public bool $consentConfirmed = false;

    public function mount(int $customer): void
    {
        $company = $this->crmCompany('crm.view');
        $model = $this->findCustomer($company->id, $customer);
        $this->customerId = $model->id;
        $this->email = (string) $model->email;
    }

    public function saveEmail(): void
    {
        $company = $this->crmCompany('crm.manage');
        $customer = $this->findCustomer($company->id, $this->customerId);
        $this->validate(['email' => ['nullable', 'email:rfc', 'max:255']], [], ['email' => 'e-mail']);

        $email = mb_strtolower(trim($this->email));

        if ($email === mb_strtolower((string) $customer->email)) {
            return;
        }

        // Consentimento vale para o endereço: trocar o e-mail zera o aceite e o opt-out anterior.
        DB::table('customers')->where('id', $customer->id)->where('company_id', $company->id)->update([
            'email' => $email !== '' ? $email : null,
            'email_marketing_opt_in_at' => null,
            'email_marketing_opt_out_at' => null,
            'email_marketing_opt_in_source' => null,
            'updated_at' => now(),
        ]);

        $this->consentConfirmed = false;
        session()->flash('status', 'E-mail atualizado. Registre o consentimento de novo, se o cliente autorizou.');
    }

    public function registerConsent(): void
    {
        $company = $this->crmCompany('crm.manage');
        $customer = $this->findCustomer($company->id, $this->customerId);

        if (! $this->consentConfirmed) {
            $this->addError('consentConfirmed', 'Confirme que o cliente autorizou receber e-mails da loja.');

            return;
        }

        try {
            app(CustomerConsentService::class)->optIn($customer, 'manual');
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

        $this->consentConfirmed = false;
        session()->flash('status', 'Consentimento registrado.');
    }

    public function revokeConsent(): void
    {
        $company = $this->crmCompany('crm.manage');
        $customer = $this->findCustomer($company->id, $this->customerId);

        app(CustomerConsentService::class)->optOut($customer, 'manual');
        session()->flash('status', 'O cliente não vai mais receber e-mails da loja.');
    }

    public function render()
    {
        $company = $this->crmCompany('crm.view');
        $customer = $this->findCustomer($company->id, $this->customerId);
        $consent = app(CustomerConsentService::class);
        $suppressionReason = $consent->suppressionReason($customer);

        return view('livewire.admin.crm.customer-profile', [
            'customer' => $customer,
            'profile' => app(CustomerProfileService::class)->profile($customer),
            'segments' => CustomerProfileService::SEGMENTS,
            'suppressed' => $suppressionReason !== null && $suppressionReason !== 'manual',
            'suppressionReason' => $suppressionReason,
            'canManage' => $this->canCrm('crm.manage', $company),
        ])->layout('layouts.app', ['title' => $customer->name ?: 'Cliente']);
    }

    private function findCustomer(int $companyId, int $id): Customer
    {
        $query = Customer::withoutGlobalScopes()
            ->where('customers.company_id', $companyId)
            ->where('customers.phone', '!=', 'pdv-guest');

        CustomerProfileService::excludeMarketplaceOnly($query, $companyId);

        $customer = $query->find($id);

        abort_unless($customer, 404);

        return $customer;
    }
}
