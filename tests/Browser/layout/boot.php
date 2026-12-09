<?php

// Sobe a aplicação isolada para a auditoria de layout: .env, banco e storage ficam em $SC.
$sc = getenv('SC');
$repo = dirname(__DIR__, 3);

if (! $sc || ! is_file($sc.'/.env.e2e')) {
    fwrite(STDERR, "Defina SC com uma pasta descartável que tenha .env.e2e (ver README).\n");
    exit(1);
}

// Com config em cache o Laravel ignora o .env.e2e e usaria o ambiente real.
if (is_file($repo.'/bootstrap/cache/config.php')) {
    fwrite(STDERR, "Há config em cache. Rode 'php artisan config:clear' antes.\n");
    exit(1);
}

define('LARAVEL_START', microtime(true));
require $repo.'/vendor/autoload.php';
$app = require $repo.'/bootstrap/app.php';
$app->useEnvironmentPath($sc);
$app->loadEnvironmentFrom('.env.e2e');
$app->useStoragePath($sc.'/storage');
$app->booted(function () use ($sc) {
    \Illuminate\Support\Facades\Vite::useHotFile($sc.'/no-hot');
    \Illuminate\Support\Facades\Http::preventStrayRequests();
});

return $app;
