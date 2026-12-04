<?php

namespace App\Http\Controllers\Kiosk;

use App\Http\Controllers\Controller;
use App\Services\Kiosk\QueueBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Os dois PWAs do módulo Totem: o totem (`/totem/`) e a fila de senhas da TV (`/painel-senhas/`). Cada um
 * tem manifest, ícone, service worker e página de "sem conexão" próprios, em escopos que não se cruzam:
 * assim os dois podem ser instalados no mesmo aparelho. Sem dados sensíveis: o que identifica o totem é o
 * cookie do pareamento e o painel é o token do link.
 *
 * `start_url` nunca pode ficar fora do `scope` (nem depender de redirect de barra final): fora dele o app
 * instalado mostra a barra de endereço e o service worker não controla a página.
 */
class PwaController extends Controller
{
    public const TOTEM_SCOPE = '/totem/';

    public const BOARD_SCOPE = '/painel-senhas/';

    public function manifest(): JsonResponse
    {
        return $this->manifestResponse([
            'id' => self::TOTEM_SCOPE,
            'name' => 'Veddi Totem',
            'short_name' => 'Totem',
            'description' => 'Totem de autoatendimento: o cliente pede e paga sozinho.',
            'start_url' => route('kiosk.app', [], false),
            'scope' => self::TOTEM_SCOPE,
            'orientation' => 'any',
            'theme_color' => '#6b0f9a',
            'icons' => $this->icons('totem'),
        ])->header('Cache-Control', 'public, max-age=3600');
    }

    /** O `start_url` leva o token do link; o `id` é por filial, então trocar o link atualiza o mesmo app. */
    public function boardManifest(string $token, QueueBoard $board): JsonResponse
    {
        $branch = $board->resolve($token) ?? abort(404);

        return $this->manifestResponse([
            'id' => self::BOARD_SCOPE.'filial-'.$branch->id,
            'name' => 'Veddi Senhas · '.$branch->name,
            'short_name' => 'Senhas',
            'description' => 'Fila de pedidos na TV: senhas em preparo e prontas para retirar.',
            'start_url' => route('kiosk.board', ['token' => $token], false),
            'scope' => self::BOARD_SCOPE,
            'orientation' => 'any',
            'theme_color' => '#15803d',
            'icons' => $this->icons('fila'),
        ])->withHeaders(['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function serviceWorker(): Response
    {
        return $this->serviceWorkerResponse('veddi-totem-', 'v2', route('kiosk.offline', [], false), self::TOTEM_SCOPE);
    }

    public function boardServiceWorker(): Response
    {
        return $this->serviceWorkerResponse('veddi-fila-', 'v1', route('kiosk.board.offline', [], false), self::BOARD_SCOPE);
    }

    public function offline(): Response
    {
        return $this->offlineResponse('Totem sem conexão', 'Tentando reconectar sozinho. Se demorar, chame um atendente.', route('kiosk.offline', [], false), route('kiosk.app', [], false));
    }

    public function boardOffline(): Response
    {
        return $this->offlineResponse('Painel de senhas sem conexão', 'Tentando reconectar sozinho. Acompanhe a sua senha no balcão.', route('kiosk.board.offline', [], false), null);
    }

    private function manifestResponse(array $manifest): JsonResponse
    {
        return response()->json($manifest + [
            'lang' => 'pt-BR',
            'display' => 'fullscreen',
            'display_override' => ['fullscreen', 'standalone'],
            'background_color' => '#ffffff',
        ])->header('Content-Type', 'application/manifest+json');
    }

    /** Ícones desenhados dentro da zona segura: o mesmo arquivo serve "any" e "maskable". */
    private function icons(string $app): array
    {
        $icons = [];

        foreach (['any', 'maskable'] as $purpose) {
            foreach ([192, 512] as $size) {
                $icons[] = ['src' => "/favicon/pwa/{$app}-{$size}.png", 'sizes' => "{$size}x{$size}", 'type' => 'image/png', 'purpose' => $purpose];
            }
        }

        return $icons;
    }

    private function serviceWorkerResponse(string $cachePrefix, string $version, string $offlineUrl, string $scope): Response
    {
        return response(view('kiosk.sw', compact('cachePrefix', 'version', 'offlineUrl'))->render(), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            // O navegador confere o service worker a cada abertura: nunca servir versão velha do cache HTTP.
            'Cache-Control' => 'no-cache, max-age=0',
            'Service-Worker-Allowed' => $scope,
        ]);
    }

    /** @param  string|null  $homeUrl  para onde ir quando a própria página offline foi aberta direto */
    private function offlineResponse(string $title, string $message, string $selfUrl, ?string $homeUrl): Response
    {
        return response()
            ->view('kiosk.offline', compact('title', 'message', 'selfUrl', 'homeUrl'))
            ->header('Cache-Control', 'no-cache');
    }
}
