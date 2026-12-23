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
    // Cliente sem login: link adulterado ou vencido mostra aviso próprio, nunca o 403 que pede login.
    $this->get($url.'x')->assertOk()->assertSee('Este link de avaliação não está disponível')->assertDontSee('Fazer login');
    Livewire::test(Review::class, ['token' => $url])->call('rate', 2)->call('rate', 5)->assertDontSee('Avaliar também no Google');
    expect(OrderReview::count())->toBe(1);
    $this->assertDatabaseHas('company_notifications', ['type' => 'negative_review', 'company_id' => $this->c->id]);
    $this->travel(8)->days();
    $this->get($url)->assertOk()->assertSee('Este link de avaliação não está disponível')->assertDontSee('Como foi seu pedido');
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
    Livewire::test(\App\Livewire\Driver::class)->call('start')->call('change', $stop->id, 'arrive')->assertSet('notice', 'Chegada registrada.')
        ->set('code', $stop->confirmation_code === '0000' ? '1111' : '0000')->call('change', $stop->id, 'delivered')->assertHasErrors('code')->assertDontSee('role="alert" class="rounded-xl border border-red-500/50', false)
        ->set('code', $stop->confirmation_code)->call('change', $stop->id, 'delivered')->assertSet('notice', 'Entrega registrada.');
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

it('mostra o código de quatro dígitos apenas na sessão com acesso ao pedido', function () {
    $user = matrixUser($this->c, $this->b, 'entrega');
    $driver = waveDriver($this->c, $this->b, $user->id);
    $order = waveReadyOrder($this->w);
    app(DispatchService::class)->dispatch($this->b, $driver->id, [$order->id]);
    $stop = DeliveryRunStop::firstOrFail();
    expect($stop->confirmation_code)->toMatch('/^[0-9]{4}$/');
    $stop->update(['confirmation_code' => '0123']);
    auth()->logout();
    $url = '/'.$this->c->slug.'/acompanhar';
    $tracking = ["chat_tracking.{$this->c->id}" => $order->id];

    $this->withSession($tracking)->get($url)->assertOk()->assertDontSee('Código da entrega:');
    app(\App\Services\Chat\ChatAccess::class)->grantOrder($order->refresh(), false);
    $this->withSession($tracking)->get($url)->assertOk()->assertSee('Código da entrega:')->assertSee('>0123</strong>', false);
    $this->flushSession();
    $this->get($url)->assertOk()->assertDontSee('Código da entrega:');
});

it('limita erros por parada e volta a aceitar o código após um minuto', function () {
    $user = matrixUser($this->c, $this->b, 'entrega');
    $driver = waveDriver($this->c, $this->b, $user->id);
    $order = waveReadyOrder($this->w);
    app(DispatchService::class)->dispatch($this->b, $driver->id, [$order->id]);
    $stop = DeliveryRunStop::firstOrFail();
    $stop->update(['confirmation_code' => '0123']);
    $screen = Livewire::actingAs($user)->test(\App\Livewire\Driver::class)->call('start')->call('change', $stop->id, 'arrive')->set('code', '1234');
    for ($i = 0; $i < 5; $i++) {
        $screen->call('change', $stop->id, 'delivered')->assertSee('Código de confirmação não confere.');
    }
    $screen->set('code', '0123')->call('change', $stop->id, 'delivered')->assertSee('Muitas tentativas.');
    expect($order->refresh()->status)->toBe('out_for_delivery');
    $this->travel(61)->seconds();
    $screen->call('change', $stop->id, 'delivered')->assertHasNoErrors();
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

// ── Regressões da auditoria da Onda 3 ────────────────────────────────────────

it('KDS renderiza opções agrupadas e oculta venda de balcão paga do PDV', function () {
    $delivery = waveReadyOrder($this->w, ['status' => 'preparing', 'order_type' => 'delivery']);
    \App\Models\OrderItem::create([
        'order_id' => $delivery->id,
        'product_id' => $this->w['product']->id,
        'product_name' => 'X-Burger',
        'unit_price' => 30,
        'quantity' => 1,
        'subtotal' => 30,
        'options' => [['group_name' => 'Adicionais', 'selections' => [['name' => 'Bacon Extra', 'qty' => 2]]]],
    ]);

    $counter = waveReadyOrder($this->w, ['status' => 'paid', 'order_type' => 'pdv', 'is_open_tab' => false, 'delivery_address_id' => null]);
    \App\Models\OrderItem::create([
        'order_id' => $counter->id,
        'product_id' => $this->w['product']->id,
        'product_name' => 'Agua Balcao',
        'unit_price' => 5,
        'quantity' => 1,
        'subtotal' => 5,
    ]);

    $this->get('/admin/orders/kds/cozinha')
        ->assertOk()
        ->assertSee('X-Burger')
        ->assertSee('2× Bacon Extra')
        ->assertDontSee('Agua Balcao');
});

it('rastreio de entrega só expõe GPS do entregador para a próxima parada aberta (LGPD)', function () {
    $u = matrixUser($this->c, $this->b, 'entrega');
    $driver = waveDriver($this->c, $this->b, $u->id);
    $first = waveReadyOrder($this->w);
    $second = waveReadyOrder($this->w);

    $run = app(DispatchService::class)->dispatch($this->b, $driver->id, [$first->id, $second->id]);
    $run->update(['status' => 'in_progress']);
    $driver->update(['last_lat' => -23.55052, 'last_lng' => -46.633308, 'last_location_at' => now()]);

    $stops = DeliveryRunStop::where('delivery_run_id', $run->id)->orderBy('sequence')->get();
    $firstOrder = \App\Models\Order::findOrFail($stops[0]->order_id);
    $secondOrder = \App\Models\Order::findOrFail($stops[1]->order_id);

    $harness = new class
    {
        use \App\Livewire\Chat\Concerns\HasPaymentFlow;

        public ?int $companyId = null;

        public ?\App\Models\Order $mockOrder = null;

        protected function findOwnOrder(): ?\App\Models\Order
        {
            return $this->mockOrder;
        }
    };
    $harness->companyId = $this->c->id;

    $harness->mockOrder = $firstOrder;
    $firstProgress = $harness->getDeliveryProgressProperty();
    expect($firstProgress['point'])->toContain('-23.55052')
        ->and($firstProgress['code'])->toBe($stops[0]->confirmation_code);

    $harness->mockOrder = $secondOrder;
    $secondProgress = $harness->getDeliveryProgressProperty();
    expect($secondProgress['point'])->toBeNull()
        ->and($secondProgress['arrived'])->toBeNull();
});

it('avaliação pública funciona mesmo com outra empresa ligada no container', function () {
    $this->b->update(['google_review_url' => 'https://g.page/r/cross-tenant']);
    $o = $this->w['order'];
    $o->update(['status' => 'delivered']);
    $url = Review::link($o);

    $other = matrixWorld();
    app()->instance('current.company', $other['company']);

    Livewire::test(Review::class, ['token' => $url])
        ->call('rate', 5)
        ->call('google')
        ->assertRedirect('https://g.page/r/cross-tenant');

    expect(OrderReview::withoutGlobalScopes()->where('order_id', $o->id)->first()?->google_redirect_clicked_at)->not->toBeNull();
});

it('sugestão de tributação cobre CRT 2 e garante plano de contas no acerto do entregador', function () {
    config(['stock.cosmos_token' => 'fake', 'stock.gtin_lookup_enabled' => true]);
    Http::fake(['*' => Http::response(['description' => 'Refrigerante', 'ncm' => ['code' => '22021000']])]);
    $config = new CompanyFiscalConfig(['company_id' => $this->c->id, 'branch_id' => $this->b->id, 'crt' => 2]);
    $result = app(\App\Services\Fiscal\TaxSuggestionService::class)->suggest('Refri', '7891234567895', null, $config);

    expect($result->fields['cfop'])->toBe('5102')
        ->and($result->fields['icms_situation'])->toBe('00');

    \App\Models\BranchModule::withoutGlobalScopes()->firstOrCreate(['branch_id' => $this->b->id, 'module' => 'finance'], ['company_id' => $this->c->id, 'complimentary' => true, 'enabled_at' => now()]);
    $driver = waveDriver($this->c, $this->b);
    $order = waveReadyOrder($this->w);
    app(DispatchService::class)->dispatch($this->b, $driver->id, [$order->id]);
    app(DispatchService::class)->advanceStop($driver, DeliveryRunStop::firstOrFail()->id, 'delivered');

    $settlement = app(DriverSettlementService::class)->settle($driver, 0, $this->admin->id);
    $entry = \App\Models\FinanceEntry::withoutGlobalScopes()->find($settlement->finance_entry_id);
    expect($entry?->category_id)->not->toBeNull();
});

it('TopProductsTool inclui produtos sem ficha técnica e ignora excluídos', function () {
    $order = waveReadyOrder($this->w, ['status' => 'delivered', 'order_type' => 'delivery', 'created_at' => now()->subHours(2)]);
    \App\Models\OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $this->w['product']->id,
        'product_name' => $this->w['product']->name,
        'unit_price' => 20,
        'quantity' => 3,
        'subtotal' => 60,
    ]);

    $data = app(\App\Services\Ai\Tools\TopProductsTool::class)->run($this->admin, $this->c, $this->b->id, today(), now()->addMinute());
    expect($data)->toHaveKey('P · unidades', 3)
        ->and($data)->toHaveKey('P · receita (centavos)', 6000);
});

it('contingência administrativa libera entregador com app travado em rota', function () {
    $u = matrixUser($this->c, $this->b, 'entrega');
    $driver = waveDriver($this->c, $this->b, $u->id);
    $order = waveReadyOrder($this->w);
    app(DispatchService::class)->dispatch($this->b, $driver->id, [$order->id]);
    $stop = DeliveryRunStop::firstOrFail();

    Livewire::test(\App\Livewire\Admin\Delivery\Dispatch::class)
        ->call('forceFailStop', $driver->id, $stop->id)
        ->assertHasNoErrors();

    expect($stop->refresh()->status)->toBe('failed')
        ->and($driver->refresh()->status)->toBe('available');
});

it('entregador ignora telefone hash de marketplace e mantém standalone na avaliação após envio', function () {
    $u = matrixUser($this->c, $this->b, 'entrega');
    waveDriver($this->c, $this->b, $u->id);
    $this->w['order']->customer->update(['phone' => '99food:'.str_repeat('a1', 32)]);
    $this->w['order']->update(['channel' => '99food', 'external_order_id' => '99-1']);

    $this->actingAs($u);
    expect((new \App\Livewire\Driver)->contactPhoneOf($this->w['order']->fresh()))->toBeNull();

    $this->actingAs($this->admin);
    $delivered = waveReadyOrder($this->w, ['status' => 'delivered']);
    $url = Review::link($delivered);

    $component = Livewire::test(Review::class, ['token' => $url]);
    expect($component->get('standalone'))->toBeFalse();

    $this->get($url)->assertOk()->assertSee('<main', false);
});

it('sugestão de tributação casa plurais e lote salva apenas produtos selecionados', function () {
    $config = CompanyFiscalConfig::withoutGlobalScopes()->create([
        'company_id' => $this->c->id,
        'branch_id' => $this->b->id,
        'crt' => 1,
    ]);

    $result = app(\App\Services\Fiscal\TaxSuggestionService::class)->suggest('Coca-Cola 2L', null, 'Refrigerantes', $config);
    expect($result)->not->toBeNull()
        ->and($result->fields['ncm'])->toBe('22021000');

    $p1 = \App\Models\Product::create(['company_id' => $this->c->id, 'product_category_id' => $this->w['product']->product_category_id, 'name' => 'Refrigerante Lata', 'price' => 7, 'active' => true]);
    $p2 = \App\Models\Product::create(['company_id' => $this->c->id, 'product_category_id' => $this->w['product']->product_category_id, 'name' => 'Cerveja Long Neck', 'price' => 12, 'active' => true]);

    Livewire::test(\App\Livewire\Admin\Fiscal\Templates::class)
        ->call('suggestTax')
        // Correspondência só por nome/categoria (confiança baixa) nunca vem marcada.
        ->assertSet('taxSelectedIds', [])
        ->set('taxSelectedIds', [(string) $p1->id])
        ->call('confirmTax')
        ->assertHasNoErrors();

    expect($p1->fresh()->fiscal_data['ncm'] ?? null)->toBe('22021000')
        ->and($p2->fresh()->fiscal_data['ncm'] ?? null)->toBeNull();
});

it('Veddi IA roteia finanças e produtos com lucro, e PostLoginDestination protege KDS', function () {
    Livewire::test(\App\Livewire\Admin\Assistant::class)
        ->set('question', 'Quais produtos deram mais lucro hoje?')
        ->call('ask')
        ->assertHasNoErrors()
        ->assertSee('Fonte dos dados');

    Livewire::test(\App\Livewire\Admin\Assistant::class)
        ->set('question', 'Como estão as finanças?')
        ->call('ask')
        ->assertHasNoErrors()
        ->assertSee('Fonte dos dados');

    $barUser = matrixUser($this->c, $this->b, 'bar');
    $req = \Illuminate\Http\Request::create('/admin/login');
    expect(\App\Support\Auth\PostLoginDestination::canReach($barUser, $req, '/admin/orders/kds/cozinha'))->toBeFalse()
        ->and(\App\Support\Auth\PostLoginDestination::canReach($barUser, $req, '/admin/orders/kds/bar'))->toBeTrue();
});
