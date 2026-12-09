<?php

use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\Company;
use App\Models\Kiosk;
use App\Models\PaymentTerminal;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\User;
use App\Services\Kiosk\KioskPairingService;

$company = Company::create(['name' => 'Veddi Burger', 'slug' => 'veddi-burger', 'order_prefix' => 'VB', 'active' => true, 'status' => 'ACTIVE', 'plan' => 'essencial', 'kiosk_module_enabled' => true, 'pdv_module_enabled' => true, 'email' => 'loja@teste.com', 'tagline' => 'Hambúrguer artesanal', 'primary_color' => '#b3261e', 'primary_color_dark' => '#2b1b17', 'secondary_color' => '#f2a900', 'accent_color' => '#e8d9c9']);
app()->instance('current.company', $company);
$branch = Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua A, 1', 'number' => '1', 'neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP', 'cep' => '01310-100', 'phone' => '(11) 94000-1234', 'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59', 'payment_methods' => ['chat' => ['pickup' => ['pix_online', 'cash']]]]);
$cats = [];
foreach (['Lanches', 'Bebidas', 'Sobremesas'] as $i => $n) {
    $cats[$n] = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => $n, 'active' => true, 'sort_order' => $i]);
}
$mk = function ($cat, $name, $price, $extra = []) use ($company, $branch, $cats) {
    $p = Product::withoutGlobalScopes()->create(array_merge(['company_id' => $company->id, 'product_category_id' => $cats[$cat]->id, 'name' => $name, 'price' => $price, 'active' => true, 'available_in_totem' => true, 'sort_order' => 1], $extra));
    DB::table('branch_product')->insert(['branch_id' => $branch->id, 'product_id' => $p->id, 'available' => 1]);

    return $p;
};
$burger = $mk('Lanches', 'X-Burger Artesanal', 25.9);
foreach ([['X-Bacon', 29.9], ['Veggie Burger', 27.9], ['Cheese Salada', 22.5], ['Duplo Smash', 34.9]] as [$n,$p]) {
    $mk('Lanches', $n, $p);
}
$g = ProductOptionGroup::create(['company_id' => $company->id, 'name' => 'Ponto da carne', 'total_qty' => 1, 'min_qty' => 1, 'fixed' => false]);
$burger->optionGroups()->attach($g->id, ['sort_order' => 0]);
foreach (['Mal passado', 'Ao ponto', 'Bem passado'] as $n) {
    ProductOption::create(['product_option_group_id' => $g->id, 'name' => $n, 'additional_price' => 0, 'active' => true]);
}
$g2 = ProductOptionGroup::create(['company_id' => $company->id, 'name' => 'Adicionais', 'total_qty' => 3, 'min_qty' => 0, 'fixed' => false]);
$burger->optionGroups()->attach($g2->id, ['sort_order' => 1]);
foreach (['Bacon' => 5, 'Ovo' => 3, 'Cheddar' => 4] as $n => $a) {
    ProductOption::create(['product_option_group_id' => $g2->id, 'name' => $n, 'additional_price' => $a, 'active' => true]);
}
$mk('Bebidas', 'Refrigerante lata', 7, ['suggest_in_totem' => true]);
$mk('Bebidas', 'Suco natural', 9.5);
$mk('Sobremesas', 'Brownie', 12, ['suggest_in_totem' => true]);
$cust = CardTerminalCustomer::withoutGlobalScopes()->create(['company_id' => $company->id, 'provider' => 'connecttef', 'document' => '12345678000199', 'request_identifier' => 'veddi-1', 'active' => true]);
$term = PaymentTerminal::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'card_terminal_customer_id' => $cust->id, 'name' => 'POS totem', 'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'SP-E2E']);
$kiosk = Kiosk::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Totem balcão', 'payment_terminal_id' => $term->id, 'payment_methods' => ['card', 'pix', 'counter'], 'payment_wait_seconds' => 60, 'pix_wait_seconds' => 60, 'lock_screen' => false, 'show_coupon' => true]);
// Cupons do coupon.js: sem limite por cliente, com limite (pede telefone) e preso ao Pix.
foreach ([['BEMVINDO10', 'percentage', 10, null, null], ['TELEFONE5', 'fixed', 5, 1, null], ['SOPIX', 'percentage', 20, null, 'PIX']] as [$code, $type, $value, $perCustomer, $method]) {
    \App\Models\Coupon::withoutGlobalScopes()->create(['company_id' => $company->id, 'code' => $code, 'name' => $code, 'type' => $type, 'discount_value' => $value, 'scope' => 'order', 'max_uses_per_customer' => $perCustomer, 'payment_method' => $method, 'active' => true]);
}
$kiosk->forceFill(['admin_pin_hash' => Hash::make('123456')])->save();
$admin = User::factory()->create(['email' => 'admin@teste.com', 'password' => Hash::make('secret1234'), 'email_verified_at' => now()]);
$admin->companies()->attach($company->id, ['role' => 'company_admin']);
\App\Services\Company\UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');
\App\Services\Company\UserPermissionService::grantPdvPermissions($company); // o módulo PDV liga com pdv.operate para o admin
DB::table('pdv_cash_sessions')->insert(['company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $admin->id, 'opening_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
file_put_contents(getenv('SC').'/code.txt', app(KioskPairingService::class)->issueCode($kiosk));
echo "seed ok\n";
