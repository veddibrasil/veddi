<?php

namespace App\Services\Crm;

use App\Models\Company;
use App\Models\CrmCampaign;
use App\Models\CrmCampaignRecipient;
use App\Models\Order;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Automações do CRM e atribuição de pedidos às campanhas.
 *
 * - reconquista: cliente que entrou em "em risco" recebe uma vez (unique por automação);
 * - depois do primeiro pedido: cliente com 1 pedido feito entre 1 e 3 dias atrás;
 * - atribuição: pedido próprio confirmado até N dias depois do último e-mail enviado ao cliente
 *   (último toque), um pedido por envio e um envio por pedido.
 */
class CrmAutomationService
{
    public const DEFAULTS = [
        CrmCampaign::TRIGGER_WINBACK => [
            'name' => 'Reconquista',
            'subject' => 'Sentimos sua falta, {{primeiro_nome}}!',
            'body' => "Oi, {{primeiro_nome}}!\n\nFaz um tempinho que você não pede na {{loja}}. Que tal matar a saudade hoje?\n\nO cardápio está te esperando.",
        ],
        CrmCampaign::TRIGGER_POST_FIRST_ORDER => [
            'name' => 'Depois do primeiro pedido',
            'subject' => 'Obrigado pelo seu primeiro pedido, {{primeiro_nome}}!',
            'body' => "Oi, {{primeiro_nome}}!\n\nObrigado por pedir na {{loja}}. Esperamos que tenha gostado.\n\nQuando bater a fome de novo, é só chamar.",
        ],
    ];

    public function __construct(
        private CustomerAudienceResolver $audience,
        private CrmCampaignService $campaigns,
    ) {}

    /** Cria (pausadas) as automações que a empresa ainda não tem. */
    public function ensureDefaults(Company $company): void
    {
        foreach (self::DEFAULTS as $trigger => $default) {
            CrmCampaign::query()->firstOrCreate(
                ['company_id' => $company->id, 'kind' => CrmCampaign::KIND_AUTOMATION, 'automation_trigger' => $trigger],
                [
                    'name' => $default['name'],
                    'channel' => 'email',
                    'email_subject' => $default['subject'],
                    'email_body' => $default['body'],
                    'status' => CrmCampaignService::STATUS_PAUSED,
                ],
            );
        }
    }

    /** Roda as automações ativas. Devolve quantos clientes entraram na fila. */
    public function run(): int
    {
        $queued = 0;

        CrmCampaign::query()
            ->where('kind', CrmCampaign::KIND_AUTOMATION)
            ->where('status', CrmCampaignService::STATUS_ACTIVE)
            ->orderBy('id')
            ->get()
            ->each(function (CrmCampaign $automation) use (&$queued) {
                $company = Company::find($automation->company_id);

                if (! CrmAccess::enabledFor($company) || ! $company->active) {
                    return;
                }

                $queued += $this->runOne($automation);
            });

        return $queued;
    }

    public function runOne(CrmCampaign $automation): int
    {
        $query = $this->audience->query((int) $automation->company_id, []);

        match ($automation->automation_trigger) {
            CrmCampaign::TRIGGER_WINBACK => $query->where('customers.rfm_segment', CustomerProfileService::SEGMENT_AT_RISK),
            CrmCampaign::TRIGGER_POST_FIRST_ORDER => $query
                ->where('customers.orders_count_cached', 1)
                ->whereBetween('customers.first_order_at', [now()->subDays(3), now()->subDay()]),
            default => $query->whereRaw('1 = 0'),
        };

        return $this->campaigns->enqueue($automation, $query, (int) config('crm.max_recipients_per_campaign', 5000));
    }

    /** Liga pedidos às campanhas (último toque). Devolve quantos pedidos foram atribuídos. */
    public function attributeConversions(): int
    {
        $days = max(1, (int) config('crm.attribution_days', 7));
        $attributed = 0;

        Order::withoutGlobalScopes()
            ->whereNotNull('customer_id')
            ->where('created_at', '>=', now()->subDays($days + 1))
            ->whereIn('status', Order::CONFIRMED_STATUSES)
            ->whereIn('channel', CustomerProfileService::ownChannels())
            ->whereNull('staff_user_id')
            ->whereExists(function ($sub) use ($days) {
                $sub->select(DB::raw(1))
                    ->from('crm_campaign_recipients as r')
                    ->whereColumn('r.company_id', 'orders.company_id')
                    ->whereColumn('r.customer_id', 'orders.customer_id')
                    ->where('r.status', 'sent')
                    ->where('r.sent_at', '>=', now()->subDays($days * 2 + 1));
            })
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('crm_campaign_recipients as r2')
                    ->whereColumn('r2.converted_order_id', 'orders.id');
            })
            ->select(['id', 'company_id', 'customer_id', 'total', 'created_at'])
            ->chunkById(500, function ($orders) use ($days, &$attributed) {
                foreach ($orders as $order) {
                    $recipient = CrmCampaignRecipient::query()
                        ->where('company_id', $order->company_id)
                        ->where('customer_id', $order->customer_id)
                        ->where('status', 'sent')
                        ->whereNull('converted_order_id')
                        ->where('sent_at', '<=', $order->created_at)
                        ->where('sent_at', '>=', $order->created_at->copy()->subDays($days))
                        ->orderByDesc('sent_at')
                        ->orderByDesc('id')
                        ->first();

                    if (! $recipient) {
                        continue;
                    }

                    $revenue = max(0, Money::toCents($order->total));
                    $updated = CrmCampaignRecipient::whereKey($recipient->id)
                        ->whereNull('converted_order_id')
                        ->update([
                            'converted_order_id' => $order->id,
                            'converted_at' => $order->created_at,
                            'attributed_revenue_cents' => $revenue,
                            'updated_at' => now(),
                        ]);

                    if ($updated === 1) {
                        CrmCampaign::whereKey($recipient->campaign_id)->incrementEach([
                            'attributed_orders_count' => 1,
                            'attributed_revenue_cents' => $revenue,
                        ]);
                        $attributed++;
                    }
                }
            });

        return $attributed;
    }
}
