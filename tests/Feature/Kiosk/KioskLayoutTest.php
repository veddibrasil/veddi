<?php

use App\Livewire\Admin\Kiosks\Index;
use App\Models\Kiosk;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\User;
use App\Services\Kiosk\KioskTheme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

function kioskLayoutAdmin(array $ctx): User
{
    $user = User::factory()->create();
    DB::table('company_user')->insert(['company_id' => $ctx['company']->id, 'user_id' => $user->id, 'role' => 'company_admin', 'created_at' => now(), 'updated_at' => now()]);

    return $user;
}

/** Produto com um grupo obrigatório de escolha única (cai na folha do produto, não entra direto). */
function kioskWithOptions(array $ctx): array
{
    $group = ProductOptionGroup::create(['company_id' => $ctx['company']->id, 'name' => 'Tamanho', 'total_qty' => 1, 'min_qty' => 1, 'fixed' => false]);
    $ctx['product']->optionGroups()->attach($group->id, ['sort_order' => 0]);
    $small = ProductOption::create(['product_option_group_id' => $group->id, 'name' => 'Pequena', 'additional_price' => 0, 'active' => true]);
    $big = ProductOption::create(['product_option_group_id' => $group->id, 'name' => 'Grande', 'additional_price' => 4, 'active' => true]);
    Cache::flush();

    return ['group' => $group, 'small' => $small, 'big' => $big];
}

test('tema: colunas, cantos e proporção da foto vêm da configuração do totem', function () {
    $ctx = kioskFixture();
    $theme = app(KioskTheme::class);

    $default = $theme->variables($ctx['company'], $ctx['kiosk']);
    expect($default['--k-cols'])->toBe('repeat(auto-fill, minmax(300px, 1fr))')
        ->and($default['--k-par'])->toBe('4 / 3')
        ->and($default['--k-r'])->toBe('22px')
        ->and($default['--k-rb'])->toBe('20px');

    $ctx['kiosk']->update(['columns' => 2, 'corner_style' => 'round', 'ui_scale' => 1.4]);
    $custom = $theme->variables($ctx['company'], $ctx['kiosk']->fresh());

    expect($custom['--k-cols'])->toBe('repeat(2, minmax(0, 1fr))')
        ->and($custom['--k-par'])->toBe('16 / 9')
        ->and($custom['--k-r'])->toBe('36px')
        ->and($custom['--k-rb'])->toBe('44px')
        ->and($custom['--k-scale'])->toBe('1.4');

    // Valor fora de 2 a 5 volta ao automático; só hex entra no CSS.
    $ctx['kiosk']->update(['columns' => 9]);
    expect($theme->variables($ctx['company'], $ctx['kiosk']->fresh())['--k-cols'])->toContain('auto-fill');
});

test('tema: marca com cor ruim continua legível (texto sobre primária, fundo e borda)', function () {
    $ctx = kioskFixture();
    $ctx['company']->forceFill(['primary_color' => '#ffeb3b', 'primary_color_dark' => '#fff59d', 'secondary_color' => '#fffde7', 'accent_color' => '#ffffff'])->save();
    $theme = app(KioskTheme::class);

    foreach ($theme->checks($ctx['company']->fresh()) as [$label, $ratio, $minimum]) {
        expect($ratio)->toBeGreaterThanOrEqual($minimum, "{$label}: {$ratio}");
    }
});

test('tela: produto com opções abre o diálogo "Adicionado ao pedido" e o Desfazer tira só essa adição', function () {
    $ctx = kioskWithCard();
    $opts = kioskWithOptions($ctx);

    $screen = kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)
        ->assertSet('sheetProductId', $ctx['product']->id)
        ->set('selections', [$opts['group']->id => [$opts['big']->id => 1]])
        ->set('sheetQty', 2)
        ->call('confirmSheet')
        ->assertSet('sheetProductId', null)
        ->assertSet('notice', null)
        ->assertSee('Adicionado ao pedido')
        ->assertSee('Continuar comprando')
        ->assertSee('Ver meu pedido');

    expect($screen->get('added'))->toMatchArray(['name' => 'Burger x', 'qty' => 2, 'summary' => 'Grande']);

    // Mais uma unidade da mesma linha, depois desfaz: sobram as 2 primeiras.
    $screen->call('openProduct', $ctx['product']->id)
        ->set('selections', [$opts['group']->id => [$opts['big']->id => 1]])
        ->call('confirmSheet')
        ->assertSee('Meu pedido');
    expect(array_sum(array_column($screen->get('cart'), 'qty')))->toBe(3);

    $screen->call('undoLast')->assertSet('added', null);
    expect(array_sum(array_column($screen->get('cart'), 'qty')))->toBe(2);
});

test('tela: "Continuar comprando" volta ao cardápio e "Ver meu pedido" vai direto à revisão', function () {
    $ctx = kioskWithCard();
    $opts = kioskWithOptions($ctx);

    $add = fn () => kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)
        ->set('selections', [$opts['group']->id => [$opts['small']->id => 1]])
        ->call('confirmSheet');

    $add()->call('dismissAdded')->assertSet('added', null)->assertSet('step', 'menu')->assertDontSee('Adicionado ao pedido');
    $add()->call('viewOrder')->assertSet('step', 'review')->assertSet('added', null);
});

test('tela: after_add = snack troca o diálogo pela faixa com Desfazer', function () {
    $ctx = kioskWithCard();
    $opts = kioskWithOptions($ctx);
    $ctx['kiosk']->update(['after_add' => 'snack']);

    kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)
        ->set('selections', [$opts['group']->id => [$opts['small']->id => 1]])
        ->call('confirmSheet')
        ->assertSet('added', null)
        ->assertSee('adicionado ao pedido')
        ->assertSee('Desfazer')
        ->assertSee('Ver pedido');
});

test('tela: produto sem opções entra direto e mostra a faixa, nunca o diálogo', function () {
    $ctx = kioskWithCard();

    kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)
        ->assertSet('added', null)
        ->assertSee('Burger x adicionado ao pedido')
        ->assertDontSee('Adicionado ao pedido');
});

test('tela: "Ver meu pedido" sem item ou fora do cardápio é recusado', function () {
    $ctx = kioskWithCard();

    kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')->call('viewOrder')->assertForbidden();
    kioskScreen($ctx)->call('viewOrder')->assertForbidden();
});

test('tela: Pix sem CPF volta à identificação com CPF obrigatório e sem "Pular"', function () {
    $ctx = kioskWithoutTerminal(kioskWithCard());

    $toIdentify = fn () => kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('checkout')->call('toIdentify')->call('skipIdentity')
        ->call('pay', 'pix');

    $screen = $toIdentify()
        ->assertSet('step', 'identify')
        ->assertSet('needCpf', true)
        ->assertSee('CPF na nota *')
        ->assertSee('Obrigatório para pagar com Pix')
        ->assertDontSee('Pular');

    // O servidor não deixa pular (a recusa encerra aquela instância, por isso uma nova).
    $toIdentify()->call('skipIdentity')->assertForbidden();

    // Sem CPF o servidor não deixa seguir; CPF inválido também não.
    $screen->set('cpf', '')->call('saveIdentity')->assertSet('step', 'identify')->assertSet('error', 'Informe o CPF para pagar com Pix.');
    $screen->set('cpf', '111.111.111-11')->call('saveIdentity')->assertSet('step', 'identify')->assertSee('11 números válidos');
    $screen->set('cpf', '529.982.247-25')->call('saveIdentity')->assertSet('step', 'payment')->assertSet('needCpf', false);
});

test('tela: trocar de forma de pagamento só vale nas esperas e falhas de Pix/cartão', function () {
    $ctx = kioskWithCard();

    kioskScreen($ctx)->call('start')->call('chooseAnotherMethod')->assertForbidden();
    kioskScreen($ctx)->call('start')->call('chooseConsumption', 'here')
        ->call('openProduct', $ctx['product']->id)->call('chooseAnotherMethod')->assertForbidden();
});

test('tela: a atração mostra o horário de hoje e o menu usa as classes da configuração', function () {
    $ctx = kioskWithCard();
    $ctx['kiosk']->update(['menu_layout' => 'tabs', 'low_mode' => true]);

    kioskScreen($ctx)
        ->assertSee('Toque para começar')
        ->assertSeeHtml('class="kiosk tabs low"');
});

test('painel: salva a aparência do totem e rejeita valores inventados', function () {
    $ctx = kioskFixture('look');
    $admin = kioskLayoutAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    Livewire\Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $ctx['kiosk']->id)
        ->set('menuLayout', 'tabs')->set('columns', '4')->set('cornerStyle', 'round')->set('uiScale', '1.20')->set('afterAdd', 'snack')->set('lowMode', true)
        ->set('pin', '123456')->call('save')
        ->assertHasNoErrors();

    $kiosk = Kiosk::withoutGlobalScopes()->find($ctx['kiosk']->id);
    expect($kiosk->menu_layout)->toBe('tabs')
        ->and($kiosk->columns)->toBe(4)
        ->and($kiosk->corner_style)->toBe('round')
        ->and((float) $kiosk->ui_scale)->toBe(1.2)
        ->and($kiosk->after_add)->toBe('snack')
        ->and($kiosk->low_mode)->toBeTrue();

    Livewire\Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $ctx['kiosk']->id)
        ->set('uiScale', '9.99')->set('columns', '7')->set('menuLayout', '<script>')
        ->set('pin', '123456')->call('save')
        ->assertHasErrors(['uiScale', 'columns', 'menuLayout']);

    // "Automático" volta a null no banco.
    Livewire\Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $ctx['kiosk']->id)->set('columns', 'auto')->set('pin', '123456')->call('save')->assertHasNoErrors();
    expect(Kiosk::withoutGlobalScopes()->find($ctx['kiosk']->id)->columns)->toBeNull();
});
