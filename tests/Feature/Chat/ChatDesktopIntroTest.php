<?php

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function introCompany(array $attributes = []): Company
{
    $company = Company::create(array_merge([
        'name' => 'Loja Intro',
        'slug' => 'loja-intro-'.uniqid(),
        'order_prefix' => 'INT',
        'active' => true,
        'status' => 'ACTIVE',
        'email' => 'loja@intro.test',
    ], $attributes));

    Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    return $company;
}

test('os diferenciais cadastrados pela empresa aparecem no início da conversa', function () {
    $company = introCompany(['chat_highlights' => [
        ['icon' => '🔥', 'title' => 'Forno a lenha', 'description' => 'Assado na hora'],
    ]]);

    $this->get('/'.$company->slug)->assertOk()
        ->assertSee('mc-intro', false)
        ->assertSee('Forno a lenha')
        ->assertSee('Assado na hora')
        ->assertDontSee('Salgados fresquinhos');
});

test('sem diferenciais próprios o chat mostra os padrões', function () {
    $company = introCompany();

    $this->get('/'.$company->slug)->assertOk()->assertSee('Salgados fresquinhos');
});
