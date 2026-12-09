<?php

use App\Livewire\Admin\Branches\DeliverySettings;
use App\Livewire\Admin\Branches\PaymentSettings;
use App\Livewire\Admin\Coupons\Index as Coupons;
use App\Livewire\Admin\Products\Form as ProductForm;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->company = Company::create(['name' => 'Ajuda', 'slug' => 'ajuda-campos', 'order_prefix' => 'AJU', 'active' => true, 'status' => 'ACTIVE', 'plan' => 'pro']);
    $this->branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $this->company->id, 'name' => 'Centro', 'address' => 'Rua A, 1', 'city' => 'Maringá', 'state' => 'PR', 'active' => true,
    ]);
    $admin = User::factory()->create();
    $admin->companies()->attach($this->company->id, ['role' => 'company_admin']);
    app()->instance('current.company', $this->company);
    $this->actingAs($admin);
});

test('entrega da filial explica pedido mínimo, frete grátis, taxa e faixas', function () {
    Livewire::test(DeliverySettings::class, ['branch' => $this->branch])
        ->assertSee('Soma dos itens, sem o frete.')
        ->assertSee('o frete sai de graça')
        ->assertSee('Mesmo valor para qualquer endereço atendido.')
        ->assertSee('escrito do mesmo jeito')
        ->assertSee('medida em linha reta')
        ->assertSee('vale a primeira da lista');
});

test('pagamentos da filial avisam quando o pedido online entra na fila', function () {
    Livewire::test(PaymentSettings::class, ['branch' => $this->branch])
        ->assertSee('o pedido só entra na fila depois da confirmação');
});

test('produto explica o preço base e o preço promocional', function () {
    Livewire::test(ProductForm::class)
        ->assertSee('antes de acréscimos das opções')
        ->set('promo_price_enabled', true)
        ->assertSee('no lugar do preço base')
        ->set('promo_price_type', 'percentage')
        ->assertSee('Percentual descontado do preço base.');
});

test('cupom explica desconto, pedido mínimo e limites', function () {
    Livewire::test(Coupons::class)
        ->call('openModal')
        ->assertSee('Percentual abatido do que o cupom alcança.')
        ->assertSee('Soma dos itens para o cupom valer, sem o frete.')
        ->assertSee('Pedido cancelado não conta.')
        ->assertSee('o mesmo cliente usa quantas vezes quiser')
        ->set('type', 'fixed')
        ->assertSee('Valor abatido do que o cupom alcança.');
});
