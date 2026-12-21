<?php

namespace App\Console\Commands;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiUsageLog;
use App\Models\Company;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\Ai\Assistant;
use App\Services\Ai\Tools\CmvAndLossesTool;
use App\Services\Ai\Tools\OperationalHealthTool;
use App\Services\Ai\Tools\SalesSummaryTool;
use App\Services\Messaging\WhatsAppService;
use App\Support\CompanyFeature;
use App\Support\Stock\StockNavigation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Resumo diário da Veddi IA (N4) para o primeiro administrador da empresa, uma vez por dia
 * (`ai_usage_logs` único por empresa e data), e expurgo das conversas com mais de 90 dias.
 */
class AiDailyDigest extends Command
{
    protected $signature = 'ai:send-daily-digest';

    protected $description = 'Resumo diário de gestão da Veddi IA e expurgo das conversas antigas';

    public function handle(Assistant $assistant, WhatsAppService $whatsapp): int
    {
        $failures = 0;

        foreach (Company::withoutGlobalScopes()->lazyById() as $company) {
            $this->purge($company);

            if (! $company->active || ! CompanyFeature::enabled('ai', $company->id)) {
                continue;
            }

            $owner = $company->users()
                ->wherePivot('role', 'company_admin')
                ->orderByRaw('CASE WHEN email_verified_at IS NULL THEN 1 ELSE 0 END')
                ->orderBy('users.id')
                ->first();
            if (! $owner?->email) {
                continue;
            }

            try {
                $this->sendDigest($company, $owner, $assistant, $whatsapp);
            } catch (\Throwable $e) {
                // Só ids no log: o resumo leva valores da empresa.
                Log::warning('ai.daily_digest_failed', ['company_id' => $company->id, 'error' => class_basename($e)]);
                $failures++;
            }
        }

        return $failures ? self::FAILURE : self::SUCCESS;
    }

    private function purge(Company $company): void
    {
        $cutoff = now()->subDays(90);

        AiMessage::withoutGlobalScopes()->where('company_id', $company->id)->where('created_at', '<', $cutoff)->delete();

        AiConversation::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('updated_at', '<', $cutoff)
            ->whereNotIn('id', AiMessage::withoutGlobalScopes()->where('company_id', $company->id)->select('ai_conversation_id'))
            ->delete();
    }

    private function sendDigest(Company $company, User $owner, Assistant $assistant, WhatsAppService $whatsapp): void
    {
        $start = hrtime(true);
        $day = today()->subDay();

        $alreadySent = AiUsageLog::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('feature', 'daily_summary')
            ->where('digest_date', $day->toDateString())
            ->exists();
        if ($alreadySent) {
            return;
        }

        $tools = [SalesSummaryTool::class, OperationalHealthTool::class];
        if (StockNavigation::canViewCostReports($owner, $company)) {
            $tools[] = CmvAndLossesTool::class;
        }

        $parts = [];
        $branches = $company->branches()->withoutGlobalScopes()->where('company_id', $company->id)->where('active', true)->orderBy('name')->get();

        foreach ($branches as $branch) {
            $parts[] = '— '.$branch->name;

            foreach ($tools as $tool) {
                $data = app($tool)->run($owner, $company, $branch->id, $day, today());

                if ($tool === SalesSummaryTool::class) {
                    $lastWeek = app($tool)->run($owner, $company, $branch->id, $day->copy()->subWeek(), today()->subWeek());
                    $topChannel = collect($data)
                        ->filter(fn ($value, $key) => str_ends_with($key, ' (centavos)')
                            && isset($data['Pedidos · '.str_replace(' (centavos)', '', $key)]))
                        ->sortDesc()->take(1)->all();
                    $data = [
                        'Pedidos' => $data['Pedidos'],
                        'Vendas (centavos)' => $data['Vendas (centavos)'],
                        'Mesmo dia da semana passada (centavos)' => $lastWeek['Vendas (centavos)'],
                    ] + $topChannel;
                }

                $parts[] = $assistant->format($data);
            }
        }

        if (! $parts) {
            return;
        }

        $parts[] = "\nFonte dos dados · ".$day->format('d/m/Y').' · todos os canais · vendas, operação'
            .(in_array(CmvAndLossesTool::class, $tools, true) ? ', custos' : '');
        $body = implode("\n", $parts);

        $log = AiUsageLog::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $company->id, 'feature' => 'daily_summary', 'digest_date' => $day->toDateString()],
            [
                'user_id' => $owner->id,
                'model' => 'local',
                'input_tokens' => 0,
                'output_tokens' => 0,
                'cost_usd_micros' => 0,
                'tools_called' => array_map('class_basename', $tools),
                'latency_ms' => intdiv(hrtime(true) - $start, 1_000_000),
            ],
        );

        if (! $log->wasRecentlyCreated) {
            return;
        }

        try {
            Mail::raw($body, fn ($message) => $message->to($owner->email)->subject('Resumo Veddi · '.$day->format('d/m/Y')));
        } catch (\Throwable $e) {
            $log->delete();

            throw $e;
        }

        // WhatsApp só com template aprovado e telefone configurado para esse dono; falha nele não invalida o e-mail enviado.
        $phone = config("ai.digest_whatsapp.{$company->id}.{$owner->id}");
        $connection = WhatsAppConnection::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $template = $connection?->approvedTemplate('daily_summary');
        if ($phone && $template && $whatsapp->isActiveFor($company)) {
            try {
                app(WhatsAppProviderInterface::class)->sendTemplate(
                    $whatsapp->resolveSender($company),
                    $phone,
                    $template->name,
                    [str_replace("\n", ' · ', mb_substr($body, 0, 800))],
                    $template->language,
                );
            } catch (\Throwable $e) {
                Log::warning('ai.daily_digest_whatsapp_failed', [
                    'company_id' => $company->id,
                    'error' => class_basename($e),
                ]);
            }
        }
    }
}
