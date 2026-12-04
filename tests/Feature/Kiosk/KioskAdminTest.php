<?php

use App\Livewire\Admin\Kiosks\Index;
use App\Models\Kiosk;
use App\Models\User;
use App\Services\Kiosk\KioskOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

function kioskAdmin(array $ctx): User
{
    $user = User::factory()->create();
    DB::table('company_user')->insert(['company_id' => $ctx['company']->id, 'user_id' => $user->id, 'role' => 'company_admin', 'created_at' => now(), 'updated_at' => now()]);

    return $user;
}

test('painel: só company_admin com o módulo cria totem; limite por empresa vale', function () {
    $ctx = kioskFixture('a');
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    Livewire::actingAs($admin)->test(Index::class)
        ->set('name', 'Totem novo')->set('branchId', $ctx['branch']->id)->set('methods', ['counter', 'pix'])
        ->call('create')
        ->set('name', 'Totem novo')->set('branchId', $ctx['branch']->id)->set('methods', ['counter'])
        ->set('pin', '123456')->call('save')
        ->assertHasNoErrors();

    expect(Kiosk::withoutGlobalScopes()->where('name', 'Totem novo')->exists())->toBeTrue();

    $ctx['company']->update(['kiosk_max_units' => 1]);
    Livewire::actingAs($admin)->test(Index::class)->call('create')->assertSet('showForm', false);
});

test('painel: Pix só salva se a filial tem telefone (contato da cobrança Vindi) e o totem esconde o Pix sem ele', function () {
    $ctx = kioskFixture('p');
    $ctx['branch']->update(['payment_methods' => ['chat' => ['pickup' => ['pix_online', 'cash']]]]);
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('create')
        ->set('name', 'Com Pix')->set('branchId', $ctx['branch']->id)->set('methods', ['pix'])
        ->set('pin', '123456')->call('save')
        ->assertHasErrors('methods');

    $ctx['kiosk']->update(['payment_methods' => ['pix', 'counter']]);
    $payload = app(\App\Services\Kiosk\KioskConfigPayload::class);
    expect($payload->availableMethods($ctx['kiosk']->fresh(), $ctx['branch']->fresh()))->toBe(['counter']);

    $ctx['branch']->update(['phone' => '(11) 3000-1234']);
    expect($payload->availableMethods($ctx['kiosk']->fresh(), $ctx['branch']->fresh()))->toBe(['pix', 'counter']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('create')
        ->set('name', 'Com Pix')->set('branchId', $ctx['branch']->id)->set('methods', ['pix'])
        ->set('pin', '123456')->call('save')
        ->assertHasNoErrors();
});

test('painel: nota fiscal liga e desliga por totem e o texto reflete a NFC-e automática da filial', function () {
    $ctx = kioskFixture('nf');
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('edit', $ctx['kiosk']->id)
        ->assertSet('issueFiscalNote', true)
        ->assertSet('lockScreen', true)
        ->set('pin', '123456')
        ->set('issueFiscalNote', false)
        ->assertSee('ficam "sem nota" no Controle de notas fiscais', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($ctx['kiosk']->fresh()->issue_fiscal_note)->toBeFalse();

    Livewire::actingAs($admin)->test(Index::class)->call('edit', $ctx['kiosk']->id)
        ->assertSet('issueFiscalNote', false)
        ->set('issueFiscalNote', true)->call('save')->assertHasNoErrors();
    expect($ctx['kiosk']->fresh()->issue_fiscal_note)->toBeTrue();
});

test('painel: com o bloqueio ligado o PIN é obrigatório (é a senha para sair); desligado, opcional; PIN existente basta', function () {
    $ctx = kioskFixture('lk');
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    Livewire::actingAs($admin)->test(Index::class)->call('edit', $ctx['kiosk']->id)
        ->set('lockScreen', true)->set('pin', '')->call('save')->assertHasErrors('pin');

    Livewire::actingAs($admin)->test(Index::class)->call('edit', $ctx['kiosk']->id)
        ->set('lockScreen', false)->set('pin', '')->call('save')->assertHasNoErrors();
    expect($ctx['kiosk']->fresh()->lock_screen)->toBeFalse();

    Livewire::actingAs($admin)->test(Index::class)->call('edit', $ctx['kiosk']->id)
        ->set('lockScreen', true)->set('pin', '654321')->call('save')->assertHasNoErrors();
    expect($ctx['kiosk']->fresh()->lock_screen)->toBeTrue()->and($ctx['kiosk']->fresh()->admin_pin_hash)->not->toBeNull();

    // Já tem PIN gravado: editar sem digitar de novo não trava.
    Livewire::actingAs($admin)->test(Index::class)->call('edit', $ctx['kiosk']->id)
        ->set('name', 'Totem renomeado')->set('pin', '')->call('save')->assertHasNoErrors();
});

test('painel: cartão exige maquininha dedicada e módulo PDV', function () {
    $ctx = kioskWithCard('c');
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    Livewire::actingAs($admin)->test(Index::class)
        ->call('create')
        ->set('name', 'Com cartão')->set('branchId', $ctx['branch']->id)->set('methods', ['card'])->set('terminalId', null)
        ->set('pin', '123456')->call('save')
        ->assertHasErrors('terminalId');

    // A maquininha já dedicada a outro totem não aparece como opção.
    $component = Livewire::actingAs($admin)->test(Index::class)->call('create')->set('branchId', $ctx['branch']->id);
    expect($component->instance()->terminals->pluck('id')->all())->not->toContain($ctx['terminal']->id);
});

test('painel: maquininha com cartão ou Pix exige PIN, mesmo com o bloqueio desligado', function () {
    $ctx = kioskWithCard('pn');
    $ctx['kiosk']->forceFill(['admin_pin_hash' => null])->save();
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    Livewire::actingAs($admin)->test(Index::class)->call('edit', $ctx['kiosk']->id)
        ->set('lockScreen', false)->set('pin', '')->call('save')->assertHasErrors('pin');

    Livewire::actingAs($admin)->test(Index::class)->call('edit', $ctx['kiosk']->id)
        ->set('lockScreen', false)->set('pin', '654321')->call('save')->assertHasNoErrors();
});

test('painel: código de pareamento aparece uma vez e funciona; revogar derruba o aparelho', function () {
    $ctx = kioskFixture('p');
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    $component = Livewire::actingAs($admin)->test(Index::class)->call('issueCode', $ctx['kiosk']->id);
    $code = $component->get('issuedCode');

    expect($code)->toHaveLength(8);
    $paired = app(\App\Services\Kiosk\KioskPairingService::class)->redeem($code);
    expect($paired)->not->toBeNull();

    $component->call('dismissCode')->assertSet('issuedCode', null);
    $component->call('revoke', $ctx['kiosk']->id);

    expect(app(\App\Services\Kiosk\KioskPairingService::class)->findUsableToken($paired['token']))->toBeNull();
});

test('painel: usuário sem ser admin da empresa leva 403', function () {
    $ctx = kioskFixture('z');
    $other = User::factory()->create();
    app()->instance('current.company', $ctx['company']);

    Livewire::actingAs($other)->test(Index::class)->assertForbidden();
});

test('painel: totem com pedidos não é excluído, só desativado', function () {
    $ctx = kioskWithCard('d');
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);
    app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter');

    Livewire::actingAs($admin)->test(Index::class)->call('remove', $ctx['kiosk']->id);

    expect(Kiosk::withoutGlobalScopes()->find($ctx['kiosk']->id))->not->toBeNull();
});

test('caixa: pedido do totem só é recebido com caixa aberto, escolhe a forma e libera a cozinha', function () {
    \Illuminate\Support\Facades\Event::fake([\App\Events\NewOrderPlaced::class, \App\Events\OrderStatusUpdated::class]);
    $ctx = kioskWithCard('e');
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);
    $order = app(KioskOrderService::class)->place($ctx['kiosk'], kioskCart($ctx), 'counter')['order'];

    $screen = Livewire::actingAs($admin)->test(\App\Livewire\Admin\Orders\Show::class, ['order' => $order])
        ->set('receivedAs', 'pix')->call('confirmPayment');

    // Sem caixa aberto: recusa e não paga.
    expect($order->fresh()->status)->toBe('awaiting_payment');

    DB::table('pdv_cash_sessions')->insert([
        'company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'user_id' => $admin->id,
        'opening_amount' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $screen->call('confirmPayment');

    $fresh = $order->fresh();
    expect($fresh->status)->toBe('paid')
        ->and($fresh->payments()->first()->payment_gateway)->toBe('pix_manual')
        ->and($fresh->pdv_cash_session_id)->not->toBeNull()
        ->and($fresh->kiosk_released_at)->not->toBeNull();
    \Illuminate\Support\Facades\Event::assertDispatchedTimes(\App\Events\NewOrderPlaced::class, 1);
});

test('alerta de totem sem sinal: janela de 30 min e totem online não alertam', function () {
    $ctx = kioskFixture('o2');
    \Illuminate\Support\Facades\Cache::flush();

    $ctx['kiosk']->forceFill(['last_seen_at' => now()->subMinute()])->save();
    $this->artisan('kiosk:report-offline')->expectsOutput('Totens sem sinal alertados: 0')->assertSuccessful();

    $ctx['kiosk']->forceFill(['last_seen_at' => now()->subMinutes(30)])->save();
    $this->artisan('kiosk:report-offline')->expectsOutput('Totens sem sinal alertados: 1')->assertSuccessful();
    $this->artisan('kiosk:report-offline')->expectsOutput('Totens sem sinal alertados: 0')->assertSuccessful();
});

test('fila do caixa lista só pedidos do totem aguardando no caixa, com senha, da própria empresa', function () {
    $a = kioskWithCard('qa');
    $b = kioskWithCard('qb');
    $admin = kioskAdmin($a);
    app()->instance('current.company', $a['company']);
    $mine = app(KioskOrderService::class)->place($a['kiosk'], kioskCart($a), 'counter')['order'];
    app(KioskOrderService::class)->place($a['kiosk']->fresh(), kioskCart($a), 'card', cardType: 'credit'); // cartão: não entra
    app()->instance('current.company', $b['company']);
    app(KioskOrderService::class)->place($b['kiosk'], kioskCart($b), 'counter');
    app()->instance('current.company', $a['company']);

    $orders = Livewire::actingAs($admin)->test(\App\Livewire\Admin\Kiosks\CounterQueue::class)->assertSee('001')->instance()->orders;

    expect($orders->pluck('id')->all())->toBe([$mine->id]);
});

test('painel: excluir o totem solta a maquininha dedicada para usar em outro', function () {
    $ctx = kioskWithCard('rm');
    $admin = kioskAdmin($ctx);
    app()->instance('current.company', $ctx['company']);

    Livewire::actingAs($admin)->test(Index::class)->call('remove', $ctx['kiosk']->id);

    expect(Kiosk::withTrashed()->find($ctx['kiosk']->id)->payment_terminal_id)->toBeNull();

    $second = Kiosk::withoutGlobalScopes()->create(['company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id, 'name' => 'Outro', 'payment_terminal_id' => $ctx['terminal']->id]);
    expect($second->payment_terminal_id)->toBe($ctx['terminal']->id);
});

test('painel: a escolha da maquininha começa vazia e é descartada ao trocar de filial', function () {
    $ctx = kioskWithCard('v');
    app()->instance('current.company', $ctx['company']);

    $component = Livewire::actingAs(kioskAdmin($ctx))->test(Index::class)
        ->call('create')
        ->set('methods', ['card']);

    // Opção vazia habilitada: um `placeholder` desabilitado faria a tela mostrar uma maquininha não escolhida.
    preg_match('/<option([^>]*)>\s*Escolha a maquininha/', $component->html(), $option);
    expect($option[1] ?? '')->toContain('value=""')->not->toContain('disabled');

    $component->set('terminalId', $ctx['terminal']->id)
        ->set('branchId', $ctx['branch']->id + 999)
        ->assertSet('terminalId', null);
});
