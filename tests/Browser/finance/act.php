<?php

// Ações de fixture rodadas a partir do script do navegador: php act.php <ação> [args]
$app = require __DIR__.'/../../Support/isolated-console.php';

use App\Models\Branch;
use App\Models\Company;
use App\Models\Order;
use App\Models\Payment;

$company = Company::withoutGlobalScopes()->first();
app()->instance('current.company', $company);
$branch = Branch::withoutGlobalScopes()->where('company_id', $company->id)->first();
$action = $argv[1] ?? '';

if ($action === 'paid-order') {
    // Pedido do chat pago por Pix Vindi: o financeiro deve gerar recebível sozinho.
    $total = (float) ($argv[2] ?? 100);
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'order_number' => 'LF'.random_int(1000, 9999),
        'subtotal' => $total, 'total' => $total, 'status' => 'paid', 'payment_method' => 'pix', 'order_type' => 'pickup', 'channel' => 'chat',
    ]);
    $payment = Payment::withoutGlobalScopes()->create([
        'order_id' => $order->id, 'amount' => $total, 'status' => 'pending', 'payment_gateway' => 'vindi', 'payment_method' => 'pix',
        'platform_fee' => 0.85, 'company_net_amount' => $total - 0.85,
    ]);
    $payment->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
    echo "order={$order->id} payment={$payment->id}\n";
}

if ($action === 'state') {
    $t = fn (string $table) => \Illuminate\Support\Facades\DB::table($table)->count();
    echo json_encode([
        'finance_module_enabled' => (bool) $company->fresh()->finance_module_enabled,
        'entries' => $t('finance_entries'), 'accounts' => $t('finance_accounts'), 'settlements' => $t('finance_settlements'),
        'postings' => \Illuminate\Support\Facades\Schema::hasTable('finance_payment_postings') ? $t('finance_payment_postings') : null,
    ]);
}

if ($action === 'accountant-user') {
    $u = \App\Models\User::factory()->create(['email' => 'contador@fin.test', 'name' => 'Caio Contador', 'password' => \Illuminate\Support\Facades\Hash::make('secret1234'), 'email_verified_at' => now()]);
    $u->companies()->attach($company->id, ['role' => 'contador', 'branch_id' => null]);
    \App\Services\Company\UserPermissionService::assignRolePermissions($u, $company, 'contador');
    echo "contador={$u->id}\n";
}

if ($action === 'artisan') {
    \Illuminate\Support\Facades\Artisan::call($argv[2], json_decode($argv[3] ?? '{}', true) ?: []);
    echo trim(\Illuminate\Support\Facades\Artisan::output())."\n";
}

if ($action === 'recurrences') {
    $due = \Illuminate\Support\Facades\DB::table('finance_entries')->where('company_id', $company->id)->get(['id', 'description', 'status', 'due_date', 'recurrence_id']);
    echo json_encode(['entries' => $due->count(), 'with_recurrence' => $due->whereNotNull('recurrence_id')->count()]);
}
