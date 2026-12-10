<?php

use App\Livewire\Admin\BranchComparison;
use App\Livewire\Admin\Dashboard;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Sales\BranchComparisonService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function comparisonCompany(string $name = 'Rede'): Company
{
    return Company::create([
        'name' => $name.' '.uniqid(), 'slug' => 'rede-'.uniqid(), 'order_prefix' => 'RDE',
        'active' => true, 'plan' => 'pro',
    ]);
}

function comparisonBranch(Company $company, string $name, bool $active = true): Branch
{
    return Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => $name, 'address' => 'Rua A', 'city' => 'SP',
        'active' => $active, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);
}

function comparisonOrder(Branch $branch, float $total, string $status, string $createdAt, array $extra = []): Order
{
    $customer = Customer::withoutGlobalScopes()->firstOrCreate(
        ['company_id' => $branch->company_id, 'phone' => '4199999'.$branch->company_id],
        ['name' => 'Cliente'],
    );

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $branch->company_id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => $total, 'delivery_fee' => 0, 'discount' => 0, 'total' => $total, 'fee' => 0, 'net_value' => $total,
        'status' => $status, 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'pdv',
        ...$extra,
    ]);
    $order->forceFill(['created_at' => $createdAt])->saveQuietly();

    return $order;
}

function comparisonUser(Company $company, string $role, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => $branch?->id]);
    UserPermissionService::assignRolePermissions($user, $company, $role);

    return $user;
}

test('compara faturamento, pedidos, ticket, participação e variação por filial', function () {
    $company = comparisonCompany();
    $centro = comparisonBranch($company, 'Centro');
    $norte = comparisonBranch($company, 'Norte');
    $vazia = comparisonBranch($company, 'Sul');
    $inativaSemVenda = comparisonBranch($company, 'Antiga', active: false);
    $inativaComVenda = comparisonBranch($company, 'Fechada', active: false);
    $now = CarbonImmutable::parse('2026-12-10 15:00:00');

    // Período atual (7 dias: 04/12 00:00 até 10/12 15:00)
    comparisonOrder($centro, 100, 'delivered', '2026-12-10 12:00:00');
    comparisonOrder($centro, 50, 'paid', '2026-12-04 00:10:00');
    comparisonOrder($centro, 30, 'cancelled', '2026-12-09 10:00:00');
    comparisonOrder($centro, 20, 'pending', '2026-12-09 10:00:00');
    comparisonOrder($centro, 999, 'delivered', '2026-12-09 10:00:00', ['staff_user_id' => User::factory()->create()->id]);
    comparisonOrder($norte, 50, 'preparing', '2026-12-08 20:00:00');
    comparisonOrder($inativaComVenda, 10, 'delivered', '2026-12-05 09:00:00');
    // Depois de agora não entra
    comparisonOrder($norte, 500, 'delivered', '2026-12-10 16:00:00');

    // Período anterior (27/11 00:00 até 03/12 15:00)
    comparisonOrder($centro, 100, 'delivered', '2026-12-01 12:00:00');
    comparisonOrder($norte, 100, 'delivered', '2026-11-27 08:00:00');
    // Depois do mesmo horário no período anterior: não entra na base
    comparisonOrder($norte, 300, 'delivered', '2026-12-03 18:00:00');

    // Outra empresa nunca entra
    $outra = comparisonCompany('Outra');
    comparisonOrder(comparisonBranch($outra, 'Centro'), 7000, 'delivered', '2026-12-10 12:00:00');

    $result = app(BranchComparisonService::class)->calculate($company, '7d', $now);
    $rows = collect($result['rows'])->keyBy('name');

    expect($rows->keys()->all())->toBe(['Centro', 'Norte', 'Fechada', 'Sul'])
        ->and($rows->has('Antiga'))->toBeFalse();

    expect($rows['Centro'])->toMatchArray([
        'revenue' => 150.0, 'orders' => 2, 'average_ticket' => 75.0, 'cancelled' => 1,
        'share' => 71.4, 'previous_revenue' => 100.0, 'change' => 50.0,
    ]);
    expect($rows['Norte'])->toMatchArray([
        'revenue' => 50.0, 'orders' => 1, 'previous_revenue' => 100.0, 'change' => -50.0,
    ]);
    expect($rows['Fechada'])->toMatchArray(['revenue' => 10.0, 'active' => false, 'change' => null]);
    expect($rows['Sul'])->toMatchArray(['revenue' => 0.0, 'orders' => 0, 'average_ticket' => 0.0, 'share' => 0.0]);

    expect($result['totals'])->toMatchArray([
        'revenue' => 210.0, 'orders' => 4, 'average_ticket' => 52.5, 'cancelled' => 1,
        'previous_revenue' => 200.0, 'change' => 5.0,
    ]);
});

test('hoje compara com ontem até o mesmo horário', function () {
    $company = comparisonCompany();
    $centro = comparisonBranch($company, 'Centro');
    comparisonBranch($company, 'Norte');
    $now = CarbonImmutable::parse('2026-12-10 15:00:00');

    comparisonOrder($centro, 80, 'delivered', '2026-12-10 11:00:00');
    comparisonOrder($centro, 40, 'delivered', '2026-12-09 14:00:00');
    comparisonOrder($centro, 900, 'delivered', '2026-12-09 20:00:00');

    $result = app(BranchComparisonService::class)->calculate($company, 'today', $now);
    $centroRow = collect($result['rows'])->firstWhere('name', 'Centro');

    expect($centroRow['revenue'])->toBe(80.0)
        ->and($centroRow['previous_revenue'])->toBe(40.0)
        ->and($centroRow['change'])->toBe(100.0);
});

test('período desconhecido cai em 7 dias', function () {
    $company = comparisonCompany();
    comparisonBranch($company, 'Centro');

    $result = app(BranchComparisonService::class)->calculate($company, 'ano', CarbonImmutable::parse('2026-12-10 15:00:00'));

    expect($result['period'])->toBe('7d')
        ->and($result['start']->format('Y-m-d H:i'))->toBe('2026-12-04 00:00');
});

test('dashboard mostra o comparativo ao admin com duas filiais ou mais', function () {
    $this->seed(PermissionSeeder::class);
    Carbon::setTestNow('2026-12-10 15:00:00');
    $company = comparisonCompany();
    $centro = comparisonBranch($company, 'Centro');
    comparisonBranch($company, 'Bairro Norte');
    comparisonOrder($centro, 120, 'delivered', '2026-12-10 12:00:00');
    app()->instance('current.company', $company);

    $this->actingAs(comparisonUser($company, 'company_admin'));

    Livewire::test(Dashboard::class)
        ->assertSee('Comparativo de filiais')
        ->assertSeeLivewire(BranchComparison::class);

    Livewire::test(BranchComparison::class)
        ->assertSee('Bairro Norte')
        ->assertSee('R$ 120,00')
        ->set('period', 'today')
        ->assertSet('period', 'today')
        ->set('period', 'sempre')
        ->assertSet('period', '7d');
});

test('dashboard esconde o comparativo com uma filial ativa só', function () {
    $this->seed(PermissionSeeder::class);
    $company = comparisonCompany();
    comparisonBranch($company, 'Centro');
    comparisonBranch($company, 'Fechada', active: false);
    app()->instance('current.company', $company);

    $this->actingAs(comparisonUser($company, 'company_admin'));

    Livewire::test(Dashboard::class)
        ->assertDontSee('Comparativo de filiais')
        ->assertDontSeeLivewire(BranchComparison::class);
});

test('gerente de filial não vê o comparativo da rede', function () {
    $this->seed(PermissionSeeder::class);
    $company = comparisonCompany();
    $centro = comparisonBranch($company, 'Centro');
    comparisonBranch($company, 'Norte');
    app()->instance('current.company', $company);

    $this->actingAs(comparisonUser($company, 'branch_manager', $centro));

    Livewire::test(Dashboard::class)->assertDontSee('Comparativo de filiais');
    Livewire::test(BranchComparison::class)->assertForbidden();
});
