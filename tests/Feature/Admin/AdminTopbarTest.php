<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function topbarXpath(string $html): DOMXPath
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$html);

    return new DOMXPath($document);
}

function topbarAdmin(): User
{
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Topo '.uniqid(),
        'slug' => 'topo-'.uniqid(),
        'order_prefix' => 'TOP',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'pro',
        'pdv_module_enabled' => true,
    ]);
    app()->instance('current.company', $company);
    Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Centro',
        'address' => 'Rua A, 1',
        'city' => 'Maringá',
        'state' => 'PR',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return $admin;
}

test('busca, tema, sino e conta ficam na barra do topo, fora da sidebar', function () {
    $xpath = topbarXpath($this->actingAs(topbarAdmin())->get(route('admin.orders.index'))->assertOk()->getContent());

    $topbar = '//*[@data-veddi-topbar]';
    expect($xpath->query($topbar)->length)->toBe(1);
    expect($xpath->query($topbar.'//button[@aria-keyshortcuts="Control+K Meta+K" and .//span[normalize-space(.)="Buscar telas, pedidos e produtos"]]')->length)->toBe(1);
    expect($xpath->query($topbar.'//button[@aria-label="Aparência do painel"]')->length)->toBe(1);
    expect($xpath->query($topbar.'//button[@aria-label="Notificações"]')->length)->toBe(1);
    expect($xpath->query($topbar.'//*[@data-test="logout-button"]')->length)->toBe(1);

    // Um sino só na página (antes havia um na sidebar e outro no cabeçalho do celular).
    expect($xpath->query('//button[@aria-label="Notificações"]')->length)->toBe(1);
    expect($xpath->query('//*[@data-flux-sidebar]//*[@data-test="logout-button"]')->length)->toBe(0);
    expect($xpath->query('//*[@data-flux-sidebar]//*[@data-flux-radio-group]')->length)->toBe(0);
});

test('grupos de gestão nascem fechados e o da tela atual nasce aberto', function () {
    $admin = topbarAdmin();
    $topGroup = fn (string $route) => '//ui-disclosure[@data-flux-sidebar-group][not(@data-sidebar-branch)][not(@data-sidebar-submenu)][.//a[@href="'.route($route).'"]]';

    $xpath = topbarXpath($this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->getContent());
    expect($xpath->query($topGroup('admin.orders.index').'[@open]')->length)->toBe(1);
    expect($xpath->query($topGroup('admin.categories.index').'[@open]')->length)->toBe(0);
    expect($xpath->query($topGroup('admin.users.index').'[@open]')->length)->toBe(0);
    // Dashboard fica solto no topo, sem grupo.
    expect($xpath->query('//*[@data-flux-sidebar]//a[@href="'.route('admin.dashboard').'"]/ancestor::*[@data-flux-sidebar-group]')->length)->toBe(0);

    $xpath = topbarXpath($this->actingAs($admin)->get(route('admin.categories.index'))->assertOk()->getContent());
    expect($xpath->query($topGroup('admin.categories.index').'[@open]')->length)->toBe(1);
});
