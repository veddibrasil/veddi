<?php

namespace App\Services\ExternalApi;

use App\Enums\OrderChannel;
use App\Jobs\SendApiWebhookJob;
use App\Models\ApiCredential;
use App\Models\ApiWebhookDelivery;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Webhooks de saída da API de pedidos. Grava um envio por (credencial, event_key) e enfileira o
 * SendApiWebhookJob depois do commit. Pedido: só canal `whatsapp`. Catálogo, cupom e filial:
 * agrupados numa janela (debounce) para não disparar em rajada.
 *
 * Com chave por filial: eventos de pedido e de filial/catálogo vão para a credencial da filial do
 * evento. Eventos de cupom (empresa) vão para todas as credenciais ativas da empresa.
 *
 * Roda fora do request (observers, jobs): toda consulta usa withoutGlobalScopes() + company_id.
 */
class WebhookDispatcher
{
    public const EVENTS = [
        'order.created' => 'Pedido criado pela API.',
        'order.accepted' => 'A loja aceitou o pedido.',
        'order.status_changed' => 'Nova etapa: preparing, ready, out_for_delivery ou delivered.',
        'order.paid' => 'Pagamento online (Pix) confirmado.',
        'order.cancelled' => 'Pedido cancelado ou estornado (com o motivo).',
        'order.payment_expired' => 'O Pix online venceu sem pagamento.',
        'catalog.updated' => 'Mudou o que o cardápio da filial mostra: produto, preço, opção, ou item que pausou, voltou ou acabou o estoque.',
        'coupon.updated' => 'Um cupom foi criado, alterado ou removido.',
        'branch.paused' => 'A filial entrou em pausa.',
        'branch.resumed' => 'A filial saiu da pausa.',
        'branch.updated' => 'Horário, entrega ou formas de pagamento da filial mudaram.',
        'ping' => 'Teste enviado pela tela da integração.',
    ];

    /** Pedido mudou: decide os eventos pelas colunas alteradas (chamado pelo observer). */
    public function orderUpdated(Order $order): void
    {
        if ($order->channel !== OrderChannel::WhatsApp->value) {
            return;
        }

        $events = [];
        if ($order->wasChanged('chat_accepted_at') && $order->chat_accepted_at !== null) {
            $events[] = 'order.accepted';
        }
        // O aceite já leva o status novo (preparing/scheduled) no payload: não repete como status_changed.
        if ($order->wasChanged('status') && $events === []) {
            // Pago na entrega (awaiting_payment → paid no caixa) não vira evento: a etapa segue a mesma.
            $events[] = match (true) {
                in_array($order->status, ['cancelled', 'refunded'], true) => 'order.cancelled',
                $order->status === 'paid' && ! $order->payment_on_delivery => 'order.paid',
                in_array($order->status, ['preparing', 'ready', 'out_for_delivery', 'delivered'], true) => 'order.status_changed',
                default => null,
            };
        }

        foreach (array_unique(array_filter($events)) as $event) {
            $this->forOrder($order, $event);
        }
    }

    public function forOrder(Order $order, string $event): void
    {
        if ($order->channel !== OrderChannel::WhatsApp->value) {
            return;
        }

        $orderId = $order->id;
        $companyId = (int) $order->company_id;
        $branchId = $order->branch_id ? (int) $order->branch_id : null;

        DB::afterCommit(function () use ($orderId, $companyId, $branchId, $event) {
            $credential = $this->credentialFor($companyId, $branchId);
            $order = $credential ? Order::withoutGlobalScopes()->where('company_id', $companyId)->find($orderId) : null;

            if (! $credential || ! $order) {
                return;
            }

            $this->record($credential, $event, "order:{$order->id}:{$event}:{$order->status}", [
                'order' => app(ApiOrderPresenter::class)->present($order),
            ], $order->id);
        });
    }

    /**
     * Toda escrita de estoque invalida o cardápio (inclusive a baixa de cada venda), então o aviso só sai
     * quando muda o que o bot mostra: produto, preço, opção ou se dá para vender. Quantidade não conta.
     */
    public function catalogChanged(int $companyId, int $branchId): void
    {
        $this->debounced($companyId, 'catalog.updated', "branch:{$branchId}", ['branch_id' => $branchId], branchId: $branchId, resolve: function () use ($companyId, $branchId) {
            $branch = Branch::withoutGlobalScopes()->where('company_id', $companyId)->find($branchId);
            if (! $branch) {
                return null;
            }

            $signature = app(ApiCatalog::class)->signature($branch);
            $key = ApiCatalog::signatureKey($branchId);

            if (Cache::get($key) === $signature) {
                return null;
            }

            Cache::put($key, $signature, now()->addDays(7));

            return ['branch_id' => $branchId, 'version' => app(ApiCatalog::class)->menu($branch)['version']];
        });
    }

    /** Cupom é evento de empresa: envia para todas as credenciais ativas (uma por filial). */
    public function couponChanged(int $companyId, string $code): void
    {
        foreach ($this->credentialsFor($companyId) as $credential) {
            $this->debouncedForCredential($credential, 'coupon.updated', 'coupons', ['code' => $code]);
        }
    }

    public function branchChanged(int $companyId, int $branchId, string $event = 'branch.updated'): void
    {
        $this->debounced($companyId, $event, "branch:{$branchId}", ['branch_id' => $branchId], branchId: $branchId);
    }

    /** Envio de teste da tela: sempre um novo, sem debounce. */
    public function ping(ApiCredential $credential): ApiWebhookDelivery
    {
        return $this->record($credential, 'ping', 'ping:'.Str::uuid(), ['message' => 'Webhook da VEDDI configurado.']);
    }

    /** Reenvia um envio que falhou (mesmo delivery_id, para o parceiro deduplicar). */
    public function retry(ApiWebhookDelivery $delivery): void
    {
        $delivery->forceFill(['status' => ApiWebhookDelivery::STATUS_PENDING, 'last_error' => null, 'next_attempt_at' => now()])->save();
        SendApiWebhookJob::dispatch($delivery->id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  (\Closure(): ?array)|null  $resolve  monta o payload depois do commit; null = nada mudou de fato
     *                                              (a janela é liberada para a próxima mudança real).
     */
    private function debounced(int $companyId, string $event, string $scope, array $data, ?int $branchId = null, ?\Closure $resolve = null): void
    {
        if (! config('external_api.enabled')) {
            return;
        }

        $window = max(1, (int) config('external_api.webhooks.debounce_seconds', 60));
        $bucket = intdiv(now()->getTimestamp(), $window);
        $lock = "external-api:webhook:{$companyId}:{$event}:{$scope}:{$bucket}";

        // Um envio por janela: o primeiro abre a janela e o job sai no fim dela, já com o estado final.
        if (! Cache::add($lock, 1, $window * 2)) {
            return;
        }

        DB::afterCommit(function () use ($companyId, $branchId, $event, $scope, $data, $bucket, $window, $lock, $resolve) {
            $credential = $this->credentialFor($companyId, $branchId);
            if (! $credential) {
                return;
            }

            if ($resolve !== null && ($data = $resolve()) === null) {
                Cache::forget($lock);

                return;
            }

            $this->record($credential, $event, "{$event}:{$scope}:{$bucket}", $data, delay: $window);
        });
    }

    /** Debounce para uma credencial já conhecida (sem lookup por empresa). */
    private function debouncedForCredential(ApiCredential $credential, string $event, string $scope, array $data): void
    {
        if (! config('external_api.enabled')) {
            return;
        }

        $window = max(1, (int) config('external_api.webhooks.debounce_seconds', 60));
        $bucket = intdiv(now()->getTimestamp(), $window);
        $lock = "external-api:webhook:{$credential->id}:{$event}:{$scope}:{$bucket}";

        if (! Cache::add($lock, 1, $window * 2)) {
            return;
        }

        DB::afterCommit(function () use ($credential, $event, $scope, $data, $bucket, $window) {
            $this->record($credential, $event, "{$event}:{$scope}:{$bucket}", $data, delay: $window);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function record(ApiCredential $credential, string $event, string $eventKey, array $data, ?int $orderId = null, int $delay = 0): ApiWebhookDelivery
    {
        $deliveryId = (string) Str::uuid();

        $delivery = ApiWebhookDelivery::withoutGlobalScopes()->firstOrCreate(
            ['api_credential_id' => $credential->id, 'event_key' => mb_substr($eventKey, 0, 150)],
            [
                'company_id' => $credential->company_id,
                'order_id' => $orderId,
                'event' => $event,
                'delivery_id' => $deliveryId,
                'payload' => [
                    'id' => $deliveryId,
                    'event' => $event,
                    'api_version' => 'v1',
                    'company_id' => $credential->company_id,
                    'created_at' => now()->toIso8601String(),
                    'data' => $data,
                ],
                'status' => ApiWebhookDelivery::STATUS_PENDING,
                'next_attempt_at' => now()->addSeconds($delay),
            ],
        );

        if ($delivery->wasRecentlyCreated) {
            SendApiWebhookJob::dispatch($delivery->id)->delay(now()->addSeconds($delay));

            Log::channel('external_api')->info('Webhook enfileirado', [
                'delivery_id' => $delivery->id,
                'company_id' => $credential->company_id,
                'event' => $event,
                'order_id' => $orderId,
            ]);
        }

        return $delivery;
    }

    /** Credencial ativa da filial (ou da empresa, quando branchId é null para chaves legado). */
    private function credentialFor(int $companyId, ?int $branchId = null): ?ApiCredential
    {
        if (! config('external_api.enabled')) {
            return null;
        }

        $company = Company::withoutGlobalScopes()->find($companyId);
        if (! $company || ! $company->canUseExternalApi()) {
            return null;
        }

        $branch = $branchId ? Branch::withoutGlobalScopes()->find($branchId) : null;
        $credential = app(ApiCredentialService::class)->activeFor($company, branch: $branch);

        return $credential?->hasWebhook() ? $credential : null;
    }

    /** Todas as credenciais ativas com webhook da empresa (uma por filial + eventuais legado). */
    private function credentialsFor(int $companyId): Collection
    {
        if (! config('external_api.enabled')) {
            return collect();
        }

        $company = Company::withoutGlobalScopes()->find($companyId);
        if (! $company || ! $company->canUseExternalApi()) {
            return collect();
        }

        return app(ApiCredentialService::class)->allActiveFor($company)
            ->filter(fn (ApiCredential $c) => $c->hasWebhook());
    }
}
