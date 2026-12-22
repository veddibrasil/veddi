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

if ($action === 'invite-url') {
    // O e-mail sai pelo mailer "array": o link é o mesmo que o service monta para o e-mail.
    $user = \App\Models\User::where('email', $argv[2])->firstOrFail();
    echo app(\App\Services\Finance\Accountant\AccountantAccessService::class)->invitationUrl($user)."\n";
}

if ($action === 'user-state') {
    $user = \App\Models\User::withTrashed()->where('email', $argv[2])->first();
    echo json_encode(['exists' => (bool) $user, 'trashed' => (bool) $user?->trashed(), 'role' => $user && ! $user->trashed() ? $user->roleForCompany($company) : null]);
}

if ($action === 'tax-provision') {
    // Venda de R$ 50 mil no mês passado e DAS provisionado como conta a pagar (Simples, 1ª faixa = 4%).
    $month = now()->subMonthNoOverflow()->startOfMonth();
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'order_number' => 'LF'.random_int(1000, 9999),
        'subtotal' => 50000, 'total' => 50000, 'delivery_fee' => 0, 'discount' => 0, 'fee' => 0, 'net_value' => 0,
        'status' => 'delivered', 'payment_method' => 'cash', 'order_type' => 'pickup', 'channel' => 'chat',
    ]);
    \Illuminate\Support\Facades\DB::table('orders')->where('id', $order->id)->update(['created_at' => $month->copy()->addDays(9)->setTime(12, 0)]);
    $company->forceFill(['finance_settings' => array_replace_recursive($company->finance_settings ?? [], ['tax' => ['provision' => true]])])->save();
    $tax = app(\App\Services\Finance\Tax\TaxEstimationService::class);
    $estimate = $tax->estimate($company, $tax->ensureProfiles($company)->first(), $month, true);
    echo json_encode(['entry' => $estimate->entry_id, 'estimated' => (int) round((float) $estimate->estimated_amount * 100), 'due' => \App\Models\FinanceEntry::withoutGlobalScopes()->find($estimate->entry_id)?->due_date?->toDateString()]);
}

if ($action === 'tax-state') {
    $estimate = \App\Models\TaxEstimate::withoutGlobalScopes()->where('company_id', $company->id)->whereNotNull('entry_id')->latest('id')->firstOrFail();
    $entry = \App\Models\FinanceEntry::withoutGlobalScopes()->find($estimate->entry_id);
    echo json_encode(['estimated' => (int) round((float) $estimate->estimated_amount * 100), 'paid' => (int) round((float) $estimate->paid_amount * 100), 'entry_status' => $entry->status, 'entry_amount' => (int) round((float) $entry->amount * 100)]);
}

if ($action === 'fiscal-note') {
    // NFC-e autorizada de produção no mês passado, com o XML arquivado como a emissão deixaria.
    $company->forceFill(['fiscal_notes_enabled' => true])->save();
    $issued = now()->subMonthNoOverflow()->startOfMonth()->addDays(14)->setTime(10, 0)->format('Y-m-d\TH:i:sP');
    $key = '41261011222333000181650010000000021336013563';
    $note = \App\Models\FiscalNote::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'model' => '65', 'status' => 'authorized', 'environment' => 'producao',
        'issuer_cnpj' => '11222333000181', 'access_key' => $key, 'data' => ['request_payload' => ['data_emissao' => $issued, 'items' => [['valor_bruto' => 100.0]]]],
    ]);
    \Illuminate\Support\Facades\DB::table('fiscal_notes')->where('id', $note->id)->update(['created_at' => \Illuminate\Support\Carbon::parse($issued)->setTimezone(config('app.timezone'))]);
    \Illuminate\Support\Facades\Storage::disk('local')->put("fiscal/{$company->id}/{$note->id}/xml.xml",
        '<?xml version="1.0" encoding="UTF-8"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><NFe><infNFe Id="NFe'.$key.'"><ide><mod>65</mod><nNF>2</nNF><serie>1</serie><tpAmb>1</tpAmb><dhEmi>'.$issued.'</dhEmi></ide><emit><CNPJ>11222333000181</CNPJ></emit><total><ICMSTot><vNF>100.00</vNF></ICMSTot></total></infNFe></NFe><protNFe><infProt><chNFe>'.$key.'</chNFe><cStat>100</cStat></infProt></protNFe></nfeProc>');
    echo "note={$note->id}\n";
}

if ($action === 'package-files') {
    $package = \App\Models\FinanceAccountingPackage::withoutGlobalScopes()->where('company_id', $company->id)->latest('id')->firstOrFail();
    $files = [];
    if ($package->path && \Illuminate\Support\Facades\Storage::disk('local')->exists($package->path)) {
        $zip = new ZipArchive;
        $zip->open(\Illuminate\Support\Facades\Storage::disk('local')->path($package->path));
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[] = $zip->getNameIndex($i);
        }
        $zip->close();
    }
    echo json_encode(['status' => $package->status, 'files' => $files, 'warnings' => $package->warnings, 'exports' => \App\Models\FiscalExport::withoutGlobalScopes()->where('company_id', $company->id)->pluck('status')]);
}

if ($action === 'recurrences') {
    $due = \Illuminate\Support\Facades\DB::table('finance_entries')->where('company_id', $company->id)->get(['id', 'description', 'status', 'due_date', 'recurrence_id']);
    echo json_encode(['entries' => $due->count(), 'with_recurrence' => $due->whereNotNull('recurrence_id')->count()]);
}

if ($action === 'enable-finance') {
    // Atalho do E2E extra: o fluxo de contratação já é coberto por e2e.mjs.
    $company->forceFill(['finance_module_enabled' => true])->save();
    app(\App\Services\Finance\FinanceSetupService::class)->ensure($company->fresh());
    echo "enabled\n";
}

if ($action === 'ifood-order') {
    // Pedido iFood aceito: o observer cria o recebível agregado com a comissão prevista.
    $ref = $argv[2] ?? 'IF-1';
    $company->forceFill(['finance_settings' => array_replace_recursive($company->finance_settings ?? [], ['marketplaces' => ['ifood' => ['commission_pct' => 12, 'payout_weekday' => 3]]])])->save();
    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'subtotal' => 90.00, 'total' => 100.00, 'delivery_fee' => 10.00,
        'discount' => 0, 'fee' => 0, 'net_value' => 0, 'status' => 'preparing', 'payment_method' => 'ifood', 'order_type' => 'delivery',
        'channel' => 'ifood', 'external_order_id' => $ref, 'order_number' => 'IF'.random_int(100000, 999999),
    ]);
    echo "order={$order->id}\n";
}

if ($action === 'entries') {
    echo json_encode(\Illuminate\Support\Facades\DB::table('finance_entries')->where('company_id', $company->id)
        ->get(['description', 'status', 'amount', 'expected_fee', 'source_type'])->map(fn ($e) => (array) $e)->all());
}

if ($action === 'ux') {
    $other = $branch->replicate();
    $other->name = 'Unidade Norte';
    $other->cnpj = '11222333000262';
    $other->save();
    $manager = \App\Models\User::factory()->create(['email' => 'gerente@fin.test', 'password' => bcrypt('secret1234'), 'email_verified_at' => now()]);
    $manager->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $branch->id]);
    \App\Services\Company\UserPermissionService::assignRolePermissions($manager, $company, 'branch_manager');

    $bank = \App\Models\FinanceAccount::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'type' => 'bank', 'name' => 'Banco Matriz', 'active' => true]);
    $ledger = app(\App\Services\Finance\FinanceLedger::class);
    $entry = fn ($name, $id, $days) => $ledger->createEntry($company, [
        'direction' => 'out', 'description' => $name, 'amount' => 10000, 'branch_id' => $id,
        'competence_date' => today(), 'due_date' => today()->addDays($days),
    ]);
    $ledger->settle($entry('Parcial Matriz', $branch->id, 7), $bank, 2015, today());
    $entry('Privado Norte', $other->id, 0);
    $payment = $ledger->settle($entry('Luz conciliada', $branch->id, 0), $bank, 10000, today());
    $tx = \App\Models\BankTransaction::create([
        'company_id' => $company->id, 'account_id' => $bank->id, 'external_id' => 'ux',
        'posted_at' => today(), 'amount' => '-100.00', 'memo' => 'Luz', 'status' => 'unmatched',
    ]);
    app(\App\Services\Finance\Bank\BankReconciliationService::class)->applySettlement($tx, $payment->id);
    foreach (range(1, 30) as $index) {
        $entry('Fornecedor '.$index.' '.str_repeat('abastecimento ', 10), $branch->id, 8);
    }
    echo json_encode(['branch' => $branch->id, 'other' => $other->id]);
}
