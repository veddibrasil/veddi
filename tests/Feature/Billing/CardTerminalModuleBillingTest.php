<?php

use App\Livewire\Admin\Settings\BillingSettings;
use App\Models\Company;
use App\Models\User;
use App\Services\Company\AddonModulePricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('maquininhas não fazem parte dos módulos cobrados na assinatura', function () {
    expect(AddonModulePricing::MODULES)->not->toHaveKey('card_terminal');

    $company = Company::create([
        'name' => 'Empresa Maquininha Gratuita',
        'slug' => 'maquininha-gratuita',
        'order_prefix' => 'MQG',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'essencial',
        'pdv_module_enabled' => true,
    ]);

    moduleBranch($company);

    expect(AddonModulePricing::extraFor($company))
        ->amount->toBe(99.0)
        ->description->toBe('Módulo PDV');
});

test('tela de assinatura não oferece ativação cancelamento ou licenças de maquininha', function () {
    $company = Company::create([
        'name' => 'Empresa Maquininha Gratuita',
        'slug' => 'maquininha-gratuita-tela',
        'order_prefix' => 'MGT',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'essencial',
        'pdv_module_enabled' => true,
    ]);
    moduleBranch($company);
    app()->instance('current.company', $company);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    $component = Livewire::actingAs($admin)->test(BillingSettings::class)
        ->assertDontSee('Módulo Maquininha Integrada')
        ->assertDontSee('Gerenciar licenças');

    expect(method_exists($component->instance(), 'activateCardTerminalModule'))->toBeFalse()
        ->and(method_exists($component->instance(), 'updateCardTerminalLicenses'))->toBeFalse();
});
