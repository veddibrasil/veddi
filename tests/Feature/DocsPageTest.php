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

test('a documentação cobre novas funcionalidades, remove dados obsoletos e cumpre requisitos básicos de acessibilidade', function () {
    $this->get(route('docs'))
        ->assertOk()
        ->assertSee('<h1', false)
        ->assertSee('aria-label="Menu da documentação"', false)
        ->assertSee('aria-controls="mobile-nav"', false)
        ->assertSee('Liberar do totem')
        ->assertSee('Mover para filial')
        ->assertSee('Pagamento dividido')
        ->assertSee('Atalhos de teclado no checkout')
        ->assertSee('busca automática GTIN/EAN')
        ->assertSee('Focus NFe (MD-e)')
        ->assertSee('Carta de Correção')
        ->assertSee('/painel-senhas/{token}')
        ->assertSee('58 mm (32 colunas) ou 80 mm (48 colunas)')
        ->assertDontSee('Taxa PIX (R$ 0,50)')
        ->assertDontSee('php artisan stock:reconcile-orders')
        ->assertDontSee('Gerencimento de unidades');
});

test('a documentação força modo claro sem interferir na preferência do painel', function () {
    $this->get(route('docs'))
        ->assertOk()
        ->assertSee('<meta name="color-scheme" content="light" />', false)
        ->assertSee("document.documentElement.classList.remove('dark')", false)
        ->assertSee('data-docs-light', false)
        ->assertDontSee('flux.appearance')
        ->assertDontSee('flux.min.js');

    $menu = file_get_contents(resource_path('views/components/desktop-user-menu.blade.php'));
    expect($menu)->not->toContain("route('docs')\" icon=\"book-open-text\" wire:navigate");
});

test('os menus da documentação incluem os guias de operação e gestão', function () {
    $response = $this->get(route('docs'))->assertOk()
        ->assertSee(route('docs.api'))
        ->assertSee('Loja › Empresa')
        ->assertDontSee('Configurações › Empresa')
        ->assertSee('Engenharia de cardápio')
        ->assertSee('Recebíveis');

    preg_match_all('/<nav\b[^>]*>(.*?)<\/nav>/s', $response->getContent(), $menus);
    expect($menus[1])->toHaveCount(2);

    foreach ($menus[1] as $menu) {
        foreach (['importacao', 'salao', 'cozinha', 'despacho', 'clientes', 'escalas', 'financeiro'] as $anchor) {
            expect($menu)->toContain('href="#'.$anchor.'"');
        }
    }
});

test('o guia de teste dos módulos reflete a configuração de cobrança', function (bool $automatico) {
    config(['plans.module_trial_auto_convert' => $automatico]);

    $manual = 'Só há cobrança se você contratar.';
    $automatic = 'a cobrança mensal começa automaticamente';

    $this->get(route('docs'))->assertOk()
        ->assertSee('uma vez por empresa e módulo')
        ->assertSee($automatico ? $automatic : $manual)
        ->assertDontSee($automatico ? $manual : $automatic);
})->with([true, false]);

test('cada tópico da documentação tem mídia disponível e as demonstrações incluem imagem e vídeo', function () {
    $html = $this->get(route('docs'))->assertOk()->getContent();
    preg_match_all('/<section id="([a-z0-9-]+)"[^>]*>(.*?)<\/section>/s', $html, $sections, PREG_SET_ORDER);
    expect($sections)->not->toBeEmpty();

    foreach ($sections as [, $id, $section]) {
        preg_match_all('/<(?:img|video)\b[^>]*src="[^"]*\/images\/docs\/([^"]+)"/', $section, $media);
        expect($media[1])->not->toBeEmpty("Tópico sem mídia: {$id}");
        foreach ($media[1] as $file) {
            expect(public_path("images/docs/{$file}"))->toBeFile();
        }
        if (str_contains($section, 'data-docs-demo')) {
            expect($media[1])->toContain("{$id}.png", "{$id}.mp4");
            expect($section)->toContain('preload="none"');
        }
    }
});
