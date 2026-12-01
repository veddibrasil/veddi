<?php

use App\Enums\OrderChannel;
use App\Events\NewOrderPlaced;
use App\Models\Kiosk;
use App\Models\KioskDeviceToken;
use App\Models\Order;
use App\Models\Product;
use App\Services\Kiosk\KioskPairingService;
use App\Services\Order\OrderService;
use App\Services\Sales\SoldItemsReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

// ─── Produto e pedido ─────────────────────────────────────────────────────────

test('produto novo nasce fora do totem (liberação manual)', function () {
    $ctx = kioskFixture();
    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'product_category_id' => $ctx['product']->product_category_id,
        'name' => 'Sem flag', 'price' => 10, 'active' => true,
    ]);

    expect($product->fresh()->available_in_totem)->toBeFalse();
});

test('totem cria pedido anônimo por buyerData e recusa produto não liberado para o totem', function () {
    $ctx = kioskFixture();
    $service = app(OrderService::class);
    $create = fn (int $productId) => $service->createOrder(
        customerId: null,
        branchId: $ctx['branch']->id,
        cart: ['k' => ['product_id' => $productId, 'qty' => 2]],
        notes: '',
        paymentMethod: 'CARD',
        orderType: 'pickup',
        status: 'awaiting_payment',
        channel: OrderChannel::Totem->value,
        buyerData: ['name' => 'Totem 042', 'phone' => null, 'tax_id' => null],
    );

    $order = $create($ctx['product']->id);

    expect($order->channel)->toBe('totem')
        ->and($order->order_type)->toBe('pickup')
        ->and((float) $order->total)->toBe(50.0)
        ->and($order->customer->name)->toBe('Totem 042');

    $ctx['product']->update(['available_in_totem' => false]);

    expect(fn () => $create($ctx['product']->id))->toThrow(RuntimeException::class, 'não está disponível');
});

test('totem aplica as regras de autoatendimento (quantidade inválida é recusada)', function () {
    $ctx = kioskFixture();

    expect(fn () => app(OrderService::class)->createOrder(
        customerId: null,
        branchId: $ctx['branch']->id,
        cart: ['k' => ['product_id' => $ctx['product']->id, 'qty' => 0]],
        notes: '',
        paymentMethod: 'CARD',
        orderType: 'pickup',
        channel: 'totem',
        buyerData: ['name' => 'Totem 001'],
    ))->toThrow(RuntimeException::class, 'Quantidade inválida');
});

// ─── NewOrderPlaced ───────────────────────────────────────────────────────────

test('pedido do totem não pago nunca imprime na chegada; pago imprime', function () {
    $ctx = kioskFixture();
    $order = new Order(['channel' => 'totem', 'order_type' => 'pickup', 'status' => 'awaiting_payment']);

    expect((new NewOrderPlaced($order))->printOnArrival)->toBeFalse();

    $order->status = 'paid';
    expect((new NewOrderPlaced($order))->printOnArrival)->toBeTrue();
});

test('regressão: a trava de não pago é só do totem (marketplace/chat seguem a regra antiga)', function () {
    foreach (['ifood', '99food', 'keeta', 'chat'] as $channel) {
        $order = new Order(['channel' => $channel, 'order_type' => 'delivery', 'status' => 'pending']);
        $legacy = $order->order_type !== 'pdv' && ! $order->waitsForAcceptance() && ! $order->isClosed();

        expect((new NewOrderPlaced($order))->printOnArrival)->toBe($legacy, $channel);
    }
});

test('totem não entra no aceite nem no filtro do chat nos relatórios', function () {
    expect(SoldItemsReportService::channelOf('totem', 'pickup'))->toBe('totem')
        ->and(SoldItemsReportService::channelOf('chat', 'pickup'))->toBe('chat')
        ->and(SoldItemsReportService::channelOf(null, 'pdv'))->toBe('pdv');

    $ctx = kioskFixture();
    $order = new Order(['channel' => 'totem', 'order_type' => 'pickup', 'status' => 'paid', 'company_id' => $ctx['company']->id]);

    expect($order->waitsForAcceptance())->toBeFalse()
        ->and($order->isMarketplaceOrder())->toBeFalse()
        ->and($order->origin_label)->toBe('Totem');
});

// ─── Pareamento ───────────────────────────────────────────────────────────────

test('código de pareamento é de uso único e só o hash fica no banco', function () {
    $ctx = kioskFixture();
    $pairing = app(KioskPairingService::class);

    $code = $pairing->issueCode($ctx['kiosk']);

    expect($code)->toHaveLength(8)
        ->and(DB::table('kiosk_pairing_codes')->where('code_hash', $code)->exists())->toBeFalse()
        ->and(DB::table('kiosk_pairing_codes')->where('code_hash', hash('sha256', $code))->exists())->toBeTrue();

    $paired = $pairing->redeem(strtolower(substr($code, 0, 4).'-'.substr($code, 4)));

    expect($paired)->not->toBeNull()
        ->and(strlen($paired['token']))->toBe(64)
        ->and($pairing->redeem($code))->toBeNull();
});

test('código vencido ou inexistente não pareia', function () {
    $ctx = kioskFixture();
    $pairing = app(KioskPairingService::class);
    $code = $pairing->issueCode($ctx['kiosk']);

    expect($pairing->redeem('ZZZZZZZZ'))->toBeNull();

    $this->travel(16)->minutes();

    expect($pairing->redeem($code))->toBeNull();
});

test('gerar outro código invalida o anterior', function () {
    $ctx = kioskFixture();
    $pairing = app(KioskPairingService::class);

    $first = $pairing->issueCode($ctx['kiosk']);
    $second = $pairing->issueCode($ctx['kiosk']);

    expect($pairing->redeem($first))->toBeNull()
        ->and($pairing->redeem($second))->not->toBeNull();
});

test('parear de novo mata o token antigo e revogar derruba na hora', function () {
    $ctx = kioskFixture();
    $old = kioskPair($ctx['kiosk']);
    $new = kioskPair($ctx['kiosk']);
    $pairing = app(KioskPairingService::class);

    expect($pairing->findUsableToken($old))->toBeNull()
        ->and($pairing->findUsableToken($new))->not->toBeNull();

    $pairing->revoke($ctx['kiosk']);

    expect($pairing->findUsableToken($new))->toBeNull()
        ->and(KioskDeviceToken::whereNull('revoked_at')->count())->toBe(0);
});

test('pareamento por HTTP grava cookie HttpOnly e limita tentativas', function () {
    $ctx = kioskFixture();
    $code = app(KioskPairingService::class)->issueCode($ctx['kiosk']);

    $response = $this->post(route('kiosk.pair.store'), ['code' => $code]);

    $response->assertRedirect(route('kiosk.app'));
    $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === config('kiosk.token.cookie'));
    expect($cookie)->not->toBeNull()->and($cookie->isHttpOnly())->toBeTrue()->and($cookie->getSameSite())->toBe('strict');

    foreach (range(1, 5) as $i) {
        $this->post(route('kiosk.pair.store'), ['code' => 'WRONG'.$i.'XX'])->assertSessionHasErrors('code');
    }

    $this->post(route('kiosk.pair.store'), ['code' => 'WRONG9XX'])->assertSessionHasErrors('code');
    expect(session('errors')->first('code'))->toContain('Muitas tentativas');
});

// ─── Middleware e isolamento ──────────────────────────────────────────────────

test('sem token o totem vai para o pareamento; com token abre e fixa o tenant', function () {
    $ctx = kioskFixture();

    $this->get(route('kiosk.app'))->assertRedirect(route('kiosk.pair'));
    $this->getJson(route('kiosk.app'))->assertUnauthorized();

    $token = kioskPair($ctx['kiosk']);

    $this->withCookie(config('kiosk.token.cookie'), $token)
        ->get(route('kiosk.app'))
        ->assertOk()
        ->assertSee('Toque para começar');
});

test('totem desativado, módulo cancelado ou token revogado perdem o acesso', function () {
    $ctx = kioskFixture();
    $token = kioskPair($ctx['kiosk']);
    $cookie = config('kiosk.token.cookie');

    $ctx['kiosk']->update(['status' => Kiosk::STATUS_DISABLED]);
    $this->withCookie($cookie, $token)->get(route('kiosk.app'))->assertRedirect(route('kiosk.pair'));

    $ctx['kiosk']->update(['status' => Kiosk::STATUS_ACTIVE]);
    $ctx['company']->update(['kiosk_module_enabled' => false]);
    $this->withCookie($cookie, $token)->get(route('kiosk.app'))->assertRedirect(route('kiosk.pair'));

    $ctx['company']->update(['kiosk_module_enabled' => true]);
    app(KioskPairingService::class)->revoke($ctx['kiosk']);
    $this->withCookie($cookie, $token)->get(route('kiosk.app'))->assertRedirect(route('kiosk.pair'));
});

test('KioskMultiTenancy: token da empresa A só enxerga e atualiza o totem da A', function () {
    $a = kioskFixture('a');
    $b = kioskFixture('b');
    $tokenA = kioskPair($a['kiosk']);
    $this->withCredentials()->withCookie(config('kiosk.token.cookie'), $tokenA)
        ->postJson(route('kiosk.heartbeat'), ['app_version' => '1.2.3'])
        ->assertOk()
        ->assertJsonPath('kiosk_id', $a['kiosk']->id);

    expect($a['kiosk']->fresh()->app_version)->toBe('1.2.3')
        ->and($a['kiosk']->fresh()->last_seen_at)->not->toBeNull()
        ->and(Kiosk::withoutGlobalScopes()->find($b['kiosk']->id)->last_seen_at)->toBeNull();

    // Escopo de empresa: com o tenant da A, o totem da B não aparece.
    app()->instance('current.company', $a['company']);
    expect(Kiosk::pluck('id')->all())->toBe([$a['kiosk']->id]);
});

test('heartbeat guarda o modo de exibição e a tela cheia; valor inventado é recusado', function () {
    $ctx = kioskFixture('hb');
    $token = kioskPair($ctx['kiosk']);

    $this->withCredentials()->withCookie(config('kiosk.token.cookie'), $token)
        ->postJson(route('kiosk.heartbeat'), ['display_mode' => 'fullscreen', 'fullscreen' => true])->assertOk();
    expect($ctx['kiosk']->fresh()->last_display_mode)->toBe('fullscreen')->and($ctx['kiosk']->fresh()->last_fullscreen)->toBeTrue();

    $this->withCredentials()->withCookie(config('kiosk.token.cookie'), $token)
        ->postJson(route('kiosk.heartbeat'), ['display_mode' => 'browser', 'fullscreen' => false])->assertOk();
    expect($ctx['kiosk']->fresh()->last_display_mode)->toBe('browser')->and($ctx['kiosk']->fresh()->last_fullscreen)->toBeFalse();

    $this->withCredentials()->withCookie(config('kiosk.token.cookie'), $token)
        ->postJson(route('kiosk.heartbeat'), ['display_mode' => '<script>'])->assertStatus(422);
});

test('uma maquininha só pode estar em um totem', function () {
    $a = kioskFixture('a');
    $terminalId = DB::table('payment_terminals')->insertGetId([
        'company_id' => $a['company']->id, 'branch_id' => $a['branch']->id, 'name' => 'POS', 'mode' => 'connecttef',
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $a['kiosk']->update(['payment_terminal_id' => $terminalId]);

    expect(fn () => Kiosk::withoutGlobalScopes()->create([
        'company_id' => $a['company']->id, 'branch_id' => $a['branch']->id, 'name' => 'Outro', 'payment_terminal_id' => $terminalId,
    ]))->toThrow(\Illuminate\Database\QueryException::class);
});

test('slug totem é reservado e novo totem nasce com Pagar no caixa ligado', function () {
    $ctx = kioskFixture();

    expect((new \App\Rules\ReservedSlug)->validate('slug', 'totem', function () use (&$failed) {
        $failed = true;
    }))->toBeNull()
        ->and($failed ?? false)->toBeTrue()
        ->and($ctx['kiosk']->payment_methods)->toBe(['counter']);
});
