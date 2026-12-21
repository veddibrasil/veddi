<?php

use App\Livewire\Admin\Branches\PrintMonitor as PrintMonitorComponent;
use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\PrintLog;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\Printing\PrintMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Registro de impressão e controle das filas (App\Services\Printing\PrintMonitor): cada envio
// ao QZ Tray vira uma linha em print_logs com o computador e o usuário; cada consulta da fila
// diz quem é o computador. Maringá (21/12): cupom saindo duas vezes sem rastro de quem mandou.

function monitorWorld(): array
{
    $company = Company::create(['name' => 'Monitor', 'slug' => 'mon-'.uniqid(), 'order_prefix' => 'MN', 'active' => true]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Centro', 'address' => 'Rua A, 1', 'city' => 'SP',
        'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cliente', 'phone' => '11900000001']);

    return ['company' => $company, 'branch' => $branch, 'customer' => $customer];
}

function monitorUser(Company $company, string $role, ?int $branchId = null): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => $branchId]);

    return $user;
}

/** @param  array<string, bool>  $permissions */
function monitorGrant(User $user, Company $company, array $permissions): User
{
    foreach ($permissions as $name => $granted) {
        $permission = Permission::firstOrCreate(['name' => $name], ['group' => 'branches', 'label' => $name]);
        UserPermission::create(['user_id' => $user->id, 'company_id' => $company->id, 'permission_id' => $permission->id, 'granted' => $granted]);
    }
    User::clearPermissionCache($user->id, $company->id);

    return $user;
}

function monitorOrder(array $w): Order
{
    return Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'customer_id' => $w['customer']->id,
        'order_type' => 'pdv', 'status' => 'paid', 'payment_method' => 'cash',
        'subtotal' => 10, 'delivery_fee' => 0, 'total' => 10, 'fee' => 0, 'net_value' => 10, 'notes' => '',
    ]);
}

function monitorPrinter(array $w, string $station, array $attributes = []): BranchPrinter
{
    return BranchPrinter::create($attributes + [
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'station' => $station,
        'connection_type' => 'usb', 'printer_name' => 'MP-4200 TH', 'ip_address' => null, 'port' => 9100,
        'paper_width' => 80, 'auto_print' => true, 'active' => true,
    ]);
}

function monitorJob(array $w, Order $order, string $station, string $status = 'pending'): PrintJob
{
    return PrintJob::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'order_id' => $order->id,
        'station' => $station, 'reason' => 'paid', 'status' => $status,
        'dedupe_key' => 'paid:'.$order->id.':'.$station.':'.uniqid(),
    ]);
}

// ─── Consulta da fila = computador vivo ──────────────────────────────────────

test('consulta da fila registra o computador, as estações e as impressoras dele', function () {
    $w = monitorWorld();
    monitorPrinter($w, 'cozinha');
    $caixa = monitorUser($w['company'], 'caixa', $w['branch']->id);

    $this->actingAs($caixa)->getJson(route('admin.print-jobs.index', [
        'branch' => $w['branch']->id, 'stations' => ['cozinha'], 'agent' => 'pc-cozinha-0001',
        'qz' => 1, 'printers' => ['MP-4200 TH', 'Microsoft Print to PDF'], 'page' => 'pdv',
    ]))->assertOk();

    $agent = PrintAgent::withoutGlobalScopes()->sole();
    expect($agent)
        ->company_id->toBe($w['company']->id)
        ->branch_id->toBe($w['branch']->id)
        ->agent_id->toBe('pc-cozinha-0001')
        ->user_id->toBe($caixa->id)
        ->stations->toBe(['cozinha'])
        ->printers->toBe(['MP-4200 TH', 'Microsoft Print to PDF'])
        ->qz_connected->toBeTrue()
        ->page->toBe('pdv');

    // QZ caiu: guarda a lista anterior de impressoras e marca QZ fechado.
    $this->travel(30)->seconds();
    $this->getJson(route('admin.print-jobs.index', [
        'branch' => $w['branch']->id, 'stations' => ['cozinha'], 'agent' => 'pc-cozinha-0001', 'qz' => 0,
    ]))->assertOk();

    expect(PrintAgent::withoutGlobalScopes()->count())->toBe(1)
        ->and($agent->fresh())->qz_connected->toBeFalse()->printers->toBe(['MP-4200 TH', 'Microsoft Print to PDF']);
});

test('agente novo sem estação só avisa que está vivo; tela antiga sem agente segue com todas', function () {
    $w = monitorWorld();
    monitorPrinter($w, 'geral', ['printer_name' => 'Bematech - PDV']);
    $job = monitorJob($w, monitorOrder($w), 'geral');
    $caixa = monitorUser($w['company'], 'caixa', $w['branch']->id);

    $this->actingAs($caixa)->getJson(route('admin.print-jobs.index', ['branch' => $w['branch']->id, 'agent' => 'pc-desligado-01']))
        ->assertOk()->assertJsonCount(0, 'jobs');
    expect(PrintAgent::withoutGlobalScopes()->sole()->stations)->toBe([]);

    $this->getJson(route('admin.print-jobs.index', ['branch' => $w['branch']->id]))
        ->assertOk()->assertJsonCount(1, 'jobs')->assertJsonPath('jobs.0.id', $job->id);
});

test('cozinha não se registra como atendendo estação que não é dela', function () {
    $w = monitorWorld();
    monitorPrinter($w, 'geral');
    $cozinha = monitorUser($w['company'], 'cozinha', $w['branch']->id);

    $this->actingAs($cozinha)->getJson(route('admin.print-jobs.index', [
        'branch' => $w['branch']->id, 'stations' => ['geral', 'cozinha'], 'agent' => 'pc-cozinha-0002',
    ]))->assertOk();

    expect(PrintAgent::withoutGlobalScopes()->sole()->stations)->toBe(['cozinha']);
});

// ─── Registro de envio ───────────────────────────────────────────────────────

test('envio da fila é registrado com pedido, estação e filial tirados da via', function () {
    $w = monitorWorld();
    $order = monitorOrder($w);
    $job = monitorJob($w, $order, 'cozinha', 'printing');
    $caixa = monitorUser($w['company'], 'caixa', $w['branch']->id);

    $this->actingAs($caixa)->postJson(route('admin.print-logs.store'), [
        'agent' => 'pc-cozinha-0001', 'source' => 'queue', 'outcome' => 'sent',
        'print_job_id' => $job->id, 'station' => 'geral', 'order_id' => 999999, 'printer' => 'USB MP-4200 TH',
    ])->assertCreated();

    expect(PrintLog::withoutGlobalScopes()->sole())
        ->company_id->toBe($w['company']->id)
        ->branch_id->toBe($w['branch']->id)
        ->print_job_id->toBe($job->id)
        ->order_id->toBe($order->id)
        ->station->toBe('cozinha')
        ->printer->toBe('USB MP-4200 TH')
        ->user_id->toBe($caixa->id)
        ->agent_id->toBe('pc-cozinha-0001');
});

test('fechamento e teste acham a filial pela impressora; origem inválida é recusada', function () {
    $w = monitorWorld();
    $printer = monitorPrinter($w, 'geral');
    $admin = monitorUser($w['company'], 'company_admin');

    $this->actingAs($admin)->postJson(route('admin.print-logs.store'), [
        'agent' => 'pc-caixa-00001', 'source' => 'closing', 'outcome' => 'failed', 'printer_id' => $printer->id,
        'printer' => 'USB MP-4200 TH', 'error' => 'QZ Tray não respondeu a tempo.',
    ])->assertCreated();

    expect(PrintLog::withoutGlobalScopes()->sole())->branch_id->toBe($w['branch']->id)->outcome->toBe('failed');

    $this->postJson(route('admin.print-logs.store'), ['agent' => 'pc-caixa-00001', 'source' => 'hack', 'outcome' => 'sent'])->assertUnprocessable();
    $this->postJson(route('admin.print-logs.store'), ['agent' => '<x>', 'source' => 'manual', 'outcome' => 'sent'])->assertUnprocessable();
});

test('registro não aceita via, pedido ou impressora de outra empresa nem de outra filial', function () {
    $a = monitorWorld();
    $b = monitorWorld();
    $orderB = monitorOrder($b);
    $jobB = monitorJob($b, $orderB, 'geral');
    $printerB = monitorPrinter($b, 'geral');

    app()->instance('current.company', $a['company']);
    $caixaA = monitorUser($a['company'], 'caixa', $a['branch']->id);

    $this->actingAs($caixaA)->postJson(route('admin.print-logs.store'), [
        'agent' => 'pc-empresa-a-1', 'source' => 'queue', 'outcome' => 'sent',
        'print_job_id' => $jobB->id, 'order_id' => $orderB->id, 'printer_id' => $printerB->id, 'branch_id' => $b['branch']->id,
    ])->assertCreated();

    expect(PrintLog::withoutGlobalScopes()->sole())
        ->company_id->toBe($a['company']->id)
        ->branch_id->toBeNull()
        ->print_job_id->toBeNull()
        ->order_id->toBeNull();

    $other = Branch::withoutGlobalScopes()->create([
        'company_id' => $a['company']->id, 'name' => 'Bairro', 'address' => 'Rua B, 2', 'city' => 'SP', 'active' => true,
    ]);
    $this->postJson(route('admin.print-logs.store'), [
        'agent' => 'pc-empresa-a-1', 'source' => 'manual', 'outcome' => 'sent', 'branch_id' => $other->id,
    ])->assertForbidden();
});

test('mesmo pedido enviado duas vezes na mesma estação fica marcado como repetido', function () {
    $w = monitorWorld();
    $order = monitorOrder($w);
    $base = ['company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'order_id' => $order->id, 'outcome' => 'sent', 'agent_id' => 'pc-00000001'];

    $first = PrintLog::withoutGlobalScopes()->create($base + ['source' => 'queue', 'station' => 'geral', 'printer' => 'USB Bematech - PDV']);
    $cozinha = PrintLog::withoutGlobalScopes()->create($base + ['source' => 'queue', 'station' => 'cozinha', 'printer' => 'USB MP-4200 TH']);
    $again = PrintLog::withoutGlobalScopes()->create($base + ['source' => 'manual', 'station' => 'geral', 'printer' => 'USB Bematech - PDV']);
    $failed = PrintLog::withoutGlobalScopes()->create(array_merge($base, ['source' => 'manual', 'station' => 'geral', 'outcome' => 'failed']));

    $logs = app(PrintMonitor::class)->logs($w['branch'])->keyBy('id');

    expect($logs[$first->id]->repeated)->toBeFalse()
        ->and($logs[$cozinha->id]->repeated)->toBeFalse()
        ->and($logs[$again->id]->repeated)->toBeTrue()
        ->and($logs[$failed->id]->repeated)->toBeFalse();
});

// ─── Controle das filas ──────────────────────────────────────────────────────

test('estação sem computador ligado ou com via parada aparece como problema', function () {
    $w = monitorWorld();
    monitorPrinter($w, 'geral', ['printer_name' => 'Bematech - PDV']);
    monitorPrinter($w, 'cozinha');
    $old = monitorJob($w, monitorOrder($w), 'cozinha');
    PrintJob::withoutGlobalScopes()->whereKey($old->id)->update(['created_at' => now()->subMinutes(5)]);

    PrintAgent::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'agent_id' => 'pc-caixa-0001',
        'stations' => ['geral', 'cozinha'], 'printers' => ['Bematech - PDV'], 'qz_connected' => true, 'last_seen_at' => now(),
    ]);
    PrintAgent::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'agent_id' => 'pc-cozinha-001',
        'stations' => ['cozinha'], 'printers' => ['MP-4200 TH'], 'qz_connected' => true, 'last_seen_at' => now()->subMinutes(10),
    ]);

    $stations = app(PrintMonitor::class)->stations($w['branch'])->keyBy(fn ($row) => $row['printer']->station);

    expect($stations['geral'])->problem->toBeNull()
        ->and($stations['geral']['online']->pluck('agent_id')->all())->toBe(['pc-caixa-0001'])
        ->and($stations['cozinha']['pending'])->toBe(1)
        ->and($stations['cozinha']['online'])->toBeEmpty()
        ->and($stations['cozinha']['agents']->pluck('agent_id')->all())->toBe(['pc-cozinha-001'])
        ->and($stations['cozinha']['problem'])->toContain('Nenhum computador');
});

test('mesma impressora USB em dois computadores ligados gera alerta', function () {
    $w = monitorWorld();
    monitorPrinter($w, 'cozinha');

    foreach (['pc-a-0000001', 'pc-b-0000001'] as $id) {
        PrintAgent::withoutGlobalScopes()->create([
            'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'agent_id' => $id,
            'stations' => ['cozinha'], 'printers' => ['mp-4200 th '], 'qz_connected' => true, 'last_seen_at' => now(),
        ]);
    }

    expect(app(PrintMonitor::class)->stations($w['branch'])->sole()['problem'])->toContain('2 computadores');
});

test('tela de impressoras mostra o controle e o gestor descarta vias paradas só da estação', function () {
    $w = monitorWorld();
    monitorPrinter($w, 'cozinha');
    monitorPrinter($w, 'geral', ['printer_name' => 'Bematech - PDV']);
    $order = monitorOrder($w);
    $kitchen = monitorJob($w, $order, 'cozinha');
    $counter = monitorJob($w, $order, 'geral');
    PrintLog::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'order_id' => $order->id,
        'source' => 'queue', 'station' => 'geral', 'printer' => 'USB Bematech - PDV', 'outcome' => 'sent', 'agent_id' => 'pc-caixa-0001',
    ]);

    $this->actingAs(monitorGrant(monitorUser($w['company'], 'company_admin'), $w['company'], ['branches.update' => true]));

    Livewire::test(PrintMonitorComponent::class, ['branch' => $w['branch']])
        ->assertSee('Computadores e filas')
        ->assertSee('Registro de impressão')
        ->assertSee('USB Bematech - PDV')
        ->assertSee('Descartar vias paradas')
        ->call('discardPending', 'cozinha')
        ->assertSee('1 via(s) parada(s) de Cozinha descartada(s)');

    expect($kitchen->fresh()->status)->toBe('expired')
        ->and($counter->fresh()->status)->toBe('pending');
});

test('quem só vê filiais não descarta vias; outra filial ou empresa nem abre', function () {
    $w = monitorWorld();
    monitorPrinter($w, 'cozinha');
    $job = monitorJob($w, monitorOrder($w), 'cozinha');

    $viewer = monitorGrant(monitorUser($w['company'], 'branch_manager', $w['branch']->id), $w['company'], ['branches.view' => true, 'branches.update' => false]);
    $this->actingAs($viewer);
    Livewire::test(PrintMonitorComponent::class, ['branch' => $w['branch']])
        ->assertSee('Computadores e filas')
        ->assertDontSee('Descartar vias paradas')
        ->call('discardPending', 'cozinha')
        ->assertForbidden();
    expect($job->fresh()->status)->toBe('pending');

    $noView = monitorUser($w['company'], 'caixa', $w['branch']->id);
    $this->actingAs($noView);
    Livewire::test(PrintMonitorComponent::class, ['branch' => $w['branch']])->assertForbidden();

    $other = Branch::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'name' => 'Bairro', 'address' => 'Rua B, 2', 'city' => 'SP', 'active' => true,
    ]);
    $this->actingAs(monitorGrant(monitorUser($w['company'], 'branch_manager', $other->id), $w['company'], ['branches.view' => true]));
    Livewire::test(PrintMonitorComponent::class, ['branch' => $w['branch']])->assertForbidden();

    $b = monitorWorld();
    app()->instance('current.company', $b['company']);
    $this->actingAs(monitorGrant(monitorUser($b['company'], 'company_admin'), $b['company'], ['branches.update' => true]));
    Livewire::test(PrintMonitorComponent::class, ['branch' => $w['branch']])->assertForbidden();
});
