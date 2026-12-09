<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

// O resolvedor de empresa consulta o banco em qualquer rota web.
uses(RefreshDatabase::class);

test('a página de retorno do pagamento diz que terminou e que a aba pode ser fechada', function () {
    $this->get(route('payment.complete'))
        ->assertOk()
        ->assertSee('Pagamento concluído')
        ->assertSee('Você já pode fechar esta aba');
});
