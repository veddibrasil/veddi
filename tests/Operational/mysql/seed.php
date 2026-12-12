<?php

require __DIR__.'/../../Browser/pdv/seed.php';

$customer = \App\Models\Customer::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'name' => 'Cliente de concorrência', 'phone' => '11999999999',
]);
$orders = [];
for ($index = 0; $index < 5; $index++) {
    $order = \App\Models\Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
        'subtotal' => 8, 'total' => 8, 'fee' => 0, 'net_value' => 8,
        'status' => 'pending', 'payment_method' => 'split', 'order_type' => 'pdv',
        'is_open_tab' => true, 'table_label' => 'Teste isolado',
    ]);
    $order->items()->create([
        'product_id' => $product->id, 'product_name' => $product->name,
        'quantity' => 1, 'unit_price' => 8, 'subtotal' => 8,
    ]);
    $orders[] = $order->id;
}
\Illuminate\Support\Facades\DB::table('branch_product')->update(['quantity' => 1]);
$secondUser = \App\Models\User::factory()->create(['name' => 'Segundo caixa']);
$secondSession = \App\Models\PdvCashSession::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => $secondUser->id, 'opening_amount' => 0,
]);
file_put_contents(getenv('SC').'/fixtures.json', json_encode([
    'company' => $company->id, 'orders' => $orders,
    'users' => [$user->id, $secondUser->id],
    'sessions' => [\App\Models\PdvCashSession::withoutGlobalScopes()->where('user_id', $user->id)->value('id'), $secondSession->id],
    'terminal' => \App\Models\PaymentTerminal::withoutGlobalScopes()->value('id'),
], JSON_THROW_ON_ERROR));
