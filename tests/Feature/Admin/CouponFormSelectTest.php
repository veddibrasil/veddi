<?php

use App\Livewire\Admin\Coupons\Index;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('cupom: produto grátis começa vazio e a forma de pagamento tem uma única opção "qualquer"', function () {
    $company = Company::create(['name' => 'Cupons', 'slug' => 'cupons-select', 'order_prefix' => 'CUP', 'active' => true, 'status' => 'ACTIVE', 'plan' => 'essencial']);
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    app()->instance('current.company', $company);

    $html = Livewire::actingAs($admin)->test(Index::class)->call('openModal')->set('type', 'free_product')->html();

    // Opção vazia habilitada: um `placeholder` desabilitado faria a tela mostrar um produto não escolhido.
    preg_match('/<option([^>]*)>\s*Selecione o produto/', $html, $option);

    expect($option[1] ?? '')->toContain('value=""')->not->toContain('disabled')
        ->and(preg_match_all('/<option[^>]*>\s*Qualquer forma de pagamento/', $html))->toBe(1);
});
