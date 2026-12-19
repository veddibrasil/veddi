<?php

namespace App\Jobs;

use App\Contracts\EmailMarketingProviderInterface;
use App\Models\CrmCampaignRecipient;
use App\Services\Crm\CrmCampaignService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Envia o e-mail de CRM de um cliente. Idempotente: só sai de "queued" (reserva condicional). */
class SendCrmCampaignEmailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public int $recipientId)
    {
        $this->onQueue(config('crm.queue'));
    }

    public function handle(CrmCampaignService $campaigns, EmailMarketingProviderInterface $provider): void
    {
        $campaigns->send($this->recipientId, $provider);
    }

    /** Desistiu de vez: quem ficou na fila vira falha (nunca reenvia sozinho). */
    public function failed(?Throwable $exception = null): void
    {
        $recipient = CrmCampaignRecipient::with('campaign')->find($this->recipientId);

        if ($recipient?->campaign) {
            app(CrmCampaignService::class)->markFailed($recipient, $recipient->campaign, 'Envio desistido após várias tentativas.');
        }
    }
}
