<?php

use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\Orders\Index as Orders;
use App\Livewire\Admin\Orders\Report as OrderReport;
use App\Livewire\Admin\Pdv\Report as PdvReport;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function badgeOrder(array $attributes): array
{
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Selo '.uniqid(), 'slug' => 'selo-'.uniqid(), 'order_prefix' => 'SEL',
        'active' => true, 'status' => 'ACTIVE', 'plan' => 'pro', 'pdv_module_enabled' => true,
    ]);
    app()->instance('current.company', $company);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Centro', 'address' => 'Rua A, 1', 'city' => 'Maringá', 'state' => 'PR', 'active' => true,
    ]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Maria', 'phone' => '44999990000']);
    $order = Order::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
        'subtotal' => 20, 'total' => 20, 'delivery_fee' => 0, 'status' => 'paid',
        'payment_method' => 'cash', 'order_type' => 'pdv', 'channel' => 'chat',
    ], $attributes));

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    test()->actingAs($admin);

    return [$order->fresh(), $admin];
}

/** Classes do selo de status renderizado na tela. */
function badgeClasses(string $html): array
{
    preg_match_all('/<span data-order-status="[a-z]+" class="([^"]+)"/', $html, $found);

    // min-w-20 e shrink-0 são de posição; o que precisa ser igual é a aparência.
    return array_values(array_unique(array_map(
        fn (string $classes) => implode(' ', array_diff(explode(' ', $classes), ['min-w-20', 'shrink-0'])),
        $found[1],
    )));
}

dataset('status do pedido', [
    'pendente' => ['pending', 'neutral', 'Pendente'],
    'aguardando pagamento' => ['awaiting_payment', 'yellow', 'Aguardando Pagamento'],
    'agendado' => ['scheduled', 'amber', 'Agendado'],
    'pago' => ['paid', 'green', 'Pago'],
    'preparando' => ['preparing', 'blue', 'Preparando'],
    'pronto' => ['ready', 'blue', 'Pronto'],
    'a caminho' => ['out_for_delivery', 'purple', 'A caminho'],
    'entregue' => ['delivered', 'green', 'Entregue'],
    'cancelado' => ['cancelled', 'red', 'Cancelado'],
    'reembolsado' => ['refunded', 'red', 'Reembolsado'],
]);

test('cada status tem um texto e uma cor', function (string $status, string $tone, string $label) {
    [$order] = badgeOrder(['status' => $status]);

    $html = Blade::render('<x-admin.order-status :order="$order" />', ['order' => $order]);

    expect($html)->toContain('data-order-status="'.$tone.'"')->toContain($label);
})->with('status do pedido');

test('o mesmo pedido tem o mesmo selo no Dashboard, em Pedidos e nos dois relatórios', function (string $status) {
    [$order] = badgeOrder(['status' => $status]);
    $expected = badgeClasses(Blade::render('<x-admin.order-status :order="$order" />', ['order' => $order]));

    foreach ([Dashboard::class, Orders::class, OrderReport::class, PdvReport::class] as $screen) {
        $classes = badgeClasses(Livewire::test($screen)->html());

        expect($classes)->toBe($expected, class_basename($screen).' '.$screen);
    }
})->with(['paid', 'preparing', 'ready', 'delivered', 'cancelled']);

test('pedido aguardando aceite fica vermelho em toda tela que o lista', function () {
    [$order] = badgeOrder(['status' => 'paid', 'order_type' => 'pickup', 'channel' => 'chat']);

    expect($order->awaitingAcceptance())->toBeTrue();

    foreach ([Dashboard::class, Orders::class, OrderReport::class] as $screen) {
        $html = Livewire::test($screen)->html();

        expect($html)->toContain('data-order-status="red"')->toContain('Aguardando aceite');
    }
});
