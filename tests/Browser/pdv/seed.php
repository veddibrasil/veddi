<?php

use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\CardTerminalCustomer;
use App\Models\Company;
use App\Models\PaymentTerminal;
use App\Models\PdvCashSession;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$company = Company::create([
    'name' => 'PDV isolado', 'slug' => 'pdv-isolado', 'order_prefix' => 'E2E',
    'active' => true, 'status' => 'ACTIVE', 'plan' => 'pro', 'pdv_module_enabled' => true,
    'waiter_module_enabled' => true, 'owner_cpf_cnpj' => '12345678000199',
]);
app()->instance('current.company', $company);
$branch = Branch::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'name' => 'Balcão', 'address' => 'Rua Teste, 1',
    'city' => 'SP', 'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
]);
foreach (['pdv', 'waiter'] as $module) {
    BranchModule::withoutGlobalScopes()->firstOrCreate([
        'branch_id' => $branch->id, 'module' => $module,
    ], [
        'company_id' => $company->id, 'branch_id' => $branch->id, 'module' => $module,
        'enabled_at' => now(), 'billing_starts_at' => now()->addYear(),
    ]);
}
$category = ProductCategory::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'name' => 'Salgados', 'active' => true, 'sort_order' => 1,
]);
$product = Product::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Coxinha',
    'price' => 8, 'active' => true, 'sort_order' => 1,
]);
DB::table('branch_product')->insert([
    'branch_id' => $branch->id, 'product_id' => $product->id, 'available' => true,
    'track_stock' => true, 'quantity' => 1000,
]);
$user = User::factory()->create([
    'name' => 'Caixa E2E', 'email' => 'caixa-browser@example.test',
    'password' => bcrypt('browser-test-123'), 'is_super_admin' => true,
]);
$user->companies()->attach($company->id, ['role' => 'company_admin']);
PdvCashSession::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $user->id, 'opening_amount' => 0,
]);
RestaurantTable::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'branch_id' => $branch->id, 'number' => 5, 'active' => true,
]);
$customer = CardTerminalCustomer::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'provider' => 'connecttef', 'document' => '12345678000199',
    'request_identifier' => 'isolated-test', 'active' => true,
]);
PaymentTerminal::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'card_terminal_customer_id' => $customer->id,
    'name' => 'Simulador', 'mode' => 'connecttef', 'status' => 'active',
    'external_terminal_id' => 'SP-1', 'identification_reference' => (string) Str::uuid(),
]);
