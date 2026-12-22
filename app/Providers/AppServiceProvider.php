<?php

namespace App\Providers;

use App\Contracts\AsaasServiceInterface;
use App\Contracts\CnpjLookupInterface;
use App\Contracts\EmailMarketingProviderInterface;
use App\Contracts\FiscalNoteProviderInterface;
use App\Contracts\Food99GatewayContract;
use App\Contracts\GtinLookupInterface;
use App\Contracts\IfoodGatewayContract;
use App\Contracts\KeetaGatewayContract;
use App\Contracts\OrderServiceInterface;
use App\Contracts\PrinterServiceInterface;
use App\Contracts\RefundServiceInterface;
use App\Contracts\TransactionServiceInterface;
use App\Contracts\WalletServiceInterface;
use App\Contracts\WhatsAppManagementInterface;
use App\Contracts\WhatsAppProviderInterface;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Coupon;
use App\Models\FiscalNote;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use App\Observers\FiscalNoteObserver;
use App\Observers\KeetaBranchObserver;
use App\Observers\KeetaCompanyObserver;
use App\Observers\ProductObserver;
use App\Policies\BranchPolicy;
use App\Policies\CompanyPolicy;
use App\Policies\CouponPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ProductCategoryPolicy;
use App\Policies\ProductPolicy;
use App\Policies\RolePolicy;
use App\Policies\UserPolicy;
use App\Services\Finance\TransactionService;
use App\Services\Finance\WalletService;
use App\Services\Fiscal\FocusNfeService;
use App\Services\Food99\Food99GatewayService;
use App\Services\Ifood\IfoodGatewayService;
use App\Services\Keeta\KeetaGatewayService;
use App\Services\Marketing\Providers\MailMarketingProvider;
use App\Services\Marketing\Providers\ResendProvider;
use App\Services\Messaging\MetaCloudApiProvider;
use App\Services\Order\OrderService;
use App\Services\Payment\AsaasService;
use App\Services\Printer\EscPosPrinterService;
use App\Services\Refund\RefundService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Nightwatch\Records\OutgoingRequest;

class AppServiceProvider extends ServiceProvider
{
    /** Parâmetros de URL cujo valor nunca sai do servidor pela telemetria. */
    public const SECRET_QUERY_PARAMS = '/([?&](?:client_secret|app_secret|code|access_token|auth_token|input_token|appsecret_proof|fb_exchange_token|token|pin)=)[^&#]*/i';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            \Illuminate\Contracts\Debug\ExceptionHandler::class,
            \App\Exceptions\Handler::class,
        );

        $this->app->singleton(\App\Services\Payment\AsaasCircuitBreaker::class);

        // Memo de módulos por filial: um por request/job.
        $this->app->scoped(\App\Support\Modules\ModuleAccess::class);
        // Preço por canal (M-Card-2): contexto e memória das regras valem por request/job.
        $this->app->scoped(\App\Support\Catalog\PriceContext::class);
        $this->app->scoped(\App\Services\Catalog\ProductPriceResolver::class);

        $this->app->bind(\App\Contracts\ChatCodeSender::class, function () {
            return match (config('chat_security.code_channel')) {
                'email' => new \App\Services\Chat\EmailCodeSender,
                'whatsapp' => \App\Services\Chat\WhatsAppCodeSender::isEnabled()
                    ? new \App\Services\Chat\WhatsAppCodeSender
                    : new \App\Services\Chat\UnavailableCodeSender,
                default => new \App\Services\Chat\UnavailableCodeSender,
            };
        });

        $this->app->bind(AsaasServiceInterface::class, AsaasService::class);
        $this->app->bind(\App\Contracts\CardTerminalGatewayInterface::class, fn () => \App\Services\Payment\Terminal\ConnectTefGateway::make());
        $this->app->bind(OrderServiceInterface::class, OrderService::class);
        $this->app->bind(CnpjLookupInterface::class, \App\Services\Fiscal\BrasilApiCnpjLookup::class);
        $this->app->bind(GtinLookupInterface::class, \App\Services\Supply\CompositeGtinLookup::class);
        $this->app->bind(FiscalNoteProviderInterface::class, function () {
            // O ambiente de emissão acompanha o ambiente da aplicação.
            $useProducao = app()->isProduction();

            return new FocusNfeService(
                token: config('fiscal.focus_nfe.token', ''),
                baseUrl: config(
                    $useProducao
                        ? 'fiscal.focus_nfe.base_url_producao'
                        : 'fiscal.focus_nfe.base_url_homologacao',
                    'https://homologacao.focusnfe.com.br',
                ),
            );
        });
        $this->app->bind(WalletServiceInterface::class, WalletService::class);
        $this->app->bind(\App\Contracts\MenuImportAiProviderInterface::class, \App\Services\Catalog\DefaultMenuImportAiProvider::class);
        $this->app->bind(\App\Contracts\MenuRecipeAiProviderInterface::class, \App\Services\Catalog\DefaultMenuRecipeAiProvider::class);
        $this->app->bind(\App\Contracts\DeliveryProviderInterface::class, \App\Services\Delivery\Providers\IfoodDeliveryProvider::class);
        $this->app->bind(\App\Contracts\OpenFinanceProviderInterface::class, \App\Services\Finance\Bank\Providers\PluggyOpenFinanceProvider::class);
        $this->app->bind(TransactionServiceInterface::class, TransactionService::class);
        $this->app->bind(RefundServiceInterface::class, RefundService::class);
        $this->app->bind(PrinterServiceInterface::class, EscPosPrinterService::class);
        $this->app->bind(IfoodGatewayContract::class, IfoodGatewayService::class);
        $this->app->bind(Food99GatewayContract::class, Food99GatewayService::class);
        $this->app->bind(KeetaGatewayContract::class, KeetaGatewayService::class);
        $this->app->bind(WhatsAppProviderInterface::class, MetaCloudApiProvider::class);
        $this->app->bind(WhatsAppManagementInterface::class, MetaCloudApiProvider::class);
        $this->app->bind(EmailMarketingProviderInterface::class, fn () => match (config('marketing.provider')) {
            'resend' => new ResendProvider,
            default => new MailMarketingProvider,
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Models\Payment::saved(function (\App\Models\Payment $payment) {
            if (! $payment->order_id) {
                return;
            }
            if ($payment->status === 'paid' && $payment->isDirty('status')) {
                \Illuminate\Support\Facades\DB::afterCommit(fn () => rescue(fn () => app(\App\Services\Chat\ChatFunnelTracker::class)->paid($payment->order_id)));
            }
            if ($payment->status === 'pending' && $payment->pix_copy_paste && $payment->isDirty('pix_copy_paste')) {
                \Illuminate\Support\Facades\DB::afterCommit(function () use ($payment) {
                    rescue(function () use ($payment) {
                        $order = \App\Models\Order::withoutGlobalScopes()->find($payment->order_id);
                        if ($order && app(\App\Services\Messaging\WhatsAppService::class)->shouldNotify($order, 'awaiting_payment')) {
                            \App\Jobs\SendWhatsAppOrderNotificationJob::dispatch($order->id, 'awaiting_payment');
                        }
                    });
                });
            }
        });
        // A paginação não pula para o topo da tela: focus-flow.js leva ao começo da lista.
        \Illuminate\Support\Facades\View::composer('livewire::tailwind', function (\Illuminate\View\View $view): void {
            if (! array_key_exists('scrollTo', $view->getData())) {
                $view->with('scrollTo', false);
            }
        });

        // Middlewares de rota não rodam em /livewire/update por padrão: sem isto, uma aba aberta
        // seguia agindo depois de o usuário perder o papel, a empresa ser bloqueada ou o super
        // admin ser rebaixado (e current.branch não era bindado nos updates).
        \Livewire\Livewire::addPersistentMiddleware([
            \App\Http\Middleware\CheckCompanyRole::class,
            \App\Http\Middleware\RequireSuperAdmin::class,
            \App\Http\Middleware\EnsureCompanyIsActive::class,
            \App\Http\Middleware\EnsureSupplyStockEnabled::class,
            // Totem: a cada ação Livewire o aparelho é autenticado de novo (token revogado, totem
            // desativado ou módulo cancelado derrubam a tela na hora) e o tenant vem do token.
            \App\Http\Middleware\EnsureKioskDevice::class,
        ]);

        $this->configureDefaults();
        $this->registerPolicies();
        $this->configureNotifications();
        $this->configureNightwatch();

        \Illuminate\Support\Facades\Session::extend('database-from-cookie', fn ($app) => new \App\Support\CookieFallbackSessionHandler(
            $app['session']->driver('database')->getHandler(),
            $app['cookie'],
            config('session.lifetime'),
            config('session.expire_on_close'),
            config('session.encrypt') ? $app['encrypter'] : null,
        ));

        FiscalNote::observe(FiscalNoteObserver::class);
        // NFC-e automática e cancelamento da nota de pedido cancelado (FiscalAutoIssuePolicy).
        Order::observe(\App\Observers\OrderFiscalObserver::class);
        \App\Models\Payment::observe(\App\Observers\PaymentFiscalObserver::class);
        Product::observe(ProductObserver::class);
        // Vitrine pública em cache: qualquer mudança que ela mostra descarta a cópia da empresa.
        foreach ([Product::class, \App\Models\ProductCategory::class, Branch::class, Company::class, \App\Models\DeliveryNeighborhood::class, \App\Models\OrderReview::class] as $storefrontModel) {
            $storefrontModel::observe(\App\Observers\PublicStoreCacheObserver::class);
        }
        Branch::observe(KeetaBranchObserver::class);
        Company::observe(KeetaCompanyObserver::class);
        // Webhooks da API de pedidos (sistema externo de WhatsApp); cada observer sai cedo com a API desligada.
        Order::observe(\App\Observers\OrderApiWebhookObserver::class);
        \App\Models\Payment::observe(\App\Observers\PaymentApiWebhookObserver::class);
        \App\Models\Payment::observe(\App\Observers\PaymentFinanceObserver::class);
        Order::observe(\App\Observers\OrderFinanceObserver::class);
        \App\Models\PdvAuditLog::observe(\App\Observers\PdvAuditLogFinanceObserver::class);
        \App\Models\Coupon::observe(\App\Observers\StoreApiWebhookObserver::class);
        \App\Models\BranchPause::observe(\App\Observers\StoreApiWebhookObserver::class);
        \App\Models\DeliverySetting::observe(\App\Observers\StoreApiWebhookObserver::class);
        Branch::observe(\App\Observers\StoreApiWebhookObserver::class);

        // E-mail marketing: envios por segundo somando todos os workers (conforme o plano do provedor).
        RateLimiter::for('marketing-send', function () {
            $perSecond = (int) config('marketing.sending.rate_per_second', 10);

            return $perSecond > 0 ? Limit::perSecond($perSecond) : Limit::none();
        });

        // Links públicos do e-mail (pixel, clique, descadastro One-Click): chave por destinatário + IP.
        // O throttle padrão é só por IP, e proxy de imagem do Gmail/Apple ou NAT corporativo
        // concentra muita gente no mesmo IP — o descadastro One-Click não pode virar 429.
        RateLimiter::for('marketing-links', fn (\Illuminate\Http\Request $request) => Limit::perMinute(60)
            ->by('marketing-links|'.$request->route('recipient').'|'.$request->ip()));

        // API de pedidos (sistema externo de WhatsApp) e MCP: por chave, nunca por IP (o parceiro
        // atende muitas lojas do mesmo servidor). Criação de pedido tem teto próprio.
        $apiKey = fn (\Illuminate\Http\Request $request) => 'external-api|'.(app()->bound('current.api_credential')
            ? app('current.api_credential')->id : 'ip:'.$request->ip());
        RateLimiter::for('external-api', fn (\Illuminate\Http\Request $request) => Limit::perMinute(max(1, (int) config('external_api.rate_limit', 120)))
            ->by($apiKey($request)));
        RateLimiter::for('external-api-orders', fn (\Illuminate\Http\Request $request) => Limit::perMinute(max(1, (int) config('external_api.order_rate_limit', 30)))
            ->by('orders|'.$apiKey($request)));
    }

    /**
     * O Nightwatch grava a URL completa das requisições externas. A Graph API da Meta recebe
     * client_secret, code de uso único, tokens e appsecret_proof na query, e a 99Food recebe
     * app_secret e auth_token: os valores nunca podem sair do servidor.
     */
    protected function configureNightwatch(): void
    {
        Nightwatch::redactRequests(function (\Laravel\Nightwatch\Records\Request $request) {
            if (str_ends_with($request->routeName, 'livewire.update') || $request->headers->has('X-Livewire')) {
                $request->payload->replace(['livewire' => '[redacted]']);
            }
        });

        Nightwatch::redactOutgoingRequests(function (OutgoingRequest $request) {
            $request->url = (string) preg_replace(self::SECRET_QUERY_PARAMS, '$1[redacted]', $request->url);
        });
    }

    protected function registerPolicies(): void
    {
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(ProductCategory::class, ProductCategoryPolicy::class);
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(Coupon::class, CouponPolicy::class);
        Gate::policy(Company::class, CompanyPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        Gate::define('stock.view', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('stock.view', $company);
        });
        Gate::define('stock.adjust', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('stock.adjust', $company);
        });
        Gate::define('stock.toggle', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('stock.toggle', $company);
        });
        Gate::define('company.settings', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('company.settings', $company);
        });

        Gate::define('supplies.view', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('supplies.view', $company);
        });
        Gate::define('supplies.manage', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('supplies.manage', $company);
        });
        Gate::define('supplies.receive', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('supplies.receive', $company);
        });
        Gate::define('supplies.count', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('supplies.count', $company);
        });
        Gate::define('supplies.loss', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('supplies.loss', $company);
        });
        Gate::define('suppliers.manage', function (User $user) {
            $company = app('current.company');

            return $company && $user->hasPermission('suppliers.manage', $company);
        });
    }

    protected function configureNotifications(): void
    {
        ResetPassword::toMailUsing(function ($notifiable, string $token) {
            // Host fixo do APP_URL: montar pelo host da request deixava o link com o token
            // apontar para um domínio injetado no cabeçalho.
            $url = rtrim(config('app.url'), '/').route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false);

            $expire = config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

            return (new MailMessage)
                ->subject('Redefinição de Senha')
                ->line('Você está recebendo este e-mail porque recebemos uma solicitação de redefinição de senha para sua conta.')
                ->action('Redefinir Senha', $url)
                ->line("Este link de redefinição de senha expirará em {$expire} minutos.")
                ->line('Se você não solicitou a redefinição de senha, nenhuma ação adicional é necessária.');
        });

        VerifyEmail::toMailUsing(function ($notifiable, string $url) {
            return (new MailMessage)
                ->subject('Verificação de Endereço de E-mail')
                ->line('Clique no botão abaixo para verificar seu endereço de e-mail.')
                ->action('Verificar E-mail', $url)
                ->line('Se você não criou uma conta, nenhuma ação adicional é necessária.');
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        if (app()->isProduction()) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
