<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;

function matrixWorld(): array
{
    config(['kds.enabled' => true, 'reviews.enabled' => true, 'delivery.enabled' => true, 'stock.enabled' => true, 'stock.company_ids' => [], 'finance.enabled' => true, 'finance.company_ids' => [], 'crm.enabled' => true, 'crm.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Matriz '.uniqid(), 'slug' => 'matriz-'.uniqid(), 'order_prefix' => 'MTZ',
        'active' => true, 'plan' => 'pro', 'pdv_module_enabled' => true,
        'waiter_module_enabled' => true, 'fiscal_notes_enabled' => true, 'stock_module_enabled' => true, 'finance_module_enabled' => true,
    ]);
    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Filial', 'address' => 'Rua A', 'city' => 'SP',
        'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);
    \App\Models\BranchModule::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'module' => 'delivery', 'complimentary' => true, 'enabled_at' => now()]);
    $category = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cat', 'active' => true, 'sort_order' => 1]);
    $product = Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'P', 'price' => 5, 'active' => true, 'sort_order' => 1]);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'C', 'phone' => '41999990000']);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'branch_id' => $branch->id,
        'subtotal' => 5, 'delivery_fee' => 0, 'discount' => 0, 'total' => 5, 'fee' => 0, 'net_value' => 5,
        'status' => 'pending', 'notes' => '', 'payment_method' => 'pix', 'order_type' => 'pdv',
    ]);

    return compact('company', 'branch', 'product', 'order', 'customer');
}

function matrixUser(Company $company, Branch $branch, string $slug): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $slug, 'branch_id' => $slug === 'company_admin' ? null : $branch->id]);
    // Como em produção: tela de usuários copia as permissões do tipo para o usuário.
    UserPermissionService::assignRolePermissions($user, $company, $slug);

    return $user;
}
