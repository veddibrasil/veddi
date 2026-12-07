<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->remove('X-Powered-By');
        header_remove('X-Powered-By');

        // Telas de entrada nunca vão para o cache do navegador: um formulário de login antigo,
        // reaberto pelo "voltar", leva CSRF vencido e dava "419 Page Expired" no envio.
        if ($request->routeIs('login', 'two-factor.login', 'password.request', 'password.reset')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Rotas com token na URL (painel de senhas) definem a própria política: não sobrescrever.
        if (! $response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        // wire:navigate mantém o Permissions-Policy do primeiro documento carregado; liberar
        // camera=(self) em /admin/* garante que o leitor de câmera funcione ao navegar do Dashboard.
        $cameraPolicy = $request->is('admin', 'admin/*') ? 'camera=(self)' : 'camera=()';
        $response->headers->set('Permissions-Policy', "{$cameraPolicy}, microphone=(), geolocation=(self)");

        // HSTS só em produção e sobre HTTPS (atrás do proxy, isSecure() vem do X-Forwarded-Proto):
        // em local/HTTP fixaria HTTPS no navegador para o host de desenvolvimento. Sem
        // includeSubDomains/preload até confirmar que todo subdomínio do APP_URL serve HTTPS.
        if ($request->isSecure() && app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        $devSources = app()->environment('local') ? ' http://localhost:* ws://localhost:*' : '';

        $response->headers->set(
            'Content-Security-Policy',
            "default-src 'self'; ".
            "script-src 'self' 'unsafe-inline' 'unsafe-eval' 'wasm-unsafe-eval' blob: https://unpkg.com https://api.mapbox.com https://www.googletagmanager.com https://connect.facebook.net{$devSources}; ".
            "worker-src 'self' blob:; ".
            // Embedded Signup do WhatsApp: o SDK da Meta abre iframes/popup em facebook.com.
            "child-src 'self' blob: https://www.facebook.com https://web.facebook.com; ".
            "frame-src 'self' https://www.facebook.com https://web.facebook.com https://staticxx.facebook.com; ".
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net https://unpkg.com https://api.mapbox.com{$devSources}; ".
            "img-src 'self' data: blob: https:; ".
            "font-src 'self' data: https://fonts.bunny.net; ".
            "connect-src 'self' ws: wss: https://nominatim.openstreetmap.org https://viacep.com.br https://api.mapbox.com https://events.mapbox.com https://www.googletagmanager.com https://www.google-analytics.com https://analytics.google.com https://www.facebook.com https://web.facebook.com https://graph.facebook.com{$devSources}; ".
            "object-src 'none'; ".
            "base-uri 'self'; ".
            "form-action 'self'; ".
            "frame-ancestors 'self';"
        );

        return $response;
    }
}
