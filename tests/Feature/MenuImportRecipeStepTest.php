<?php

use App\Contracts\MenuRecipeAiProviderInterface;
use App\Jobs\SuggestImportedRecipesJob;
use App\Livewire\Admin\Products\Import;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MenuImportJob;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\StockItem;
use App\Models\User;
use App\Services\Catalog\DefaultMenuRecipeAiProvider;
use App\Services\Catalog\MenuImportApplierService;
use App\Services\Catalog\MenuRecipeImportApplierService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'ai.menu_import_enabled' => true,
        'ai.endpoint' => 'https://ai.example.test/v1/chat/completions',
        'ai.key' => 'test-key',
        'ai.model' => 'test-model',
        'stock.enabled' => true,
        'stock.company_ids' => [],
    ]);
    $this->seed(PermissionSeeder::class);

    $this->company = Company::create([
        'name' => 'Hamburgueria Teste',
        'slug' => 'hamburgueria-teste',
        'order_prefix' => 'HT',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'veddi',
        'stock_module_enabled' => true,
    ]);
    $this->branch = Branch::create([
        'company_id' => $this->company->id,
        'name' => 'Matriz',
        'active' => true,
        'address' => 'Rua A',
        'city' => 'Curitiba',
        'state' => 'PR',
        'phone' => '41999990000',
        'opens_at' => '09:00:00',
        'closes_at' => '23:00:00',
    ]);
    app()->instance('current.company', $this->company);

    $this->user = User::factory()->create();
    $this->user->companies()->attach($this->company, ['role' => 'company_admin']);
    $this->actingAs($this->user);
});

test('importa cardápio, abre etapa 2 de ficha técnica, reaproveita insumos existentes e cria novos na revisão', function () {
    $existingBun = StockItem::create([
        'company_id' => $this->company->id,
        'name' => 'Pão Brioche',
        'kind' => 'ingredient',
        'unit' => 'un',
        'purchase_unit_factor' => 1,
        'active' => true,
    ]);

    $job = MenuImportJob::create([
        'company_id' => $this->company->id,
        'user_id' => $this->user->id,
        'source_type' => 'text',
        'source_ref' => 'cardapio.txt',
        'status' => MenuImportJob::STATUS_READY_FOR_REVIEW,
        'extracted_payload' => [
            'categories' => [[
                'name' => 'Lanches',
                'products' => [
                    ['name' => 'X-Burger', 'description' => 'Pão brioche, carne 180g e cheddar', 'price' => 32.00],
                    ['name' => 'X-Bacon', 'description' => 'Pão brioche, carne 180g, cheddar e bacon', 'price' => 38.00],
                    ['name' => 'Coca-Cola Lata', 'description' => '350ml', 'price' => 7.00],
                ],
            ]],
        ],
    ]);

    $page = Livewire::test(Import::class)
        ->call('selectJob', $job->id)
        ->call('applyImport')
        ->assertHasNoErrors()
        ->assertSet('activeRecipeJobId', $job->id)
        ->assertSee('Etapa 2 (opcional) — Ficha técnica com IA');

    $job->refresh();
    expect($job->imported_product_ids)->toHaveCount(3);

    [$burger, $bacon, $soda] = Product::orderBy('id')->get()->all();

    $provider = Mockery::mock(MenuRecipeAiProviderInterface::class);
    $provider->shouldReceive('suggest')
        ->once()
        ->withArgs(function (array $products, array $existingItems) use ($burger, $bacon, $soda) {
            return count($products) === 3
                && $products[0]['id'] === $burger->id
                && $products[1]['id'] === $bacon->id
                && $products[2]['id'] === $soda->id
                && count($existingItems) === 1
                && $existingItems[0]['name'] === 'Pão Brioche';
        })
        ->andReturn([
            'products' => [
                [
                    'product_id' => $burger->id,
                    'lines' => [
                        ['name' => 'pão brioche', 'kind' => 'ingredient', 'unit' => 'un', 'quantity' => 1, 'context' => 'always'],
                        ['name' => 'Hambúrguer bovino', 'kind' => 'ingredient', 'unit' => 'g', 'quantity' => 180, 'context' => 'always'],
                        ['name' => 'Embalagem lanche', 'kind' => 'packaging', 'unit' => 'un', 'quantity' => 1, 'context' => 'to_go'],
                    ],
                ],
                [
                    'product_id' => $bacon->id,
                    'lines' => [
                        ['name' => 'Pão Brioche', 'kind' => 'ingredient', 'unit' => 'un', 'quantity' => 1, 'context' => 'always'],
                        ['name' => 'Hambúrguer bovino', 'kind' => 'ingredient', 'unit' => 'g', 'quantity' => 180, 'context' => 'always'],
                        ['name' => 'Bacon fatiado', 'kind' => 'ingredient', 'unit' => 'g', 'quantity' => 40, 'context' => 'always'],
                    ],
                ],
                [
                    'product_id' => $soda->id,
                    'lines' => [],
                ],
            ],
        ]);
    app()->instance(MenuRecipeAiProviderInterface::class, $provider);

    $page->call('startRecipeSuggestion', $job->id)
        ->assertHasNoErrors()
        ->assertSet('recipeRows.0.selected', true)
        ->assertSet('recipeRows.0.lines.0.stock_item_id', (string) $existingBun->id)
        ->assertSet('recipeRows.0.lines.1.stock_item_id', '')
        ->assertSet('recipeRows.2.selected', false);

    // Usuário ajusta quantidade do hambúrguer e adiciona um insumo manual no X-Burger.
    $page->set('recipeRows.0.lines.1.quantity', '200')
        ->call('addRecipeLine', 0)
        ->set('recipeRows.0.lines.3.name', 'Queijo cheddar')
        ->set('recipeRows.0.lines.3.kind', 'ingredient')
        ->set('recipeRows.0.lines.3.unit', 'g')
        ->set('recipeRows.0.lines.3.quantity', '30')
        ->set('recipeRows.0.lines.3.context', 'always')
        ->call('applyRecipeImport')
        ->assertHasNoErrors()
        ->assertSet('activeRecipeJobId', null);

    $job->refresh();
    expect($job->recipe_status)->toBe(MenuImportJob::RECIPE_STATUS_APPLIED)
        ->and($job->recipes_applied_at)->not->toBeNull();

    // Existente (Pão Brioche) + 4 novos (Hambúrguer bovino sem duplicar entre os dois lanches, Embalagem lanche, Bacon fatiado, Queijo cheddar).
    expect(StockItem::count())->toBe(5)
        ->and(RecipeLine::where('product_id', $burger->id)->count())->toBe(4)
        ->and(RecipeLine::where('product_id', $bacon->id)->count())->toBe(3)
        ->and(RecipeLine::where('product_id', $soda->id)->count())->toBe(0);

    $beefItem = StockItem::where('name', 'Hambúrguer bovino')->sole();
    expect((float) RecipeLine::where('product_id', $burger->id)->where('stock_item_id', $beefItem->id)->sole()->quantity)->toBe(200.0)
        ->and((float) RecipeLine::where('product_id', $bacon->id)->where('stock_item_id', $beefItem->id)->sole()->quantity)->toBe(180.0);

    // Reaplicação é bloqueada (idempotência).
    expect(fn () => app(MenuRecipeImportApplierService::class)->apply($this->company, $job, [[
        'product_id' => $burger->id,
        'selected' => true,
        'lines' => [['stock_item_id' => $existingBun->id, 'quantity' => 1, 'context' => 'always']],
    ]]))->toThrow(ValidationException::class);
});

test('job de sugestão ignora produtos que já têm ficha técnica ou controle de estoque por unidade', function () {
    $job = MenuImportJob::create([
        'company_id' => $this->company->id,
        'user_id' => $this->user->id,
        'source_type' => 'text',
        'source_ref' => 'menu.txt',
        'status' => MenuImportJob::STATUS_READY_FOR_REVIEW,
    ]);

    app(MenuImportApplierService::class)->apply($this->company, $job, [
        ['name' => 'Coxinha', 'price' => 8],
        ['name' => 'Água Mineral', 'price' => 4],
        ['name' => 'Kibe', 'price' => 9],
    ]);

    [$coxinha, $agua, $kibe] = Product::orderBy('id')->get()->all();

    $farinha = StockItem::create([
        'company_id' => $this->company->id,
        'name' => 'Farinha',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_factor' => 1,
        'active' => true,
    ]);
    RecipeLine::create([
        'company_id' => $this->company->id,
        'product_id' => $coxinha->id,
        'stock_item_id' => $farinha->id,
        'quantity' => 50,
        'context' => 'always',
    ]);
    $agua->branches()->updateExistingPivot($this->branch->id, ['track_stock' => true]);

    $provider = Mockery::mock(MenuRecipeAiProviderInterface::class);
    $provider->shouldReceive('suggest')
        ->once()
        ->withArgs(fn (array $products) => count($products) === 1 && $products[0]['id'] === $kibe->id)
        ->andReturn([
            'products' => [[
                'product_id' => $kibe->id,
                'lines' => [['name' => 'Trigo para kibe', 'kind' => 'ingredient', 'unit' => 'g', 'quantity' => 60, 'context' => 'always']],
            ]],
        ]);

    (new SuggestImportedRecipesJob($job->id))->handle($provider);

    $job->refresh();
    expect($job->recipe_status)->toBe(MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW)
        ->and($job->recipe_payload['products'])->toHaveCount(1)
        ->and($job->recipe_payload['products'][0]['product_id'])->toBe($kibe->id);
});

test('bloqueia etapa de ficha técnica sem módulo de estoque ativo ou sem permissão supplies.manage', function () {
    $job = MenuImportJob::create([
        'company_id' => $this->company->id,
        'user_id' => $this->user->id,
        'source_type' => 'text',
        'source_ref' => 'menu.txt',
        'status' => MenuImportJob::STATUS_READY_FOR_REVIEW,
    ]);

    app(MenuImportApplierService::class)->apply($this->company, $job, [
        ['name' => 'Pastel', 'price' => 12],
    ]);
    $job->refresh();

    // Sem módulo de estoque ativo.
    $this->company->update(['stock_module_enabled' => false]);
    Livewire::test(Import::class)
        ->assertDontSee('Ficha técnica')
        ->call('selectRecipeJob', $job->id)
        ->assertForbidden();

    // Com módulo ativo, mas usuário sem permissão supplies.manage (só products.create).
    $this->company->update(['stock_module_enabled' => true]);
    $role = \App\Models\Role::create([
        'company_id' => $this->company->id,
        'name' => 'Cadastro Cardápio',
        'slug' => 'cadastro-cardapio',
    ]);
    $role->permissions()->sync(\App\Models\Permission::whereIn('name', ['products.create'])->pluck('id'));

    $otherUser = User::factory()->create();
    $otherUser->companies()->attach($this->company, ['role' => 'cadastro-cardapio']);
    $this->actingAs($otherUser);

    Livewire::test(Import::class)
        ->assertDontSee('Ficha técnica')
        ->call('startRecipeSuggestion', $job->id)
        ->assertForbidden();
});

test('isola empresas na revisão e na aplicação das fichas técnicas', function () {
    $job = MenuImportJob::create([
        'company_id' => $this->company->id,
        'user_id' => $this->user->id,
        'source_type' => 'text',
        'source_ref' => 'menu.txt',
        'status' => MenuImportJob::STATUS_READY_FOR_REVIEW,
    ]);
    app(MenuImportApplierService::class)->apply($this->company, $job, [
        ['name' => 'Esfiha', 'price' => 10],
    ]);
    $product = Product::sole();
    $job->refresh();
    $job->update([
        'recipe_status' => MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW,
        'recipe_payload' => ['products' => [['product_id' => $product->id, 'lines' => []]]],
    ]);

    $foreignCompany = Company::create([
        'name' => 'Outra Loja',
        'slug' => 'outra-loja-ficha',
        'order_prefix' => 'OL',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'veddi',
        'stock_module_enabled' => true,
    ]);
    $foreignStockItem = StockItem::withoutGlobalScopes()->create([
        'company_id' => $foreignCompany->id,
        'name' => 'Insumo Estrangeiro',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_factor' => 1,
        'active' => true,
    ]);

    // Tentar vincular stock_item_id de outra empresa falha com 403.
    expect(fn () => app(MenuRecipeImportApplierService::class)->apply($this->company, $job, [[
        'product_id' => $product->id,
        'selected' => true,
        'lines' => [[
            'stock_item_id' => $foreignStockItem->id,
            'quantity' => 50,
            'context' => 'always',
        ]],
    ]]))->toThrow(HttpException::class);

    // Outra empresa tentando aplicar o job da empresa A falha com 403.
    expect(fn () => app(MenuRecipeImportApplierService::class)->apply($foreignCompany, $job, [[
        'product_id' => $product->id,
        'selected' => true,
        'lines' => [['name' => 'Massa', 'kind' => 'ingredient', 'unit' => 'g', 'quantity' => 50, 'context' => 'always']],
    ]]))->toThrow(HttpException::class);

    expect(RecipeLine::withoutGlobalScopes()->count())->toBe(0);
});

test('valida insumo arquivado, conflito de unidade entre produtos e linha duplicada', function () {
    $job = MenuImportJob::create([
        'company_id' => $this->company->id,
        'user_id' => $this->user->id,
        'source_type' => 'text',
        'source_ref' => 'menu.txt',
        'status' => MenuImportJob::STATUS_READY_FOR_REVIEW,
    ]);
    app(MenuImportApplierService::class)->apply($this->company, $job, [
        ['name' => 'Prato 1', 'price' => 25],
        ['name' => 'Prato 2', 'price' => 30],
    ]);
    [$p1, $p2] = Product::orderBy('id')->get()->all();
    $job->update([
        'recipe_status' => MenuImportJob::RECIPE_STATUS_READY_FOR_REVIEW,
        'recipe_payload' => ['products' => []],
    ]);

    $archived = StockItem::create([
        'company_id' => $this->company->id,
        'name' => 'Molho Secreto',
        'kind' => 'ingredient',
        'unit' => 'ml',
        'purchase_unit_factor' => 1,
        'active' => true,
    ]);
    $archived->delete();

    $applier = app(MenuRecipeImportApplierService::class);

    // Colisão com insumo arquivado.
    expect(fn () => $applier->apply($this->company, $job, [[
        'product_id' => $p1->id,
        'selected' => true,
        'lines' => [['name' => 'molho secreto', 'kind' => 'ingredient', 'unit' => 'ml', 'quantity' => 30, 'context' => 'always']],
    ]]))->toThrow(ValidationException::class);

    // Mesmo insumo novo com unidades conflitantes entre dois produtos.
    expect(fn () => $applier->apply($this->company, $job, [
        [
            'product_id' => $p1->id,
            'selected' => true,
            'lines' => [['name' => 'Queijo Prato', 'kind' => 'ingredient', 'unit' => 'g', 'quantity' => 40, 'context' => 'always']],
        ],
        [
            'product_id' => $p2->id,
            'selected' => true,
            'lines' => [['name' => 'Queijo prato', 'kind' => 'ingredient', 'unit' => 'un', 'quantity' => 2, 'context' => 'always']],
        ],
    ]))->toThrow(ValidationException::class);

    // Linha duplicada no mesmo produto e contexto.
    expect(fn () => $applier->apply($this->company, $job, [[
        'product_id' => $p1->id,
        'selected' => true,
        'lines' => [
            ['name' => 'Arroz', 'kind' => 'ingredient', 'unit' => 'g', 'quantity' => 150, 'context' => 'always'],
            ['name' => 'arroz', 'kind' => 'ingredient', 'unit' => 'g', 'quantity' => 50, 'context' => 'always'],
        ],
    ]]))->toThrow(ValidationException::class);

    expect(RecipeLine::count())->toBe(0)
        ->and(StockItem::count())->toBe(0);
});

test('provedor padrão de IA processa JSON estrito e falha de forma clara sem configuração', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://ai.example.test/v1/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => "```json\n{\"products\":[{\"product_id\":10,\"lines\":[{\"name\":\"Carne\",\"kind\":\"ingredient\",\"unit\":\"g\",\"quantity\":150,\"context\":\"always\"}]}]}\n```",
                ],
            ]],
        ]),
    ]);

    $provider = new DefaultMenuRecipeAiProvider;
    $result = $provider->suggest([
        ['id' => 10, 'name' => 'Bife', 'category' => 'Pratos', 'description' => 'Bife acebolado'],
    ]);

    expect($result['products'])->toHaveCount(1)
        ->and($result['products'][0]['product_id'])->toBe(10)
        ->and($result['products'][0]['lines'][0]['name'])->toBe('Carne');

    config(['ai.endpoint' => '']);
    expect(fn () => $provider->suggest([['id' => 10, 'name' => 'Bife', 'category' => 'Pratos', 'description' => '']]))
        ->toThrow(RuntimeException::class);
});
