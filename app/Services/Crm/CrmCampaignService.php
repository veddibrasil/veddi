<?php

namespace App\Services\Crm;

use App\Contracts\EmailMarketingProviderInterface;
use App\DTOs\RenderedEmailData;
use App\Exceptions\EmailProviderException;
use App\Jobs\SendCrmCampaignEmailJob;
use App\Models\Company;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\Customer;
use App\Models\CustomerEmailSuppression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Campanhas e automações de e-mail do CRM do restaurante.
 *
 * Conteúdo é texto puro digitado pelo lojista: nunca vira Blade nem HTML. As variáveis são só as
 * da lista fechada e entram já como texto (o Blade do layout escapa na saída). Um envio por
 * cliente por campanha (unique campaign_id+customer_id, reserva queued -> sending com UPDATE
 * condicional, Idempotency-Key no provedor). Consentimento é conferido ao montar o público e de
 * novo antes de cada envio.
 */
class CrmCampaignService
{
    public const VARIABLES = [
        'nome' => 'Nome do cliente',
        'primeiro_nome' => 'Primeiro nome do cliente',
        'loja' => 'Nome da loja',
        'link_cardapio' => 'Link do cardápio',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_CANCELLED = 'cancelled';

    public function __construct(private CustomerAudienceResolver $audience) {}

    /** Dispara uma campanha avulsa (rascunho -> enviando). Devolve quantos clientes entraram na fila. */
    public function dispatch(CrmCampaign $campaign): int
    {
        if ($campaign->isAutomation()) {
            throw new RuntimeException('Automação não é disparada manualmente.');
        }

        $this->assertReady($campaign);

        $audienceQuery = $this->audience->query((int) $campaign->company_id, (array) $campaign->segment_filter);

        if (! (clone $audienceQuery)->exists()) {
            throw new RuntimeException('Nenhum cliente do público aceita e-mail agora.');
        }

        $claimed = CrmCampaign::whereKey($campaign->id)
            ->where('status', self::STATUS_DRAFT)
            ->update(['status' => self::STATUS_SENDING, 'sent_at' => now(), 'updated_at' => now()]);

        if ($claimed !== 1) {
            return 0;
        }

        $campaign->refresh();
        $queued = $this->enqueue($campaign, $audienceQuery, (int) config('crm.max_recipients_per_campaign', 5000));

        $this->finishIfDone($campaign);

        Log::channel('marketing')->info('CRM: campanha disparada', [
            'company_id' => $campaign->company_id,
            'campaign_id' => $campaign->id,
            'recipients' => $queued,
        ]);

        return $queued;
    }

    /**
     * Coloca na fila os clientes da consulta que ainda não estão na campanha. Usado pela campanha
     * avulsa e pelas automações (que rodam de tempos em tempos sobre a mesma campanha).
     */
    public function enqueue(CrmCampaign $campaign, Builder $customers, ?int $limit = null): int
    {
        $ids = $customers
            ->whereNotExists(function ($sub) use ($campaign) {
                $sub->select(DB::raw(1))
                    ->from('crm_campaign_recipients as ccr')
                    ->where('ccr.campaign_id', $campaign->id)
                    ->whereColumn('ccr.customer_id', 'customers.id');
            })
            ->orderBy('customers.id')
            ->when($limit, fn ($q) => $q->limit($limit))
            ->get(['customers.id', 'customers.email'])
            ->all();

        $queued = 0;

        foreach (array_chunk($ids, 500) as $chunk) {
            $now = now();
            $inserted = DB::table('crm_campaign_recipients')->insertOrIgnore(array_map(fn (Customer $customer) => [
                'company_id' => $campaign->company_id,
                'campaign_id' => $campaign->id,
                'customer_id' => $customer->id,
                'destination_hash' => hash('sha256', CustomerEmailSuppression::normalize((string) $customer->email)),
                'status' => 'queued',
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));

            $queued += $inserted;

            CrmCampaignRecipient::query()
                ->where('campaign_id', $campaign->id)
                ->whereIn('customer_id', array_map(fn (Customer $customer) => $customer->id, $chunk))
                ->where('status', 'queued')
                ->pluck('id')
                ->each(fn (int $id) => SendCrmCampaignEmailJob::dispatch($id));
        }

        if ($queued > 0) {
            CrmCampaign::whereKey($campaign->id)->increment('recipients_count', $queued);
        }

        return $queued;
    }

    /**
     * Envia o e-mail de um destinatário. Erro temporário do provedor devolve para a fila e
     * relança (o job tenta de novo); erro permanente marca falha.
     */
    public function send(int $recipientId, EmailMarketingProviderInterface $provider): void
    {
        $recipient = CrmCampaignRecipient::with('campaign')->find($recipientId);
        $campaign = $recipient?->campaign;

        if (! $recipient || ! $campaign || $recipient->status !== 'queued') {
            return;
        }

        $company = Company::find($campaign->company_id);
        $customer = Customer::withoutGlobalScopes()
            ->where('company_id', $campaign->company_id)
            ->find($recipient->customer_id);

        $sendable = in_array($campaign->status, [self::STATUS_SENDING, self::STATUS_ACTIVE], true)
            && $company
            && $company->active
            && CrmAccess::enabledFor($company)
            && $customer
            && $this->audience->stillEligible($customer);

        if (! $sendable) {
            CrmCampaignRecipient::whereKey($recipient->id)->where('status', 'queued')
                ->update(['status' => 'skipped', 'updated_at' => now()]);
            $this->finishIfDone($campaign);

            return;
        }

        $claimed = CrmCampaignRecipient::whereKey($recipient->id)
            ->where('status', 'queued')
            ->update(['status' => 'sending', 'updated_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        try {
            $messageId = $provider->send($this->render($campaign, $company, $customer, $recipient));
        } catch (EmailProviderException $e) {
            if ($e->permanent) {
                $this->markFailed($recipient, $campaign, 'Endereço recusado pelo provedor.');

                return;
            }

            CrmCampaignRecipient::whereKey($recipient->id)->where('status', 'sending')
                ->update(['status' => 'queued', 'error' => 'Falha temporária no envio.', 'updated_at' => now()]);

            throw $e;
        }

        CrmCampaignRecipient::whereKey($recipient->id)->update([
            'status' => 'sent',
            'provider_message_id' => Str::limit($messageId, 190, ''),
            'error' => null,
            'sent_at' => now(),
            'updated_at' => now(),
        ]);
        CrmCampaign::whereKey($campaign->id)->increment('sent_count');

        $this->finishIfDone($campaign);
    }

    public function markFailed(CrmCampaignRecipient $recipient, CrmCampaign $campaign, string $reason): void
    {
        $updated = CrmCampaignRecipient::whereKey($recipient->id)
            ->whereIn('status', ['queued', 'sending'])
            ->update(['status' => 'failed', 'error' => Str::limit($reason, 250), 'updated_at' => now()]);

        if ($updated === 1) {
            CrmCampaign::whereKey($campaign->id)->increment('failed_count');

            Log::channel('marketing')->warning('CRM: envio falhou', [
                'company_id' => $campaign->company_id,
                'campaign_id' => $campaign->id,
                'recipient_id' => $recipient->id,
            ]);
        }

        $this->finishIfDone($campaign);
    }

    /** Campanha avulsa sem ninguém na fila vira enviada (automação segue ativa). */
    public function finishIfDone(CrmCampaign $campaign): void
    {
        if ($campaign->isAutomation()) {
            return;
        }

        $pending = CrmCampaignRecipient::where('campaign_id', $campaign->id)
            ->whereIn('status', ['queued', 'sending'])
            ->exists();

        if (! $pending) {
            CrmCampaign::whereKey($campaign->id)
                ->where('status', self::STATUS_SENDING)
                ->update(['status' => self::STATUS_SENT, 'updated_at' => now()]);
        }
    }

    /** Monta o e-mail final (texto do lojista, variáveis da lista fechada, link de descadastro). */
    public function render(CrmCampaign $campaign, Company $company, Customer $customer, ?CrmCampaignRecipient $recipient): RenderedEmailData
    {
        $values = $this->values($company, $customer);
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $this->replace((string) $campaign->email_subject, $values)) ?? '');
        $body = $this->replace((string) $campaign->email_body, $values);
        $paragraphs = array_values(array_filter(
            array_map('trim', preg_split('/\R{2,}/', str_replace("\r", '', $body)) ?: []),
            fn (string $p) => $p !== '',
        ));

        $unsubscribeUrl = $recipient
            ? URL::signedRoute('crm.unsubscribe', ['recipient' => $recipient->id])
            : url('/');

        $html = view('emails.crm.campaign', [
            'companyName' => $company->name,
            'subject' => $subject,
            'paragraphs' => $paragraphs,
            'menuUrl' => $values['link_cardapio'],
            'unsubscribeUrl' => $unsubscribeUrl,
        ])->render();

        $text = $body."\n\nVer cardápio: ".$values['link_cardapio']
            ."\n\nVocê recebe este e-mail porque autorizou novidades de ".$company->name.'. Para sair: '.$unsubscribeUrl;

        $headers = [];
        $tags = ['crm_campaign_id' => (string) $campaign->id];

        if ($recipient) {
            $headers = [
                'List-Unsubscribe' => '<'.$unsubscribeUrl.'>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ];
            $tags['crm_recipient_id'] = (string) $recipient->id;
        }

        $fromName = trim(preg_replace('/[\r\n"<>]+/', ' ', (string) $company->name) ?? '') ?: (string) config('marketing.from.name');
        $replyTo = filter_var($company->email, FILTER_VALIDATE_EMAIL) ? $company->email : null;

        return new RenderedEmailData(
            toEmail: (string) $customer->email,
            toName: $customer->name ?: null,
            fromEmail: (string) config('marketing.from.address'),
            fromName: Str::limit($fromName, 60, ''),
            replyTo: $replyTo,
            subject: Str::limit($subject, 150, ''),
            html: $html,
            text: $text,
            headers: $headers,
            tags: $tags,
            idempotencyKey: $recipient ? 'crm-recipient-'.$recipient->id : null,
        );
    }

    /** Variáveis usadas no texto que não existem (mostradas como erro no formulário). */
    public static function unknownVariables(string $text): array
    {
        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $text, $matches);

        return array_values(array_diff(array_unique($matches[1]), array_keys(self::VARIABLES)));
    }

    public function menuUrl(Company $company): string
    {
        return route('chat.company', ['company' => $company->slug]);
    }

    /** @return array<string, string> */
    private function values(Company $company, Customer $customer): array
    {
        $name = trim((string) $customer->name);

        return [
            'nome' => $name !== '' ? $name : 'cliente',
            'primeiro_nome' => $name !== '' ? Str::before($name, ' ') : 'cliente',
            'loja' => (string) $company->name,
            'link_cardapio' => $this->menuUrl($company),
        ];
    }

    /** @param  array<string, string>  $values */
    private function replace(string $text, array $values): string
    {
        return preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\}\}/',
            fn (array $m) => array_key_exists($m[1], $values) ? $values[$m[1]] : $m[0],
            $text,
        ) ?? $text;
    }

    private function assertReady(CrmCampaign $campaign): void
    {
        if (blank($campaign->email_subject) || blank($campaign->email_body)) {
            throw new RuntimeException('Preencha o assunto e o texto do e-mail.');
        }

        $unknown = self::unknownVariables($campaign->email_subject.' '.$campaign->email_body);

        if ($unknown !== []) {
            throw new RuntimeException('Variável desconhecida: {{'.$unknown[0].'}}.');
        }
    }
}
