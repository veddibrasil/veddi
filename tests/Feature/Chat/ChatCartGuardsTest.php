<?php

use App\Livewire\Chat\OrderChat;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Services\Order\CartOptionPricing;
use App\Services\Order\MenuCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * O payload do Livewire é forjável e o cardápio vem de cache: o servidor precisa recusar, no
 * momento de adicionar, item sem preço, sem escolha obrigatória ou de produto indisponível.
 */
function cartGuardContext(array $productOverrides = [], array $pivot = []): array
{
    $company = Company::create([
        'name' => 'Empresa Carrinho',
        'slug' => 'empresa-carrinho-'.uniqid(),
        'order_prefix' => 'CRT',
        'active' => true,
        'plan' => 'pro',
    ]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Bebidas',
        'active' => true,
        'sort_order' => 1,
    ]);

    $product = Product::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Bebida 2 litros',
        'price' => 0,
        'is_variant' => true,
        'active' => true,
        'available_in_delivery' => true,
        'sort_order' => 1,
    ], $productOverrides));

    DB::table('branch_product')->insert(array_merge([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'available' => 1,
    ], $pivot));

    $component = new OrderChat;
    $component->companyId = $company->id;
    $component->selectedBranchId = $branch->id;
    $component->step = 'MENU_BROWSE';

    return compact('company', 'branch', 'category', 'product', 'component');
}

function cartGuardGroup(Product $product, Company $company, array $overrides = []): array
{
    $group = ProductOptionGroup::create(array_merge([
        'company_id' => $company->id,
        'name' => 'Refrigerante',
        'total_qty' => 5,
        'min_qty' => 0,
        'fixed' => false,
    ], $overrides));
    $product->optionGroups()->attach($group->id, ['sort_order' => 0]);

    $option = ProductOption::create([
        'product_option_group_id' => $group->id,
        'name' => 'Coca-Cola',
        'additional_price' => 15.00,
    ]);

    return [$group, $option];
}

function cartGuardSelection(ProductOptionGroup $group, ?ProductOption $option, int $qty = 1): array
{
    return [$group->id => [
        'group_name' => $group->name,
        'selections' => $option ? [$option->id => ['name' => $option->name, 'qty' => $qty, 'additional_price' => 15.0]] : [],
    ]];
}

test('item de produto com variações sem nenhuma escolha (R$ 0,00) não entra no carrinho', function () {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext();
    [$group] = cartGuardGroup($product, $company);

    $chat->addToCartWithOptions($product->id, cartGuardSelection($group, null));

    expect($chat->cart)->toBeEmpty();
    expect($chat->cartError)->toContain('Escolha as opções');
});

test('o mesmo produto entra no carrinho quando uma opção paga é escolhida', function () {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext();
    [$group, $option] = cartGuardGroup($product, $company);

    $chat->addToCartWithOptions($product->id, cartGuardSelection($group, $option, 2));

    expect($chat->cart)->toHaveCount(1);
    expect($chat->cartError)->toBeNull();
});

test('payload forjado sem o grupo obrigatório é recusado no servidor mesmo com preço base', function () {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext(['price' => 30.0, 'is_variant' => false]);
    [$group] = cartGuardGroup($product, $company, ['min_qty' => 1]);

    // Cliente omite `options` por completo — antes o mínimo do grupo nem era avaliado.
    $chat->addToCartWithOptions($product->id, []);

    expect($chat->cart)->toBeEmpty();
    expect($chat->cartError)->toContain('Escolha ao menos 1');
});

test('grupo com "Não quero" permite seguir sem escolha mesmo com mínimo maior que zero', function () {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext(['price' => 30.0, 'is_variant' => false]);
    [$group] = cartGuardGroup($product, $company, ['min_qty' => 1, 'allow_skip' => true]);

    $chat->addToCartWithOptions($product->id, cartGuardSelection($group, null));

    expect($chat->cart)->toHaveCount(1);
    expect($chat->cartError)->toBeNull();
});

test('produto simples sem preço não é adicionado', function () {
    ['product' => $product, 'component' => $chat] = cartGuardContext(['is_variant' => false, 'price' => 0]);

    $chat->addToCart($product->id);

    expect($chat->cart)->toBeEmpty();
    expect($chat->cartError)->toContain('sem preço');
});

test('produto marcado como indisponível na filial é recusado e o cache do cardápio é limpo', function () {
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'component' => $chat] = cartGuardContext(
        ['is_variant' => false, 'price' => 10.0],
        ['available' => 0],
    );

    $key = MenuCache::menuKey($branch->id, $company->id);
    Cache::put($key, 'cardapio-velho', 300);

    $chat->addToCart($product->id);

    expect($chat->cart)->toBeEmpty();
    expect($chat->cartError)->toContain('não está mais disponível');
    expect(Cache::has($key))->toBeFalse();
});

test('estoque rastreado: não deixa passar da quantidade disponível somando o que já está no carrinho', function () {
    ['product' => $product, 'component' => $chat] = cartGuardContext(
        ['is_variant' => false, 'price' => 10.0],
        ['track_stock' => 1, 'quantity' => 2, 'min_quantity' => 0],
    );

    $chat->addToCart($product->id);
    $chat->addToCart($product->id);
    expect($chat->cart[(string) $product->id]['qty'])->toBe(2);

    $chat->addToCart($product->id);

    expect($chat->cart[(string) $product->id]['qty'])->toBe(2);
    expect($chat->cartError)->not->toBeNull();
});

test('carrinho só muda enquanto o cliente escolhe ou revisa os itens', function (string $step) {
    ['product' => $product, 'component' => $component] = cartGuardContext(['price' => 10, 'is_variant' => false]);
    $component->addToCart($product->id);
    $before = $component->cart;

    $component->step = $step;
    $component->addToCart($product->id);
    $component->updateCartQty((string) $product->id, 5);
    $component->removeFromCart((string) $product->id);
    $component->decrementProductFromCart($product->id);

    expect($component->cart)->toBe($before);
})->with(['CHECKOUT_COUPON', 'CHECKOUT_CONFIRM', 'PAYMENT_PIX', 'PAYMENT_CARD_FORM', 'ORDER_CONFIRMED']);

test('quantidade inválida ou item inexistente não altera o carrinho', function () {
    ['product' => $product, 'component' => $component] = cartGuardContext(['price' => 10, 'is_variant' => false]);

    $component->addToCart($product->id, -3);
    $component->updateCartQty('inexistente', 2);

    expect($component->cart)->toBe([]);
});

/** Cento de 2 sabores: grupo obrigatório de exatamente 2 escolhas. */
function cartGuardFlavors(Product $product, Company $company, array $groupOverrides = []): array
{
    $group = ProductOptionGroup::create(array_merge([
        'company_id' => $company->id,
        'name' => 'Escolha 2 sabores',
        'total_qty' => 2,
        'min_qty' => 2,
        'fixed' => false,
    ], $groupOverrides));
    $product->optionGroups()->attach($group->id, ['sort_order' => 0]);

    $coxinha = ProductOption::create(['product_option_group_id' => $group->id, 'name' => 'Coxinha', 'additional_price' => 29.95]);
    $kibe = ProductOption::create(['product_option_group_id' => $group->id, 'name' => 'Kibe', 'additional_price' => 29.95]);
    $churros = ProductOption::create(['product_option_group_id' => $group->id, 'name' => 'Churros', 'additional_price' => 34.95]);

    return [$group, $coxinha, $kibe, $churros];
}

function cartGuardTwoFlavors(ProductOptionGroup $group, ProductOption $a, ProductOption $b): array
{
    return [$group->id => [
        'group_name' => $group->name,
        'selections' => [
            $a->id => ['name' => $a->name, 'qty' => 1, 'additional_price' => (float) $a->additional_price],
            $b->id => ['name' => $b->name, 'qty' => 1, 'additional_price' => (float) $b->additional_price],
        ],
    ]];
}

test('"a partir de" soma o mínimo de escolhas do grupo obrigatório pelas opções mais baratas', function () {
    ['company' => $company, 'product' => $product] = cartGuardContext();
    cartGuardFlavors($product, $company);

    expect(app(CartOptionPricing::class)->minimumUnitPrice($product->fresh()))->toBe(59.90);
});

test('"a partir de" respeita o máximo por opção e o "Não quero"', function () {
    ['company' => $company, 'product' => $product] = cartGuardContext();
    [, $coxinha, $kibe] = cartGuardFlavors($product, $company);
    $coxinha->update(['max_qty' => 1]);
    $kibe->update(['additional_price' => 40.00]);

    expect(app(CartOptionPricing::class)->minimumUnitPrice($product->fresh()))->toBe(64.90);

    ProductOptionGroup::query()->update(['allow_skip' => true]);

    expect(app(CartOptionPricing::class)->minimumUnitPrice($product->fresh()))->toBe(0.0);
});

test('preço fixo com grupo obrigatório de sabores grátis mostra o próprio preço', function () {
    ['company' => $company, 'product' => $product] = cartGuardContext(['price' => 59.90, 'is_variant' => false]);
    [$group] = cartGuardFlavors($product, $company);
    ProductOption::where('product_option_group_id', $group->id)->update(['additional_price' => 0]);

    expect(app(CartOptionPricing::class)->minimumUnitPrice($product->fresh()))->toBe(59.90);
});

test('janela de sabores adiciona várias unidades com a mesma escolha numa linha só', function () {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext();
    [$group, $coxinha, $kibe] = cartGuardFlavors($product, $company);

    $chat->addToCartWithOptions($product->id, cartGuardTwoFlavors($group, $coxinha, $kibe), 4);

    expect($chat->cart)->toHaveCount(1);
    expect(array_values($chat->cart)[0]['qty'])->toBe(4);
});

test('mesma escolha soma na linha existente; escolha diferente abre outra linha', function () {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext();
    [$group, $coxinha, $kibe, $churros] = cartGuardFlavors($product, $company);

    $chat->addToCartWithOptions($product->id, cartGuardTwoFlavors($group, $coxinha, $kibe), 2);
    $chat->addToCartWithOptions($product->id, cartGuardTwoFlavors($group, $kibe, $coxinha));
    $chat->addToCartWithOptions($product->id, cartGuardTwoFlavors($group, $coxinha, $churros));

    expect($chat->cart)->toHaveCount(2);
    expect(array_column($chat->cart, 'qty'))->toBe([3, 1]);
});

test('quantidade da janela fora de 1..99 é ignorada', function (int $qty) {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext();
    [$group, $coxinha, $kibe] = cartGuardFlavors($product, $company);

    $chat->addToCartWithOptions($product->id, cartGuardTwoFlavors($group, $coxinha, $kibe), $qty);

    expect($chat->cart)->toBe([]);
})->with([0, -2, 100]);

test('quantidade da janela respeita o estoque da filial', function () {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext(
        [],
        ['track_stock' => 1, 'quantity' => 3, 'min_quantity' => 0],
    );
    [$group, $coxinha, $kibe] = cartGuardFlavors($product, $company);

    $chat->addToCartWithOptions($product->id, cartGuardTwoFlavors($group, $coxinha, $kibe), 4);

    expect($chat->cart)->toBe([]);
    expect($chat->cartError)->toContain('não está mais disponível');
});

test('"+" da vitrine repete a última escolha sem pedir os sabores de novo', function () {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext(
        [],
        ['track_stock' => 1, 'quantity' => 3, 'min_quantity' => 0],
    );
    [$group, $coxinha, $kibe, $churros] = cartGuardFlavors($product, $company);

    $chat->addToCartWithOptions($product->id, cartGuardTwoFlavors($group, $coxinha, $kibe));
    $chat->addToCartWithOptions($product->id, cartGuardTwoFlavors($group, $coxinha, $churros));

    $data = $chat->buildProductDataForSidebar($product->fresh()->load('optionGroups.options', 'optionGroups.inactiveOptions'));
    expect($data['lastChoice'])->toBe('1× Coxinha + 1× Churros');

    $chat->repeatLastCartItem($product->id);
    expect(array_column($chat->cart, 'qty'))->toBe([1, 2]);

    $chat->repeatLastCartItem($product->id);
    expect(array_column($chat->cart, 'qty'))->toBe([1, 2]);
    expect($chat->cartError)->toContain('não está mais disponível');
});

test('"+" sem escolha anterior no carrinho não oferece repetir', function () {
    ['company' => $company, 'product' => $product, 'component' => $chat] = cartGuardContext();
    cartGuardFlavors($product, $company);

    $data = $chat->buildProductDataForSidebar($product->fresh()->load('optionGroups.options', 'optionGroups.inactiveOptions'));
    expect($data['lastChoice'])->toBeNull();

    $chat->repeatLastCartItem($product->id);
    expect($chat->cart)->toBe([]);
});
