<?php

namespace App\Livewire\Admin\Crm;

use App\Contracts\EmailMarketingProviderInterface;
use App\Exceptions\EmailProviderException;
use App\Livewire\Admin\Crm\Concerns\AuthorizesCrm;
use App\Models\Company;
use App\Models\CrmCampaign;
use App\Models\Customer;
use App\Services\Crm\CrmCampaignService;
use App\Services\Crm\CustomerAudienceResolver;
use App\Services\Crm\CustomerProfileService;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

/**
 * Criar/editar campanha avulsa (rascunho) ou o texto de uma automação. Campanha enviada só é
 * vista. O público é contado no servidor com o mesmo filtro do disparo.
 */
class CampaignForm extends Component
{
    use AuthorizesCrm;

    #[Locked]
    public ?int $campaignId = null;

    #[Locked]
    public bool $isAutomation = false;

    #[Locked]
    public bool $editable = true;

    public string $name = '';

    public string $subject = '';

    public string $body = '';

    /** @var list<string> */
    public array $segments = [];

    public string $minOrders = '';

    public string $inactiveDays = '';

    public string $activeDays = '';

    public function mount(?int $campaign = null): void
    {
        $company = $this->crmCompany('crm.campaigns');

        if ($campaign === null) {
            $this->body = "Oi, {{primeiro_nome}}!\n\n";

            return;
        }

        $model = $this->findCampaign($company, $campaign);
        $this->campaignId = $model->id;
        $this->isAutomation = $model->isAutomation();
        $this->editable = $this->isAutomation || $model->status === CrmCampaignService::STATUS_DRAFT;
        $this->name = (string) $model->name;
        $this->subject = (string) $model->email_subject;
        $this->body = (string) $model->email_body;

        $filter = (array) $model->segment_filter;
        $this->segments = array_values(array_map('strval', (array) ($filter['segments'] ?? [])));
        $this->minOrders = (string) ($filter['min_orders'] ?? '');
        $this->inactiveDays = (string) ($filter['inactive_days'] ?? '');
        $this->activeDays = (string) ($filter['active_days'] ?? '');
    }

    #[Computed]
    public function audienceCount(): int
    {
        $company = $this->crmCompany('crm.campaigns');

        return app(CustomerAudienceResolver::class)->count($company->id, $this->filter());
    }

    public function save(): void
    {
        $this->persist();
        session()->flash('status', $this->isAutomation ? 'Texto da automação salvo.' : 'Rascunho salvo.');
    }

    public function send(): void
    {
        abort_if($this->isAutomation, 404);
        $campaign = $this->persist();

        try {
            $queued = app(CrmCampaignService::class)->dispatch($campaign);
        } catch (RuntimeException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

        session()->flash('status', $queued > 0
            ? "Campanha enviada para {$queued} ".($queued === 1 ? 'cliente' : 'clientes').'.'
            : 'Nenhum cliente do público aceita e-mail agora. A campanha foi encerrada sem envios.');

        $this->redirectRoute('admin.crm.campaigns', navigate: true);
    }

    /** Manda uma prévia para o e-mail de quem está no painel (sem descadastro, sem contar no público). */
    public function sendTest(): void
    {
        $company = $this->crmCompany('crm.campaigns');
        $user = auth()->user();
        $key = 'crm-test|'.$user->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            session()->flash('error', 'Muitas prévias seguidas. Tente de novo em alguns minutos.');

            return;
        }

        $this->validateContent();
        RateLimiter::hit($key, 600);

        $preview = new CrmCampaign([
            'company_id' => $company->id,
            'name' => $this->name ?: 'Prévia',
            'kind' => CrmCampaign::KIND_CAMPAIGN,
            'email_subject' => '[Teste] '.$this->subject,
            'email_body' => $this->body,
        ]);
        $preview->id = 0;
        $stand = new Customer(['name' => $user->name, 'email' => $user->email]);
        $stand->company_id = $company->id;

        try {
            app(EmailMarketingProviderInterface::class)->send(
                app(CrmCampaignService::class)->render($preview, $company, $stand, null)
            );
        } catch (EmailProviderException) {
            session()->flash('error', 'O provedor de e-mail recusou a prévia. Tente de novo mais tarde.');

            return;
        }

        session()->flash('status', 'Prévia enviada para o seu e-mail.');
    }

    public function render()
    {
        $company = $this->crmCompany('crm.campaigns');

        return view('livewire.admin.crm.campaign-form', [
            'segmentOptions' => CustomerProfileService::SEGMENTS,
            'variables' => CrmCampaignService::VARIABLES,
            'menuUrl' => app(CrmCampaignService::class)->menuUrl($company),
        ])->layout('layouts.app', ['title' => $this->isAutomation ? 'Automação' : 'Campanha']);
    }

    private function persist(): CrmCampaign
    {
        $company = $this->crmCompany('crm.campaigns');
        abort_unless($this->editable, 403);
        $this->validateContent();

        $data = [
            'name' => trim($this->name),
            'email_subject' => trim($this->subject),
            'email_body' => rtrim($this->body),
        ];

        if ($this->campaignId === null) {
            $campaign = CrmCampaign::create($data + [
                'company_id' => $company->id,
                'channel' => 'email',
                'kind' => CrmCampaign::KIND_CAMPAIGN,
                'status' => CrmCampaignService::STATUS_DRAFT,
                'segment_filter' => $this->filter(),
                'created_by' => auth()->id(),
            ]);
            $this->campaignId = $campaign->id;

            return $campaign;
        }

        $campaign = $this->findCampaign($company, $this->campaignId);

        if (! $campaign->isAutomation() && $campaign->status !== CrmCampaignService::STATUS_DRAFT) {
            abort(403);
        }

        $campaign->update($campaign->isAutomation() ? $data : $data + ['segment_filter' => $this->filter()]);

        return $campaign;
    }

    private function validateContent(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'subject' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
            'segments' => ['array'],
            'segments.*' => ['string', 'in:'.implode(',', array_keys(CustomerProfileService::SEGMENTS))],
            'minOrders' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'inactiveDays' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'activeDays' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ], [], [
            'name' => 'nome', 'subject' => 'assunto', 'body' => 'texto',
            'minOrders' => 'mínimo de pedidos', 'inactiveDays' => 'dias sem pedir', 'activeDays' => 'pediu nos últimos dias',
        ]);

        $unknown = CrmCampaignService::unknownVariables($this->subject.' '.$this->body);

        if ($unknown !== []) {
            throw ValidationException::withMessages(['body' => 'Variável desconhecida: {{'.$unknown[0].'}}.']);
        }
    }

    /** @return array<string, mixed> */
    private function filter(): array
    {
        return array_filter([
            'segments' => array_values(array_intersect($this->segments, array_keys(CustomerProfileService::SEGMENTS))),
            'min_orders' => ctype_digit($this->minOrders) ? (int) $this->minOrders : 0,
            'inactive_days' => ctype_digit($this->inactiveDays) ? (int) $this->inactiveDays : 0,
            'active_days' => ctype_digit($this->activeDays) ? (int) $this->activeDays : 0,
        ]);
    }

    private function findCampaign(Company $company, int $id): CrmCampaign
    {
        return CrmCampaign::query()->where('company_id', $company->id)->findOrFail($id);
    }
}
