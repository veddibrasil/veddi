<?php

namespace App\Livewire\Admin\Crm;

use App\Livewire\Admin\Crm\Concerns\AuthorizesCrm;
use App\Models\Customer;
use App\Services\Crm\CustomerProfileService;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Clientes da loja (N1): segmentos RFM, busca e consentimento de e-mail. Só pedidos próprios. */
class Customers extends Component
{
    use AuthorizesCrm;
    use WithPagination;

    public const CONSENT_FILTERS = ['' => 'Todos', 'yes' => 'Aceitam e-mail', 'no' => 'Sem consentimento'];

    #[Url(as: 'busca', except: '')]
    public string $search = '';

    #[Url(as: 'segmento', except: '')]
    public string $segment = '';

    #[Url(as: 'email', except: '')]
    public string $consent = '';

    public function mount(): void
    {
        $this->crmCompany('crm.view');
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'segment', 'consent'], true)) {
            $this->resetPage();
        }
    }

    public function toggleSegment(string $segment): void
    {
        $this->segment = $this->segment === $segment || ! array_key_exists($segment, CustomerProfileService::SEGMENTS) ? '' : $segment;
        $this->resetPage();
    }

    public function refreshSegments(): void
    {
        $company = $this->crmCompany('crm.manage');
        $key = 'crm-refresh|'.$company->id;

        if (RateLimiter::tooManyAttempts($key, 1)) {
            session()->flash('error', 'Os segmentos acabaram de ser atualizados. Tente de novo em um minuto.');

            return;
        }

        RateLimiter::hit($key, 60);
        $count = app(CustomerProfileService::class)->refreshCompany($company->id);
        session()->flash('status', "Segmentos atualizados: {$count} clientes com pedido.");
    }

    public function render()
    {
        $company = $this->crmCompany('crm.view');
        $search = trim($this->search);
        $digits = preg_replace('/\D/', '', $search);

        $customers = Customer::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('phone', '!=', 'pdv-guest')
            ->when($search !== '', function ($q) use ($search, $digits) {
                $q->where(function ($w) use ($search, $digits) {
                    $w->where('name', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');

                    if (strlen($digits) >= 4) {
                        $w->orWhere('phone', 'like', '%'.$digits.'%');
                    }
                });
            })
            ->when(array_key_exists($this->segment, CustomerProfileService::SEGMENTS), fn ($q) => $q->where('rfm_segment', $this->segment))
            ->when($this->consent === 'yes', fn ($q) => $q->whereNotNull('email_marketing_opt_in_at')->whereNull('email_marketing_opt_out_at'))
            ->when($this->consent === 'no', fn ($q) => $q->where(fn ($w) => $w->whereNull('email_marketing_opt_in_at')->orWhereNotNull('email_marketing_opt_out_at')))
            ->orderByRaw('last_order_at IS NULL')
            ->orderByDesc('last_order_at')
            ->orderByDesc('id')
            ->paginate(25);

        $profiles = app(CustomerProfileService::class);

        return view('livewire.admin.crm.customers', [
            'customers' => $customers,
            'segments' => CustomerProfileService::SEGMENTS,
            'segmentCounts' => $profiles->segmentCounts($company->id),
            'consentCount' => app(\App\Services\Crm\CustomerAudienceResolver::class)->count($company->id, []),
            'canManage' => $this->canCrm('crm.manage', $company),
            'canCampaigns' => $this->canCrm('crm.campaigns', $company),
        ])->layout('layouts.app', ['title' => 'Clientes']);
    }
}
