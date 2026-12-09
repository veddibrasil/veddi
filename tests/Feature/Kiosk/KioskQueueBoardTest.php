<?php

use App\Livewire\Admin\Kiosks\Index;
use App\Models\Branch;
use App\Models\Order;
use App\Models\User;
use App\Rules\ReservedSlug;
use App\Services\Kiosk\QueueBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

function boardOrder(array $ctx, int $code, string $status, array $extra = []): Order
{
    $order = new Order;
    $order->forceFill(array_merge([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'channel' => 'totem',
        'order_type' => 'pickup',
        'status' => $status,
        'total' => 25,
        'subtotal' => 25,
        'pickup_code' => $code,
        'kiosk_released_at' => now(),
    ], $extra))->save();

    return $order;
}

function boardToken(array $ctx): string
{
    $token = QueueBoard::newToken();
    Branch::withoutGlobalScopes()->whereKey($ctx['branch']->id)->update(['queue_display_token' => $token]);

    return $token;
}

test('painel de senhas: separa preparando e pronto, só do totem, pago e da filial do token', function () {
    $ctx = kioskFixture('a');
    $other = kioskFixture('b');
    $token = boardToken($ctx);

    boardOrder($ctx, 12, 'preparing');
    boardOrder($ctx, 13, 'paid');
    boardOrder($ctx, 7, 'ready');
    // Fora do painel: não liberado, aguardando pagamento, entregue, outro canal, pronto há muito tempo, outra empresa.
    boardOrder($ctx, 20, 'preparing', ['kiosk_released_at' => null]);
    boardOrder($ctx, 21, 'awaiting_payment');
    boardOrder($ctx, 22, 'delivered');
    boardOrder($ctx, 23, 'preparing', ['channel' => 'chat']);
    $stale = boardOrder($ctx, 24, 'ready');
    DB::table('orders')->where('id', $stale->id)->update(['updated_at' => now()->subMinutes(45)]);
    boardOrder($other, 99, 'preparing');

    $data = $this->getJson(route('kiosk.board.data', $token))->assertOk()->json();

    expect($data['preparing'])->toBe(['012', '013'])
        ->and($data['ready'])->toBe(['007'])
        ->and($data['preparing_total'])->toBe(2)
        ->and($data['ready_total'])->toBe(1);
});

test('painel de senhas: só expõe a senha, nunca dados do cliente ou do pedido', function () {
    $ctx = kioskFixture('a');
    $token = boardToken($ctx);
    boardOrder($ctx, 5, 'preparing', ['total' => 77.77]);

    $page = $this->get(route('kiosk.board', $token))->assertOk();

    $page->assertSee($ctx['company']->name)->assertSee('Preparando')->assertSee('Pronto')
        ->assertDontSee('77,77')->assertDontSee('77.77');
    expect($this->getJson(route('kiosk.board.data', $token))->json())
        ->toHaveKeys(['preparing', 'ready', 'preparing_total', 'ready_total', 'updated_at'])
        ->and(array_keys($this->getJson(route('kiosk.board.data', $token))->json()))->toHaveCount(5);
});

test('painel de senhas: respostas privadas (sem cache, sem referer) e noindex', function () {
    $ctx = kioskFixture('a');
    $token = boardToken($ctx);

    $response = $this->get(route('kiosk.board', $token))->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('X-Robots-Tag'))->toContain('noindex');
});

test('painel de senhas: token inválido, mal formado, revogado ou de módulo desligado dá 404', function () {
    $ctx = kioskFixture('a');
    $token = boardToken($ctx);

    $this->get(route('kiosk.board', str_repeat('a', 40)))->assertNotFound();
    $this->get(route('kiosk.board', 'curto'))->assertNotFound();
    $this->getJson(route('kiosk.board.data', str_repeat('b', 40)))->assertNotFound();

    $this->get(route('kiosk.board', $token))->assertOk();

    $ctx['company']->forceFill(['kiosk_module_enabled' => false])->save();
    $this->get(route('kiosk.board', $token))->assertNotFound();
    $ctx['company']->forceFill(['kiosk_module_enabled' => true])->save();

    Branch::withoutGlobalScopes()->whereKey($ctx['branch']->id)->update(['active' => false]);
    $this->get(route('kiosk.board', $token))->assertNotFound();
    Branch::withoutGlobalScopes()->whereKey($ctx['branch']->id)->update(['active' => true, 'queue_display_token' => null]);
    $this->get(route('kiosk.board', $token))->assertNotFound();
});

test('painel de senhas: o token de uma filial nunca mostra senhas de outra', function () {
    $a = kioskFixture('a');
    $b = kioskFixture('b');
    $tokenA = boardToken($a);
    boardOrder($a, 1, 'preparing');
    boardOrder($b, 2, 'preparing');

    expect($this->getJson(route('kiosk.board.data', $tokenA))->json('preparing'))->toBe(['001']);
});

test('painel de senhas: limita a quantidade por coluna e informa o total', function () {
    $ctx = kioskFixture('a');
    $token = boardToken($ctx);
    config(['kiosk.queue_board.max_per_column' => 3]);

    foreach (range(1, 5) as $code) {
        boardOrder($ctx, $code, 'preparing');
    }

    $data = $this->getJson(route('kiosk.board.data', $token))->json();

    expect($data['preparing'])->toHaveCount(3)->and($data['preparing_total'])->toBe(5);
});

test('admin: company_admin cria, troca e desativa o link do painel; só filial com totem', function () {
    $ctx = kioskFixture('a');
    $admin = kioskPanelAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    $component = Livewire::actingAs($admin)->test(Index::class)->call('generateBoardLink', $ctx['branch']->id);
    $first = Branch::withoutGlobalScopes()->find($ctx['branch']->id)->queue_display_token;
    expect($first)->toMatch('/^[A-Za-z0-9]{40}$/');
    $this->getJson(route('kiosk.board.data', $first))->assertOk();

    $component->call('generateBoardLink', $ctx['branch']->id);
    $second = Branch::withoutGlobalScopes()->find($ctx['branch']->id)->queue_display_token;
    expect($second)->not->toBe($first);
    $this->getJson(route('kiosk.board.data', $first))->assertNotFound();

    $component->call('revokeBoardLink', $ctx['branch']->id);
    expect(Branch::withoutGlobalScopes()->find($ctx['branch']->id)->queue_display_token)->toBeNull();
    $this->getJson(route('kiosk.board.data', $second))->assertNotFound();

    // Filial sem totem não ganha painel.
    $empty = Branch::withoutGlobalScopes()->create(['company_id' => $ctx['company']->id, 'name' => 'Sem totem', 'address' => 'Rua B', 'city' => 'SP', 'active' => true]);
    Livewire::actingAs($admin)->test(Index::class)->call('generateBoardLink', $empty->id);
    expect(Branch::withoutGlobalScopes()->find($empty->id)->queue_display_token)->toBeNull();
});

test('admin: não gera link para filial de outra empresa nem sem ser company_admin', function () {
    $ctx = kioskFixture('a');
    $other = kioskFixture('b');
    app()->instance('current.company', $ctx['company']);

    $manager = User::factory()->create();
    DB::table('company_user')->insert(['company_id' => $ctx['company']->id, 'user_id' => $manager->id, 'role' => 'branch_manager', 'created_at' => now(), 'updated_at' => now()]);
    Livewire::actingAs($manager)->test(Index::class)->assertForbidden();

    $admin = kioskPanelAdmin($ctx);
    app()->instance('current.company', $ctx['company']);
    expect(fn () => Livewire::actingAs($admin)->test(Index::class)->call('generateBoardLink', $other['branch']->id))->not->toThrow(Throwable::class);
    expect(Branch::withoutGlobalScopes()->find($other['branch']->id)->queue_display_token)->toBeNull();
});

test('admin: a tela mostra o link do totem, o passo a passo e o link do painel', function () {
    $ctx = kioskFixture('a');
    $admin = kioskPanelAdmin($ctx);
    app()->instance('current.company', $ctx['company']);
    $token = boardToken($ctx);

    Livewire::actingAs($admin)->test(Index::class)
        ->assertSee(route('kiosk.app'))
        ->assertSee(route('kiosk.pair'))
        ->assertSee('Passo a passo da instalação')
        ->assertSee(route('kiosk.board', $token));
});

test('totem instalável: manifest, service worker e tela offline públicos', function () {
    $manifest = $this->get(route('kiosk.manifest'))->assertOk();
    expect($manifest->headers->get('Content-Type'))->toContain('manifest+json');
    $json = $manifest->json();
    expect($json['start_url'])->toBe('/totem/app')->and($json['scope'])->toBe('/totem/')->and($json['display'])->toBe('fullscreen')
        ->and(collect($json['icons'])->pluck('sizes')->all())->toContain('192x192', '512x512');

    foreach ($json['icons'] as $icon) {
        expect(public_path($icon['src']))->toBeFile();
    }

    $sw = $this->get(route('kiosk.sw'))->assertOk();
    expect($sw->headers->get('Content-Type'))->toContain('javascript')
        ->and($sw->headers->get('Service-Worker-Allowed'))->toBe('/totem/')
        ->and($sw->getContent())->toContain('/totem/offline');

    $this->get(route('kiosk.offline'))->assertOk()->assertSee('Estamos sem conexão');
    $this->get(route('kiosk.pair'))->assertOk()->assertSee('rel="manifest"', false)->assertSee('Instalar o totem');
});

function kioskPanelAdmin(array $ctx): User
{
    $user = User::factory()->create();
    DB::table('company_user')->insert(['company_id' => $ctx['company']->id, 'user_id' => $user->id, 'role' => 'company_admin', 'created_at' => now(), 'updated_at' => now()]);

    return $user;
}

test('instala o totem e a fila como dois PWAs separados, com escopos que não se cruzam', function () {
    $token = boardToken(kioskFixture('p'));

    $totem = $this->get(route('kiosk.manifest'))->assertOk()->json();
    $board = $this->get(route('kiosk.board.manifest', $token))->assertOk()->json();

    foreach (['id', 'name', 'short_name', 'start_url', 'scope', 'theme_color'] as $key) {
        expect($board[$key])->not->toBe($totem[$key]);
    }

    expect(array_column($totem['icons'], 'src'))->not->toContain(...array_column($board['icons'], 'src'))
        ->and($totem['start_url'])->toStartWith($totem['scope'])
        ->and($board['start_url'])->toStartWith($board['scope'])
        ->and($board['scope'])->not->toStartWith($totem['scope'])
        ->and($totem['scope'])->not->toStartWith($board['scope']);

    foreach ([...$totem['icons'], ...$board['icons']] as $icon) {
        expect(public_path($icon['src']))->toBeFile();
    }

    $this->get(route('kiosk.board.sw'))->assertOk()->assertHeader('Service-Worker-Allowed', '/painel-senhas/')->assertSee('veddi-fila-', false);
    $this->get(route('kiosk.sw'))->assertOk()->assertHeader('Service-Worker-Allowed', '/totem/')->assertSee('veddi-totem-', false)->assertSee('startsWith(CACHE_PREFIX)', false);
    $this->get(route('kiosk.board.offline'))->assertOk()->assertSee('Painel de senhas sem conexão');
    $this->get(route('kiosk.board', $token))->assertOk()->assertSee(route('kiosk.board.manifest', $token, false), false);
});

test('mantém os endereços antigos, nega manifest de link inválido e reserva o slug', function () {
    $token = boardToken(kioskFixture('p'));

    $this->get('/totem')->assertRedirect('/totem/app');
    $this->get('/totem/painel/'.$token)->assertRedirect(route('kiosk.board', $token));
    $this->get(route('kiosk.board.manifest', str_repeat('a', 40)))->assertNotFound();
    $this->get(route('kiosk.board', str_repeat('a', 40)))->assertNotFound()->assertSee('painel de senhas não está ativo');

    expect(Validator::make(['slug' => 'painel-senhas'], ['slug' => [new ReservedSlug]])->fails())->toBeTrue();

    // Nomes de rota repetidos só estouram no route:cache do deploy.
    expect(fn () => app('router')->getRoutes()->compile())->not->toThrow(LogicException::class);
});

test('manifest do site tem nome da marca e ícones que existem', function () {
    $manifest = json_decode(file_get_contents(public_path('favicon/site.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['name'])->toBe('Veddi')->and($manifest['short_name'])->toBe('Veddi');

    foreach ($manifest['icons'] as $icon) {
        expect(public_path($icon['src']))->toBeFile();
    }
});
