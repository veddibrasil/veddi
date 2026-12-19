<?php

use App\Jobs\SendManagerPushJob;
use App\Livewire\Chat\Review;
use App\Models\CompanyFiscalConfig;
use App\Models\DeliveryDriver;
use App\Models\DeliveryRunStop;
use App\Models\ManagerAlert;
use App\Models\ManagerAlertPreference;
use App\Models\OrderReview;
use App\Models\PushSubscription;
use App\Services\Delivery\DispatchService;
use App\Services\Delivery\DriverSettlementService;
use App\Services\Messaging\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);
require_once __DIR__.'/../../Support/RouteMatrix.php';
beforeEach(function () {
    config(['ai.enabled' => true, 'manager.enabled' => true, 'tax_suggestions.enabled' => true]);
    $this->w = matrixWorld();
    $this->c = $this->w['company'];
    $this->b = $this->w['branch'];
    $this->admin = matrixUser($this->c, $this->b, 'company_admin');
    $this->actingAs($this->admin);
    app()->instance('current.company', $this->c);
});
it('abre o modo TV e impede troca de estação e acesso operacional ao gestor', function () {
    $this->get('/admin/orders/kds')->assertOk();
    $this->get('/admin/delivery/dispatch')->assertOk();
    $this->get('/admin/reviews')->assertOk();
    $this->get('/gestor')->assertOk();
    $this->get('/admin/dashboard')->assertOk();
    $this->get('/gestor/sw.js')->assertOk()->assertSee("const scope = '/gestor'", false);
    $this->get('/entregador/manifest.webmanifest')->assertJsonPath('scope', '/entregador');
    $this->actingAs(matrixUser($this->c, $this->b, 'bar'))->get('/admin/orders/kds/cozinha')->assertForbidden();
    $this->get('/admin/orders/kds/bar')->assertOk();
    $this->get('/gestor')->assertForbidden();
});
it('valida link, deduplica avaliação e avisa o gerente', function () {
    $o = $this->w['order'];
    $o->update(['status' => 'delivered']);
    $url = Review::link($o);
    $this->get($url)->assertOk();
    $this->get($url.'x')->assertForbidden();
    Livewire::test(Review::class, ['token' => $url])->call('rate', 2)->call('rate', 5)->assertDontSee('Avaliar também no Google');
    expect(OrderReview::count())->toBe(1);
    $this->assertDatabaseHas('company_notifications', ['type' => 'negative_review', 'company_id' => $this->c->id]);
    $this->travel(8)->days();
    $this->get($url)->assertForbidden();
});
it('registra clique Google apenas para cinco estrelas', function () {
    $this->b->update(['google_review_url' => 'https://g.page/r/test']);
    $o = $this->w['order'];
    $o->update(['status' => 'delivered']);
    Livewire::test(Review::class, ['token' => Review::link($o)])->call('rate', 5)->assertSee('Avaliar também no Google')->call('google')->assertRedirect('https://g.page/r/test');
    expect(OrderReview::first()->google_redirect_clicked_at)->not->toBeNull();
});
it('confere filial e quota antes de responder com dados auditáveis', function () {
    config(['ai.included_questions_per_month' => 1]);
    Livewire::test(\App\Livewire\Admin\Assistant::class)->set('question', 'Quanto vendi hoje?')->call('ask')->assertSee('Fonte dos dados')->set('question', 'vendas')->call('ask')->assertHasErrors('question');
    Livewire::test(\App\Livewire\Admin\Assistant::class)->set('branch', 9999)->set('question', 'vendas')->call('ask')->assertForbidden();
    Livewire::test(\App\Livewire\Admin\Assistant::class)->set('question', 'Como está o DRE?')->call('ask')->assertHasErrors('question');
});
it('despacha e fecha uma rota uma única vez', function () {
    $u = matrixUser($this->c, $this->b, 'entrega');
    $o = $this->w['order'];
    $o->update(['status' => 'ready', 'order_type' => 'delivery']);
    Livewire::test(\App\Livewire\Admin\Delivery\Dispatch::class)->set('form.name', 'Rui')->set('form.user_id', $u->id)->set('form.phone', '41999998888')->set('form.payout_per_delivery', '7,00')->call('saveDriver')->assertHasNoErrors();
    $d = DeliveryDriver::firstOrFail();
    app(DispatchService::class)->dispatch($this->b, $d->id, [$o->id]);
    expect($o->refresh()->status)->toBe('out_for_delivery');
    $this->actingAs($u)->get('/entregador')->assertOk();
    $stop = DeliveryRunStop::firstOrFail();
    Livewire::test(\App\Livewire\Driver::class)->call('start')->call('change', $stop->id, 'arrive')->call('change', $stop->id, 'delivered');
    expect($o->refresh()->status)->toBe('delivered');
    $service = app(DriverSettlementService::class);
    expect($service->settle($d, 100)->net_cents)->toBe(600)->and($service->settle($d, 0))->toBeNull();
});
it('silencia na madrugada, remove 410 e deduplica push', function () {
    config(['manager.public_key' => 'pub', 'manager.private_key' => 'priv']);
    $ids = ['company_id' => $this->c->id, 'user_id' => $this->admin->id];
    $p = ManagerAlertPreference::create($ids + ['quiet_hours_start' => '22:00:00', 'quiet_hours_end' => '07:00:00']);
    $a = ManagerAlert::create($ids + ['title' => 'teste', 'url' => '/gestor', 'alert_key' => 'test', 'window' => '2026']);
    PushSubscription::create($ids + ['endpoint_hash' => 'hash', 'endpoint' => 'https://fcm.googleapis.com/example', 'public_key' => 'x', 'auth_token' => 'y', 'device_label' => 'phone']);
    $job = new SendManagerPushJob($this->c->id, $a->id);
    $push = Mockery::mock(WebPushService::class)->makePartial();
    $push->shouldReceive('send')->once()->andReturn(410);
    $this->travelTo(today()->setHour(2));
    $job->handle($push);
    expect(PushSubscription::count())->toBe(1);
    $this->travelTo(today()->setHour(9));
    $job->handle($push);
    $job->handle($push);
    expect(PushSubscription::count())->toBe(0);
});
it('persiste o NCM e CEST Cosmos e sugere sem alterar o produto', function () {
    config(['stock.cosmos_token' => 'fake', 'stock.gtin_lookup_enabled' => true]);
    Http::fake(['*' => Http::response(['description' => 'Bebida', 'ncm' => ['code' => '22030000'], 'cest' => ['code' => '0302100']])]);
    $config = new CompanyFiscalConfig(['company_id' => $this->c->id, 'branch_id' => $this->b->id, 'crt' => 1]);
    $result = app(\App\Services\Fiscal\TaxSuggestionService::class)->suggest('Teste', '7891234567895', null, $config);
    expect($result->fields['ncm'])->toBe('22030000')->and($result->fields['cest'])->toBe('0302100');
    $this->assertDatabaseHas('gtin_lookups', ['ncm' => '22030000', 'cest' => '0302100']);
});

// ── N3: despacho, ocorrência e acerto ────────────────────────────────────────

function waveDriver($company, $branch, ?int $userId = null, int $perDelivery = 700): DeliveryDriver
{
    return DeliveryDriver::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $userId,
        'name' => 'Rui', 'phone' => '41999998888', 'vehicle_type' => 'moto',
        'payout_model' => 'per_delivery', 'payout_per_delivery_cents' => $perDelivery,
    ]);
}

function waveReadyOrder($world, array $attributes = []): \App\Models\Order
{
    $order = $world['order']->replicate();
    $order->fill($attributes + ['status' => 'ready', 'order_type' => 'delivery'])->save();

    return $order->refresh();
}

it('despacho avulso conclui pela tela e devolve ocorrência para a fila', function () {
    $driver = waveDriver($this->c, $this->b);
    $first = waveReadyOrder($this->w);
    $second = waveReadyOrder($this->w);

    Livewire::test(\App\Livewire\Admin\Delivery\Dispatch::class)
        ->assertSee($first->displayNumber())
        ->set('ids', [(string) $first->id, (string) $second->id])
        ->set('driverId', $driver->id)
        ->call('sendRun')
        ->assertHasNoErrors();

    expect($first->refresh()->status)->toBe('out_for_delivery')
        ->and($driver->refresh()->status)->toBe('on_route');

    $stops = DeliveryRunStop::orderBy('sequence')->get();
    $service = app(DispatchService::class);

    // Só a primeira parada aceita ação.
    expect(fn () => $service->advanceStop($driver, $stops[1]->id, 'delivered'))
        ->toThrow(\Illuminate\Validation\ValidationException::class);

    Livewire::test(\App\Livewire\Admin\Delivery\Dispatch::class)->call('completeStop', $driver->id, $stops[0]->id);
    $service->advanceStop($driver, $stops[1]->id, 'failed', 'Cliente não atende');

    expect($first->refresh()->status)->toBe('delivered')
        ->and($stops[1]->refresh()->status)->toBe('failed')
        ->and($driver->refresh()->status)->toBe('available')
        ->and(\App\Models\DeliveryRun::first()->status)->toBe('completed');

    Livewire::test(\App\Livewire\Admin\Delivery\Dispatch::class)->call('resolveFailure', $stops[1]->id, true);
    expect($second->refresh()->status)->toBe('ready')
        ->and($stops[1]->refresh()->resolved_at)->not->toBeNull();

    // Volta para a fila e sai em outra rota com o mesmo pedido.
    $service->dispatch($this->b, $driver->id, [$second->id]);
    expect(DeliveryRunStop::where('order_id', $second->id)->count())->toBe(2);
});

it('recusa pedido de outra filial, pedido não pronto e entregador ocupado', function () {
    $driver = waveDriver($this->c, $this->b);
    $notReady = waveReadyOrder($this->w, ['status' => 'preparing']);
    $service = app(DispatchService::class);

    expect(fn () => $service->dispatch($this->b, $driver->id, [$notReady->id]))
        ->toThrow(\Illuminate\Validation\ValidationException::class);

    $other = matrixWorld();
    $foreign = waveReadyOrder($other);
    expect(fn () => $service->dispatch($this->b, $driver->id, [$foreign->id]))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($foreign->refresh()->status)->toBe('ready');

    $service->dispatch($this->b, $driver->id, [waveReadyOrder($this->w)->id]);
    expect(fn () => $service->dispatch($this->b, $driver->id, [waveReadyOrder($this->w)->id]))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('pedido cancelado na rota vira ocorrência e não é marcado entregue', function () {
    $driver = waveDriver($this->c, $this->b);
    $order = waveReadyOrder($this->w);
    app(DispatchService::class)->dispatch($this->b, $driver->id, [$order->id]);
    $order->update(['status' => 'cancelled']);

    $stop = DeliveryRunStop::firstOrFail();
    app(DispatchService::class)->advanceStop($driver, $stop->id, 'delivered');

    expect($stop->refresh()->status)->toBe('failed')
        ->and($stop->failure_reason)->toBe('Pedido cancelado durante a rota.')
        ->and($order->refresh()->status)->toBe('cancelled');
});

it('código de confirmação errado não conclui a entrega', function () {
    $driver = waveDriver($this->c, $this->b);
    $order = waveReadyOrder($this->w);
    app(DispatchService::class)->dispatch($this->b, $driver->id, [$order->id]);
    $stop = DeliveryRunStop::firstOrFail();
    $wrong = $stop->confirmation_code === '0000' ? '1111' : '0000';

    expect(fn () => app(DispatchService::class)->advanceStop($driver, $stop->id, 'delivered', code: $wrong))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
    app(DispatchService::class)->advanceStop($driver, $stop->id, 'delivered', code: $stop->confirmation_code);

    expect($order->refresh()->status)->toBe('delivered');
});

it('acerto vira conta a pagar no financeiro e vales em reais pela tela', function () {
    \App\Models\BranchModule::withoutGlobalScopes()->firstOrCreate(['branch_id' => $this->b->id, 'module' => 'finance'], ['company_id' => $this->c->id, 'complimentary' => true, 'enabled_at' => now()]);
    $driver = waveDriver($this->c, $this->b);
    $order = waveReadyOrder($this->w);
    app(DispatchService::class)->dispatch($this->b, $driver->id, [$order->id]);
    app(DispatchService::class)->advanceStop($driver, DeliveryRunStop::firstOrFail()->id, 'delivered');

    Livewire::test(\App\Livewire\Admin\Delivery\Dispatch::class)
        ->set("advances.{$driver->id}", '9,99')
        ->call('closeShift', $driver->id)
        ->assertHasErrors("advances.{$driver->id}");

    Livewire::test(\App\Livewire\Admin\Delivery\Dispatch::class)
        ->set("advances.{$driver->id}", '2,50')
        ->call('closeShift', $driver->id)
        ->assertHasNoErrors();

    $settlement = \App\Models\DeliveryDriverSettlement::firstOrFail();
    expect($settlement->gross_cents)->toBe(700)
        ->and($settlement->net_cents)->toBe(450)
        ->and($settlement->finance_entry_id)->not->toBeNull();
    $this->assertDatabaseHas('finance_entries', ['company_id' => $this->c->id, 'source_type' => 'driver_settlement', 'source_key' => 'settlement:'.$settlement->id]);
});

it('entregador de outra empresa ou sem cadastro não abre o app', function () {
    $loose = matrixUser($this->c, $this->b, 'entrega');
    $this->actingAs($loose)->get('/entregador')->assertForbidden();

    waveDriver($this->c, $this->b, $loose->id)->update(['active' => false]);
    $this->get('/entregador')->assertForbidden();

    $this->actingAs(matrixUser($this->c, $this->b, 'cozinha'))->get('/entregador')->assertForbidden();
});

it('pedido de marketplace entregue pela plataforma fica fora do despacho', function () {
    $order = waveReadyOrder($this->w, ['channel' => 'ifood', 'external_order_id' => 'ext-1', 'external_metadata' => ['order_type' => 'DELIVERY', 'delivered_by' => 'IFOOD']]);

    expect(app(DispatchService::class)->readyOrders($this->b)->pluck('id'))->not->toContain($order->id);
});

// ── N5 / N8 / N4: isolamento e permissões ────────────────────────────────────

it('painel de avaliações não mostra outra empresa e tratativa exige permissão', function () {
    $other = matrixWorld();
    $other['order']->update(['status' => 'delivered']);
    OrderReview::withoutGlobalScopes()->create(['company_id' => $other['company']->id, 'branch_id' => $other['branch']->id, 'order_id' => $other['order']->id, 'rating' => 1, 'comment' => 'segredo-outra', 'channel' => 'tracking']);
    $this->w['order']->update(['status' => 'delivered']);
    $mine = OrderReview::create(['company_id' => $this->c->id, 'branch_id' => $this->b->id, 'order_id' => $this->w['order']->id, 'rating' => 2, 'comment' => 'minha-nota', 'channel' => 'tracking']);

    Livewire::test(\App\Livewire\Admin\Reviews\Index::class)
        ->assertSee('minha-nota')
        ->assertDontSee('segredo-outra')
        ->set("reply.{$mine->id}", 'Liguei para o cliente')
        ->call('respond', $mine->id)
        ->assertHasNoErrors();

    expect($mine->refresh()->manager_reply)->toBe('Liguei para o cliente');
});

it('papéis operacionais não abrem gestor, IA nem despacho', function () {
    foreach (['caixa', 'cozinha', 'garcom', 'entrega'] as $role) {
        $user = matrixUser($this->c, $this->b, $role);
        $this->actingAs($user)->get('/gestor')->assertForbidden();
        $this->actingAs($user)->get('/admin/delivery/dispatch')->assertForbidden();
    }

    $this->actingAs(matrixUser($this->c, $this->b, 'caixa'));
    Livewire::test(\App\Livewire\Admin\Assistant::class)->assertForbidden();
});

it('IA não vê conversa de outro usuário e não conta pergunta recusada', function () {
    Livewire::test(\App\Livewire\Admin\Assistant::class)->set('question', 'Quanto faturei de vendas nesta semana?')->call('ask')->assertSee('Fonte dos dados');

    $manager = matrixUser($this->c, $this->b, 'branch_manager');
    $this->actingAs($manager);
    Livewire::test(\App\Livewire\Admin\Assistant::class)->assertDontSee('Quanto faturei de vendas nesta semana?')
        ->set('question', 'qual a previsão do tempo')->call('ask')->assertHasErrors('question');

    expect(\App\Models\AiUsageLog::where('feature', 'assistant')->count())->toBe(1);
});

it('alerta de queda de vendas ignora movimento pequeno', function () {
    ManagerAlertPreference::create(['company_id' => $this->c->id, 'user_id' => $this->admin->id, 'sales_drop_pct' => 10]);
    $this->travelTo(now()->setTime(12, 0));
    $this->w['order']->replicate()->fill(['status' => 'paid', 'total' => 50, 'created_at' => now()->subWeek()->subHour()])->save();

    $this->artisan('manager:alerts')->assertSuccessful();
    expect(ManagerAlert::where('alert_key', 'like', 'sales-%')->count())->toBe(0);
});
