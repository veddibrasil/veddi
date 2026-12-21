<?php

use App\Events\NewOrderPlaced;
use App\Events\OrderAcceptedForProduction;
use App\Events\PrintJobQueued;
use App\Livewire\Admin\Branches\PrinterSettings;
use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Printing\PrintQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Fila de impressão automática (App\Services\Printing\PrintQueue): cada via é uma linha em
// print_jobs, as telas da filial disputam a linha e só uma imprime. Antes, toda tela aberta
// imprimia o mesmo pedido (Apucarana: comanda saindo nas duas impressoras).

function printQueueWorld(): array
{
    $company = Company::create(['name' => 'Fila Teste', 'slug' => 'fila-'.uniqid(), 'order_prefix' => 'FT', 'active' => true]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Centro', 'address' => 'Rua A, 1', 'city' => 'SP',
        'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);

    $kitchen = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Salgados', 'station' => 'cozinha']);
    $bar = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Bebidas', 'station' => 'bar']);

    return [
        'company' => $company,
        'branch' => $branch,
        'customer' => Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cliente Fila', 'phone' => '11900000000']),
        'kitchen' => Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_category_id' => $kitchen->id, 'name' => 'Coxinha', 'price' => 10, 'active' => true]),
        'drink' => Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_category_id' => $bar->id, 'name' => 'Suco', 'price' => 8, 'active' => true]),
    ];
}

function printQueuePrinter(array $w, string $station, array $attributes = []): BranchPrinter
{
    static $ip = 10;

    return BranchPrinter::create($attributes + [
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'station' => $station,
        'ip_address' => '192.168.0.'.$ip++, 'port' => 9100, 'paper_width' => 80, 'auto_print' => true, 'active' => true,
    ]);
}

/** @param  array<int, string>  $products  chaves de $w ('kitchen', 'drink') */
function printQueueOrder(array $w, array $attributes = [], array $products = ['kitchen']): Order
{
    $order = Order::withoutGlobalScopes()->create($attributes + [
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'customer_id' => $w['customer']->id,
        'order_type' => 'pdv', 'status' => 'paid', 'payment_method' => 'cash',
        'subtotal' => 18, 'delivery_fee' => 0, 'total' => 18, 'fee' => 0, 'net_value' => 18, 'notes' => '',
    ]);

    foreach ($products as $key) {
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $w[$key]->id, 'product_name' => $w[$key]->name,
            'unit_price' => $w[$key]->price, 'quantity' => 1, 'subtotal' => $w[$key]->price,
        ]);
    }

    return $order->fresh();
}

function printQueueRoleUser(Company $company, string $role, ?int $branchId = null): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => $branchId]);

    return $user;
}

function printQueueJobs(Order $order): \Illuminate\Support\Collection
{
    return PrintJob::withoutGlobalScopes()->where('order_id', $order->id)->orderBy('id')->get();
}

// ─── Criação das vias ─────────────────────────────────────────────────────────

test('venda paga cria uma via por impressora automática ativa; cozinha/bar só com item da estação', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    printQueuePrinter($w, 'cozinha');
    printQueuePrinter($w, 'bar');
    printQueuePrinter($w, 'entrega', ['auto_print' => false]);
    $order = printQueueOrder($w, products: ['drink']);

    app(PrintQueue::class)->queuePaidOrder($order);
    app(PrintQueue::class)->queuePaidOrder($order); // mesmo evento de novo: nada novo

    $jobs = printQueueJobs($order)->sortBy('station')->values();
    expect($jobs->pluck('station')->all())->toBe(['bar', 'geral'])
        ->and($jobs->pluck('reason')->unique()->all())->toBe(['paid'])
        ->and($jobs->pluck('status')->unique()->all())->toBe(['pending'])
        ->and($jobs->pluck('dedupe_key')->all())->toBe(["paid:{$order->id}:bar", "paid:{$order->id}:geral"]);
});

test('impressora inativa ou sem cupom automático não ganha via', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral', ['active' => false]);
    printQueuePrinter($w, 'cozinha', ['auto_print' => false]);

    expect(app(PrintQueue::class)->queuePaidOrder(printQueueOrder($w)))->toBeEmpty()
        ->and(PrintJob::withoutGlobalScopes()->count())->toBe(0);
});

test('impressora sem vendas diretas do PDV não ganha via da venda de balcão, mas segue no aceite e na comanda', function () {
    // Maringá: água vendida no balcão saía no caixa e na cozinha. A cozinha desliga a venda
    // direta e continua recebendo pedido aceito (chat/marketplace) e comanda.
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    printQueuePrinter($w, 'cozinha', ['print_direct_sales' => false]);
    $queue = app(PrintQueue::class);

    $sale = printQueueOrder($w);
    expect($queue->queuePaidOrder($sale)->pluck('station')->all())->toBe(['geral']);

    $chat = printQueueOrder($w, ['order_type' => 'delivery', 'status' => 'confirmed']);
    expect($queue->queueProduction($chat)->pluck('station')->all())->toBe(['cozinha']);

    $tab = printQueueOrder($w, ['status' => 'pending']);
    expect($queue->queueTab($tab, ['cozinha' => null])->pluck('station')->all())->toBe(['cozinha']);
});

test('impressora nova sai com vendas diretas do PDV ligado', function () {
    $w = printQueueWorld();
    $printer = printQueuePrinter($w, 'cozinha');

    expect($printer->print_direct_sales)->toBeTrue()
        ->and($printer->fresh()->print_direct_sales)->toBeTrue();
});

test('nota fiscal vai para a impressora do balcão quando cozinha e balcão estão marcadas', function () {
    // Maringá 21/12: MySQL devolvia a cozinha primeiro e a NFC-e do caixa ia para a MP-4200 da cozinha.
    $w = printQueueWorld();
    printQueuePrinter($w, 'cozinha', ['print_fiscal_note' => true]);
    $geral = printQueuePrinter($w, 'geral', ['print_fiscal_note' => true]);
    printQueuePrinter($w, 'bar', ['print_fiscal_note' => false]);

    $printers = $w['branch']->printers()->get()->sortByDesc('station')->values(); // cozinha antes de geral

    expect(BranchPrinter::fiscalNotePrinter($printers)?->id)->toBe($geral->id);

    $geral->update(['active' => false]);
    expect(BranchPrinter::fiscalNotePrinter($w['branch']->printers()->get())?->station)->toBe('cozinha')
        ->and(BranchPrinter::fiscalNotePrinter(collect()))->toBeNull();
});

test('pedido confirmado na chegada e depois aceito sai uma vez só na cozinha', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'cozinha');
    printQueuePrinter($w, 'geral');
    $order = printQueueOrder($w, [
        'channel' => 'ifood', 'payment_method' => 'ifood', 'order_type' => 'delivery', 'status' => 'preparing',
        'external_metadata' => ['ifood_status' => 'CONFIRMED'],
    ]);

    $arrival = new NewOrderPlaced($order);
    expect($arrival->printOnArrival)->toBeTrue();

    event($arrival);
    event(new OrderAcceptedForProduction($order));

    $jobs = printQueueJobs($order);
    expect($jobs->pluck('station')->all())->toBe(['cozinha']) // produção nunca manda via pra geral
        ->and($jobs->first()->reason)->toBe('production')
        ->and($jobs->first()->dedupe_key)->toBe("production:{$order->id}:cozinha");
});

test('pedido que ainda espera aceite não imprime na chegada, só no aceite', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'cozinha');
    $order = printQueueOrder($w, [
        'channel' => 'ifood', 'payment_method' => 'ifood', 'order_type' => 'delivery', 'status' => 'pending',
        'external_metadata' => ['ifood_status' => 'PLACED'],
    ]);

    event(new NewOrderPlaced($order));
    expect(printQueueJobs($order))->toBeEmpty();

    $order->update(['status' => 'preparing', 'external_metadata' => ['ifood_status' => 'CONFIRMED']]);
    expect(printQueueJobs($order)->pluck('station')->all())->toBe(['cozinha']);
});

test('venda do PDV não gera via de produção pelo caminho do aceite', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'cozinha');
    $order = printQueueOrder($w);

    expect(app(PrintQueue::class)->queueProduction($order))->toBeEmpty();
});

test('via nova avisa as telas da filial em tempo real', function () {
    Event::fake([PrintJobQueued::class]);
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');

    $job = app(PrintQueue::class)->queuePaidOrder(printQueueOrder($w))->sole();

    Event::assertDispatched(PrintJobQueued::class, fn (PrintJobQueued $e) => $e->broadcastWith() === [
        'print_job_id' => $job->id, 'branch_id' => $w['branch']->id, 'station' => 'geral',
    ] && $e->broadcastOn()[0]->name === "private-orders.{$w['company']->id}");
});

// ─── Disputa entre telas ──────────────────────────────────────────────────────

test('só uma tela pega a via; só quem pegou confirma', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    $job = app(PrintQueue::class)->queuePaidOrder(printQueueOrder($w))->sole();
    $queue = app(PrintQueue::class);

    expect($queue->claim($job, 'tela-caixa-1'))->toBeTrue()
        ->and($queue->claim($job->fresh(), 'tela-caixa-2'))->toBeFalse()
        ->and($queue->complete($job, 'tela-caixa-2'))->toBeFalse()
        ->and($queue->complete($job, 'tela-caixa-1'))->toBeTrue();

    $job->refresh();
    expect($job->status)->toBe('printed')
        ->and($job->claimed_by)->toBe('tela-caixa-1')
        ->and($job->printed_at)->not->toBeNull()
        ->and($job->printer_label)->toStartWith('192.168.0.')
        ->and($queue->pendingFor($w['company']->id, $w['branch']->id, BranchPrinter::STATIONS))->toBeEmpty();
});

test('falha conta tentativa e espera antes de voltar; na terceira a via fica como falhou', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    $queue = app(PrintQueue::class);
    $job = $queue->queuePaidOrder(printQueueOrder($w))->sole();

    $queue->claim($job, 'tela-1');
    $queue->fail($job->fresh(), 'tela-1', 'Impressora sem papel');
    $job->refresh();

    expect($job->status)->toBe('pending')
        ->and($job->attempts)->toBe(1)
        ->and($job->last_error)->toBe('Impressora sem papel')
        ->and($queue->pendingFor($w['company']->id, $w['branch']->id, ['geral']))->toBeEmpty(); // ainda no intervalo

    $this->travel(11)->seconds();
    expect($queue->pendingFor($w['company']->id, $w['branch']->id, ['geral'])->pluck('id')->all())->toBe([$job->id]);

    foreach ([2, 3] as $attempt) {
        $this->travel(11)->seconds();
        expect($queue->claim($job->fresh(), 'tela-1'))->toBeTrue();
        $queue->fail($job->fresh(), 'tela-1', 'Impressora sem papel');
    }

    expect($job->fresh())->status->toBe('failed')->attempts->toBe(3);
});

test('tela que desiste antes de tentar devolve a via sem gastar tentativa', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    $queue = app(PrintQueue::class);
    $job = $queue->queuePaidOrder(printQueueOrder($w))->sole();

    $queue->claim($job, 'tela-1');
    $queue->fail($job->fresh(), 'tela-1', 'Impressora não está neste computador', countAttempt: false);

    expect($job->fresh())->status->toBe('pending')->attempts->toBe(0)->available_at->toBeNull()
        ->and($queue->claim($job->fresh(), 'tela-2'))->toBeTrue();
});

test('via pega por tela que sumiu volta pra fila; via velha vira não impressa', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    printQueuePrinter($w, 'cozinha');
    $queue = app(PrintQueue::class);
    [$geral, $cozinha] = $queue->queuePaidOrder(printQueueOrder($w))->all();

    $queue->claim($geral, 'tela-que-fechou');

    $this->travel(121)->seconds();
    $pending = $queue->pendingFor($w['company']->id, $w['branch']->id, BranchPrinter::STATIONS);

    expect($pending->pluck('id')->sort()->values()->all())->toBe([$geral->id, $cozinha->id])
        ->and($geral->fresh())->attempts->toBe(1)->claimed_by->toBeNull();

    $this->travel(30)->minutes();
    expect($queue->pendingFor($w['company']->id, $w['branch']->id, BranchPrinter::STATIONS))->toBeEmpty()
        ->and($geral->fresh()->status)->toBe('expired')
        ->and($cozinha->fresh()->status)->toBe('expired');
});

test('impressora desativada depois da via: a via falha em vez de sair em outra', function () {
    $w = printQueueWorld();
    $printer = printQueuePrinter($w, 'geral');
    $queue = app(PrintQueue::class);
    $job = $queue->queuePaidOrder(printQueueOrder($w))->sole();

    $printer->update(['active' => false]);

    expect($queue->claim($job, 'tela-1'))->toBeFalse()
        ->and($job->fresh()->status)->toBe('failed');
});

// ─── Endpoints usados pelas telas ─────────────────────────────────────────────

test('caixa lista as vias da filial, pega uma e recebe os bytes do cupom', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    printQueuePrinter($w, 'cozinha', ['connection_type' => 'usb', 'printer_name' => 'Elgin i7 Plus', 'ip_address' => null]);
    $order = printQueueOrder($w);
    ['geral' => $geral, 'cozinha' => $cozinha] = app(PrintQueue::class)->queuePaidOrder($order)->keyBy('station')->all();
    $caixa = printQueueRoleUser($w['company'], 'caixa', $w['branch']->id);

    $list = $this->actingAs($caixa)
        ->getJson(route('admin.print-jobs.index', ['branch' => $w['branch']->id, 'stations' => ['cozinha']]))
        ->assertOk();

    expect($list->json('poll_seconds'))->toBe(15)
        ->and($list->json('jobs'))->toBe([[
            'id' => $cozinha->id, 'station' => 'cozinha', 'order_id' => $order->id,
            'printer' => ['connection_type' => 'usb', 'ip' => null, 'port' => 9100, 'name' => 'Elgin i7 Plus'],
        ]]);

    $claim = $this->postJson(route('admin.print-jobs.claim', $cozinha), ['agent' => 'aba-caixa-0001'])->assertOk();
    expect(base64_decode($claim->json('payload')))->toContain('Coxinha')
        ->and($claim->json('printer.name'))->toBe('Elgin i7 Plus');

    $this->postJson(route('admin.print-jobs.claim', $cozinha), ['agent' => 'aba-caixa-0002'])->assertStatus(409);
    $this->postJson(route('admin.print-jobs.complete', $cozinha), ['agent' => 'aba-caixa-0002'])->assertStatus(409);
    $this->postJson(route('admin.print-jobs.complete', $cozinha), ['agent' => 'aba-caixa-0001'])->assertOk();

    $this->postJson(route('admin.print-jobs.claim', $geral), ['agent' => 'aba-caixa-0001'])->assertOk();
    $this->postJson(route('admin.print-jobs.fail', $geral), ['agent' => 'aba-caixa-0001', 'error' => 'printer-not-installed', 'count_attempt' => false])->assertOk();

    expect($cozinha->fresh()->status)->toBe('printed')
        ->and($geral->fresh())->status->toBe('pending')->attempts->toBe(0);
});

test('id da aba precisa ser um identificador simples', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    $job = app(PrintQueue::class)->queuePaidOrder(printQueueOrder($w))->sole();
    $caixa = printQueueRoleUser($w['company'], 'caixa', $w['branch']->id);

    $this->actingAs($caixa)->postJson(route('admin.print-jobs.claim', $job), ['agent' => 'x'])->assertUnprocessable();
    $this->actingAs($caixa)->postJson(route('admin.print-jobs.claim', $job), ['agent' => '<script>alert(1)</script>'])->assertUnprocessable();

    expect($job->fresh()->status)->toBe('pending');
});

test('garçom não usa a fila; cozinha de outra filial não vê nem pega a via', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'cozinha');
    $job = app(PrintQueue::class)->queuePaidOrder(printQueueOrder($w))->sole();
    $other = Branch::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'name' => 'Bairro', 'address' => 'Rua B, 2', 'city' => 'SP', 'active' => true,
    ]);

    $garcom = printQueueRoleUser($w['company'], 'garcom', $w['branch']->id);
    $this->actingAs($garcom)->getJson(route('admin.print-jobs.index', ['branch' => $w['branch']->id]))->assertForbidden();
    $this->actingAs($garcom)->postJson(route('admin.print-jobs.claim', $job), ['agent' => 'aba-garcom-01'])->assertForbidden();

    $cozinhaOutra = printQueueRoleUser($w['company'], 'cozinha', $other->id);
    $this->actingAs($cozinhaOutra)->getJson(route('admin.print-jobs.index', ['branch' => $w['branch']->id]))->assertForbidden();
    $this->actingAs($cozinhaOutra)->postJson(route('admin.print-jobs.claim', $job), ['agent' => 'aba-cozinha-01'])->assertForbidden();

    expect($job->fresh()->status)->toBe('pending');
});

test('via de outra empresa não aparece nem pode ser pega', function () {
    $a = printQueueWorld();
    $b = printQueueWorld();
    printQueuePrinter($b, 'geral');
    $jobB = app(PrintQueue::class)->queuePaidOrder(printQueueOrder($b))->sole();

    app()->instance('current.company', $a['company']);
    $caixaA = printQueueRoleUser($a['company'], 'caixa', $a['branch']->id);

    $this->actingAs($caixaA)->getJson(route('admin.print-jobs.index', ['branch' => $b['branch']->id]))->assertNotFound();
    $this->actingAs($caixaA)->postJson(route('admin.print-jobs.claim', $jobB), ['agent' => 'aba-caixa-a-01'])->assertNotFound();

    expect($jobB->fresh()->status)->toBe('pending');
});

// ─── Tela de impressoras ──────────────────────────────────────────────────────

test('tela de impressoras mostra as últimas vias e reenvia a que falhou', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    $job = app(PrintQueue::class)->queuePaidOrder(printQueueOrder($w))->sole();
    PrintJob::withoutGlobalScopes()->whereKey($job->id)->update(['status' => 'failed', 'last_error' => 'Impressora sem papel']);

    $admin = printQueueRoleUser($w['company'], 'company_admin');

    Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $w['branch']])
        ->assertSee('Últimas impressões automáticas')
        ->assertSee('Impressora sem papel')
        ->assertSee('Falhou')
        ->call('reprint', $job->id);

    $jobs = PrintJob::withoutGlobalScopes()->where('order_id', $job->order_id)->orderBy('id')->get();
    expect($jobs)->toHaveCount(2)
        ->and($jobs[1])->reason->toBe('reprint')->status->toBe('pending')->dedupe_key->toBeNull()->station->toBe('geral');
});

test('reenviar via de outra filial não funciona', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    $job = app(PrintQueue::class)->queuePaidOrder(printQueueOrder($w))->sole();
    $other = Branch::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'name' => 'Bairro', 'address' => 'Rua B, 2', 'city' => 'SP', 'active' => true,
    ]);

    $admin = printQueueRoleUser($w['company'], 'company_admin');

    expect(fn () => Livewire::actingAs($admin)
        ->test(PrinterSettings::class, ['branch' => $other])
        ->call('reprint', $job->id))->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

    expect(PrintJob::withoutGlobalScopes()->count())->toBe(1);
});

test('painel e fila limitam cozinha e bar à estação autorizada mesmo com requisição direta', function (string $role) {
    $w = printQueueWorld();
    $general = printQueuePrinter($w, 'geral');
    $own = printQueuePrinter($w, $role, ['name' => 'Produção', 'columns' => 42]);
    $jobs = app(PrintQueue::class)->queuePaidOrder(printQueueOrder($w, products: ['kitchen', 'drink']))->keyBy('station');
    $this->actingAs(printQueueRoleUser($w['company'], $role, $w['branch']->id));

    $page = Livewire::test(\App\Livewire\Admin\Orders\Index::class)->assertSee('Impressão neste computador');
    $branches = $page->instance()->printerPanel();
    expect($branches)->toHaveCount(1)
        ->and($branches[0]['settingsUrl'])->toBeNull()
        ->and($branches[0]['printers'])->toHaveCount(1)
        ->and($branches[0]['printers'][0])->toMatchArray(['station' => $role, 'testUrl' => null, 'columns' => 42]);

    $this->getJson(route('admin.print-jobs.index', ['branch' => $w['branch']->id]))
        ->assertOk()->assertJsonCount(1, 'jobs')->assertJsonPath('jobs.0.station', $role);
    $this->getJson(route('admin.print-jobs.index', ['branch' => $w['branch']->id, 'stations' => ['geral']]))
        ->assertOk()->assertJsonCount(0, 'jobs');
    foreach (['claim', 'fail', 'complete'] as $action) {
        $this->postJson(route('admin.print-jobs.'.$action, $jobs['geral']), ['agent' => 'agente-cozinha'])->assertForbidden();
    }
    foreach ([$general, $own] as $printer) {
        $this->getJson(route('admin.pdv.print.test', $printer))->assertForbidden();
    }
    $this->postJson(route('admin.print-jobs.claim', $jobs[$role]), ['agent' => 'agente-cozinha'])->assertOk();
})->with(['cozinha', 'bar']);

test('entrega pode abrir o diagnóstico sem receber impressoras ou reservar vias', function () {
    $w = printQueueWorld();
    printQueuePrinter($w, 'geral');
    $job = app(PrintQueue::class)->queuePaidOrder(printQueueOrder($w))->sole();
    $this->actingAs(printQueueRoleUser($w['company'], 'entrega', $w['branch']->id));
    Livewire::test(\App\Livewire\Admin\Orders\Index::class)
        ->assertSee('Impressão neste computador')
        ->assertSee('Como configurar o QZ Tray e a impressora')
        ->assertSee('Baixar certificado da Veddi')
        ->call('printerPanel')->assertReturned([]);
    $this->postJson(route('admin.print-jobs.claim', $job), ['agent' => 'agente-entrega'])->assertForbidden();
});

test('gestor configura na lista de pedidos sem assumir vias e vê apenas impressoras ativas da empresa', function () {
    $w = printQueueWorld();
    $printer = printQueuePrinter($w, 'geral');
    printQueuePrinter($w, 'bar', ['active' => false]);
    $this->actingAs(printQueueRoleUser($w['company'], 'company_admin'));
    $page = Livewire::test(\App\Livewire\Admin\Orders\Index::class)->assertDontSeeHtml('data-print-agent=');
    $branches = $page->instance()->printerPanel();
    expect($branches)->toHaveCount(1)
        ->and($branches[0]['settingsUrl'])->toBe(route('admin.branches.printer', $w['branch']))
        ->and($branches[0]['printers'])->toHaveCount(1)
        ->and($branches[0]['printers'][0]['testUrl'])->toBe(route('admin.pdv.print.test', $printer));
});
