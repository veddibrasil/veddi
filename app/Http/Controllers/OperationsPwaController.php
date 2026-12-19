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
            return response("<!doctype html><html lang='pt-BR'><meta name='viewport' content='width=device-width,initial-scale=1'><title>$name</title><h1>Sem conexão</h1><a href='$scope'>Tentar novamente</a></html>");
        }

        return response(str_replace('__SCOPE__', $scope, file_get_contents(resource_path('js/operations-sw.js'))), 200, ['Content-Type' => 'application/javascript', 'Service-Worker-Allowed' => $scope, 'Cache-Control' => 'no-cache']);
    }
}
