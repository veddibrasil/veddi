<?php

use App\Livewire\Admin\Branches\Form;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function limitWorld(int $branches): User
{
    $company = Company::create([
        'name' => 'Limite '.uniqid(),
        'slug' => 'limite-'.uniqid(),
        'order_prefix' => 'LIM',
        'active' => true,
        'plan' => 'essencial',
    ]);
    app()->instance('current.company', $company);

    foreach (range(1, $branches) as $number) {
        Branch::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'name' => "Filial {$number}",
            'address' => 'Rua A, 1',
            'city' => 'Maringá',
            'state' => 'PR',
            'active' => true,
        ]);
    }

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return $admin;
}

test('administrador no limite do plano vê o motivo real e o caminho para os planos', function () {
    $admin = limitWorld(1);

    Livewire::actingAs($admin)->test(Form::class)
        ->assertSee('Limite de filiais do plano atual atingido')
        ->assertSeeHtml('href="'.route('admin.billing').'"')
        ->assertSee('o plano atual não permite mais filiais')
        ->assertDontSee('não tem permissão')
        ->assertDontSee('Somente leitura');
});

test('abaixo do limite não há aviso de plano nem de permissão', function () {
    config(['plans.essencial.max_branches' => 2]);
    $admin = limitWorld(1);

    Livewire::actingAs($admin)->test(Form::class)
        ->assertDontSee('Limite de filiais do plano atual atingido')
        ->assertDontSee('não tem permissão');
});
