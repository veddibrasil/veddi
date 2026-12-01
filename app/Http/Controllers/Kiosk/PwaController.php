<?php

namespace App\Http\Controllers\Kiosk;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Totem instalável (PWA): manifest, service worker e página de "sem conexão". Rotas públicas e sem
 * dados da empresa: o que identifica o aparelho continua sendo o cookie do pareamento.
 */
class PwaController extends Controller
{
    public function manifest(): JsonResponse
    {
        return response()->json([
            'id' => '/totem/',
            'name' => 'Veddi Totem',
            'short_name' => 'Totem',
            'description' => 'Totem de autoatendimento: o cliente pede e paga sozinho.',
            'lang' => 'pt-BR',
            'start_url' => '/totem/',
            'scope' => '/totem/',
            'display' => 'fullscreen',
            'display_override' => ['fullscreen', 'standalone'],
            'orientation' => 'any',
            'background_color' => '#ffffff',
            'theme_color' => '#6b0f9a',
            'icons' => [
                ['src' => '/favicon/web-app-manifest-192x192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/favicon/web-app-manifest-512x512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/favicon/web-app-manifest-192x192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'],
                ['src' => '/favicon/web-app-manifest-512x512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ])->header('Content-Type', 'application/manifest+json')->header('Cache-Control', 'public, max-age=3600');
    }

    public function serviceWorker(): Response
    {
        return response(view('kiosk.sw')->render(), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            // O navegador confere o service worker a cada abertura: nunca servir versão velha do cache HTTP.
            'Cache-Control' => 'no-cache, max-age=0',
            'Service-Worker-Allowed' => '/totem/',
        ]);
    }

    public function offline(): Response
    {
        return response()->view('kiosk.offline')->header('Cache-Control', 'no-cache');
    }
}
