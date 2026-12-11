<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('super admin visualiza detalhes da empresa com metricas', function () {
    $company = Company::create([
        'name' => 'Empresa Detalhes',
        'slug' => 'empresa-detalhes-'.uniqid(),
        'order_prefix' => 'DET',
        'active' => true,
        'plan' => 'essencial',
        'status' => 'ACTIVE',
    ]);

    $manager = User::factory()->create();
    $company->users()->attach($manager->id, ['role' => 'company_admin']);

    $customer = Customer::create([
        'company_id' => $company->id,
        'name' => 'Cliente Teste',
        'phone' => '11999999999',
    ]);

    $branch = Branch::create([
        'company_id' => $company->id,
        'name' => 'Filial Teste',
        'active' => true,
    ]);

    Order::create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'subtotal' => 50,
        'delivery_fee' => 0,
        'total' => 50,
        'status' => 'delivered',
        'payment_method' => 'pix',
        'order_type' => 'delivery',
        'fee' => 0.5,
        'net_value' => 49.5,
    ]);

    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    $this->actingAs($superAdmin)
        ->get(route('superadmin.companies.show', $company))
        ->assertOk()
        ->assertSee('Empresa Detalhes')
        ->assertSee('R$ 50,00')
        ->assertSee($manager->email);
});

test('metricas da empresa ficam cacheadas por alguns minutos, sem recalcular a cada visita', function () {
    $company = Company::create([
        'name' => 'Empresa Cache',
        'slug' => 'empresa-cache-'.uniqid(),
        'order_prefix' => 'CCH',
        'active' => true,
        'plan' => 'essencial',
        'status' => 'ACTIVE',
    ]);

    $customer = Customer::create([
        'company_id' => $company->id,
        'name' => 'Cliente Cache',
        'phone' => '11999998888',
    ]);

    $branch = Branch::create([
        'company_id' => $company->id,
        'name' => 'Filial Cache',
        'active' => true,
    ]);

    Order::create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'subtotal' => 20,
        'delivery_fee' => 0,
        'total' => 20,
        'status' => 'delivered',
        'payment_method' => 'pix',
        'order_type' => 'delivery',
        'fee' => 0.2,
        'net_value' => 19.8,
    ]);

    $superAdmin = User::factory()->create(['is_super_admin' => true]);
    $this->actingAs($superAdmin);

    $this->get(route('superadmin.companies.show', $company))->assertSee('R$ 20,00');

    // Segundo pedido criado dentro do TTL do cache (5min) — a métrica exibida
    // não deve mudar até o cache expirar, provando que está de fato cacheada.
    Order::create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'subtotal' => 30,
        'delivery_fee' => 0,
        'total' => 30,
        'status' => 'delivered',
        'payment_method' => 'pix',
        'order_type' => 'delivery',
        'fee' => 0.3,
        'net_value' => 29.7,
    ]);

    $this->get(route('superadmin.companies.show', $company))
        ->assertSee('R$ 20,00')
        ->assertDontSee('R$ 50,00');
});

test('taxa da plataforma soma a margem PIX retida em pagamentos antigos', function () {
    $company = Company::create([
        'name' => 'Empresa PIX',
        'slug' => 'empresa-pix-'.uniqid(),
        'order_prefix' => 'PIX',
        'active' => true,
        'plan' => 'essencial',
        'status' => 'ACTIVE',
    ]);

    $customer = Customer::create([
        'company_id' => $company->id,
        'name' => 'Cliente Teste',
        'phone' => '11999999999',
    ]);

    $branch = Branch::create([
        'company_id' => $company->id,
        'name' => 'Filial Teste',
        'active' => true,
    ]);

    $order = Order::create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'subtotal' => 100,
        'delivery_fee' => 0,
        'total' => 100,
        'status' => 'delivered',
        'payment_method' => 'pix',
        'order_type' => 'delivery',
        'fee' => 1,
        'net_value' => 99,
    ]);

    Payment::create([
        'order_id' => $order->id,
        'payment_gateway' => 'vindi',
        'amount' => 100,
        'status' => 'paid',
        'paid_at' => now(),
    ]);

    // Pagamento atual: sem margem, não soma nada.
    Payment::create([
        'order_id' => $order->id,
        'payment_gateway' => 'vindi',
        'amount' => 200,
        'platform_fee' => 0,
        'company_net_amount' => 198.30,
        'status' => 'paid',
        'paid_at' => now(),
    ]);

    $superAdmin = User::factory()->create(['is_super_admin' => true]);

    // Taxa do plano (R$1,00) + margem do PIX antigo (100 * 0,14% = R$0,14) = R$1,14.
    $this->actingAs($superAdmin)
        ->get(route('superadmin.companies.show', $company))
        ->assertOk()
        ->assertSee('R$ 1,14')
        ->assertSee('R$ 0,14');
});
