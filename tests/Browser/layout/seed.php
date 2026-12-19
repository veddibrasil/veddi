<?php

use App\Models\Company;
use App\Models\User;
use App\Services\Company\UserPermissionService as Perms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$now = now();

// Sem o seeder faltam permissões (relatório, fiscal) e as telas respondem 403.
app(\Database\Seeders\PermissionSeeder::class)->run();
$ins = function (string $table, array $data) use ($now) {
    $cols = \Illuminate\Support\Facades\Schema::getColumnListing($table);
    if (in_array('created_at', $cols)) {
        $data += ['created_at' => $now, 'updated_at' => $now];
    }

    return DB::table($table)->insertGetId($data);
};

$mkCompany = fn (array $a) => Company::create(array_merge([
    'active' => true, 'status' => 'ACTIVE', 'plan' => 'essencial', 'primary_color' => '#b3261e',
    'primary_color_dark' => '#2b1b17', 'secondary_color' => '#f2a900', 'accent_color' => '#e8d9c9',
], $a));

$full = $mkCompany(['name' => 'Veddi Burger', 'slug' => 'veddi-burger', 'order_prefix' => 'VB', 'email' => 'loja@teste.com', 'tagline' => 'Hambúrguer artesanal']);
$full->forceFill(['pdv_module_enabled' => true, 'waiter_module_enabled' => true, 'kiosk_module_enabled' => true, 'stock_module_enabled' => true, 'fiscal_notes_enabled' => true, 'pdv_manual_discount_enabled' => true])->save();
$empty = $mkCompany(['name' => 'Loja Nova', 'slug' => 'loja-nova', 'order_prefix' => 'LN', 'email' => 'nova@teste.com']);
$empty->forceFill(['pdv_module_enabled' => true, 'stock_module_enabled' => true, 'fiscal_notes_enabled' => true, 'kiosk_module_enabled' => true])->save();

$mkUser = function (string $email, string $name, ?Company $c, ?string $role = null, array $extra = []) {
    $u = User::factory()->create(['email' => $email, 'name' => $name, 'password' => Hash::make('secret1234'), 'email_verified_at' => now()]);
    $u->forceFill($extra)->save();
    if ($c) {
        $u->companies()->attach($c->id, ['role' => $role]);
        app()->instance('current.company', $c);
        Perms::assignRolePermissions($u, $c, $role);
    }

    return $u;
};

$mkUser('super@teste.com', 'Super Admin', null, null, ['is_super_admin' => true]);
$admin = $mkUser('admin@teste.com', 'Ana Administradora', $full, 'company_admin');
$mkUser('vazio@teste.com', 'Vitor Loja Nova', $empty, 'company_admin');
$others = [];
foreach (['branch_manager' => 'gerente', 'caixa' => 'caixa', 'cozinha' => 'cozinha', 'bar' => 'bar', 'entrega' => 'entrega', 'garcom' => 'garcom'] as $role => $slug) {
    $others[$role] = $mkUser("$slug@teste.com", ucfirst($slug).' Teste', $full, $role);
}
Perms::grantPdvPermissions($full);
Perms::grantPdvPermissions($empty);

app()->instance('current.company', $full);

$branches = [];
foreach (['Matriz Centro', 'Filial Shopping Norte Piso Superior Praça de Alimentação'] as $i => $n) {
    $addr = $ins('addresses', ['line1' => 'Avenida Brasil', 'number' => (string) (100 + $i), 'neighborhood' => 'Centro', 'city' => 'Maringá', 'state' => 'PR', 'cep' => '87013-000']);
    $branches[] = $ins('branches', ['company_id' => $full->id, 'name' => $n, 'phone' => '(44) 94000-1234', 'active' => 1, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59', 'address_id' => $addr, 'offers_delivery' => 1, 'order_prefix' => $i ? 'SN' : 'MC']);
}
DB::table('company_user')->where('company_id', $full->id)->whereIn('user_id', collect($others)->pluck('id'))->update(\Illuminate\Support\Facades\Schema::hasColumn('company_user', 'branch_id') ? ['branch_id' => $branches[0]] : []);

$cats = [];
foreach (['Lanches', 'Bebidas', 'Sobremesas'] as $i => $n) {
    $cats[] = $ins('product_categories', ['company_id' => $full->id, 'name' => $n, 'active' => 1, 'sort_order' => $i]);
}
$products = [];
foreach ([['X-Burger Artesanal', 25.9, 0], ['X-Bacon', 29.9, 0], ['Super Combo Família com Quatro Hambúrgueres Duplos, Batata Grande e Refrigerante 2 Litros', 149.9, 0], ['Refrigerante lata', 7, 1], ['Suco natural', 9.5, 1], ['Brownie', 12, 2], ['Pudim', 11, 2]] as $i => [$n, $p, $c]) {
    $id = $ins('products', ['company_id' => $full->id, 'product_category_id' => $cats[$c], 'name' => $n, 'description' => 'Descrição do produto de teste.', 'price' => $p, 'active' => 1, 'sort_order' => $i, 'available_in_totem' => 1]);
    foreach ($branches as $b) {
        DB::table('branch_product')->insert(['branch_id' => $b, 'product_id' => $id, 'available' => 1]);
    }
    $products[] = [$id, $n, $p];
}

$customers = [];
foreach (['Maria Souza', 'João Carlos de Albuquerque Pereira da Silva Neto', 'Pedro Lima'] as $i => $n) {
    $customers[] = $ins('customers', ['company_id' => $full->id, 'name' => $n, 'phone' => '4499999000'.$i]);
}

$statuses = ['awaiting_payment', 'pending', 'paid', 'scheduled', 'preparing', 'ready', 'out_for_delivery', 'delivered', 'cancelled', 'delivered', 'delivered', 'delivered'];
$orderIds = [];
foreach ($statuses as $i => $s) {
    [$pid, $pn, $pp] = $products[$i % count($products)];
    $o = $ins('orders', ['company_id' => $full->id, 'order_number' => 'MC'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'customer_id' => $customers[$i % 3], 'branch_id' => $branches[$i % 2], 'subtotal' => $pp * 2, 'total' => $pp * 2 + 5, 'delivery_fee' => 5, 'status' => $s, 'payment_method' => ['pix', 'credit_card', 'cash'][$i % 3], 'order_type' => $i % 2 ? 'pickup' : 'delivery', 'channel' => ['chat', 'chat', 'ifood', 'totem'][$i % 4], 'notes' => $i === 4 ? 'Sem cebola, por favor, e mandar sachês extras de maionese caseira.' : null, 'created_at' => $now->copy()->subHours($i), 'updated_at' => $now]);
    $ins('order_items', ['order_id' => $o, 'product_id' => $pid, 'product_name' => $pn, 'unit_price' => $pp, 'quantity' => 2, 'subtotal' => $pp * 2]);
    $ins('payments', ['order_id' => $o, 'amount' => $pp * 2 + 5, 'status' => in_array($s, ['awaiting_payment', 'pending']) ? 'pending' : 'paid', 'payment_gateway' => 'vindi', 'paid_at' => $now]);
    $orderIds[] = $o;
}

foreach ([['BEMVINDO10', 'percentage', 10, 1], ['FRETE5', 'fixed', 5, 1], ['NATAL-ESPECIAL-2026', 'percentage', 25, 0]] as [$code, $type, $v, $active]) {
    $ins('coupons', ['company_id' => $full->id, 'code' => $code, 'name' => 'Cupom '.$code, 'type' => $type, 'discount_value' => $v, 'scope' => 'order', 'active' => $active]);
}

$supplier = $ins('suppliers', ['company_id' => $full->id, 'name' => 'Distribuidora de Alimentos Paraná Ltda', 'document' => '12345678000199', 'phone' => '4433334444']);
foreach ([['Pão brioche', 'un'], ['Carne bovina moída', 'kg'], ['Queijo cheddar fatiado', 'kg'], ['Óleo de soja', 'l']] as $i => [$n, $u]) {
    $item = $ins('stock_items', ['company_id' => $full->id, 'name' => $n, 'unit' => $u, 'default_supplier_id' => $supplier, 'active' => 1]);
    $ins('branch_stock_item', array_intersect_key(['branch_id' => $branches[0], 'stock_item_id' => $item, 'company_id' => $full->id, 'quantity' => $i ? 12 : 0, 'min_quantity' => 5], array_flip(\Illuminate\Support\Facades\Schema::getColumnListing('branch_stock_item'))));
    $ins('stock_item_movements', ['company_id' => $full->id, 'branch_id' => $branches[0], 'stock_item_id' => $item, 'type' => 'adjustment', 'quantity' => 12, 'quantity_after' => 12, 'user_id' => $admin->id]);
}
$ins('stock_entries', ['company_id' => $full->id, 'branch_id' => $branches[0], 'supplier_id' => $supplier, 'reference_number' => 'NF 1234', 'entry_date' => $now->toDateString(), 'total' => 540.5, 'status' => 'draft', 'source' => 'manual']);
foreach (range(1, 6) as $n) {
    $ins('restaurant_tables', ['company_id' => $full->id, 'branch_id' => $branches[0], 'number' => (string) $n, 'active' => 1]);
}
// Pedido pela mesa: token fixo para a auditoria abrir /m/{token}.
if (\Illuminate\Support\Facades\Schema::hasColumn('restaurant_tables', 'qr_token')) {
    DB::table('restaurant_tables')->where('branch_id', $branches[0])->where('number', '1')->update(['qr_token' => str_repeat('a1B2', 10)]);
    DB::table('branches')->where('id', $branches[0])->update(['table_qr_enabled' => 1]);
}
// Módulos por filial (branch_modules) e pagos novos (Financeiro, Entregas): sem isso PDV, Mesas,
// Entregas e Financeiro respondem 403 e as telas novas nunca entram na auditoria visual.
DB::table('companies')->where('id', $full->id)->update(['finance_module_enabled' => 1, 'delivery_module_enabled' => 1]);
foreach ($branches as $b) {
    foreach (['pdv', 'waiter', 'fiscal', 'kiosk', 'stock', 'finance', 'delivery'] as $module) {
        $ins('branch_modules', ['company_id' => $full->id, 'branch_id' => $b, 'module' => $module, 'complimentary' => 0, 'enabled_at' => $now]);
    }
}
$ins('fiscal_notes', ['company_id' => $full->id, 'order_id' => $orderIds[7], 'branch_id' => $branches[1], 'status' => 'authorized', 'model' => '65', 'number' => '101', 'series' => '1']);
$ins('fiscal_notes', ['company_id' => $full->id, 'order_id' => $orderIds[9], 'branch_id' => $branches[1], 'status' => 'error', 'model' => '65']);
$ins('company_wallet_entries', ['company_id' => $full->id, 'order_id' => $orderIds[7], 'type' => 'credit', 'amount' => 51.8, 'description' => 'Pedido MC0008']);
$ins('kiosks', ['company_id' => $full->id, 'branch_id' => $branches[0], 'name' => 'Totem balcão', 'payment_methods' => json_encode(['counter', 'pix'])]);

echo 'seed ok orders='.implode(',', array_slice($orderIds, 0, 3))."\n";
