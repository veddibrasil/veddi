<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Hash;

$app = require __DIR__.'/../../Support/isolated-console.php';
app(PermissionSeeder::class)->run();
$company = Company::create([
    'name' => 'Loja do cardápio', 'slug' => 'loja-cardapio', 'order_prefix' => 'GUI',
    'active' => true, 'status' => 'ACTIVE', 'plan' => 'pro',
    'email' => 'loja@menu.test',
]);
app()->instance('current.company', $company);
Branch::create([
    'name' => 'Matriz', 'active' => true, 'address' => 'Rua A, 1', 'city' => 'Maringá',
    'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
]);
$admin = User::factory()->create([
    'name' => 'Dona da loja', 'email' => 'admin@menu.test',
    'password' => Hash::make('secret1234'), 'email_verified_at' => now(),
]);
$admin->companies()->attach($company->id, ['role' => 'company_admin']);
