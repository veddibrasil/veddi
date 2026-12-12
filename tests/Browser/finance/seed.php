<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\UserPermissionService as Perms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

app(\Database\Seeders\PermissionSeeder::class)->run();

$company = Company::create([
    'name' => 'Loja Financeiro', 'slug' => 'loja-financeiro', 'order_prefix' => 'LF', 'email' => 'loja@teste.com',
    'active' => true, 'status' => 'ACTIVE', 'plan' => 'essencial',
    'asaas_customer_id' => 'cus_fin', 'asaas_subscription_id' => 'sub_atual',
    'owner_cpf_cnpj' => '11222333000181',
]);
Subscription::create([
    'company_id' => $company->id, 'asaas_subscription_id' => 'sub_atual', 'plan' => 'essencial', 'status' => 'active',
    'amount' => 59.0, 'billing_cycle' => 'MONTHLY', 'next_due_date' => now()->addDays(20)->toDateString(),
]);
app()->instance('current.company', $company);

$addr = DB::table('addresses')->insertGetId(['line1' => 'Avenida Brasil', 'number' => '100', 'neighborhood' => 'Centro', 'city' => 'Maringá', 'state' => 'PR', 'cep' => '87013-000', 'created_at' => now(), 'updated_at' => now()]);
$branch = Branch::withoutGlobalScopes()->create([
    'company_id' => $company->id, 'name' => 'Matriz', 'cnpj' => '11222333000181', 'active' => true, 'address_id' => $addr,
    'phone' => '(44) 94000-1234', 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
]);

$admin = User::factory()->create(['email' => 'admin@fin.test', 'name' => 'Ana Admin', 'password' => Hash::make('secret1234'), 'email_verified_at' => now()]);
$admin->companies()->attach($company->id, ['role' => 'company_admin']);
Perms::assignRolePermissions($admin, $company, 'company_admin');

echo "seed ok company={$company->id} branch={$branch->id}\n";
