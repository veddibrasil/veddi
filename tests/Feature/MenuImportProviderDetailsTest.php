<?php

use App\Services\Catalog\DefaultMenuImportAiProvider;
use Illuminate\Support\Facades\Http;

test('leitor local associa promoções, canais e submenus somente ao respectivo produto', function () {
    config(['ai.endpoint' => '']);

    $menu = <<<'TXT'
LANCHES
Hambúrguer - de R$ 25,90 por R$ 20,00
Descrição: Pão, queijo e carne
EAN: 0012345678905
Preparo: 15 minutos
Disponível: não
iFood: R$ 30,00
PDV: 22,00
Submenu: Ponto da carne (1 a 1)
- Mal passado
- Ao ponto
Adicionais (0-2):
• Bacon + R$ 3,50
• Ovo +2,00
Torta - sob consulta
Suco
R$ 8,00
Promoção: R$ 6,00
TXT;

    $result = (new DefaultMenuImportAiProvider)->extract('pdf', 'menu.pdf', $menu);
    $products = $result['categories'][0]['products'];
    expect($products)->toHaveCount(3)
        ->and($products[0])->toMatchArray([
            'name' => 'Hambúrguer',
            'price' => 25.9,
            'promo_price' => 20.0,
            'description' => 'Pão, queijo e carne',
            'barcode' => '0012345678905',
            'prep_time_minutes' => 15,
            'active' => false,
            'channel_prices' => ['ifood' => 30.0, 'pdv' => 22.0],
        ])
        ->and($products[0]['option_groups'][0])->toMatchArray(['name' => 'Ponto da carne', 'min' => 1, 'max' => 1])
        ->and($products[0]['option_groups'][0]['options'][1])->toBe(['name' => 'Ao ponto', 'price' => 0.0])
        ->and($products[0]['option_groups'][1]['max'])->toBe(2)
        ->and($products[0]['option_groups'][1]['options'])->toBe([
            ['name' => 'Bacon', 'price' => 3.5],
            ['name' => 'Ovo', 'price' => 2.0],
        ])
        ->and($products[1])->toBe(['name' => 'Torta', 'description' => null, 'price' => null])
        ->and($products[2])->toMatchArray(['name' => 'Suco', 'price' => 8.0, 'promo_price' => 6.0]);
});

test('provedor pede detalhes à IA e mantém preços desconhecidos para revisão', function () {
    config(['ai.endpoint' => 'https://ai.example.test', 'ai.key' => 'test', 'ai.model' => 'test']);
    $menu = ['categories' => [['name' => 'Bolos', 'products' => [['name' => 'Torta', 'price' => null]]]]];
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode($menu)]]]])]);

    expect((new DefaultMenuImportAiProvider)->extract('pdf', 'menu.pdf', 'Torta'))->toBe($menu);
    Http::assertSent(function ($request) {
        expect($request['messages'][0]['content'])->toContain('promo_price', 'barcode', 'prep_time_minutes', 'channel_prices', 'option_groups', 'active', 'is_variant=true');

        return true;
    });
});

test('leitor local preserva ingredientes entre o nome do produto e o preço', function () {
    config(['ai.endpoint' => '']);
    $html = '<h2>LANCHES</h2><h3>X-Burger</h3><p>Pão, carne e queijo</p><div>R$ 19,90</div>';
    $menu = (new DefaultMenuImportAiProvider)->extract('url', 'https://loja.example.test', $html);
    expect($menu['categories'][0]['products'])->toBe([['description' => 'Pão, carne e queijo', 'name' => 'X-Burger', 'price' => 19.9]]);
});

test('une a tabela de preços aos sabores por tamanho e componente do kit', function () {
    $menu = <<<'TXT'
REFEIÇÕES
Unidade 300g R$ 14,00
Unidade 400g R$ 18,00
COMBOS
KIT 5 REFEIÇÕES + 5 CALDOS R$ 120,00
REFEIÇÕES ULTRACONGELADAS
Pratos preparados diariamente
e congelados na origem.
SABORES 300G:
R01) Arroz com
feijão
LINHA TURBO - 400G:
T01) Carne assada
VEGETARIANOS
V01) Legumes
P01) Tilápia
Acréscimo de R$ 2,00 por unidade para refeições com peixe.
PEIXES
CALDOS ULTRACONGELADOS
Caldo artesanal
SABORES:
C01) Verde:
couve, batata
e alho.
TXT;
    $data = (new DefaultMenuImportAiProvider)->readText($menu);
    $rows = collect($data['categories'])->pluck('products')->flatten(1)->keyBy('name');
    $regular = $rows['Unidade 300g'];
    expect($regular['description'])->toBe('Pratos preparados diariamente e congelados na origem.')
        ->and(array_column($regular['option_groups'][0]['options'], 'name'))->toBe(['R01) Arroz com feijão', 'V01) Legumes', 'P01) Tilápia'])
        ->and(array_column($regular['option_groups'][0]['options'], 'price'))->toBe([0, 0, 2.0])
        ->and(array_column($rows['Unidade 400g']['option_groups'][0]['options'], 'name'))->toBe(['T01) Carne assada']);
    $groups = $rows['KIT 5 REFEIÇÕES + 5 CALDOS']['option_groups'];
    expect(array_column($groups, 'min'))->toBe([5, 5])
        ->and(array_column($groups, 'max'))->toBe([5, 5])
        ->and($groups[1]['options'][0]['description'])->toBe('couve, batata e alho.');
});

test('preços da JotaJá aceitam vírgula e preservam valores alternativos sem usar preço a partir de', function () {
    $data = ['props' => ['pageProps' => ['produtosAPI' => [
        ['Id' => 1, 'Nome' => 'A', 'Valor' => 'R$ 25,50', 'ValorExibicao' => '22,50', 'UsarValorPromocional' => true],
        ['Id' => 2, 'Nome' => 'B', 'ValorProduto' => '25.50'],
        ['Id' => 3, 'Nome' => 'C', 'Valor' => 0, 'ValorExibicao' => '25,50'],
        ['Id' => 4, 'Nome' => 'D', 'Valor' => 0, 'ValorExibicao' => '25,50', 'ApartirDe' => true],
        ['Id' => 5, 'Nome' => 'E', 'Valor' => '1.410,00'],
    ]]]];
    $result = app(App\Services\Catalog\JotaJaMenu::class)->read('<script id="__NEXT_DATA__">'.json_encode($data).'</script>');
    $rows = $result['categories'][0]['products'];
    expect(array_column($rows, 'price'))->toBe([25.5, 25.5, 25.5, null, 1410.0])
        ->and($rows[0]['promo_price'])->toBe(22.5)->and($rows[3]['selected'])->toBeFalse();
});
