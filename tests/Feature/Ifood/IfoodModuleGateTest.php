<?php

use App\Livewire\Admin\Integrations\Index as IntegrationsIndex;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function ifoodGateTestCompany(array $attributes = []): Company
{
    $company = Company::create(array_merge([
        'name' => 'Empresa Gate iFood',
        'slug' => 'empresa-gate-ifood-'.uniqid(),
        'order_prefix' => 'GTI',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'essencial',
    ], $attributes));

    Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Principal',
        'address' => 'Rua A',
        'city' => 'São Paulo',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    return $company;
}

function ifoodGateTestAdmin(Company $company): User
{
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return $admin;
}

test('empresa sem nenhum módulo acessa integrações', function () {
    $company = ifoodGateTestCompany();
    app()->instance('current.company', $company);
    $admin = ifoodGateTestAdmin($company);

    Livewire::actingAs($admin)
        ->test(IntegrationsIndex::class)
        ->assertOk();
});
