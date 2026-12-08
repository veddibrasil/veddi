<?php

use App\Livewire\SuperAdmin\Companies\Form;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('erros do cadastro de empresa usam o nome do campo na tela', function () {
    $this->actingAs(User::factory()->create(['is_super_admin' => true]));

    Livewire::test(Form::class)
        ->call('save')
        ->assertSee('nome da empresa')
        ->assertSee('endereço da loja (slug)')
        ->assertDontSee('O campo name');
});
