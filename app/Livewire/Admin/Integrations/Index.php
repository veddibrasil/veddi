<?php

namespace App\Livewire\Admin\Integrations;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Food99Integration;
use App\Models\IfoodIntegration;
use App\Models\KeetaIntegration;
use Livewire\Component;

class Index extends Component
{
    /** @var array<int, array{key: string, name: string, description: string, icon: string, state: string, status: string, route: string|null}> */
    public array $integrations = [];

    public function mount(): void
    {
        $company = app('current.company');

        abort_unless($company->canUseMarketplaceIntegrations(), 403, 'Módulo de Integrações não está habilitado para esta empresa.');

        // Pausada ou aguardando reconexão continua sendo uma filial ligada ao iFood: o card mostra
        // que precisa de atenção em vez de "Não conectado".
        $integrations = IfoodIntegration::where('company_id', $company->id)
            ->whereNotNull('merchant_id')
            ->get(['status']);
        $connected = $integrations->where('status', 'active')->count();
        $attention = $integrations->whereIn('status', ['paused', 'reauthorization_required'])->count();
        $branches = Branch::where('company_id', $company->id)->count();

        $this->integrations = [
            [
                'key' => 'ifood',
                'name' => 'iFood',
                'description' => 'Receba pedidos do iFood direto no painel, com cardápio e status sincronizados automaticamente.',
                'icon' => 'link',
                'state' => match (true) {
                    $attention > 0 => 'attention',
                    $connected > 0 => 'connected',
                    default => 'disconnected',
                },
                'status' => match (true) {
                    $attention > 0 => $attention === 1 ? '1 filial precisa de atenção' : "{$attention} filiais precisam de atenção",
                    $connected > 0 => "{$connected} de {$branches} ".($branches === 1 ? 'filial conectada' : 'filiais conectadas'),
                    default => 'Nenhuma filial conectada',
                },
                'route' => route('admin.settings.ifood'),
            ],
        ];

        if ($company->canUseFood99Integration()) {
            $this->integrations[] = $this->food99Card($company->id, $branches);
        }

        if ($company->canUseKeetaIntegration()) {
            $this->integrations[] = $this->keetaCard($company->id, $branches);
        }

        if ($company->canUseExternalApi()) {
            $this->integrations[] = $this->externalApiCard($company);
        }
    }

    /** API de pedidos para sistema externo (WhatsApp): uma chave por filial. */
    private function externalApiCard(Company $company): array
    {
        // Com chave por filial: busca qualquer chave ativa da empresa para o status do card.
        $credentials = app(\App\Services\ExternalApi\ApiCredentialService::class)->allActiveFor($company);
        $credential = $credentials->first();
        $activeCount = $credentials->count();

        $failing = $credentials->isNotEmpty() ? \App\Models\ApiWebhookDelivery::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('status', \App\Models\ApiWebhookDelivery::STATUS_FAILED)
            ->where('created_at', '>=', now()->subDay())
            ->exists() : false;

        return [
            'key' => 'external-api',
            'name' => 'API de pedidos (WhatsApp)',
            'description' => 'Conecte um sistema de atendimento por WhatsApp para vender com o cardápio, preços e pedidos do VEDDI.',
            'icon' => 'code-bracket',
            'state' => match (true) {
                $failing => 'attention',
                $credentials->isNotEmpty() => 'connected',
                default => 'disconnected',
            },
            'status' => match (true) {
                $failing => 'Webhook com falha nas últimas 24 h',
                $activeCount > 1 => "{$activeCount} filiais com chave ativa",
                $credential?->last_used_at !== null => 'Chave ativa · último uso '.$credential->last_used_at->diffForHumans(),
                $credential !== null => 'Chave ativa, ainda não usada',
                default => 'Nenhuma chave gerada',
            },
            'route' => route('admin.settings.api'),
        ];
    }

    private function keetaCard(int $companyId, int $branches): array
    {
        $integrations = KeetaIntegration::where('company_id', $companyId)->whereNotNull('keeta_merchant_id')->get(['status']);
        $connected = $integrations->where('status', KeetaIntegration::STATUS_ACTIVE)->count();
        $attention = $integrations->whereIn('status', [KeetaIntegration::STATUS_PAUSED, KeetaIntegration::STATUS_ERROR, KeetaIntegration::STATUS_REVOKED])->count();

        return [
            'key' => 'keeta',
            'name' => 'Keeta',
            'description' => 'Receba pedidos da Keeta no painel com aceite automático e cardápio sincronizado com o VEDDI.',
            'icon' => 'shopping-bag',
            'state' => match (true) {
                $attention > 0 => 'attention',
                $connected > 0 => 'connected',
                default => 'disconnected',
            },
            'status' => match (true) {
                $attention > 0 => $attention === 1 ? '1 filial precisa de atenção' : "{$attention} filiais precisam de atenção",
                $connected > 0 => "{$connected} de {$branches} ".($branches === 1 ? 'filial conectada' : 'filiais conectadas'),
                default => 'Nenhuma filial conectada',
            },
            'route' => route('admin.settings.keeta'),
        ];
    }

    private function food99Card(int $companyId, int $branches): array
    {
        $integrations = Food99Integration::where('company_id', $companyId)->whereNotNull('shop_id')->get(['status']);
        $connected = $integrations->where('status', Food99Integration::STATUS_ACTIVE)->count();
        $attention = $integrations->whereIn('status', [Food99Integration::STATUS_PAUSED, Food99Integration::STATUS_ERROR])->count();

        return [
            'key' => '99food',
            'name' => '99Food',
            'description' => 'Receba pedidos da 99Food no painel, aceite em até 5 minutos e mantenha cardápio e loja sincronizados.',
            'icon' => 'truck',
            'state' => match (true) {
                $attention > 0 => 'attention',
                $connected > 0 => 'connected',
                default => 'disconnected',
            },
            'status' => match (true) {
                $attention > 0 => $attention === 1 ? '1 filial precisa de atenção' : "{$attention} filiais precisam de atenção",
                $connected > 0 => "{$connected} de {$branches} ".($branches === 1 ? 'filial conectada' : 'filiais conectadas'),
                default => 'Nenhuma filial conectada',
            },
            'route' => route('admin.settings.99food'),
        ];
    }

    public function render()
    {
        return view('livewire.admin.integrations.index')
            ->layout('layouts.app', ['title' => 'Integrações']);
    }
}
