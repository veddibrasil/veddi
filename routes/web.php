<?php

use App\Helpers\Validation;
use App\Http\Controllers\AsaasSimulatePaymentController;
use App\Http\Controllers\AsaasWebhookController;
use App\Http\Controllers\EmailProviderWebhookController;
use App\Http\Controllers\FiscalWebhookController;
use App\Http\Controllers\FocusReceivedNfeWebhookController;
use App\Http\Controllers\Food99WebhookController;
use App\Http\Controllers\IfoodWebhookController;
use App\Http\Controllers\KeetaAuthorizationWebhookController;
use App\Http\Controllers\KeetaMerchantController;
use App\Http\Controllers\KeetaWebhookController;
use App\Http\Controllers\MarketingTrackingController;
use App\Http\Controllers\MarketingUnsubscribeController;
use App\Http\Controllers\RegisterCompanyController;
use App\Http\Controllers\VindiSimulatePaymentController;
use App\Http\Controllers\VindiWebhookController;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route(auth()->user()->homeRouteName());
    }

    // Rota protegida (admin.dashboard) faria o middleware 'auth' gravar ela como
    // intended na sessão, e o LoginResponse (redirect()->intended()) priorizaria
    // esse intended sobre homeRouteName() — garçom cairia sempre no dashboard.
    return redirect()->route('login');
});

Route::get('/health', \App\Http\Controllers\HealthController::class)->name('health');

// --- Onboarding público ---
Route::get('/cadastro', [RegisterCompanyController::class, 'create'])->name('register.create');
Route::post('/cadastro', [RegisterCompanyController::class, 'store'])->middleware('throttle:5,1')->name('register.store');

// --- Simulação de pagamento Asaas (somente APP_DEBUG=true) ---
Route::post('/dev/simulate/asaas-payment', AsaasSimulatePaymentController::class)->name('dev.simulate.asaas-payment');

// --- Simulação de pagamento Vindi (somente APP_DEBUG=true) ---
Route::post('/dev/simulate/vindi-payment', VindiSimulatePaymentController::class)->name('dev.simulate.vindi-payment');

// --- Webhook Asaas (sem auth, sem CSRF — coberto por webhooks/* em bootstrap/app.php) ---
Route::post('/webhooks/asaas', AsaasWebhookController::class)
    ->middleware('throttle:60,1')
    ->name('webhook.asaas');

// --- Webhook Vindi Intermediador (sem auth, sem CSRF — coberto por webhooks/* em bootstrap/app.php) ---
Route::post('/webhooks/vindi', VindiWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhook.vindi');

// --- Webhook Focus NFe (sem auth, sem CSRF — coberto por webhooks/* em bootstrap/app.php) ---
Route::post('/webhooks/fiscal', FiscalWebhookController::class)
    ->middleware('throttle:60,1')
    ->name('webhook.fiscal');

// --- Webhook Focus NFe MD-e: NF-es recebidas → rascunho de entrada no estoque (E6) ---
Route::post('/webhooks/fiscal/received', FocusReceivedNfeWebhookController::class)
    ->middleware('throttle:60,1')
    ->name('webhook.fiscal.received');

// --- Webhook iFood (sem auth, sem CSRF — coberto por webhooks/* em bootstrap/app.php) ---
Route::post('/webhooks/ifood', IfoodWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhook.ifood');

// --- Webhook 99Food (sem auth, sem CSRF — coberto por webhooks/* em bootstrap/app.php) ---
// Hub único: todos os callbacks de todas as lojas chegam dos servidores da 99, daí o limite maior.
Route::post('/webhooks/99food', Food99WebhookController::class)
    ->middleware('throttle:600,1')
    ->name('webhook.99food');

// --- Webhook ConnectTEF (Maquininha Integrada; sem auth, sem CSRF — coberto por webhooks/*) ---
Route::post('/webhooks/connecttef', \App\Http\Controllers\ConnectTefWebhookController::class)
    ->middleware('throttle:600,1')
    ->name('webhook.connecttef');

// --- Webhooks Keeta (sem auth, sem CSRF — coberto por webhooks/* em bootstrap/app.php) ---
// Hub único: eventos de pedido de todas as lojas (X-App-MerchantId) e autorizações 1301/1302.
Route::post('/webhooks/keeta/orders', KeetaWebhookController::class)
    ->middleware('throttle:600,1')
    ->name('webhook.keeta.orders');
Route::post('/webhooks/keeta/authorization', KeetaAuthorizationWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhook.keeta.authorization');

// GET merchant do Open Delivery: a Keeta busca aqui o cardápio de cada filial (X-API-KEY).
Route::get('/integrations/keeta/merchant/{merchantRef}', KeetaMerchantController::class)
    ->middleware('throttle:120,1')
    ->where('merchantRef', '[A-Za-z0-9\-]{36,100}')
    ->name('integrations.keeta.merchant');

// --- Webhook WhatsApp Cloud API (sem auth, sem CSRF — coberto por webhooks/* em bootstrap/app.php) ---
// GET = verificação do endpoint pela Meta; POST = eventos de todas as WABAs (assinatura X-Hub-Signature-256).
// Throttle generoso: a Meta envia em rajadas e reenvia o que receber 429.
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
    ->middleware('throttle:60,1')
    ->name('webhook.whatsapp.verify');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])
    ->middleware('throttle:1200,1')
    ->name('webhook.whatsapp');

// --- Webhook do provedor de e-mail marketing (sem auth, sem CSRF — coberto por webhooks/*) ---
Route::post('/webhooks/email', EmailProviderWebhookController::class)
    ->middleware('throttle:600,1')
    ->name('webhook.email');

// --- Webhook entrega terceirizada (N3 fase 2, onda 4 — coberto por webhooks/*) ---
Route::post('/webhooks/delivery/{provider}', \App\Http\Controllers\ExternalDeliveryWebhookController::class)
    ->where('provider', '[a-z0-9_\-]{2,30}')
    ->middleware('throttle:600,1')
    ->name('webhook.delivery');

// --- Webhook Open Finance (M-Fin-2, onda 4 — coberto por webhooks/*) ---
Route::post('/webhooks/open-finance/{provider}', \App\Http\Controllers\OpenFinanceWebhookController::class)
    ->where('provider', '[a-z0-9_\-]{2,30}')
    ->middleware('throttle:300,1')
    ->name('webhook.open-finance');

// --- E-mail marketing: links públicos assinados por destinatário (sem login) ---
// POST do descadastro é o One-Click (List-Unsubscribe-Post), fora do CSRF em bootstrap/app.php.
Route::get('/email/u/{recipient}', [MarketingUnsubscribeController::class, 'show'])
    ->whereNumber('recipient')->middleware('throttle:marketing-links')->name('marketing.unsubscribe');
Route::post('/email/u/{recipient}', [MarketingUnsubscribeController::class, 'store'])
    ->whereNumber('recipient')->middleware('throttle:marketing-links')->name('marketing.unsubscribe.store');
// CRM do restaurante: descadastro do cliente final (link assinado, One-Click fora do CSRF).
Route::get('/email/cu/{recipient}', [\App\Http\Controllers\CrmUnsubscribeController::class, 'show'])
    ->whereNumber('recipient')->middleware('throttle:marketing-links')->name('crm.unsubscribe');
Route::post('/email/cu/{recipient}', [\App\Http\Controllers\CrmUnsubscribeController::class, 'store'])
    ->whereNumber('recipient')->middleware('throttle:marketing-links')->name('crm.unsubscribe.store');
Route::get('/email/o/{recipient}', [MarketingTrackingController::class, 'open'])
    ->whereNumber('recipient')->middleware('throttle:marketing-links')->name('marketing.open');
Route::get('/email/c/{recipient}', [MarketingTrackingController::class, 'click'])
    ->whereNumber('recipient')->middleware('throttle:marketing-links')->name('marketing.click');

// --- API pública ---
Route::post('/api/validate-cpf', function (Request $request) {
    $cpf = $request->input('cpf', '');
    $valid = Validation::isValidCpf($cpf);

    return response()->json(['valid' => $valid]);
})->middleware('throttle:30,1')->name('api.validate-cpf');

// --- Documentação pública ---
Route::view('/docs', 'docs')->name('docs');
Route::view('/docs/api', 'docs-api')->name('docs.api');

// --- Termos legais públicos ---
// O texto completo e versionado mora no site institucional; o app aponta para a mesma versão
// (config/legal.php) e preserva as rotas antigas. Redirect temporário: o destino pode mudar.
foreach ([
    'terms' => '/termos-de-uso',
    'privacy' => '/politica-de-privacidade',
    'cancellation' => '/politica-de-cancelamento',
    'delivery' => '/politica-de-entrega',
] as $document => $path) {
    Route::get($path, fn () => redirect()->away(config("legal.documents.{$document}.url")))->name("legal.{$document}");
}

// --- Chat Público ---
// --- Totem de autoatendimento (aparelho pareado; tenant vem do token, nunca da URL) ---
// Antes de /{company}: 'totem' e 'painel-senhas' são slugs reservados (ReservedSlug).
Route::prefix('totem')->name('kiosk.')->group(function () {
    Route::get('/parear', [\App\Http\Controllers\Kiosk\PairKioskController::class, 'show'])->name('pair');
    Route::post('/parear', [\App\Http\Controllers\Kiosk\PairKioskController::class, 'store'])->middleware('throttle:30,1')->name('pair.store');

    // Totem instalável (PWA): sem dados da empresa, abre antes do pareamento.
    Route::get('/manifest.webmanifest', [\App\Http\Controllers\Kiosk\PwaController::class, 'manifest'])->name('manifest');
    Route::get('/sw.js', [\App\Http\Controllers\Kiosk\PwaController::class, 'serviceWorker'])->name('sw');
    Route::get('/offline', [\App\Http\Controllers\Kiosk\PwaController::class, 'offline'])->name('offline');

    // O app fica em /totem/app: /totem (sem barra) ficaria fora do escopo /totem/ do PWA.
    Route::redirect('/', '/totem/app')->name('entry');
    // Endereço antigo do painel de senhas (TVs já configuradas).
    Route::get('/painel/{token}', fn (string $token) => redirect()->route('kiosk.board', ['token' => $token]))->where('token', '[A-Za-z0-9]{40}')->name('board.legacy');

    // Fora do throttle por IP abaixo: totens da mesma rede somariam impressões e levariam 429 no pico. O
    // controller limita a assinatura por totem.
    Route::middleware('kiosk.device')->group(function () {
        Route::get('/api/qz-certificate', [\App\Http\Controllers\Kiosk\QzSignatureController::class, 'certificate'])->name('qz-certificate');
        Route::post('/api/qz-sign', [\App\Http\Controllers\Kiosk\QzSignatureController::class, 'sign'])->name('qz-sign');
    });

    Route::middleware(['kiosk.device', 'throttle:60,1'])->group(function () {
        Route::get('/app', \App\Livewire\Kiosk\KioskApp::class)->name('app');
        Route::post('/api/heartbeat', \App\Http\Controllers\Kiosk\HeartbeatController::class)->name('heartbeat');
    });
});

// Painel de senhas da TV: sem login, link secreto por filial (token), só mostra senhas. É um PWA separado
// do totem, por isso fora do prefixo /totem.
Route::prefix('painel-senhas')->name('kiosk.board')->group(function () {
    Route::get('/sw.js', [\App\Http\Controllers\Kiosk\PwaController::class, 'boardServiceWorker'])->name('.sw');
    Route::get('/offline', [\App\Http\Controllers\Kiosk\PwaController::class, 'boardOffline'])->name('.offline');

    Route::middleware('throttle:300,1')->group(function () {
        Route::get('/{token}', [\App\Http\Controllers\Kiosk\QueueBoardController::class, 'show'])->name('');
        Route::get('/{token}/dados', [\App\Http\Controllers\Kiosk\QueueBoardController::class, 'data'])->name('.data');
        Route::get('/{token}/manifest.webmanifest', [\App\Http\Controllers\Kiosk\PwaController::class, 'boardManifest'])->name('.manifest');
    });
});

// Pedido pelo QR Code da mesa: sem login, a mesa (e o tenant) vem só do token secreto do QR.
// Antes de /{company}: 'm' é slug reservado (ReservedSlug).
Route::get('/m/{token}', \App\Livewire\Table\TableOrder::class)
    ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:120,1')->name('table.qr');

// Convite do contador (financeiro): link assinado do e-mail, sem login. Leva à definição de senha.
Route::get('/admin/convite-contador/{user}', \App\Http\Controllers\Finance\AccountantInvitationController::class)
    ->whereNumber('user')->middleware('throttle:20,1')->name('finance.accountant.invite');

Route::get('/{appScope}/{asset}', \App\Http\Controllers\OperationsPwaController::class)
    ->whereIn('appScope', ['gestor', 'entregador'])->whereIn('asset', ['manifest.webmanifest', 'sw.js', 'offline.html']);
Route::middleware(['auth', 'verified', 'company.active'])->group(function () {
    Route::get('/entregador', \App\Livewire\Driver::class)->name('driver.home');
    Route::post('/entregador/location', \App\Http\Controllers\DriverLocationController::class)->middleware('throttle:6,1');
    Route::get('/gestor', \App\Livewire\Manager::class)->name('manager.home');
});
Route::get('/avaliar/{token}', \App\Livewire\Chat\Review::class)->middleware('throttle:30,1')->name('reviews.rate');

// --- Onda 4: rotas públicas (antes de /{company} — slugs reservados em ReservedSlug) ---
Route::get('/sitemap-lojas.xml', [\App\Http\Controllers\PublicStoreController::class, 'sitemap'])
    ->middleware('throttle:60,1')
    ->name('public.store.sitemap');
Route::get('/loja/{company}', [\App\Http\Controllers\PublicStoreController::class, 'show'])
    ->middleware('throttle:120,1')
    ->name('public.store');
Route::get('/cotacao/{token}', \App\Livewire\Public\PurchaseQuoteForm::class)
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware('throttle:60,1')
    ->name('purchase-quotes.public');
Route::get('/{company}/reservas', \App\Livewire\Public\Reservations::class)
    ->middleware('throttle:60,1')
    ->name('public.reservations');

Route::get('/{company}/acompanhar', \App\Livewire\Chat\OrderChat::class)->name('chat.tracking');
Route::get('/{company}', \App\Livewire\Chat\OrderChat::class)->name('chat.company');

// --- Fechar popup de conclusão de pagamento ---
Route::get('/payment/complete', fn () => view('payment.complete'))->name('payment.complete');

// --- Painel Administrativo da Empresa ---

// Rota de assinatura acessível mesmo com empresa bloqueada
Route::middleware(['auth', 'verified', 'company.role:company_admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/billing', \App\Livewire\Admin\Settings\BillingSettings::class)->name('billing');
        Route::get('/wallet', \App\Livewire\Admin\Wallet\CompanyWallet::class)->name('wallet');
    });

// Logado mas sem nenhuma tela liberada (sem papel na empresa, tipo de usuário sem permissões).
// Fora de company.role/active de propósito: é o destino quando nada mais abre.
Route::get('/admin/sem-acesso', fn () => view('admin.no-access'))
    ->middleware(['auth'])
    ->name('admin.no-access');

// Troca de empresa: fora de company.active para permitir sair de uma empresa bloqueada pelo billing.
Route::post('/admin/trocar-empresa', \App\Http\Controllers\Admin\CompanySwitchController::class)
    ->middleware(['auth', 'verified'])
    ->name('admin.company.switch');

Route::middleware(['auth', 'verified', 'company.active'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {

        // Central de novidades (M-Plat-3, onda 4): acessível aos papéis operacionais e administrativos.
        Route::get('/novidades', \App\Livewire\Admin\Announcements\Index::class)->name('announcements.index');

        // Dashboard é do painel administrativo: company_admin + branch_manager (e tipo da empresa com
        // orders.view, conferido no mount). Cozinha, caixa, bar, entrega e garçom abrem a própria tela.
        Route::middleware('company.role:company_admin,branch_manager')->group(function () {
            Route::get('/delivery/dispatch', \App\Livewire\Admin\Delivery\Dispatch::class)->name('delivery.dispatch');
            Route::get('/reservations', \App\Livewire\Admin\Reservations\Index::class)->name('reservations.index');
            Route::get('/dashboard', \App\Livewire\Admin\Dashboard::class)->name('dashboard');
        });

        // Pedidos: company_admin + branch_manager + cozinha + caixa + bar + entrega
        Route::middleware('company.role:company_admin,branch_manager,cozinha,caixa,bar,entrega')->group(function () {
            Route::get('/reviews', \App\Livewire\Admin\Reviews\Index::class)->name('reviews.index');
            Route::get('/orders/kds/{station?}', \App\Livewire\Admin\Orders\Index::class)->name('orders.kds');
            Route::get('/orders', \App\Livewire\Admin\Orders\Index::class)->name('orders.index');
            Route::get('/reports/chat-funnel', \App\Livewire\Admin\Reports\ChatFunnel::class)->name('reports.chat-funnel');
            Route::get('/orders/report', \App\Livewire\Admin\Orders\Report::class)->name('orders.report');
            Route::get('/kiosks/caixa', \App\Livewire\Admin\Kiosks\CounterQueue::class)->name('kiosks.counter');
            Route::get('/orders/report/pdf', \App\Http\Controllers\Admin\Orders\ReportPdfController::class)->name('orders.report.pdf');
            Route::get('/orders/closing/pdf', \App\Http\Controllers\Admin\Orders\OrderClosingPdfController::class)->name('orders.closing.pdf');
            Route::get('/orders/{order}/receipt/{station?}', \App\Http\Controllers\Admin\Orders\ReceiptPdfController::class)->name('orders.receipt');
            Route::get('/orders/{order}/fiscal-note/print', \App\Http\Controllers\Admin\Orders\FiscalNoteReceiptController::class)->name('orders.fiscal-receipt');
            Route::get('/orders/{order}', \App\Livewire\Admin\Orders\Show::class)->name('orders.show');
            // O componente aplica products.pause e o escopo de filial por papel.
            Route::get('/products/pauses', \App\Livewire\Admin\Products\Pauses::class)->name('products.pauses');
        });

        // Cardápio e estoque de insumos: company_admin + branch_manager
        Route::middleware('company.role:company_admin,branch_manager')->group(function () {
            Route::get('/categories', \App\Livewire\Admin\Categories\Index::class)->name('categories.index');

            Route::get('/products', \App\Livewire\Admin\Products\Index::class)->name('products.index');
            Route::get('/products/import', \App\Livewire\Admin\Products\Import::class)->name('products.import');
            Route::get('/products/bulk-edit', \App\Livewire\Admin\Products\BulkEdit::class)->name('products.bulk-edit');
            Route::get('/products/channel-prices', \App\Livewire\Admin\Products\ChannelPrices::class)->name('products.channel-prices');
            // Engenharia de cardápio (M-Card-1): orders.report conferido no mount.
            Route::get('/reports/menu-engineering', \App\Livewire\Admin\Reports\MenuEngineering::class)->name('reports.menu-engineering');
            Route::get('/products/create', \App\Livewire\Admin\Products\Form::class)->name('products.create');
            Route::get('/products/{product}/edit', \App\Livewire\Admin\Products\Form::class)->name('products.edit');
            Route::get('/products/{product}/recipe', \App\Livewire\Admin\Products\Recipe::class)
                ->middleware('stock.supply')
                ->name('products.recipe');
            // Tributação em lote mexe no cadastro fiscal do produto: mesmo papel do cardápio.
            Route::get('/fiscal/tributacao', \App\Livewire\Admin\Fiscal\Templates::class)->name('fiscal.templates');

            // Estoque: ponto de entrada adapta conforme stock_module_enabled (Itens ou Produtos de revenda)
            Route::get('/stock', \App\Http\Controllers\Admin\StockEntrypointController::class)->name('stock.index');
            Route::get('/stock/products', \App\Livewire\Admin\Stock\Index::class)->name('stock.products');
            Route::middleware('stock.supply')->group(function () {
                Route::get('/stock/suppliers', \App\Livewire\Admin\Stock\Suppliers::class)->name('stock.suppliers');
                Route::get('/stock/coverage', \App\Livewire\Admin\Stock\Coverage::class)->name('stock.coverage');
                // E2: entradas (supplies.receive verificado no mount)
                Route::get('/stock/entries', \App\Livewire\Admin\Stock\Entries::class)->name('stock.entries');
                // E3: lista de compras (supplies.view verificado no mount)
                Route::get('/stock/comprar', \App\Livewire\Admin\Stock\ShoppingList::class)->name('stock.shopping');
                Route::get('/stock/cotacoes', \App\Livewire\Admin\Stock\Quotes::class)->name('stock.quotes');
                Route::get('/stock/relatorios', \App\Livewire\Admin\Stock\CostReports::class)->name('stock.cost-reports');
            });
        });

        // Estoque E2: contagem e perdas (cozinha e bar também têm acesso)
        Route::middleware(['company.role:company_admin,branch_manager,cozinha,bar', 'stock.supply'])->group(function () {
            Route::get('/stock/counts', \App\Livewire\Admin\Stock\Count::class)->name('stock.counts');
            Route::get('/stock/losses', \App\Livewire\Admin\Stock\Losses::class)->name('stock.losses');
        });

        // Estoque E2: extrato (caixa também tem acesso)
        Route::middleware(['company.role:company_admin,branch_manager,caixa', 'stock.supply'])->group(function () {
            Route::get('/stock/movements', \App\Livewire\Admin\Stock\Movements::class)->name('stock.movements');
        });

        // Financeiro do lojista (docs/plano-modulo-financeiro.md): módulo pago. O contador abre só a leitura
        // (cada tela confere a permissão no mount); gravar exige finance.manage/settle/settings.
        Route::middleware(['company.role:company_admin,branch_manager,contador', 'finance.module'])->group(function () {
            Route::get('/finance', \App\Livewire\Admin\Finance\Dashboard::class)->name('finance.dashboard');
            Route::prefix('finance')->name('finance.')->group(function () {
                Route::get('/payables', \App\Livewire\Admin\Finance\Entries::class)->defaults('direction', 'out')->name('payables');
                Route::get('/receivables', \App\Livewire\Admin\Finance\Entries::class)->defaults('direction', 'in')->name('receivables');
                Route::get('/receivables-sales', \App\Livewire\Admin\Finance\Receivables::class)->name('sales-receivables');
                Route::get('/accounts', \App\Livewire\Admin\Finance\Accounts::class)->name('accounts');
                Route::get('/reconciliation', \App\Livewire\Admin\Finance\Reconciliation::class)->name('reconciliation');
                Route::get('/marketplace-settlements', \App\Livewire\Admin\Finance\MarketplaceSettlements::class)->name('marketplace-settlements');
                Route::get('/dre', \App\Livewire\Admin\Finance\Dre::class)->name('dre');
                Route::get('/cash-flow', \App\Livewire\Admin\Finance\CashFlow::class)->name('cash-flow');
                Route::get('/channel-results', \App\Livewire\Admin\Finance\ChannelResults::class)->name('channel-results');
                Route::get('/taxes', \App\Livewire\Admin\Finance\Taxes::class)->name('taxes');
                Route::get('/settings', \App\Livewire\Admin\Finance\Settings::class)->name('settings');
                Route::get('/accountant', \App\Livewire\Admin\Finance\Accountant::class)->name('accountant');
                Route::get('/accountant/packages/{package}', \App\Http\Controllers\Admin\FinanceAccountingPackageController::class)->whereNumber('package')->name('accountant.download');
            });
        });

        // Fiscal — company_admin + branch_manager + caixa + contador (leitura; cada tela confere a permissão)
        Route::middleware('company.role:company_admin,branch_manager,caixa,contador')->group(function () {
            Route::get('/fiscal/lotes/{export}', \App\Http\Controllers\Admin\FiscalExportController::class)->whereNumber('export')->name('fiscal.export');
            Route::get('/fiscal/documentos/{note}/{type}', \App\Http\Controllers\Admin\FiscalDocumentController::class)->name('fiscal.document');
            Route::get('/fiscal/controle', \App\Livewire\Admin\Fiscal\IssueControl::class)->name('fiscal.control');
            Route::get('/fiscal/notas', \App\Livewire\Admin\Fiscal\Notes::class)->name('fiscal.notes');
            Route::get('/fiscal/configuracoes', \App\Livewire\Admin\Fiscal\Config::class)->name('fiscal.config');
        });

        // Gestão completa: só company_admin
        Route::middleware('company.role:company_admin')->group(function () {
            Route::get('/settings', \App\Livewire\Admin\Settings\CompanySettings::class)->name('settings');
            Route::get('/stock/settings', \App\Livewire\Admin\Stock\Settings::class)->name('stock.settings');
            Route::get('/primeiros-passos', \App\Livewire\Admin\Setup\Wizard::class)->name('setup');
            Route::get('/settings/whatsapp', \App\Livewire\Admin\Settings\WhatsAppSettings::class)->name('settings.whatsapp');
            Route::get('/kiosks', \App\Livewire\Admin\Kiosks\Index::class)->name('kiosks.index');
            // Links antigos e Assinatura levam à escolha da filial; o vínculo sempre pertence a ela.
            Route::get('/settings/maquininhas', fn () => redirect()->route('admin.branches.index'))->name('settings.card-terminals');
            Route::get('/branches/{branch}/maquininhas', \App\Livewire\Admin\Settings\CardTerminalSettings::class)->name('branches.card-terminals');
            Route::get('/settings/ifood', \App\Livewire\Admin\Settings\IfoodIntegrationSettings::class)->name('settings.ifood');
            Route::get('/settings/99food', \App\Livewire\Admin\Settings\Food99IntegrationSettings::class)->name('settings.99food');
            Route::get('/settings/keeta', \App\Livewire\Admin\Settings\KeetaIntegrationSettings::class)->name('settings.keeta');
            Route::get('/settings/keeta/callback', \App\Http\Controllers\Admin\KeetaAuthorizationCallbackController::class)->name('settings.keeta.callback');
            Route::get('/settings/api', \App\Livewire\Admin\Settings\ApiIntegrationSettings::class)->name('settings.api');
            Route::get('/integrations', \App\Livewire\Admin\Integrations\Index::class)->name('integrations.index');
            Route::get('/reports/sold-items', \App\Livewire\Admin\Reports\SoldItems::class)->name('reports.sold-items');
            // CRM do restaurante (piloto: config/crm.php). Cada tela confere crm.view/crm.campaigns.
            Route::get('/crm/clientes', \App\Livewire\Admin\Crm\Customers::class)->name('crm.customers');
            Route::get('/crm/clientes/{customer}', \App\Livewire\Admin\Crm\CustomerProfile::class)->whereNumber('customer')->name('crm.customers.show');
            Route::get('/crm/campanhas', \App\Livewire\Admin\Crm\Campaigns::class)->name('crm.campaigns');
            Route::get('/crm/campanhas/nova', \App\Livewire\Admin\Crm\CampaignForm::class)->name('crm.campaigns.create');
            Route::get('/crm/campanhas/{campaign}', \App\Livewire\Admin\Crm\CampaignForm::class)->whereNumber('campaign')->name('crm.campaigns.edit');

            Route::get('/roles', \App\Livewire\Admin\Roles\Index::class)->name('roles.index');

            Route::get('/users', \App\Livewire\Admin\Users\Index::class)->name('users.index');
            Route::get('/users/{user}/permissions', \App\Livewire\Admin\Users\Permissions::class)->name('users.permissions');
            Route::get('/team/schedules', \App\Livewire\Admin\Team\Schedules::class)->name('team.schedules');

        });

        // Filiais e cupons: company_admin + branch_manager (autorização fina por Policy/permissão dentro do componente)
        Route::middleware('company.role:company_admin,branch_manager')->group(function () {
            Route::get('/branches', \App\Livewire\Admin\Branches\Index::class)->name('branches.index');
            Route::get('/branches/create', \App\Livewire\Admin\Branches\Form::class)->name('branches.create');
            Route::get('/branches/{branch}/edit', \App\Livewire\Admin\Branches\Form::class)->name('branches.edit');
            Route::get('/branches/{branch}/delivery', \App\Livewire\Admin\Branches\DeliverySettings::class)->name('branches.delivery');
            Route::get('/branches/{branch}/payments', \App\Livewire\Admin\Branches\PaymentSettings::class)->name('branches.payments');
            Route::get('/branches/{branch}/printer', \App\Livewire\Admin\Branches\PrinterSettings::class)->name('branches.printer');
            Route::get('/branches/{branch}/service-charges', \App\Livewire\Admin\Branches\ServiceCharges::class)->name('branches.service-charges');
            Route::get('/branches/{branch}/tables', \App\Livewire\Admin\Branches\RestaurantTables::class)->name('branches.tables');
            Route::get('/branches/{branch}/tables/qr', \App\Http\Controllers\Admin\TableQrPrintController::class)->name('branches.tables.qr');
            Route::get('/branches/{branch}/pauses', \App\Livewire\Admin\Branches\Pauses::class)->name('branches.pauses');

            Route::get('/coupons', \App\Livewire\Admin\Coupons\Index::class)->name('coupons.index');
        });

        // PDV — exige módulo PDV habilitado + permissão pdv.operate/pdv.waiter_operate (verificado no componente)
        Route::get('/pdv', \App\Livewire\Admin\Pdv\Selector::class)->name('pdv');
        Route::get('/pdv/impressao', \App\Livewire\Admin\Pdv\Terminal::class)->name('pdv.checkout');
        Route::get('/pdv/comandas', \App\Livewire\Admin\Pdv\TabTerminal::class)->name('pdv.tabs');
        Route::get('/pdv/report', \App\Livewire\Admin\Pdv\Report::class)->name('pdv.report');
        Route::get('/pdv/service-charges', \App\Livewire\Admin\Pdv\ServiceChargeSettlements::class)->name('pdv.service-charges');
        Route::get('/pdv/conciliacao-maquininha', \App\Livewire\Admin\Pdv\CardChargeReconciliation::class)->name('pdv.card-reconcile');
        Route::get('/pdv/cash-sessions/{cashSession}/print', \App\Http\Controllers\Admin\Pdv\CashClosingReportController::class)->name('pdv.cash-session.print');
        Route::get('/pdv/print/receipt/{order}/{station?}', [\App\Http\Controllers\Admin\Pdv\PrintPayloadController::class, 'receipt'])->name('pdv.print.receipt');
        Route::get('/pdv/print/test/{printer}', [\App\Http\Controllers\Admin\Pdv\PrintPayloadController::class, 'test'])->name('pdv.print.test');
        Route::get('/pdv/print/closing', [\App\Http\Controllers\Admin\Pdv\PrintPayloadController::class, 'closing'])->name('pdv.print.closing');
        Route::get('/pdv/print/fiscal-note/{order}', [\App\Http\Controllers\Admin\Pdv\PrintPayloadController::class, 'fiscalNote'])->name('pdv.print.fiscal-note');
        Route::get('/pdv/fiscal-note-status/{order}', [\App\Http\Controllers\Admin\Pdv\PrintPayloadController::class, 'fiscalNoteStatus'])->name('pdv.fiscal-note-status');
        Route::get('/pdv/qz-certificate', [\App\Http\Controllers\Admin\Pdv\QzTraySignatureController::class, 'certificate'])->name('pdv.qz-certificate');
        Route::post('/pdv/qz-sign', [\App\Http\Controllers\Admin\Pdv\QzTraySignatureController::class, 'sign'])->name('pdv.qz-sign');
        // Fila de impressão automática: as telas da filial pegam cada via uma vez só (print-agent.js).
        Route::get('/print-jobs', [\App\Http\Controllers\Admin\PrintJobController::class, 'index'])->name('print-jobs.index');
        Route::post('/print-jobs/{printJob}/claim', [\App\Http\Controllers\Admin\PrintJobController::class, 'claim'])->name('print-jobs.claim');
        Route::post('/print-jobs/{printJob}/complete', [\App\Http\Controllers\Admin\PrintJobController::class, 'complete'])->name('print-jobs.complete');
        Route::post('/print-jobs/{printJob}/fail', [\App\Http\Controllers\Admin\PrintJobController::class, 'fail'])->name('print-jobs.fail');
        // Registro de impressão: todo envio ao QZ Tray (fila, botões, nota fiscal, teste).
        Route::post('/print-logs', [\App\Http\Controllers\Admin\PrintLogController::class, 'store'])->middleware('throttle:240,1')->name('print-logs.store');

    });

// --- Super Admin Panel (sem CompanyScope, sem identify.company) ---
Route::middleware(['auth', 'verified', 'super.admin'])
    ->prefix('superadmin')
    ->name('superadmin.')
    ->group(function () {
        Route::get('/dashboard', \App\Livewire\SuperAdmin\Dashboard::class)->name('dashboard');
        Route::get('/companies', \App\Livewire\SuperAdmin\Companies\Index::class)->name('companies.index');
        Route::get('/companies/create', \App\Livewire\SuperAdmin\Companies\Form::class)->name('companies.create');
        Route::get('/companies/{company}', \App\Livewire\SuperAdmin\Companies\Show::class)->name('companies.show');
        Route::get('/companies/{company}/edit', \App\Livewire\SuperAdmin\Companies\Form::class)->name('companies.edit');
        Route::get('/users', \App\Livewire\SuperAdmin\Users\Index::class)->name('users.index');
        Route::get('/users/{user}/permissions', \App\Livewire\SuperAdmin\Permissions\UserPermissions::class)->name('users.permissions');
        Route::get('/permissions', \App\Livewire\SuperAdmin\Permissions\Index::class)->name('permissions.index');
        Route::get('/whatsapp', \App\Livewire\SuperAdmin\WhatsApp\Connections::class)->name('whatsapp.index');
        Route::get('/integracoes', \App\Livewire\SuperAdmin\Integrations\Connections::class)->name('integrations.index');
        Route::get('/health', \App\Livewire\SuperAdmin\Health\Index::class)->name('health.index');
        Route::get('/announcements', \App\Livewire\SuperAdmin\Announcements\Index::class)->name('announcements.index');
        Route::get('/announcements/create', \App\Livewire\SuperAdmin\Announcements\Form::class)->name('announcements.create');
        Route::get('/announcements/{announcement}/edit', \App\Livewire\SuperAdmin\Announcements\Form::class)->name('announcements.edit');

        // E-mail marketing (público: usuários das empresas; nunca clientes finais dos restaurantes)
        Route::prefix('marketing')->name('marketing.')->group(function () {
            Route::redirect('/', '/superadmin/marketing/campaigns')->name('index');
            Route::get('/campaigns', \App\Livewire\SuperAdmin\Marketing\Campaigns\Index::class)->name('campaigns.index');
            Route::get('/campaigns/create', \App\Livewire\SuperAdmin\Marketing\Campaigns\Wizard::class)->name('campaigns.create');
            Route::get('/campaigns/{campaign}/edit', \App\Livewire\SuperAdmin\Marketing\Campaigns\Wizard::class)->name('campaigns.edit');
            Route::get('/campaigns/{campaign}/export', \App\Http\Controllers\SuperAdmin\MarketingCampaignExportController::class)->name('campaigns.export');
            Route::get('/campaigns/{campaign}', \App\Livewire\SuperAdmin\Marketing\Campaigns\Show::class)->name('campaigns.show');
            Route::get('/templates', \App\Livewire\SuperAdmin\Marketing\Templates\Index::class)->name('templates.index');
            Route::get('/templates/create', \App\Livewire\SuperAdmin\Marketing\Templates\Form::class)->name('templates.create');
            Route::get('/templates/{template}/edit', \App\Livewire\SuperAdmin\Marketing\Templates\Form::class)->name('templates.edit');
            Route::get('/segments', \App\Livewire\SuperAdmin\Marketing\Segments\Index::class)->name('segments.index');
            Route::get('/contacts', \App\Livewire\SuperAdmin\Marketing\Contacts\Index::class)->name('contacts.index');
            Route::get('/contacts/{list}', \App\Livewire\SuperAdmin\Marketing\Contacts\Show::class)->name('contacts.show');
            Route::get('/automations', \App\Livewire\SuperAdmin\Marketing\Automations\Index::class)->name('automations.index');
            Route::get('/automations/create', \App\Livewire\SuperAdmin\Marketing\Automations\Form::class)->name('automations.create');
            Route::get('/automations/{automation}/edit', \App\Livewire\SuperAdmin\Marketing\Automations\Form::class)->name('automations.edit');
            Route::get('/suppressions', \App\Livewire\SuperAdmin\Marketing\Suppressions\Index::class)->name('suppressions.index');
        });

        Route::post('/simulate/asaas-payment', AsaasSimulatePaymentController::class)->name('simulate.asaas-payment');
        Route::post('/simulate/vindi-payment', VindiSimulatePaymentController::class)->name('simulate.vindi-payment');
    });

// --- API Financeira (escrow/marketplace) ---
Route::middleware(['auth', 'verified', 'company.role:company_admin', 'throttle:60,1'])
    ->prefix('api/company')
    ->name('api.company.')
    ->group(function () {
        Route::get('/balance', [\App\Http\Controllers\Api\CompanyBalanceController::class, 'balance'])
            ->name('balance');
        Route::get('/balance/forecast', [\App\Http\Controllers\Api\CompanyBalanceController::class, 'forecast'])
            ->name('balance.forecast');
        // Saque e antecipação foram desativados: saldo/saque/antecipação foi migrado
        // pro portal Vindi (ver commit a9ba8d2). O endpoint de saque nunca completava
        // a transferência real (ficava travado em "processing" pra sempre) e não
        // havia tela de operador pra resolver isso manualmente.
    });

require __DIR__.'/settings.php';
