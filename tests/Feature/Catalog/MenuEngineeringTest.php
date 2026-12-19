<?php

use App\Livewire\Admin\Reports\MenuEngineering;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\StockItem;
use App\Services\Sales\MenuEngineeringService;
use App\Services\Supply\StockCostReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** Margens fixas por produto (quantidade, receita, custo), sem montar vendas e estoque. */
function fakeMargins(array $rows): void
{
    app()->instance(StockCostReport::class, new class($rows) extends StockCostReport
    {
        public function __construct(private array $rows) {}

        public function productMargins(int $companyId, int $branchId, \Carbon\CarbonInterface $from, \Carbon\CarbonInterface $until): Collection
        {
            return collect($this->rows)->map(fn (array $row) => $row + ['resale_cost' => 0.0, 'resale_quantity' => 0]);
        }
    });
}

function menuProduct(array $ctx, string $name, float $price): Product
{
    return Product::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id,
        'product_category_id' => $ctx['category']->id,
        'name' => $name,
        'price' => $price,
        'active' => true,
        'sort_order' => 1,
    ]);
}

function analyzeMenu(array $ctx, ?int $categoryId = null): array
{
    return app(MenuEngineeringService::class)->analyze(
        $ctx['company']->id,
        $ctx['branch']->id,
        CarbonImmutable::parse('2026-12-01'),
        CarbonImmutable::parse('2026-12-31'),
        $categoryId,
    );
}

test('classifica os quatro quadrantes com limiares em centavos exatos', function () {
    $ctx = pdvContext();
    $star = menuProduct($ctx, 'X-Tudo', 30);
    $horse = menuProduct($ctx, 'Cheese', 20);
    $puzzle = menuProduct($ctx, 'Costela', 45);
    $dog = menuProduct($ctx, 'Salada', 18);

    // Total: 200 unidades, N = 4 → popularidade mínima = 70% × 1/4 = 17,5% (35 unidades).
    // Margem total = 1200 + 300 + 500 + 50 = 2050,00 → média 10,25 por unidade.
    fakeMargins([
        $star->id => ['name' => 'X-Tudo', 'quantity' => 80, 'revenue' => 2400.00, 'cost' => 1200.00],   // 15,00/un, 40%
        $horse->id => ['name' => 'Cheese', 'quantity' => 75, 'revenue' => 1500.00, 'cost' => 1200.00],  // 4,00/un, 37,5%
        $puzzle->id => ['name' => 'Costela', 'quantity' => 20, 'revenue' => 900.00, 'cost' => 400.00],  // 25,00/un, 10%
        $dog->id => ['name' => 'Salada', 'quantity' => 25, 'revenue' => 450.00, 'cost' => 400.00],      // 2,00/un, 12,5%
    ]);

    $result = analyzeMenu($ctx);
    $byId = collect($result['items'])->keyBy('product_id');

    expect($byId[$star->id]['class'])->toBe('star')
        ->and($byId[$horse->id]['class'])->toBe('plowhorse')
        ->and($byId[$puzzle->id]['class'])->toBe('puzzle')
        ->and($byId[$dog->id]['class'])->toBe('dog')
        ->and($byId[$star->id]['unit_margin_cents'])->toBe(1500)
        ->and($byId[$horse->id]['margin_cents'])->toBe(30000)
        ->and($result['thresholds'])->toBe(['popularity_pct' => 17.5, 'avg_margin_cents' => 1025])
        ->and($result['totals'])->toBe(['quantity' => 200, 'revenue_cents' => 525000, 'margin_cents' => 205000])
        ->and($result['counts'])->toBe(['star' => 1, 'plowhorse' => 1, 'puzzle' => 1, 'dog' => 1])
        ->and($result['items'][0]['product_id'])->toBe($star->id);
});

test('limiar exato conta como alto (>=)', function () {
    $ctx = pdvContext();
    $a = menuProduct($ctx, 'A', 10);
    $b = menuProduct($ctx, 'B', 10);

    // N = 2 → 35%; A tem exatamente 35% e a mesma margem unitária da média.
    fakeMargins([
        $a->id => ['name' => 'A', 'quantity' => 35, 'revenue' => 350.00, 'cost' => 175.00], // 5,00/un
        $b->id => ['name' => 'B', 'quantity' => 65, 'revenue' => 650.00, 'cost' => 325.00], // 5,00/un
    ]);

    $byId = collect(analyzeMenu($ctx)['items'])->keyBy('product_id');

    expect($byId[$a->id]['class'])->toBe('star')
        ->and($byId[$b->id]['class'])->toBe('star');
});

test('produto sem custo fica fora da matriz com o motivo', function () {
    $ctx = pdvContext();
    $withRecipe = menuProduct($ctx, 'Com ficha', 20);
    $resale = menuProduct($ctx, 'Refri', 6);

    $stockItem = StockItem::withoutGlobalScopes()->create(['company_id' => $ctx['company']->id, 'name' => 'Farinha', 'kind' => 'ingredient', 'unit' => 'kg', 'active' => true]);
    RecipeLine::create(['company_id' => $ctx['company']->id, 'product_id' => $withRecipe->id, 'stock_item_id' => $stockItem->id, 'quantity' => 0.1]);

    fakeMargins([
        $ctx['product']->id => ['name' => 'Coxinha', 'quantity' => 10, 'revenue' => 80.00, 'cost' => 30.00],
        $withRecipe->id => ['name' => 'Com ficha', 'quantity' => 5, 'revenue' => 100.00, 'cost' => null],
        $resale->id => ['name' => 'Refri', 'quantity' => 8, 'revenue' => 48.00, 'cost' => null],
    ]);

    $result = analyzeMenu($ctx);
    $missing = collect($result['without_cost'])->keyBy('product_id');

    expect($result['items'])->toHaveCount(1)
        ->and($missing)->toHaveCount(2)
        ->and($missing[$withRecipe->id]['has_recipe'])->toBeTrue()
        ->and($missing[$resale->id]['has_recipe'])->toBeFalse()
        ->and($missing[$resale->id]['reason'])->toContain('Sem ficha técnica');
});

test('filtro de categoria e produtos de outra empresa não entram', function () {
    $ctx = pdvContext();
    $otherCategory = \App\Models\ProductCategory::withoutGlobalScopes()->create(['company_id' => $ctx['company']->id, 'name' => 'Bebidas', 'active' => true, 'sort_order' => 2]);
    $drink = Product::withoutGlobalScopes()->create(['company_id' => $ctx['company']->id, 'product_category_id' => $otherCategory->id, 'name' => 'Suco', 'price' => 9, 'active' => true, 'sort_order' => 1]);

    $foreign = Company::create(['name' => 'Outra', 'slug' => 'outra-'.uniqid(), 'order_prefix' => 'OUT', 'active' => true]);
    $foreignCategory = \App\Models\ProductCategory::withoutGlobalScopes()->create(['company_id' => $foreign->id, 'name' => 'X', 'active' => true, 'sort_order' => 1]);
    $foreignProduct = Product::withoutGlobalScopes()->create(['company_id' => $foreign->id, 'product_category_id' => $foreignCategory->id, 'name' => 'Estranho', 'price' => 9, 'active' => true, 'sort_order' => 1]);

    fakeMargins([
        $ctx['product']->id => ['name' => 'Coxinha', 'quantity' => 10, 'revenue' => 80.00, 'cost' => 30.00],
        $drink->id => ['name' => 'Suco', 'quantity' => 4, 'revenue' => 36.00, 'cost' => 12.00],
        $foreignProduct->id => ['name' => 'Estranho', 'quantity' => 4, 'revenue' => 36.00, 'cost' => 12.00],
    ]);

    $filtered = analyzeMenu($ctx, $otherCategory->id);
    expect(collect($filtered['items'])->pluck('product_id')->all())->toBe([$drink->id]);

    $all = analyzeMenu($ctx);
    $foreignRow = collect($all['items'])->firstWhere('product_id', $foreignProduct->id);
    // Sem o produto na empresa, a linha não traz dados do cadastro alheio nem ação de edição.
    expect($foreignRow['exists'])->toBeFalse()
        ->and($foreignRow['category'])->toBeNull();
});

test('tela: permissão antes do recurso, filial travada e quadrante filtrável', function () {
    $ctx = pdvContext();
    config(['catalog.menu_engineering.enabled' => false]);

    Livewire::actingAs($ctx['admin'])->test(MenuEngineering::class)->assertStatus(404);

    $waiter = makeWaiter($ctx['company'], $ctx['branch']);
    Livewire::actingAs($waiter)->test(MenuEngineering::class)->assertStatus(403);

    config(['catalog.menu_engineering.enabled' => true, 'catalog.menu_engineering.company_ids' => []]);
    $cheap = menuProduct($ctx, 'Pão de queijo', 5);
    fakeMargins([
        $ctx['product']->id => ['name' => 'Coxinha', 'quantity' => 50, 'revenue' => 400.00, 'cost' => 100.00],
        $cheap->id => ['name' => 'Pão de queijo', 'quantity' => 5, 'revenue' => 25.00, 'cost' => 20.00],
    ]);

    Livewire::actingAs($ctx['admin'])
        ->test(MenuEngineering::class)
        ->assertSet('branchFilter', (string) $ctx['branch']->id)
        ->assertSee('Coxinha')
        ->assertSee('Pão de queijo')
        ->set('classFilter', 'dog')
        ->assertViewHas('items', fn ($items) => $items->pluck('name')->all() === ['Pão de queijo']);

    // Filial da URL fora do alcance cai na primeira permitida.
    $foreign = Company::create(['name' => 'Outra', 'slug' => 'outra-'.uniqid(), 'order_prefix' => 'OUT', 'active' => true]);
    $otherBranch = Branch::withoutGlobalScopes()->create(['company_id' => $foreign->id, 'name' => 'Alheia', 'address' => 'R', 'city' => 'SP', 'active' => true]);
    Livewire::withQueryParams(['filial' => $otherBranch->id])
        ->actingAs($ctx['admin'])
        ->test(MenuEngineering::class)
        ->assertSet('branchFilter', (string) $ctx['branch']->id);
});
