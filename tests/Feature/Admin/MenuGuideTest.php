<?php

use App\Livewire\Admin\Categories\Index as Categories;
use App\Livewire\Admin\Products\Form;
use App\Livewire\Admin\Products\Index as Products;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\UserPermission;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->company = Company::create([
        'name' => 'Loja do guia', 'slug' => 'loja-guia', 'order_prefix' => 'GUI',
        'active' => true, 'plan' => 'pro',
    ]);
    app()->instance('current.company', $this->company);
    $this->admin = User::factory()->create();
    $this->admin->companies()->attach($this->company->id, ['role' => 'company_admin']);
    $this->branch = Branch::create([
        'name' => 'Matriz', 'active' => true, 'address' => 'Rua A, 1', 'city' => 'Maringá',
    ]);
    $this->actingAs($this->admin);
});

test('guia pode ser consultado nas telas do cardápio sem criar cadastros', function (string $component) {
    Livewire::test($component)
        ->assertOk()
        ->assertSee('Como montar meu cardápio')
        ->assertSee('O que cada campo faz neste passo')
        ->assertSee('R$ 23')
        ->assertSee('Produto não apareceu?');

    expect(Product::count())->toBe(0)
        ->and(ProductCategory::count())->toBe(0);
})->with([Categories::class, Products::class, Form::class]);

test('atalhos do guia apontam para seções reais e não submetem o formulário', function () {
    $html = Livewire::test(Form::class)->html();
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
    $xpath = new DOMXPath($dom);

    foreach ($xpath->query('//*[@data-menu-guide]//a[starts-with(@href, "#")]') as $link) {
        $id = substr($link->getAttribute('href'), 1);
        expect($xpath->query('//*[@id="'.$id.'"]')->length)->toBe(1);
    }
    foreach ($xpath->query('//*[@data-menu-guide]//button') as $button) {
        expect($button->getAttribute('type'))->toBe('button');
    }
    expect($xpath->query('//select[@id="menu-product-category"][@aria-describedby="menu-category-help"]')->length)->toBe(1)
        ->and($xpath->query('//label[@for="menu-product-category"]')->length)->toBe(1);
});

test('o cadastro simples continua funcionando com a ajuda e mantém dados após erro', function () {
    $category = ProductCategory::create(['name' => 'Lanches', 'active' => true, 'sort_order' => 0]);
    Livewire::test(Form::class)
        ->set('name', 'X-salada')
        ->set('product_category_id', $category->id)
        ->set('selectedBranches', [(string) $this->branch->id])
        ->set('price', '')
        ->call('save')->assertHasErrors(['price'])
        ->assertSet('name', 'X-salada')
        ->assertSee('Como montar meu cardápio')
        ->set('price', '20.00')
        ->call('save')->assertHasNoErrors()
        ->assertRedirect(route('admin.products.index'));

    $product = Product::where('name', 'X-salada')->firstOrFail();
    expect($product->company_id)->toBe($this->company->id)
        ->and($product->price)->toBe('20.00')
        ->and($product->branches()->pluck('branches.id')->all())->toBe([$this->branch->id]);
});

test('guia respeita permissões dos atalhos e não mostra categorias de outra empresa', function () {
    $other = Company::create(['name' => 'Outra', 'slug' => 'outra-guia', 'order_prefix' => 'OUT', 'active' => true]);
    ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $other->id, 'name' => 'Categoria privada da outra loja', 'active' => true, 'sort_order' => 0,
    ]);
    $viewer = User::factory()->create();
    $viewer->companies()->attach($this->company->id, ['role' => 'viewer']);
    UserPermission::create([
        'user_id' => $viewer->id, 'company_id' => $this->company->id,
        'permission_id' => Permission::where('name', 'products.view')->firstOrFail()->id, 'granted' => true,
    ]);

    Livewire::actingAs($viewer)->test(Products::class)
        ->assertOk()
        ->assertSee('Como montar meu cardápio')
        ->assertDontSee('Cadastrar produto')
        ->assertDontSee('Abrir categorias')
        ->assertDontSee('Categoria privada da outra loja');
});

test('edição mantém o guia disponível e recolhido', function () {
    $category = ProductCategory::create(['name' => 'Lanches', 'active' => true, 'sort_order' => 0]);
    $product = Product::create([
        'product_category_id' => $category->id, 'name' => 'X-salada', 'price' => 20, 'active' => true,
    ]);
    $dom = new DOMDocument;
    @$dom->loadHTML(Livewire::test(Form::class, ['product' => $product->fresh()])->html());
    $xpath = new DOMXPath($dom);

    expect($xpath->query('//*[@data-menu-guide]')->length)->toBe(1)
        ->and($xpath->query('//*[@data-menu-guide][@open]')->length)->toBe(0);
});

test('super admin pode consultar guia sem empresa selecionada', function () {
    app()->forgetInstance('current.company');
    $this->actingAs(User::factory()->create(['is_super_admin' => true]));

    expect(\Illuminate\Support\Facades\Blade::render('<x-admin.menu-guide />'))
        ->toContain('Cadastrar produto', 'Abrir categorias');
});
