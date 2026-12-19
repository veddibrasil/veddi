<?php

namespace App\Livewire\Admin\Crm;

use App\Livewire\Admin\Crm\Concerns\AuthorizesCrm;
use App\Models\CrmCampaign;
use App\Services\Crm\CrmAutomationService;
use App\Services\Crm\CrmCampaignService;
use Livewire\Component;

/** Campanhas de e-mail do CRM (avulsas) e automações (reconquista, pós-primeiro pedido). */
class Campaigns extends Component
{
    use AuthorizesCrm;

    public function mount(): void
    {
        $company = $this->crmCompany('crm.campaigns');
        app(CrmAutomationService::class)->ensureDefaults($company);
    }

    public function toggleAutomation(int $id): void
    {
        $company = $this->crmCompany('crm.campaigns');
        $automation = CrmCampaign::query()
            ->where('company_id', $company->id)
            ->where('kind', CrmCampaign::KIND_AUTOMATION)
            ->findOrFail($id);

        $activate = $automation->status !== CrmCampaignService::STATUS_ACTIVE;

        if ($activate && CrmCampaignService::unknownVariables($automation->email_subject.' '.$automation->email_body) !== []) {
            session()->flash('error', 'Corrija o texto da automação antes de ligar.');

            return;
        }

        $automation->update(['status' => $activate ? CrmCampaignService::STATUS_ACTIVE : CrmCampaignService::STATUS_PAUSED]);
        session()->flash('status', $activate ? "Automação \"{$automation->name}\" ligada." : "Automação \"{$automation->name}\" pausada.");
    }

    public function deleteDraft(int $id): void
    {
        $company = $this->crmCompany('crm.campaigns');

        $deleted = CrmCampaign::query()
            ->where('company_id', $company->id)
            ->where('kind', CrmCampaign::KIND_CAMPAIGN)
            ->where('status', CrmCampaignService::STATUS_DRAFT)
            ->whereKey($id)
            ->delete();

        session()->flash($deleted === 1 ? 'status' : 'error', $deleted === 1 ? 'Rascunho excluído.' : 'Só rascunho pode ser excluído.');
    }

    public function render()
    {
        $company = $this->crmCompany('crm.campaigns');

        $all = CrmCampaign::query()
            ->where('company_id', $company->id)
            ->orderByDesc('id')
            ->get();

        return view('livewire.admin.crm.campaigns', [
            'campaigns' => $all->where('kind', CrmCampaign::KIND_CAMPAIGN)->values(),
            'automations' => $all->where('kind', CrmCampaign::KIND_AUTOMATION)->sortBy('id')->values(),
            'triggers' => CrmCampaign::TRIGGERS,
        ])->layout('layouts.app', ['title' => 'Campanhas']);
    }
}
