<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('todo link interno da documentação aponta para uma seção que existe', function () {
    $html = $this->get(route('docs'))->assertOk()->getContent();

    preg_match_all('/href="#([a-z0-9-]+)"/', $html, $links);
    preg_match_all('/<section id="([a-z0-9-]+)"/', $html, $sections);

    expect(array_diff(array_unique($links[1]), $sections[1]))->toBeEmpty()
        ->and(array_diff($sections[1], $links[1]))->toBeEmpty()
        ->and($sections[1])->toBe(array_unique($sections[1]));
});

test('a documentação guia o cadastro inicial e avisa as armadilhas', function () {
    $this->get(route('docs'))
        ->assertOk()
        ->assertSee('Primeiros passos')
        ->assertSee('Completar a filial')
        ->assertSee('só aparece no chat depois de salvar um frete ativo')
        ->assertSee('Sem o e-mail da conta Vindi');
});
