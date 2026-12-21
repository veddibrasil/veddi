<?php

namespace App\Http\Controllers;

class OperationsPwaController
{
    public function __invoke(string $appScope, string $asset)
    {
        $scope = '/'.$appScope;
        $name = $appScope === 'gestor' ? 'Veddi Gestão' : 'Veddi Entregas';
        if ($asset === 'manifest.webmanifest') {
            return response()->json(['name' => $name, 'short_name' => $name, 'scope' => $scope, 'start_url' => $scope, 'display' => 'standalone', 'theme_color' => '#020617', 'background_color' => '#020617', 'icons' => array_map(fn ($size) => ['src' => "/favicon/web-app-manifest-{$size}x{$size}.png", 'sizes' => "{$size}x{$size}", 'type' => 'image/png'], [192, 512])], 200, ['Content-Type' => 'application/manifest+json']);
        }
        if ($asset === 'offline.html') {
            return response("<!doctype html><html lang='pt-BR' style='color-scheme:dark'><meta charset='utf-8'><meta name='viewport' content='width=device-width,initial-scale=1'><title>$name</title><body style='margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#020617;color:#f8fafc;font-family:system-ui,-apple-system,sans-serif;padding:24px'><main style='max-width:360px;width:100%;text-align:center;background:#0f172a;border:1px solid #334155;border-radius:16px;padding:24px'><h1 style='margin:0 0 8px;font-size:22px'>Sem conexão</h1><p style='margin:0 0 20px;color:#cbd5e1;font-size:15px'>Verifique a internet do aparelho para continuar.</p><a href='$scope' style='display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 24px;border-radius:12px;background:#7A00A3;color:#fff;font-weight:700;text-decoration:none'>Tentar novamente</a></main></body></html>");
        }

        return response(str_replace('__SCOPE__', $scope, file_get_contents(resource_path('js/operations-sw.js'))), 200, ['Content-Type' => 'application/javascript', 'Service-Worker-Allowed' => $scope, 'Cache-Control' => 'no-cache']);
    }
}
