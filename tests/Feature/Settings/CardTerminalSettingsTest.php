<?php

use App\Livewire\Admin\Settings\CardTerminalSettings;
use App\Models\CardTerminalCustomer;
use App\Models\Company;
use App\Models\PaymentTerminal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function settingsTerminalCompany(array $attributes = []): Company
{
    $company = Company::create(array_merge([
        'name' => 'Empresa Vínculo', 'slug' => 'vinc-'.uniqid(), 'order_prefix' => 'VNC', 'active' => true,
        'status' => 'ACTIVE', 'plan' => 'essencial', 'owner_cpf_cnpj' => '12345678000199',
        'pdv_module_enabled' => true, 'card_terminal_module_enabled' => true, 'card_terminal_licenses' => 1,
    ], $attributes))->fresh();

    CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'provider' => 'connecttef', 'document' => '12345678000199',
        'request_identifier' => "veddi-company-{$company->id}", 'active' => true,
    ]);

    return $company;
}

function settingsTerminalAdmin(Company $company, string $role = 'company_admin'): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role]);

    return $user;
}

test('admin gera o QR de vínculo e a tela sai do estado de espera quando a maquininha é confirmada', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR-PAYLOAD', 'referencia' => 'x', 'expiresAt' => 1], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $admin = settingsTerminalAdmin($company);

    $component = Livewire::actingAs($admin)
        ->test(CardTerminalSettings::class)
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertHasNoErrors()
        ->assertSet('qrCode', 'QR-PAYLOAD');

    $terminal = PaymentTerminal::withoutGlobalScopes()->firstOrFail();
    expect($terminal->status)->toBe('pending_identification');

    // ConnectTEF confirma o vínculo (smartpos.identificado já processado).
    $terminal->update(['status' => 'active', 'external_terminal_id' => 'SP-5']);

    $component->call('checkLinking')
        ->assertSet('qrCode', null)
        ->assertSee('vinculada ao PDV');
});

test('nome obrigatório para abrir o vínculo', function () {
    Http::fake();
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class)
        ->set('name', '')
        ->call('startLinking')
        ->assertHasErrors(['name']);

    Http::assertNothingSent();
});

test('vínculo além das licenças mostra erro e não pede QR', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR', 'referencia' => 'x', 'expiresAt' => 1], 201)]);
    $company = settingsTerminalCompany(['card_terminal_licenses' => 1]);
    app()->instance('current.company', $company);
    $admin = settingsTerminalAdmin($company);

    Livewire::actingAs($admin)->test(CardTerminalSettings::class)->set('name', 'Caixa 1')->call('startLinking');

    Livewire::actingAs($admin)
        ->test(CardTerminalSettings::class)
        ->set('name', 'Caixa 2')
        ->call('startLinking')
        ->assertHasErrors(['name']);

    expect(PaymentTerminal::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(1);
});

test('inativar maquininha libera a licença', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $customerId = CardTerminalCustomer::withoutGlobalScopes()->where('company_id', $company->id)->value('id');
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'card_terminal_customer_id' => $customerId, 'name' => 'Caixa 1',
        'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'SP-1',
        'identification_reference' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class)
        ->call('deactivate', $terminal->id);

    expect($terminal->refresh()->status)->toBe('inactive');
});

test('papel que não é admin não abre nem inativa maquininha', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR', 'referencia' => 'x', 'expiresAt' => 1], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $manager = settingsTerminalAdmin($company, 'branch_manager');

    Livewire::actingAs($manager)
        ->test(CardTerminalSettings::class)
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertStatus(403);

    expect(PaymentTerminal::withoutGlobalScopes()->count())->toBe(0);
});
