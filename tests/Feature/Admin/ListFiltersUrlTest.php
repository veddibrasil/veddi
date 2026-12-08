<?php

use App\Livewire\Admin\Coupons\Index as Coupons;
use App\Livewire\Admin\Orders\Report as OrderReport;
use App\Livewire\Admin\Pdv\Report as PdvReport;
use App\Livewire\Admin\Products\Index as Products;
use App\Livewire\Admin\Users\Index as Users;
use App\Livewire\SuperAdmin\Companies\Index as Companies;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** @return array{company: Company, branch: Branch, order: Order, admin: User} */
function filterCompany(string $name): array
{
    $company = Company::create([
        'name' => $name, 'slug' => str($name)->slug().'-'.uniqid(), 'order_prefix' => 'FIL',
        'active' => true, 'status' => 'ACTIVE', 'plan' => 'pro', 'pdv_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Filial '.$name, 'address' => 'Rua A, 1', 'city' => 'Maringá', 'state' => 'PR', 'active' => true,
    ]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cliente '.$name, 'phone' => '44'.random_int(100000000, 999999999)]);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
        'subtotal' => 20, 'total' => 20, 'delivery_fee' => 0, 'status' => 'delivered',
        'payment_method' => 'cash', 'order_type' => 'pdv', 'channel' => 'chat',
    ]);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return compact('company', 'branch', 'order', 'admin');
}

dataset('relatórios', [
    'pedidos' => [OrderReport::class],
    'pdv' => [PdvReport::class],
]);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->mine = filterCompany('Minha');
    app()->instance('current.company', $this->mine['company']);
    $this->actingAs($this->mine['admin']);
});

test('relatórios abrem já filtrados pela URL', function (string $screen) {
    Livewire::withQueryParams(['dateStart' => '2020-01-01', 'dateEnd' => '2020-01-31', 'branchFilter' => (string) $this->mine['branch']->id])
        ->test($screen)
        ->assertSet('dateStart', '2020-01-01')
        ->assertSet('dateEnd', '2020-01-31')
        ->assertSet('branchFilter', (string) $this->mine['branch']->id)
        ->assertViewHas('orders', fn ($orders) => $orders->total() === 0);
})->with('relatórios');

test('data inválida na URL cai no mês atual em vez de quebrar', function (string $screen) {
    Livewire::withQueryParams(['dateStart' => 'abc', 'dateEnd' => '31/01/2020'])
        ->test($screen)
        ->assertOk()
        ->assertSet('dateStart', now()->startOfMonth()->format('Y-m-d'))
        ->assertSet('dateEnd', now()->endOfMonth()->format('Y-m-d'))
        ->assertViewHas('orders', fn ($orders) => $orders->total() === 1);
})->with('relatórios');

test('filial de outra empresa na URL não mostra pedido dela', function (string $screen) {
    $other = filterCompany('Outra');

    Livewire::withQueryParams(['branchFilter' => (string) $other['branch']->id])
        ->test($screen)
        ->assertViewHas('orders', fn ($orders) => $orders->total() === 0)
        ->assertDontSee($other['order']->order_number)
        ->assertDontSee('Filial Outra');
})->with('relatórios');

test('produtos, cupons e usuários abrem filtrados pela URL', function () {
    $category = ProductCategory::create(['company_id' => $this->mine['company']->id, 'name' => 'Salgados', 'sort_order' => 0]);
    foreach (['Coxinha', 'Refrigerante'] as $name) {
        Product::create(['company_id' => $this->mine['company']->id, 'product_category_id' => $category->id, 'name' => $name, 'price' => 8]);
    }
    foreach (['ATIVO10' => true, 'PARADO10' => false] as $code => $active) {
        Coupon::create(['company_id' => $this->mine['company']->id, 'code' => $code, 'name' => $code, 'type' => 'percentage', 'discount_value' => 10, 'active' => $active]);
    }

    Livewire::withQueryParams(['search' => 'Coxi'])->test(Products::class)
        ->assertViewHas('products', fn ($products) => $products->pluck('name')->all() === ['Coxinha'])
        ->assertSee('1 resultado');

    Livewire::withQueryParams(['filterStatus' => 'inactive'])->test(Coupons::class)
        ->assertSee('PARADO10')
        ->assertDontSee('ATIVO10');

    Livewire::withQueryParams(['search' => 'ninguem-com-este-nome'])->test(Users::class)
        ->assertViewHas('users', fn ($users) => $users->total() === 0);
});

test('lista de empresas do super admin abre filtrada pela URL', function () {
    filterCompany('Outra');
    $super = User::factory()->create(['is_super_admin' => true]);
    app()->forgetInstance('current.company');

    Livewire::actingAs($super)->withQueryParams(['search' => 'Outra'])->test(Companies::class)
        ->assertViewHas('companies', fn ($companies) => $companies->pluck('name')->all() === ['Outra']);
});
