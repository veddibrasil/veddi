<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // API de pedidos para sistema externo (WhatsApp) e servidor MCP: sem sessão, CSRF nem
        // IdentifyCompany; o tenant vem da chave (AuthenticateApiCredential).
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sem HEADER_X_FORWARDED_HOST: com REMOTE_ADDR qualquer origem conta como
        // proxy, então quem mandasse X-Forwarded-Host escolhia o host de url() —
        // inclusive o do link de redefinição de senha enviado por e-mail. Assume que o
        // proxy à frente (Laravel Cloud) repassa o Host original; Proto/For/Port seguem
        // confiáveis para HTTPS e IP do cliente.
        $middleware->trustProxies(
            at: env('TRUSTED_PROXIES', 'REMOTE_ADDR'),
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR |
                \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT |
                \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO,
        );
        // email/u/*: descadastro One-Click (RFC 8058) vem do cliente de e-mail, sem token; o link é assinado.
        $csrfExcept = ['webhooks/*', 'email/u/*', 'email/cu/*'];
        if (filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN)) {
            $csrfExcept[] = 'dev/simulate/*';
        }
        $middleware->validateCsrfTokens(except: $csrfExcept);
        // Resolve tenant on every web request (including Livewire AJAX calls)
        $middleware->web(append: [
            \App\Http\Middleware\IdentifyCompany::class,
        ]);
        // Sem isso, IdentifyCompany rodava DEPOIS de SubstituteBindings (registro no grupo
        // 'web' só garante posição relativa, não prioridade de execução) — toda rota com
        // model binding implícito (ex.: {product}, {branch}) resolvia o model sem
        // CompanyScope, porque app('current.company') ainda não existia. Isso permitia
        // IDOR cross-tenant: um company_admin de uma empresa acessando/editando registro
        // de outra só trocando o ID na URL. current.company precisa existir antes do bind.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\IdentifyCompany::class,
        );
        // Mesma razão do IdentifyCompany: o tenant da chave precisa existir antes do model binding,
        // e antes do throttle, que conta por chave (external-api).
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\ThrottleRequests::class,
            prepend: \App\Http\Middleware\AuthenticateApiCredential::class,
        );
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->alias([
            'identify.company' => \App\Http\Middleware\IdentifyCompany::class,
            'company.role' => \App\Http\Middleware\CheckCompanyRole::class,
            'super.admin' => \App\Http\Middleware\RequireSuperAdmin::class,
            'company.active' => \App\Http\Middleware\EnsureCompanyIsActive::class,
            'kiosk.device' => \App\Http\Middleware\EnsureKioskDevice::class,
            'stock.supply' => \App\Http\Middleware\EnsureSupplyStockEnabled::class,
            'finance.module' => \App\Http\Middleware\EnsureFinanceEnabled::class,
            'api.credential' => \App\Http\Middleware\AuthenticateApiCredential::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API de pedidos e MCP: todo erro no formato {"error": {"code", "message", "details"}}.
        $isExternalApi = fn (\Illuminate\Http\Request $request) => $request->is('api/v1', 'api/v1/*', 'mcp/v1');
        $exceptions->shouldRenderJsonWhen(fn (\Illuminate\Http\Request $request) => $isExternalApi($request) || $request->expectsJson());
        // Erro de negócio (loja fechada, preço mudou...) é resposta esperada, não falha: não vai pro log.
        $exceptions->dontReport(\App\Exceptions\ExternalApiException::class);
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) use ($isExternalApi) {
            if (! $isExternalApi($request) || $e instanceof \App\Exceptions\ExternalApiException) {
                return null;
            }

            return \App\Services\ExternalApi\ApiErrorRenderer::render($e);
        });
        // Telas de entrada que ficam abertas por horas (tablet da cozinha, balcão): a sessão/CSRF
        // vence e o envio caía numa página "419 Page Expired" ou "429 Too Many Requests" seca, sem
        // formulário nem saída. Volta ao login com aviso (Livewire trata o 419 dele no próprio JS).
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson() || ! $request->routeIs('login.store', 'two-factor.login.store', 'logout')) {
                return null;
            }

            if ($e->getStatusCode() === 419) {
                $redirect = redirect()->route('login');

                return $request->routeIs('logout')
                    ? $redirect->with('status', 'Você saiu. Entre novamente quando quiser.')
                    : $redirect->withInput($request->only('email'))
                        ->withErrors(['email' => 'Sua sessão expirou. Tente entrar novamente.']);
            }

            if ($e->getStatusCode() === 429 && $request->routeIs('login.store')) {
                $seconds = max(1, (int) ($e->getHeaders()['Retry-After'] ?? 60));

                return redirect()->route('login')
                    ->withInput($request->only('email'))
                    ->withErrors(['email' => "Muitas tentativas de entrada. Tente de novo em {$seconds} segundos."]);
            }

            return null;
        });
    })->create();
