<?php

use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Deploy roda só `migrate`: o que o PermissionSeeder define tem que chegar pelas migrations.
it('entrega por migration todas as permissões dos papéis padrão do sistema', function () {
    $snapshot = fn () => Role::whereNull('company_id')
        ->with('permissions')
        ->get()
        // pdv.operate do administrador é concedida por usuário ao ativar o módulo PDV, não pelo papel.
        ->mapWithKeys(fn (Role $role) => [$role->slug => $role->permissions->pluck('name')
            ->reject(fn (string $name) => $role->slug === 'company_admin' && $name === 'pdv.operate')
            ->sort()->values()->all()])
        ->sortKeys()
        ->all();

    $migrated = $snapshot();

    $this->seed(PermissionSeeder::class);

    expect($migrated)->toEqual($snapshot());
});
