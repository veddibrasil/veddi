<?php

use App\Livewire\Admin\Branches\Pauses;
use App\Livewire\Admin\Branches\PrinterSettings;
use App\Livewire\Admin\Kiosks\CounterQueue;
use App\Livewire\Admin\Kiosks\Index as Kiosks;
use App\Livewire\Admin\Pdv\Report as PdvReport;
use App\Livewire\Admin\Products\Index as Products;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserPermission;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->company = Company::create([
        'name' => 'Vazia', 'slug' => 'loja-vazia', 'order_prefix' => 'VAZ', 'active' => true, 'status' => 'ACTIVE',
        'plan' => 'pro', 'pdv_module_enabled' => true, 'kiosk_module_enabled' => true,
    ]);
    $this->branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $this->company->id, 'name' => 'Centro', 'address' => 'Rua A, 1', 'city' => 'Maringá', 'state' => 'PR', 'active' => true,
    ]);
    $this->admin = User::factory()->create();
    $this->admin->companies()->attach($this->company->id, ['role' => 'company_admin']);
    app()->instance('current.company', $this->company);
    $this->actingAs($this->admin);
});

test('produtos sem cadastro oferecem o primeiro produto a quem pode criar', function () {
    Livewire::test(Products::class)
        ->assertSee('Nenhum produto cadastrado')
        ->assertSee('Cadastrar produto')
        ->assertSeeHtml(route('admin.products.create'));
});

test('produtos sem resultado no filtro oferecem limpar os filtros', function () {
    Livewire::test(Products::class)
        ->set('search', 'inexistente')
        ->assertSee('Nenhum produto encontrado')
        ->assertSee('Limpar filtros')
        // O guia "Como montar meu cardápio" mantém seu próprio botão; aqui vale só o convite do estado vazio.
        ->assertDontSee('O cardápio começa por aqui');
});

test('quem não pode criar produto não vê o botão', function () {
    $manager = User::factory()->create();
    $manager->companies()->attach($this->company->id, ['role' => 'branch_manager', 'branch_id' => $this->branch->id]);
    UserPermission::create([
        'user_id' => $manager->id, 'company_id' => $this->company->id,
        'permission_id' => Permission::where('name', 'products.create')->value('id'), 'granted' => false,
    ]);

    Livewire::actingAs($manager)->test(Products::class)
        ->assertDontSee('Cadastrar produto')
        ->assertSee('Peça ao administrador');
});

test('totens, fila do caixa, relatório PDV, pausas e impressoras dizem o próximo passo', function () {
    Livewire::test(Kiosks::class)->assertSee('Nenhum totem cadastrado')->assertSee('Cadastrar totem');
    Livewire::test(CounterQueue::class)->assertSee('a senha aparece aqui sozinha');
    Livewire::test(PdvReport::class)->assertSee('Nenhuma sessão no período')->assertSeeHtml(route('admin.pdv'));
    Livewire::test(Pauses::class, ['branch' => $this->branch])->assertSee('use "Nova pausa" acima');
    Livewire::test(PrinterSettings::class, ['branch' => $this->branch])->assertSee('cadastre a impressora no formulário abaixo');
});
