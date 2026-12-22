<?php

namespace App\Livewire\Admin\Settings;

use App\Models\ApiCredential;
use App\Models\ApiWebhookDelivery;
use App\Models\Branch;
use App\Models\Company;
use App\Services\ExternalApi\ApiCredentialService;
use App\Services\ExternalApi\WebhookDispatcher;
use App\Services\ExternalApi\WebhookUrlGuard;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Chave da API de pedidos por filial. Cada filial tem sua própria chave e webhook.
 * A chave e o segredo aparecem uma vez; no banco só ficam o hash e o segredo criptografado.
 * Toda ação relê a credencial pela filial selecionada: nada do estado público decide o que é alterado.
 */
class ApiIntegrationSettings extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;

    /** Filial atualmente selecionada na tela. */
    #[Locked]
    public int $selectedBranchId = 0;

    /** Chave recém-gerada: só nesta resposta, nunca vai para a sessão nem para o banco em texto. */
    #[Locked]
    public ?string $plainToken = null;

    #[Locked]
    public ?string $plainSecret = null;

    public string $webhookUrl = '';

    public function mount(?int $initialBranchId = null): void
    {
        abort_unless($this->company()->canUseExternalApi(), 404);

        $branches = $this->branches();
        $selected = ($initialBranchId ? $branches->firstWhere('id', $initialBranchId) : null) ?? $branches->first();
        $this->selectedBranchId = $selected?->id ?? 0;
        $this->webhookUrl = (string) $this->credential()?->webhook_url;
    }

    public function selectBranch(int $branchId): void
    {
        abort_unless($this->branches()->contains('id', $branchId), 403);

        $this->selectedBranchId = $branchId;
        $this->plainToken = $this->plainSecret = null;
        $this->webhookUrl = (string) $this->credential()?->webhook_url;
        unset($this->credentialData, $this->deliveries);
    }

    public function generate(ApiCredentialService $service): void
    {
        $branch = $this->selectedBranch();
        $issued = $service->issue($this->company(), auth()->user(), 'WhatsApp', $branch);
        $this->plainToken = $issued['token'];
        $this->plainSecret = null;
        unset($this->credentialData);

        Log::channel('external_api')->info('API: chave gerada no painel', [
            'company_id' => $this->company()->id,
            'branch_id' => $branch?->id,
            'credential_id' => $issued['credential']->id,
            'user_id' => auth()->id(),
        ]);
        session()->flash('status', 'Chave gerada. Copie agora: ela não aparece de novo. A chave anterior deixou de funcionar.');
    }

    public function revoke(ApiCredentialService $service): void
    {
        $branch = $this->selectedBranch();
        $count = $service->revokeFor($this->company(), $branch);
        $this->plainToken = $this->plainSecret = null;
        unset($this->credentialData);

        Log::channel('external_api')->info('API: chave revogada no painel', [
            'company_id' => $this->company()->id,
            'branch_id' => $branch?->id,
            'revoked' => $count,
            'user_id' => auth()->id(),
        ]);
        session()->flash('status', 'Chave revogada. O sistema externo não consegue mais acessar a loja.');
    }

    public function saveWebhook(ApiCredentialService $service, WebhookUrlGuard $guard): void
    {
        $credential = $this->credential();
        if (! $credential) {
            $this->addError('webhookUrl', 'Gere a chave antes de configurar o webhook.');

            return;
        }

        $url = trim($this->webhookUrl);
        if ($url !== '' && ($refusal = $guard->refusal($url))) {
            $this->addError('webhookUrl', $refusal);

            return;
        }

        $this->resetErrorBag('webhookUrl');
        $secret = $service->updateWebhookUrl($credential, $url === '' ? null : $url);
        $this->plainSecret = $secret;
        unset($this->credentialData);

        session()->flash('status', match (true) {
            $url === '' => 'Webhook removido. O sistema externo precisa consultar os pedidos por GET.',
            $secret !== null => 'Webhook salvo. Copie o segredo de assinatura agora: ele não aparece de novo.',
            default => 'Webhook salvo.',
        });
    }

    public function rotateSecret(ApiCredentialService $service): void
    {
        $credential = $this->credential();
        if (! $credential?->webhook_url) {
            return;
        }

        $this->plainSecret = $service->rotateWebhookSecret($credential);
        session()->flash('status', 'Segredo novo gerado. Atualize no sistema externo: o anterior deixou de valer.');
    }

    public function sendPing(WebhookDispatcher $dispatcher): void
    {
        $credential = $this->credential();
        if (! $credential?->hasWebhook()) {
            session()->flash('error', 'Configure a URL do webhook antes de enviar o teste.');

            return;
        }

        $dispatcher->ping($credential);
        unset($this->deliveries);
        session()->flash('status', 'Teste enfileirado. O resultado aparece na lista de envios em instantes.');
    }

    public function retry(int $deliveryId, WebhookDispatcher $dispatcher): void
    {
        $delivery = ApiWebhookDelivery::withoutGlobalScopes()
            ->where('company_id', $this->company()->id)
            ->whereKey($deliveryId)
            ->first();

        if (! $delivery || $delivery->status === ApiWebhookDelivery::STATUS_SENT) {
            return;
        }

        $dispatcher->retry($delivery);
        unset($this->deliveries);
        session()->flash('status', 'Reenvio enfileirado.');
    }

    public function refreshDeliveries(): void
    {
        unset($this->deliveries);
    }

    /** @return array<string, mixed>|null */
    #[Computed]
    public function credentialData(): ?array
    {
        $credential = $this->credential();

        return $credential ? [
            'key_prefix' => $credential->key_prefix,
            'created_at' => $credential->created_at,
            'last_used_at' => $credential->last_used_at,
            'webhook_url' => $credential->webhook_url,
            'has_secret' => filled($credential->webhook_secret),
        ] : null;
    }

    #[Computed]
    public function deliveries()
    {
        $credential = $this->credential();

        if (! $credential) {
            return collect();
        }

        return ApiWebhookDelivery::withoutGlobalScopes()
            ->where('api_credential_id', $credential->id)
            ->latest('id')
            ->limit(50)
            ->get(['id', 'event', 'order_id', 'status', 'attempts', 'response_code', 'last_error', 'sent_at', 'created_at']);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<Branch> */
    #[Computed]
    public function branches()
    {
        return Branch::withoutGlobalScopes()
            ->where('company_id', $this->company()->id)
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    public function render()
    {
        return view('livewire.admin.settings.api-integration-settings', [
            'baseUrl' => url('/api/v1'),
            'mcpUrl' => url('/mcp/v1'),
            'docsUrl' => url('/docs/api'),
            'openapiUrl' => url('/api/v1/openapi.yaml'),
        ])->layout('layouts.app', ['title' => 'API de pedidos (WhatsApp)']);
    }

    private function company(): Company
    {
        return app('current.company');
    }

    private function selectedBranch(): ?Branch
    {
        return $this->selectedBranchId
            ? $this->branches()->firstWhere('id', $this->selectedBranchId)
            : null;
    }

    private function credential(): ?ApiCredential
    {
        $branch = $this->selectedBranch();

        return app(ApiCredentialService::class)->activeFor($this->company(), branch: $branch);
    }
}
