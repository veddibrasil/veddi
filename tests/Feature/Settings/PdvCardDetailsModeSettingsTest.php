<?php

use App\Livewire\Admin\Settings\CompanySettings;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function pdvCardModeCompany(): Company
{
    return Company::create([
        'name' => 'Empresa Cartão',
        'slug' => 'empresa-cartao-'.uniqid(),
        'order_prefix' => 'CRT',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => \App\Enums\Plan::Essencial,
        'pdv_module_enabled' => true,
    ])->fresh();
}

test('dados do cartão no PDV começam no modo básico', function () {
    $company = pdvCardModeCompany();

    expect($company->pdv_card_details_mode)->toBe('basic');
});

test('empresa salva o modo completo de dados do cartão', function () {
    $company = pdvCardModeCompany();
    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(CompanySettings::class)
        ->set('pdvCardDetailsMode', 'full')
        ->call('save')
        ->assertHasNoErrors();

    expect($company->refresh()->pdv_card_details_mode)->toBe('full');
});

test('modo de dados do cartão fora da lista é recusado', function () {
    $company = pdvCardModeCompany();
    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    Livewire::actingAs($admin)
        ->test(CompanySettings::class)
        ->set('pdvCardDetailsMode', 'tudo')
        ->call('save')
        ->assertHasErrors(['pdvCardDetailsMode']);

    expect($company->refresh()->pdv_card_details_mode)->toBe('basic');
});
