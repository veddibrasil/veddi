<?php

use App\Jobs\CheckFood99CatalogTaskJob;
use App\Jobs\ExpireFood99RequestsJob;
use App\Jobs\MonitorIfoodWebhookHealthJob;
use App\Jobs\MonitorKeetaWebhookHealthJob;
use App\Jobs\PollIfoodEventsJob;
use App\Jobs\PollKeetaEventsJob;
use App\Jobs\ReconcileFood99OrdersJob;
use App\Jobs\ReconcilePendingFiscalNotesJob;
use App\Jobs\RefreshFood99TokensJob;
use App\Jobs\ResolveExpiredVindiPaymentsJob;
use App\Jobs\SyncFood99CatalogJob;
use App\Jobs\SyncIfoodCatalogJob;
use App\Jobs\SyncKeetaCatalogJob;
use App\Models\Food99Integration;
use App\Models\IfoodIntegration;
use App\Models\KeetaIntegration;
use App\Services\Payment\AsaasCircuitBreaker;
use App\Services\Payment\AsaasService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Bloqueia empresas inadimplentes após 3 dias úteis do vencimento
Schedule::command('companies:block-overdue')->dailyAt('08:00');

// Fim do teste grátis e do ciclo de quem cancelou (também avisa as contas do antigo plano grátis).
Schedule::command('companies:enforce-billing-status')->hourly()->withoutOverlapping()->onOneServer();

// Maquininha integrada: cobrança sem retorno do ConnectTEF vira revisão (não cancela sozinho).
Schedule::job(new \App\Jobs\FlagStaleCardTerminalPaymentsJob)->everyFiveMinutes()->withoutOverlapping();

// Avisa restaurantes com integração iFood sem autorização ou sem consultar o iFood (pedidos não chegam)
Schedule::command('ifood:check-connections')
    ->name('ifood-check-connections')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Avisa restaurantes com WhatsApp inativo (coexistência sem uso do app), com erro ou com qualidade baixa
Schedule::command('whatsapp:check-connections')
    ->name('whatsapp-check-connections')
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->onOneServer();

// Vendas no sino do admin: "Agir agora" todo dia (estoque acabando, campeão fora de venda, queda forte)
Schedule::command('sales:notify')
    ->name('sales-notify-daily')
    ->dailyAt('08:30')
    ->withoutOverlapping()
    ->onOneServer();

// Vendas no sino do admin: resumo da semana anterior, às segundas
Schedule::command('sales:notify --weekly')
    ->name('sales-notify-weekly')
    ->weeklyOn(1, '08:30')
    ->withoutOverlapping()
    ->onOneServer();

// Conexões presas aguardando templates: relê o status na Meta. Cobre webhook de aprovação perdido
// (ou chegado no meio do provisionamento) e templates que falharam ao ser criados.
Schedule::command('whatsapp:sync-templates --pending')
    ->name('whatsapp-sync-pending-templates')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Comentado: snapshot de rendimento depende de saldo Vindi/Asaas — endpoints não confirmados.
// Schedule::job(new \App\Jobs\RecordPlatformYieldSnapshot)
//     ->name('record-platform-yield')
//     ->dailyAt('6:00')
//     ->withoutOverlapping()
//     ->onOneServer();

Schedule::job(new \App\Jobs\ExpireUnacceptedChatOrders)
    ->name('expire-unaccepted-chat-orders')
    ->everyMinute()
    ->withoutOverlapping(expiresAt: 5)
    ->onOneServer();

// Totem: cancela pedido não pago (caixa sem receber, cartão abandonado) e devolve o estoque. Cobrança de cartão aberta nunca é cancelada.
Schedule::job(new \App\Jobs\ExpireKioskOrdersJob)
    ->name('expire-kiosk-orders')
    ->everyTwoMinutes()
    ->withoutOverlapping(expiresAt: 5)
    ->onOneServer();

// Totem ativo e sem heartbeat em horário de funcionamento: alerta no Discord (a cada 30 min por totem).
Schedule::command('kiosk:report-offline')
    ->everyFiveMinutes()
    ->withoutOverlapping(expiresAt: 5)
    ->onOneServer();

// Resolve pagamentos Vindi presos em pending após expiração (webhook perdido)
Schedule::job(new ResolveExpiredVindiPaymentsJob)
    ->name('resolve-expired-vindi-payments')
    ->everyFifteenMinutes()
    ->withoutOverlapping(expiresAt: 10)
    ->onOneServer();

// Resolve notas fiscais presas em pending quando o webhook da Focus NFe nunca chega
Schedule::job(new ReconcilePendingFiscalNotesJob)
    ->name('reconcile-pending-fiscal-notes')
    ->everyFifteenMinutes()
    ->withoutOverlapping(expiresAt: 10)
    ->onOneServer();

// NFC-e automática: pega pedidos prontos que escaparam do observer (filiais com a chave ligada).
Schedule::command('fiscal:auto-issue')
    ->everyFiveMinutes()
    ->withoutOverlapping(expiresAt: 10)
    ->onOneServer();

// R6: pagamento Vindi pago sem CompanyTransaction ou sem recebível no financeiro avisa no Discord.
// Só confere o banco local (nenhuma chamada à Yapay), então roda sem depender de endpoint externo.
Schedule::job(new \App\Jobs\VindiReconciliationJob)
    ->name('vindi-reconciliation')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();

// M-Chat-1: pares "quem leva X também leva Y" por filial para a sugestão do carrinho do chat.
Schedule::job(new \App\Jobs\ComputeBranchProductPairingsJob)
    ->name('compute-branch-product-pairings')
    ->dailyAt('03:30')
    ->when(fn () => (bool) config('catalog.upsell.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

// Comentado: reconciliação depende do endpoint da Financial API do iFood — não confirmado em sandbox ainda.
// Schedule::job(new \App\Jobs\ReconcileIfoodSettlementsJob)
//     ->name('reconcile-ifood-settlements')
//     ->dailyAt('04:00')
//     ->withoutOverlapping()
//     ->onOneServer();

// Presença iFood: polling contínuo de todas as integrações distribuídas ativas.
Schedule::job(new PollIfoodEventsJob)
    ->name('poll-ifood-events')
    ->everyThirtySeconds()
    ->withoutOverlapping(expiresAt: 1)
    ->onOneServer();

// Detecta integrações iFood cujo webhook parou de chegar e aciona o fallback
// de polling acima (via webhook_status=degraded).
Schedule::job(new MonitorIfoodWebhookHealthJob)
    ->name('monitor-ifood-webhook-health')
    ->everyFiveMinutes()
    ->withoutOverlapping(expiresAt: 3)
    ->onOneServer();

// Sync completo de catálogo iFood (preço/cardápio) — segurança além do sync em
// tempo real de disponibilidade (ProductObserver -> SyncIfoodCatalogJob por item).
// Só lojas operacionais e com o cardápio já publicado pelo restaurante (publicação é opt-in).
Schedule::call(function () {
    IfoodIntegration::operational()
        ->with('company')
        ->whereNotNull('catalog_published_at')
        ->get()
        ->filter(fn (IfoodIntegration $integration) => $integration->isOperational())
        ->each(fn (IfoodIntegration $integration) => SyncIfoodCatalogJob::dispatch($integration->branch_id));
})
    ->name('sync-ifood-catalog-full')
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->onOneServer();

// ─── 99Food (tudo desligado com FOOD99_ENABLED=false) ───────────────────────
$food99Enabled = fn () => (bool) config('food99.enabled');

// Avisa restaurantes com 99Food desconectada, loja offline/bloqueada ou sem callbacks; fecha a
// loja na 99 de empresa que não pode operar.
Schedule::command('food99:check-connections')
    ->name('food99-check-connections')
    ->everyTenMinutes()
    ->when($food99Enabled)
    ->withoutOverlapping()
    ->onOneServer();

// Token da loja renovado antes de vencer (aceite tem prazo de 5 min).
Schedule::job(new RefreshFood99TokensJob)
    ->name('refresh-food99-tokens')
    ->everyTenMinutes()
    ->when($food99Enabled)
    ->withoutOverlapping(expiresAt: 9)
    ->onOneServer();

// Sem polling de eventos na 99: pedidos em aberto são relidos pra cobrir callback perdido.
Schedule::job(new ReconcileFood99OrdersJob)
    ->name('reconcile-food99-orders')
    ->everyThreeMinutes()
    ->when($food99Enabled)
    ->withoutOverlapping(expiresAt: 3)
    ->onOneServer();

// Solicitações do cliente sem resposta no prazo + pausas da filial replicadas na 99.
Schedule::call(function () {
    ExpireFood99RequestsJob::dispatch();
    app(\App\Services\Food99\Food99StoreStatusSync::class)->applyDuePauses();
})
    ->name('food99-minutely')
    ->everyMinute()
    ->when($food99Enabled)
    ->withoutOverlapping(expiresAt: 2)
    ->onOneServer();

// Upload de cardápio em andamento: um job por loja consulta a task, sem HTTP dentro do scheduler.
// Conta do envio, não de updated_at: a renovação do token mexe nele a cada 10 min.
Schedule::call(function () {
    Food99Integration::operational()
        ->where('catalog_sync_status', 'running')
        ->where('catalog_queued_at', '<', now()->subMinute())
        ->pluck('id')
        ->each(fn (int $id) => CheckFood99CatalogTaskJob::dispatch($id));
})
    ->name('food99-catalog-task-check')
    ->everyMinute()
    ->when($food99Enabled)
    ->withoutOverlapping(expiresAt: 2)
    ->onOneServer();

// Cardápio completo de madrugada (fora do horário do iFood), só lojas com cardápio publicado.
Schedule::call(function () {
    Food99Integration::operational()
        ->with('company')
        ->whereNotNull('catalog_published_at')
        ->get()
        ->filter(fn (Food99Integration $integration) => $integration->isOperational())
        ->each(fn (Food99Integration $integration) => SyncFood99CatalogJob::dispatch($integration->branch_id));
})
    ->name('sync-food99-catalog-full')
    ->dailyAt('04:30')
    ->when($food99Enabled)
    ->withoutOverlapping()
    ->onOneServer();

// ─── Keeta (tudo desligado com KEETA_ENABLED=false) ─────────────────────────
$keetaEnabled = fn () => (bool) config('keeta.enabled');

// Avisa restaurantes com Keeta revogada/sem vínculo ou cardápio recusado; fecha a loja na Keeta
// de empresa que não pode operar.
Schedule::command('keeta:check-connections')
    ->name('keeta-check-connections')
    ->everyTenMinutes()
    ->when($keetaEnabled)
    ->withoutOverlapping()
    ->onOneServer();

// Fallback do webhook: polling das lojas sem webhook saudável (2 chamadas/min por token, até 100 lojas cada).
Schedule::job(new PollKeetaEventsJob)
    ->name('poll-keeta-events')
    ->everyThirtySeconds()
    ->when($keetaEnabled)
    ->withoutOverlapping(expiresAt: 1)
    ->onOneServer();

// Loja que parou de receber webhook entra no polling acima (webhook_status=degraded).
Schedule::job(new MonitorKeetaWebhookHealthJob)
    ->name('monitor-keeta-webhook-health')
    ->everyFiveMinutes()
    ->when($keetaEnabled)
    ->withoutOverlapping(expiresAt: 3)
    ->onOneServer();

// Solicitações de reembolso sem resposta no prazo + pausas da filial replicadas na Keeta.
Schedule::call(function () {
    app(\App\Services\Keeta\KeetaRequestService::class)->expireOverdue();
    app(\App\Services\Keeta\KeetaStoreStatusSync::class)->applyDuePauses();
})
    ->name('keeta-minutely')
    ->everyMinute()
    ->when($keetaEnabled)
    ->withoutOverlapping(expiresAt: 2)
    ->onOneServer();

// Aviso diário de cardápio (a Keeta busca o GET merchant de novo), só lojas com cardápio publicado.
Schedule::call(function () {
    KeetaIntegration::operational()
        ->with('company')
        ->whereNotNull('catalog_published_at')
        ->get()
        ->filter(fn (KeetaIntegration $integration) => $integration->isOperational())
        ->each(fn (KeetaIntegration $integration) => SyncKeetaCatalogJob::dispatch($integration->branch_id));
})
    ->name('sync-keeta-catalog-full')
    ->dailyAt('04:45')
    ->when($keetaEnabled)
    ->withoutOverlapping()
    ->onOneServer();

// Probe de recovery automático do Asaas — executa apenas se o circuit não estiver fechado
Schedule::call(function () {
    $cb = app(AsaasCircuitBreaker::class);

    if ($cb->getState() === 'closed') {
        return;
    }

    try {
        app(AsaasService::class)->probeHealth();
    } catch (Throwable) {
        // recordFailure() já foi chamado dentro de AsaasService::request()
    }
})
    ->name('asaas-health-probe')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Temporary authentication/access records contain hashes only; remove after expiry.
Schedule::call(function () {
    foreach (['chat_phone_challenges', 'chat_remembered_devices', 'chat_order_access'] as $table) {
        \Illuminate\Support\Facades\DB::table($table)->where('expires_at', '<', now()->subDay())->delete();
    }
})->name('chat-security-prune')->daily()->withoutOverlapping()->onOneServer();

// API externa: histórico de webhooks enviados (payload com dados do pedido) só fica X dias.
Schedule::call(function () {
    \Illuminate\Support\Facades\DB::table('api_webhook_deliveries')
        ->where('created_at', '<', now()->subDays((int) config('external_api.webhooks.keep_days', 30)))
        ->delete();
})->name('external-api-webhook-prune')->daily()->withoutOverlapping()->onOneServer();

// Impressão: registro de envios e computadores vistos ficam 30 dias (diagnóstico).
Schedule::call(function () {
    \Illuminate\Support\Facades\DB::table('print_logs')->where('created_at', '<', now()->subDays(30))->delete();
    \Illuminate\Support\Facades\DB::table('print_agents')->where('last_seen_at', '<', now()->subDays(30))->delete();
})->name('print-monitor-prune')->daily()->withoutOverlapping()->onOneServer();

Schedule::job(new \App\Jobs\ArchiveFiscalDocuments)->hourly()->withoutOverlapping()->onOneServer();

// Estoque geral: reconcilia consumo de insumos dos pedidos das últimas 48 h (rede de segurança).
Schedule::command('stock:reconcile-orders')
    ->name('stock-reconcile-orders')
    ->hourly()
    ->when(fn () => (bool) config('stock.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

// Estoque geral E6: busca NF-es recebidas via Focus NFe (MD-e) para filiais habilitadas.
Schedule::command('stock:sync-focus-nfes')
    ->name('stock-sync-focus-nfes')
    ->everyThirtyMinutes()
    ->when(fn () => (bool) config('stock.enabled'))
    ->withoutOverlapping(expiresAt: 25)
    ->onOneServer();

// E-mail marketing: inicia campanhas agendadas, decide teste A/B e retoma lotes (inclusive após o
// limite diário de aquecimento). Os envios em si rodam na fila 'marketing'.
Schedule::command('marketing:dispatch-scheduled')
    ->name('marketing-dispatch-scheduled')
    ->everyMinute()
    ->withoutOverlapping(expiresAt: 5)
    ->onOneServer();

// E-mail marketing: automações (cadastro abandonado, empresa sem pedidos).
Schedule::command('marketing:run-automations')
    ->name('marketing-run-automations')
    ->everyFifteenMinutes()
    ->withoutOverlapping(expiresAt: 30)
    ->onOneServer();

// E-mail marketing: eventos (aberturas, cliques, entregas) com mais de 12 meses.
Schedule::command('marketing:prune-events')
    ->name('marketing-prune-events')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->onOneServer();

// Prova que o scheduler roda e que cada fila processa tarefas, mesmo sem movimento comercial.
Schedule::command('operations:heartbeat')
    ->everyMinute()
    ->when(fn () => (bool) config('operations.enabled'))
    ->withoutOverlapping(expiresAt: 2)
    ->onOneServer();

// Financeiro: gera os títulos futuros das recorrências (horizonte em config('finance.recurrence_horizon_days')).
Schedule::command('finance:generate-recurrences')
    ->name('finance-generate-recurrences')
    ->dailyAt('04:00')
    ->when(fn () => (bool) config('finance.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

// Financeiro: estimativa do imposto do mês anterior e do atual (provisão do DAS, quando ligada).
Schedule::command('finance:estimate-taxes')
    ->name('finance-estimate-taxes')
    ->dailyAt('05:00')
    ->when(fn () => (bool) config('finance.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

// CRM do restaurante (Onda 2, N1): segmentos RFM de madrugada, automações de manhã (horário
// comercial) e atribuição de pedidos às campanhas de hora em hora.
Schedule::command('crm:refresh-rfm')
    ->name('crm-refresh-rfm')
    ->dailyAt('04:30')
    ->when(fn () => (bool) config('crm.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('crm:run-automations')
    ->name('crm-run-automations')
    ->dailyAt('10:00')
    ->when(fn () => (bool) config('crm.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('crm:attribute-conversions')
    ->name('crm-attribute-conversions')
    ->hourly()
    ->when(fn () => (bool) config('crm.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

// Onda 3 (N8): alertas do app do gestor; o push sai pelo SendManagerPushJob.
Schedule::command('manager:alerts')
    ->name('manager-alerts')
    ->everyFiveMinutes()
    ->when(fn () => (bool) config('manager.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

// Onda 3 (N4): resumo diário da Veddi IA e expurgo das conversas com mais de 90 dias (roda
// mesmo com a IA desligada, para o expurgo valer depois de um piloto).
Schedule::command('ai:send-daily-digest')
    ->name('ai-daily-digest')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->onOneServer();

// Onda 4 (M-Plat-1): saúde das empresas e risco de churn.
Schedule::job(new \App\Jobs\ComputeCompanyHealthJob)
    ->name('compute-company-health')
    ->dailyAt('06:00')
    ->when(fn () => (bool) config('platform.health_enabled', true))
    ->withoutOverlapping()
    ->onOneServer();

// Onda 4 (M-Plat-2): avisos D-3 e encerramento D0 dos testes grátis de módulos (D5: expira sem cobrar).
Schedule::command('billing:process-module-trials')
    ->name('billing-process-module-trials')
    ->dailyAt('07:00')
    ->when(fn () => (bool) config('plans.module_trial_enabled', true))
    ->withoutOverlapping()
    ->onOneServer();

// Onda 4 (M-Est-1): alertas de lotes vencendo ou vencidos (FEFO).
Schedule::command('stock:check-expiring-lots')
    ->name('stock-check-expiring-lots')
    ->dailyAt('07:30')
    ->when(fn () => (bool) config('stock.enabled') && (bool) config('stock.fefo_enabled', true))
    ->withoutOverlapping()
    ->onOneServer();

// Onda 4 (M-Fin-2): sincronização automática de extratos Open Finance (2x ao dia).
Schedule::job(new \App\Jobs\SyncOpenFinanceTransactionsJob)
    ->name('sync-open-finance-transactions')
    ->twiceDaily(6, 18)
    ->when(fn () => (bool) config('finance.enabled') && (bool) config('finance.open_finance_enabled', false))
    ->withoutOverlapping()
    ->onOneServer();
