<?php

use App\Livewire\Admin\Branches\RestaurantTables;
use App\Livewire\Admin\Delivery\Dispatch;
use App\Livewire\Admin\Reservations\Index as ReservationsIndex;
use App\Livewire\Public\Reservations as PublicReservations;
use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RestaurantTable;
use App\Models\ServiceChargePayoutRule;
use App\Models\TableWaitlistEntry;
use App\Models\User;
use App\Services\Delivery\Providers\IfoodDeliveryProvider;
use App\Services\Pdv\ServiceChargeDistributionService;
use App\Services\Reservations\ReservationService;
use App\Support\Pdv\FloorMapLayout;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** Mundo mínimo da Onda 4 (salão/operação/canais): empresa, filial com PDV, admin. */
function w4aWorld(string $name = 'Salao'): array
{
    config([
        'delivery.enabled' => true,
        'delivery.external_enabled' => true,
        'reservations.enabled' => true,
        'public_store.enabled' => true,
    ]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => $name.' '.uniqid(), 'slug' => strtolower($name).'-'.uniqid(), 'order_prefix' => 'WA',
        'active' => true, 'status' => 'ACTIVE', 'plan' => 'veddi',
        'pdv_module_enabled' => true, 'delivery_module_enabled' => true, 'public_store_enabled' => true,
    ]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Av. Principal, 100', 'city' => 'Curitiba',
        'state' => 'PR', 'phone' => '41999990000', 'active' => true, 'opens_at' => '09:00:00', 'closes_at' => '23:00:00',
    ]);
    foreach (['pdv', 'delivery'] as $mod) {
        BranchModule::withoutGlobalScopes()->firstOrCreate(
            ['branch_id' => $branch->id, 'module' => $mod],
            ['company_id' => $company->id, 'complimentary' => true, 'enabled_at' => now()]
        );
    }

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return compact('company', 'branch', 'admin');
}

test('loja pública escapa </script> da descrição no JSON-LD (sem XSS)', function () {
    ['company' => $company] = w4aWorld();
    $cat = ProductCategory::create(['company_id' => $company->id, 'name' => 'Salgados', 'active' => true, 'sort_order' => 1]);
    Product::create([
        'company_id' => $company->id, 'product_category_id' => $cat->id, 'name' => 'Coxinha', 'price' => 8.5,
        'description' => 'x</script><script>window.XSS=1</script>', 'active' => true, 'available_in_delivery' => true, 'sort_order' => 1,
    ]);

    $html = $this->get(route('public.store', ['company' => $company->slug]))->assertOk()->getContent();

    expect($html)->not->toContain('<script>window.XSS=1</script>');
    preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
    expect(json_decode($m[1] ?? '', true))->toBeArray();
});

test('mapa do salão: mesa sem posição entra na grade e posicionada mantém coordenadas', function () {
    ['company' => $company, 'branch' => $branch] = w4aWorld();

    $a = RestaurantTable::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'number' => 1, 'active' => true, 'pos_x' => 40, 'pos_y' => 24, 'shape' => 'round']);
    $b = RestaurantTable::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'number' => 2, 'active' => true]);

    $layout = FloorMapLayout::arrange(collect([$a->fresh(), $b->fresh()]));
    $byId = collect($layout['items'])->keyBy('id');

    expect($layout['positioned'])->toBeTrue()
        ->and($byId[$a->id])->toMatchArray(['x' => 40, 'y' => 24, 'w' => 104, 'h' => 104, 'auto' => false])
        ->and($byId[$b->id]['auto'])->toBeTrue()
        ->and($byId[$b->id]['y'])->toBeGreaterThan(24 + 104)
        ->and(FloorMapLayout::clamp(13))->toBe(16)
        ->and(FloorMapLayout::clamp(-50))->toBe(0)
        ->and(FloorMapLayout::clamp(99999))->toBe(FloorMapLayout::MAX);
});

test('mapa do salão: saveMapLayout grava só mesas da filial e ignora outra empresa', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4aWorld();
    $mine = RestaurantTable::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'number' => 1, 'active' => true]);

    $other = w4aWorld('Outra');
    $foreign = RestaurantTable::create(['company_id' => $other['company']->id, 'branch_id' => $other['branch']->id, 'number' => 1, 'active' => true, 'pos_x' => 8, 'pos_y' => 8]);
    app()->instance('current.company', $company);

    Livewire::actingAs($admin)
        ->test(RestaurantTables::class, ['branch' => $branch])
        ->call('saveMapLayout', [
            ['id' => $mine->id, 'pos_x' => 203, 'pos_y' => -5, 'shape' => 'round', 'zone' => '  Varanda ', 'capacity' => 99],
            ['id' => $foreign->id, 'pos_x' => 400, 'pos_y' => 400, 'shape' => 'rect', 'zone' => 'Invasão', 'capacity' => 2],
        ]);

    expect($mine->fresh())
        ->pos_x->toBe(200)
        ->pos_y->toBe(0)
        ->shape->toBe('round')
        ->zone->toBe('Varanda')
        ->capacity->toBe(50)
        ->and($foreign->fresh())->pos_x->toBe(8)->zone->toBeNull();
});

test('rateio: período que cruza rateio já fechado da filial é recusado', function () {
    ['branch' => $branch, 'admin' => $admin] = w4aWorld();
    $svc = app(ServiceChargeDistributionService::class);
    $svc->ruleFor($branch)->update(['distribution_mode' => ServiceChargePayoutRule::MODE_EQUAL_SHIFT, 'house_retention_pct' => 0]);

    $waiter = User::factory()->create();
    $waiter->companies()->attach($branch->company_id, ['role' => 'garcom', 'branch_id' => $branch->id]);
    app(\App\Services\Team\ShiftScheduleService::class)->checkIn($branch, $waiter, $admin->id);

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $branch->company_id, 'name' => 'Cli', 'phone' => '41999991111']);
    Order::withoutGlobalScopes()->create([
        'company_id' => $branch->company_id, 'customer_id' => $customer->id, 'branch_id' => $branch->id, 'attendant_id' => $waiter->id,
        'order_type' => 'pdv', 'channel' => 'pdv', 'status' => 'delivered', 'payment_method' => 'cash',
        'subtotal' => 100, 'service_fee' => 10, 'delivery_fee' => 0, 'discount' => 0, 'total' => 110, 'fee' => 0, 'net_value' => 110, 'notes' => '',
    ]);

    $first = $svc->createDraft($branch, now()->startOfDay(), now()->endOfDay());
    $svc->closeSettlement($first, $admin, postToFinance: false);

    expect(fn () => $svc->createDraft($branch, now()->startOfDay(), now()->endOfDay()))
        ->toThrow(ValidationException::class);
});

test('entrega parceira: provedor iFood não simula entregador em produção', function () {
    ['company' => $company, 'branch' => $branch] = w4aWorld();
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cli', 'phone' => '41999994444']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 60, 'delivery_fee' => 8, 'discount' => 0, 'total' => 68, 'fee' => 0, 'net_value' => 68,
        'status' => 'ready', 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'delivery',
    ]);

    config(['delivery.ifood_envios.base_url' => null, 'delivery.ifood_envios.token' => null]);
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => app(IfoodDeliveryProvider::class)->quote($order))->toThrow(RuntimeException::class);
});

test('Despacho: cotação de entrega parceira só para pedido pronto de entrega da filial', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4aWorld();
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cli', 'phone' => '41999994444']);
    $make = fn (string $status, string $type) => Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 60, 'delivery_fee' => 8, 'discount' => 0, 'total' => 68, 'fee' => 0, 'net_value' => 68,
        'status' => $status, 'notes' => '', 'payment_method' => 'pix', 'order_type' => $type,
    ]);
    $pending = $make('pending', 'delivery');
    $pickup = $make('ready', 'pickup');

    $component = Livewire::actingAs($admin)->test(Dispatch::class)->set('branchId', $branch->id);

    $component->call('quoteExternalDelivery', $pending->id)->assertHasErrors('ids')->assertSet('externalQuote', null);
    $component->call('quoteExternalDelivery', $pickup->id)->assertHasErrors('ids')->assertSet('externalQuote', null);
});

test('reservas públicas: erro do serviço aparece no campo do formulário', function () {
    ['company' => $company, 'branch' => $branch] = w4aWorld();
    $svc = app(ReservationService::class);
    $svc->settingsFor($branch)->update(['reservations_enabled' => true, 'waitlist_enabled' => true, 'max_covers_per_slot' => 2, 'max_party_size' => 2]);

    Livewire::test(PublicReservations::class, ['company' => $company->slug])
        ->set('branchId', $branch->id)
        ->set('guestName', 'Ana Souza')
        ->set('guestPhone', '41999990001')
        ->set('partySize', 8)
        ->set('reservedDate', now()->addDay()->toDateString())
        ->set('reservedTime', '20:00')
        ->call('submitReservation')
        ->assertHasErrors('partySize')
        ->assertSet('confirmationCode', null);
});

test('painel de reservas: remover da fila só na filial e empresa da tela', function () {
    ['company' => $company, 'branch' => $branch, 'admin' => $admin] = w4aWorld();
    $svc = app(ReservationService::class);
    $svc->settingsFor($branch)->update(['reservations_enabled' => true, 'waitlist_enabled' => true]);
    $mine = $svc->joinWaitlist($branch, 'Carlos', '41999990003', 2);

    $other = w4aWorld('Outra');
    $svc->settingsFor($other['branch'])->update(['waitlist_enabled' => true]);
    $foreign = $svc->joinWaitlist($other['branch'], 'Intruso', '41999990004', 2);
    app()->instance('current.company', $company);

    $c = Livewire::actingAs($admin)->test(ReservationsIndex::class);
    $c->call('removeWaitlist', $mine->id);
    expect($mine->fresh()->status)->toBe('cancelled');

    expect(fn () => $c->call('removeWaitlist', $foreign->id))->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect(TableWaitlistEntry::withoutGlobalScopes()->find($foreign->id)->status)->toBe('waiting');
});

test('telas da Onda 4 (salão/operação/canais) compilam sem erro de sintaxe Blade', function () {
    $views = [
        'livewire.admin.branches.restaurant-tables',
        'livewire.admin.branches.service-charges',
        'livewire.admin.pdv.tab-terminal',
        'livewire.admin.pdv._map-table',
        'livewire.admin.pdv.service-charge-settlements',
        'livewire.admin.reservations.index',
        'livewire.admin.team.schedules',
        'livewire.admin.delivery.dispatch',
        'livewire.admin.settings.card-terminal-settings',
        'livewire.admin.announcements.index',
        'livewire.super-admin.announcements.index',
        'livewire.super-admin.announcements.form',
        'livewire.super-admin.health.index',
        'livewire.public.reservations',
        'store.show',
    ];

    foreach ($views as $view) {
        $php = app('blade.compiler')->compileString(file_get_contents(app('view')->getFinder()->find($view)));
        expect(fn () => token_get_all($php, TOKEN_PARSE))->not->toThrow(ParseError::class, $view);
    }
});
