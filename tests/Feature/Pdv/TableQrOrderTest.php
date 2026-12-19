<?php

use App\Exceptions\OrderPlacementException;
use App\Livewire\Admin\Branches\RestaurantTables;
use App\Livewire\Admin\Pdv\TableQrRequests;
use App\Livewire\Table\TableOrder;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\TableQrRequest;
use App\Services\Pdv\TableQrOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// pdvContext(), makeWaiter() e openTable() ficam em tests/Pest.php.

beforeEach(function () {
    config(['catalog.table_qr.enabled' => true, 'catalog.table_qr.company_ids' => []]);
});

/** Contexto do PDV com o QR ligado na filial e a mesa 5 com token. */
function qrContext(string $approval = 'none'): array
{
    $ctx = pdvContext();
    $ctx['branch']->forceFill(['table_qr_enabled' => true, 'table_qr_approval' => $approval])->save();
    $ctx['table'] = openTable($ctx['company'], $ctx['branch']);
    $ctx['token'] = app(TableQrOrderService::class)->ensureToken($ctx['table']);

    return $ctx;
}

function qrLine(int $productId, int $qty = 1): array
{
    return ['product_id' => $productId, 'qty' => $qty, 'options' => [], 'notes' => null];
}

test('token resolve a mesa só com recurso, filial e mesa ligados', function () {
    ['table' => $table, 'token' => $token, 'branch' => $branch, 'company' => $company] = qrContext();
    $service = app(TableQrOrderService::class);

    expect($service->resolve($token)?->id)->toBe($table->id)
        ->and($service->resolve('x'))->toBeNull()
        ->and($service->resolve(str_repeat('a', 40)))->toBeNull();

    $branch->forceFill(['table_qr_enabled' => false])->save();
    expect($service->resolve($token))->toBeNull();
    $branch->forceFill(['table_qr_enabled' => true])->save();

    config(['catalog.table_qr.company_ids' => [$company->id + 1]]);
    expect($service->resolve($token))->toBeNull();
    config(['catalog.table_qr.company_ids' => [$company->id]]);
    expect($service->resolve($token)?->id)->toBe($table->id);

    $table->update(['active' => false]);
    expect($service->resolve($token))->toBeNull();
});

test('trocar o token invalida o QR impresso', function () {
    ['table' => $table, 'token' => $token] = qrContext();
    $service = app(TableQrOrderService::class);

    $new = $service->rotateToken($table);

    expect($new)->not->toBe($token)
        ->and($service->resolve($token))->toBeNull()
        ->and($service->resolve($new)?->id)->toBe($table->id);
});

test('sem aprovação o pedido do QR abre a comanda da mesa com preço do servidor e vai à produção', function () {
    ['table' => $table, 'product' => $product, 'branch' => $branch, 'company' => $company] = qrContext('none');
    BranchPrinter::create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'station' => 'cozinha',
        'ip_address' => '192.168.0.11', 'port' => 9100, 'paper_width' => 80, 'active' => true,
    ]);

    $line = qrLine($product->id, 2);
    $line['unit'] = 0.01; // preço vindo do celular é ignorado
    $request = app(TableQrOrderService::class)->submit($table, [$line], 'Ana <b>', str_repeat('a', 64));

    expect($request->status)->toBe(TableQrRequest::STATUS_APPROVED)
        ->and($request->customer_name)->toBe('Ana');

    $order = Order::withoutGlobalScopes()->findOrFail($request->order_id);
    expect($order->is_open_tab)->toBeTrue()
        ->and($order->restaurant_table_id)->toBe($table->id)
        ->and($order->table_label)->toBe('Mesa 5 · Ana')
        ->and((float) $order->total)->toBe(16.0)
        ->and($order->production_sent_at)->not->toBeNull()
        ->and((int) $order->items()->first()->kitchen_sent_quantity)->toBe(2);

    expect(PrintJob::withoutGlobalScopes()->where('order_id', $order->id)->count())->toBe(1);
});

test('segundo pedido da mesa entra na mesma comanda e só o novo vai à produção', function () {
    ['table' => $table, 'product' => $product] = qrContext('none');
    $service = app(TableQrOrderService::class);

    $first = $service->submit($table, [qrLine($product->id)], null, str_repeat('a', 64));
    $second = $service->submit($table, [qrLine($product->id, 3)], null, str_repeat('b', 64));

    expect($second->order_id)->toBe($first->order_id);

    $order = Order::withoutGlobalScopes()->findOrFail($first->order_id);
    expect((int) $order->items()->sum('quantity'))->toBe(4)
        ->and((float) $order->total)->toBe(32.0)
        ->and((int) $order->items()->first()->kitchen_sent_quantity)->toBe(4)
        ->and(Order::withoutGlobalScopes()->where('is_open_tab', true)->count())->toBe(1);
});

test('aprovação "first": pedido que abre a comanda espera o garçom; os seguintes entram direto', function () {
    ['table' => $table, 'product' => $product, 'company' => $company, 'branch' => $branch] = qrContext('first');
    $service = app(TableQrOrderService::class);

    $pending = $service->submit($table, [qrLine($product->id)], null, str_repeat('a', 64));
    expect($pending->status)->toBe(TableQrRequest::STATUS_PENDING)
        ->and(Order::withoutGlobalScopes()->count())->toBe(0);

    // mesmo celular não empilha outro pedido enquanto o primeiro espera
    expect(fn () => $service->submit($table, [qrLine($product->id)], null, str_repeat('a', 64)))
        ->toThrow(OrderPlacementException::class);

    $waiter = makeWaiter($company, $branch);
    $this->actingAs($waiter);

    Livewire::test(TableQrRequests::class, ['branchId' => $branch->id])
        ->assertSee('Mesa 5')
        ->call('approve', $pending->id)
        ->assertSet('error', null);

    expect($pending->fresh()->status)->toBe(TableQrRequest::STATUS_APPROVED)
        ->and(Order::withoutGlobalScopes()->where('is_open_tab', true)->count())->toBe(1);

    $next = $service->submit($table, [qrLine($product->id)], null, str_repeat('c', 64));
    expect($next->status)->toBe(TableQrRequest::STATUS_APPROVED);
});

test('pedido aprovado uma vez só e recusa não lança nada', function () {
    ['table' => $table, 'product' => $product, 'company' => $company, 'branch' => $branch] = qrContext('always');
    $service = app(TableQrOrderService::class);
    $waiter = makeWaiter($company, $branch);

    $request = $service->submit($table, [qrLine($product->id)], null, str_repeat('a', 64));
    $service->approve($request, $waiter);

    expect(fn () => $service->approve($request->fresh(), $waiter))->toThrow(OrderPlacementException::class);
    expect((int) Order::withoutGlobalScopes()->first()->items()->sum('quantity'))->toBe(1);

    $rejected = $service->submit($table, [qrLine($product->id)], null, str_repeat('b', 64));
    expect($service->reject($rejected, $waiter))->toBeTrue()
        ->and($rejected->fresh()->status)->toBe(TableQrRequest::STATUS_REJECTED)
        ->and((int) Order::withoutGlobalScopes()->first()->items()->sum('quantity'))->toBe(1);
});

test('produto fora do PDV, pausado ou sem estoque é recusado', function () {
    ['table' => $table, 'product' => $product, 'branch' => $branch] = qrContext('none');
    $service = app(TableQrOrderService::class);

    $product->update(['available_in_pdv' => false]);
    expect(fn () => $service->submit($table, [qrLine($product->id)], null, str_repeat('a', 64)))->toThrow(OrderPlacementException::class);
    $product->update(['available_in_pdv' => true]);

    DB::table('branch_product')->where('branch_id', $branch->id)->update(['track_stock' => true, 'quantity' => 0]);
    expect(fn () => $service->submit($table, [qrLine($product->id)], null, str_repeat('a', 64)))->toThrow(OrderPlacementException::class);

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

test('produto de outra empresa nunca entra pelo QR', function () {
    ['table' => $table] = qrContext('none');
    $other = pdvContext();
    // pdvContext() trocou o current.company; o QR resolve o tenant pela mesa.

    expect(fn () => app(TableQrOrderService::class)->submit($table, [qrLine($other['product']->id)], null, str_repeat('a', 64)))
        ->toThrow(OrderPlacementException::class);
});

test('página pública do QR monta carrinho, envia e mostra a conta', function () {
    ['token' => $token, 'product' => $product, 'table' => $table] = qrContext('none');
    app()->forgetInstance('current.company');

    $component = Livewire::test(TableOrder::class, ['token' => $token])
        ->assertSee('Mesa 5')
        ->assertSee('Coxinha')
        ->call('openProduct', $product->id)
        ->assertSet('view', 'product')
        ->set('sheetQty', 2)
        ->call('addToCart')
        ->assertSet('view', 'menu')
        ->assertCount('cart', 1)
        ->call('showCart')
        ->set('customerName', 'Bia')
        ->call('submit')
        ->assertSet('error', null)
        ->assertSet('view', 'sent')
        ->assertSee('Pedido enviado');

    $order = Order::withoutGlobalScopes()->where('restaurant_table_id', $table->id)->firstOrFail();
    expect((float) $order->total)->toBe(16.0)
        ->and($order->table_label)->toBe('Mesa 5 · Bia');

    $component->call('showBill')
        ->assertSee('16,00')
        ->call('requestBill')
        ->assertSee('garçom foi avisado');

    expect($order->fresh()->bill_requested_at)->not->toBeNull();
});

test('rota pública responde 404 para QR desligado e abre para QR válido', function () {
    ['token' => $token, 'branch' => $branch] = qrContext();

    $this->get('/m/'.$token)->assertOk()->assertSee('Mesa 5');

    $branch->forceFill(['table_qr_enabled' => false])->save();
    $this->get('/m/'.$token)->assertNotFound();
    $this->get('/m/'.str_repeat('Z', 40))->assertNotFound();
});

test('admin liga o QR da filial, troca o QR da mesa e imprime os cartões', function () {
    ['admin' => $admin, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch);
    $this->actingAs($admin);

    Livewire::test(RestaurantTables::class, ['branch' => $branch])
        ->assertSet('qrAvailable', true)
        ->set('qrEnabled', true)
        ->set('qrApproval', 'always')
        ->call('saveQrSettings')
        ->assertHasNoErrors()
        ->call('rotateQr', $table->id);

    $branch->refresh();
    expect($branch->table_qr_enabled)->toBeTrue()
        ->and($branch->table_qr_approval)->toBe('always')
        ->and($table->fresh()->qr_token)->toHaveLength(40);

    $this->get(route('admin.branches.tables.qr', $branch))
        ->assertOk()
        ->assertSee('Mesa 5')
        ->assertSee('data:image/svg+xml;base64', false);
});

test('recurso desligado esconde as opções e a impressão responde 404', function () {
    config(['catalog.table_qr.enabled' => false]);
    ['admin' => $admin, 'branch' => $branch, 'company' => $company] = pdvContext();
    openTable($company, $branch);
    $this->actingAs($admin);

    Livewire::test(RestaurantTables::class, ['branch' => $branch])
        ->assertSet('qrAvailable', false)
        ->assertDontSee('Pedido pelo QR Code da mesa');

    $this->get(route('admin.branches.tables.qr', $branch))->assertNotFound();
});

test('garçom de outra filial não vê nem aprova pedido do QR', function () {
    ['table' => $table, 'product' => $product, 'company' => $company, 'branch' => $branch] = qrContext('always');
    $request = app(TableQrOrderService::class)->submit($table, [qrLine($product->id)], null, str_repeat('a', 64));

    $otherBranch = \App\Models\Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Outra', 'address' => 'Rua B, 2', 'city' => 'SP', 'active' => true,
    ]);
    $waiter = makeWaiter($company, $otherBranch);
    $this->actingAs($waiter);

    Livewire::test(TableQrRequests::class, ['branchId' => $branch->id])
        ->assertDontSee('Mesa 5')
        ->call('approve', $request->id)
        ->assertForbidden();

    expect($request->fresh()->status)->toBe(TableQrRequest::STATUS_PENDING);
});

test('empresa sem o recurso no piloto não resolve QR', function () {
    ['company' => $company, 'token' => $token] = qrContext();
    config(['catalog.table_qr.company_ids' => [999999]]);

    expect(TableQrOrderService::enabledFor($company))->toBeFalse()
        ->and(app(TableQrOrderService::class)->resolve($token))->toBeNull()
        ->and(TableQrOrderService::enabledFor(Company::find($company->id)))->toBeFalse();
});
