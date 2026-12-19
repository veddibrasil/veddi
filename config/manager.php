<?php

/*
 * App do gestor (/gestor, N8, onda 3) + Web Push. Desligado por padrão.
 * Chaves VAPID: gere uma vez com
 * `php -r "require 'vendor/autoload.php'; print_r(Minishlink\\WebPush\\VAPID::createVapidKeys());"`.
 */
return [
    'enabled' => (bool) env('MANAGER_PWA_ENABLED', false),
    'company_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('MANAGER_PWA_COMPANY_IDS', ''))))),
    'public_key' => env('VAPID_PUBLIC_KEY'),
    'private_key' => env('VAPID_PRIVATE_KEY'),
    'subject' => env('VAPID_SUBJECT', env('APP_URL')),
];
