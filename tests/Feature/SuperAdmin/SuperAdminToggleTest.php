<?php

use App\Livewire\SuperAdmin\Users\Index as UsersIndex;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// V-17: o super admin não pode tirar o próprio acesso (trancaria a plataforma sem ninguém para devolver).
test('super admin não revoga o próprio privilégio', function () {
    $self = User::factory()->create(['is_super_admin' => true]);

    Livewire::actingAs($self)
        ->test(UsersIndex::class)
        ->call('confirmToggleSuperAdmin', $self->id)
        ->call('toggleSuperAdmin');

    expect($self->fresh()->is_super_admin)->toBeTrue();
});

test('super admin promove e revoga outro usuário', function () {
    $admin = User::factory()->create(['is_super_admin' => true]);
    $other = User::factory()->create(['is_super_admin' => false]);

    Livewire::actingAs($admin)
        ->test(UsersIndex::class)
        ->call('confirmToggleSuperAdmin', $other->id)
        ->call('toggleSuperAdmin');

    expect($other->fresh()->is_super_admin)->toBeTrue();
});

test('o id do usuário a alternar não pode ser trocado pelo cliente', function () {
    $admin = User::factory()->create(['is_super_admin' => true]);
    $other = User::factory()->create(['is_super_admin' => false]);

    Livewire::actingAs($admin)
        ->test(UsersIndex::class)
        ->set('togglingSuperAdminId', $other->id)
        ->assertStatus(500);
})->throws(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
