<?php

namespace App\Jobs;

use App\Models\ApiCredential;
use App\Models\ApiWebhookDelivery;
use App\Services\ExternalApi\WebhookSigner;
use App\Services\ExternalApi\WebhookUrlGuard;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Envia um webhook da API de pedidos ao sistema externo, assinado com o segredo da chave.
 * 2xx = entregue; 408, 429, 5xx e falha de rede = retenta com backoff; outro 4xx = falha
 * permanente. Nunca loga corpo, URL completa nem segredo: só ids, evento e código HTTP.
 */
class SendApiWebhookJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $deliveryId)
    {
        $this->onQueue('default');
        $this->afterCommit();
        $this->tries = (int) config('external_api.webhooks.tries', 8);
    }

    public function uniqueId(): string
    {
        return (string) $this->deliveryId;
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return (array) config('external_api.webhooks.backoff', [30, 120, 300, 900, 1800, 3600]);
    }

    public function handle(WebhookUrlGuard $guard): void
    {
        $delivery = ApiWebhookDelivery::withoutGlobalScopes()->find($this->deliveryId);

        if (! $delivery || $delivery->status === ApiWebhookDelivery::STATUS_SENT) {
            return;
        }

        $credential = $this->credentialFor($delivery);
        if (! $credential) {
            $this->markFailed($delivery, 'Integração desativada ou sem URL de webhook.');

            return;
        }

        if ($refusal = $guard->refusal($credential->webhook_url)) {
            $this->markFailed($delivery, 'URL recusada: '.$refusal);

            return;
        }

        $body = json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = time();
        $delivery->forceFill(['attempts' => $delivery->attempts + 1])->save();

        try {
            $response = Http::timeout((int) config('external_api.webhooks.timeout', 10))
                ->connectTimeout(5)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders([
                    'User-Agent' => 'VEDDI-Webhooks/1.0',
                    'X-Veddi-Event' => $delivery->event,
                    'X-Veddi-Delivery' => $delivery->delivery_id,
                    'X-Veddi-Timestamp' => (string) $timestamp,
                    'X-Veddi-Signature' => WebhookSigner::sign((string) $credential->webhook_secret, $timestamp, $body),
                ])
                ->withBody($body, 'application/json')
                ->post($credential->webhook_url);
        } catch (ConnectionException $e) {
            $this->retryLater($delivery, null, 'Sem conexão com o destino.');

            return;
        }

        $code = $response->status();

        if ($response->successful()) {
            $delivery->forceFill(['status' => ApiWebhookDelivery::STATUS_SENT, 'response_code' => $code, 'last_error' => null, 'sent_at' => now(), 'next_attempt_at' => null])->save();
            Log::channel('external_api')->info('Webhook entregue', $this->context($delivery, $code));

            return;
        }

        if ($code === 408 || $code === 429 || $code >= 500) {
            $this->retryLater($delivery, $code, "HTTP {$code}");

            return;
        }

        $this->markFailed($delivery, "HTTP {$code}", $code);
    }

    public function failed(?Throwable $exception): void
    {
        $delivery = ApiWebhookDelivery::withoutGlobalScopes()->find($this->deliveryId);

        if ($delivery && $delivery->status !== ApiWebhookDelivery::STATUS_SENT) {
            $delivery->forceFill(['status' => ApiWebhookDelivery::STATUS_FAILED, 'next_attempt_at' => null])->save();
            Log::channel('external_api')->warning('Webhook esgotou as tentativas', $this->context($delivery, $delivery->response_code));
        }
    }

    /** Envio feito antes de girar a chave segue para a URL/segredo da chave ativa da empresa. */
    private function credentialFor(ApiWebhookDelivery $delivery): ?ApiCredential
    {
        $credential = ApiCredential::withoutGlobalScopes()->find($delivery->api_credential_id);

        if (! $credential?->isUsable()) {
            $credential = ApiCredential::withoutGlobalScopes()
                ->where('company_id', $delivery->company_id)
                ->whereNull('revoked_at')->where('active', true)
                ->latest('id')->first();
        }

        return $credential?->hasWebhook() && $credential->company?->canUseExternalApi() ? $credential : null;
    }

    private function retryLater(ApiWebhookDelivery $delivery, ?int $code, string $error): void
    {
        $backoff = $this->backoff();
        $wait = (int) ($backoff[min($this->attempts() - 1, count($backoff) - 1)] ?? 60);
        $delivery->forceFill(['response_code' => $code, 'last_error' => $error, 'next_attempt_at' => now()->addSeconds($wait)])->save();

        Log::channel('external_api')->info('Webhook será reenviado', $this->context($delivery, $code));

        throw new RuntimeException("Webhook {$delivery->id}: {$error}");
    }

    private function markFailed(ApiWebhookDelivery $delivery, string $error, ?int $code = null): void
    {
        $delivery->forceFill(['status' => ApiWebhookDelivery::STATUS_FAILED, 'response_code' => $code, 'last_error' => mb_substr($error, 0, 255), 'next_attempt_at' => null])->save();

        Log::channel('external_api')->warning('Webhook recusado', $this->context($delivery, $code));
    }

    /** @return array<string, mixed> */
    private function context(ApiWebhookDelivery $delivery, ?int $code): array
    {
        return [
            'delivery_id' => $delivery->id,
            'company_id' => $delivery->company_id,
            'order_id' => $delivery->order_id,
            'event' => $delivery->event,
            'attempts' => $delivery->attempts,
            'response_code' => $code,
        ];
    }
}
