<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Os simuladores não têm autenticação: APP_DEBUG ligado por engano em produção não pode
// permitir marcar cobrança como paga.
test('simuladores de pagamento ficam fechados em produção mesmo com debug ligado', function (string $uri) {
    config(['app.debug' => true]);
    app()->detectEnvironment(fn () => 'production');
    $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);

    $this->postJson($uri, ['company_id' => 1, 'order_id' => 1])->assertForbidden();
})->with(['/dev/simulate/asaas-payment', '/dev/simulate/vindi-payment']);

// V-06: staging público costuma rodar com APP_DEBUG=true; só local/testing podem simular.
test('simuladores de pagamento ficam fechados em staging mesmo com debug ligado', function (string $uri) {
    config(['app.debug' => true]);
    app()->detectEnvironment(fn () => 'staging');
    $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);

    $this->postJson($uri, ['company_id' => 1, 'order_id' => 1])->assertForbidden();
})->with(['/dev/simulate/asaas-payment', '/dev/simulate/vindi-payment']);
