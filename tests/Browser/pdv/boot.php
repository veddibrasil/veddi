<?php

$app = require __DIR__.'/../layout/boot.php';
$app->booted(function () {
    // Simulate only the terminal API; every other outbound HTTP request remains blocked.
    \Illuminate\Support\Facades\Http::fake([
        'http://connecttef.invalid/v1/payments' => \Illuminate\Support\Facades\Http::response([
            'referencia' => 'ack', 'status' => 'processando',
            'targets' => [['smartposId' => 'SP-1', 'status' => 'enviado']],
        ], 202),
    ]);
});

return $app;
