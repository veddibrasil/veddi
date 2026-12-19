<?php

use App\Jobs\ComputeBranchProductPairingsJob;
use App\Livewire\Chat\OrderChat;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Chat\CartUpsellService;
use App\Services\Order\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'catalog.upsell.enabled' => true,
        'catalog.upsell.company_ids' => [],
        'catalog.upsell.min_support' => 2,
        'catalog.upsell.max_suggestions' => 3,
    ]);
});

/** Empresa com filial e produtos (Burger, Batata, Refri, Sobremesa) disponíveis na filial. */
function upsellWorld(string $slug = 'upsell'): array
{
    $company = Company::create(['name' => 'Upsell '.$slug, 'slug' => $slug.'-'.uniqid(), 'order_prefix' => 'UPS', 'active' => true]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Centro', 'address' => 'Rua A, 1', 'city' => 'SP',
        'active' => true, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);
    $category = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Lanches', 'active' => true, 'sort_order' => 1]);

    $products = [];
    foreach (['burger' => 25, 'fries' => 12, 'soda' => 7, 'dessert' => 10] as $key => $price) {
        $products[$key] = Product::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'product_category_id' => $category->id, 'name' => ucfirst($key),
            'price' => $price, 'active' => true, 'sort_order' => 1,
        ]);
        DB::table('branch_product')->insert(['branch_id' => $branch->id, 'product_id' => $products[$key]->id, 'available' => 1]);
    }

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cliente', 'phone' => '11999990000']);

    return compact('company', 'branch', 'products', 'customer');
}

/** Pedido confirmado com os produtos informados (uma unidade de cada). */
function upsellOrder(array $world, array $productKeys, array $attributes = []): Order
{
    $order = Order::withoutGlobalScopes()->create(array_replace([
        'company_id' => $world['company']->id, 'branch_id' => $world['branch']->id, 'customer_id' => $world['customer']->id,
        'subtotal' => 10, 'total' => 10, 'status' => 'delivered', 'payment_method' => 'pix', 'order_type' => 'delivery',
    ], \Illuminate\Support\Arr::except($attributes, ['created_at'])));

    if (isset($attributes['created_at'])) {
        $order->forceFill(['created_at' => $attributes['created_at']])->saveQuietly();
    }

    foreach ($productKeys as $key) {
        $product = $world['products'][$key];
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'unit_price' => $product->price, 'quantity' => 1, 'subtotal' => $product->price,
        ]);
    }

    return $order;
}

function upsellChat(array $world, array $cartKeys, string $step = 'CART_REVIEW'): OrderChat
{
    $chat = new OrderChat;
    $chat->companyId = $world['company']->id;
    $chat->selectedBranchId = $world['branch']->id;
    $chat->step = $step;
    $chat->cart = collect($cartKeys)->mapWithKeys(fn (string $key) => [(string) $world['products'][$key]->id => [
        'product_id' => $world['products'][$key]->id, 'qty' => 1, 'name' => $world['products'][$key]->name, 'price' => (float) $world['products'][$key]->price,
    ]])->all();

    return $chat;
}

test('calcula pares com suporte mínimo e confiança por filial', function () {
    $w = upsellWorld();
    upsellOrder($w, ['burger', 'fries', 'soda']);
    upsellOrder($w, ['burger', 'fries']);
    upsellOrder($w, ['burger', 'fries']);
    upsellOrder($w, ['burger', 'soda']);
    upsellOrder($w, ['burger', 'dessert']);
    // Fora da conta: cancelado, consumo de funcionário e pedido antigo.
    upsellOrder($w, ['burger', 'dessert'], ['status' => 'cancelled']);
    upsellOrder($w, ['burger', 'dessert'], ['staff_user_id' => \App\Models\User::factory()->create()->id]);
    upsellOrder($w, ['burger', 'dessert'], ['created_at' => now()->subDays(40)]);

    $count = app(CartUpsellService::class)->computeBranch($w['company']->id, $w['branch']->id);

    $pairs = DB::table('branch_product_pairings')->where('branch_id', $w['branch']->id)
        ->where('product_id', $w['products']['burger']->id)
        ->pluck('confidence', 'suggested_product_id');

    // Burger em 5 pedidos: com batata 3 (0,6), com refri 2 (0,4); sobremesa só 1 (abaixo do suporte).
    expect((float) $pairs[$w['products']['fries']->id])->toBe(0.6)
        ->and((float) $pairs[$w['products']['soda']->id])->toBe(0.4)
        ->and($pairs->has($w['products']['dessert']->id))->toBeFalse()
        ->and($count)->toBeGreaterThan(0);

    // Recalcular substitui (não duplica).
    app(CartUpsellService::class)->computeBranch($w['company']->id, $w['branch']->id);
    expect(DB::table('branch_product_pairings')->where('branch_id', $w['branch']->id)->count())->toBe($count);
});

test('sugere pelos pares, sem itens do carrinho nem indisponíveis, e cai nos mais vendidos', function () {
    $w = upsellWorld();
    foreach (range(1, 3) as $i) {
        upsellOrder($w, ['burger', 'fries']);
        upsellOrder($w, ['burger', 'soda']);
    }
    upsellOrder($w, ['dessert']);
    $service = app(CartUpsellService::class);
    $service->computeBranch($w['company']->id, $w['branch']->id);

    $ids = fn ($products) => $products->pluck('id')->all();

    expect($ids($service->suggest($w['company']->id, $w['branch']->id, [$w['products']['burger']->id])))
        ->toBe([$w['products']['fries']->id, $w['products']['soda']->id, $w['products']['dessert']->id]);

    // Batata pausada na filial e refri sem estoque saem; sobremesa (fallback) fica.
    DB::table('branch_product')->where('product_id', $w['products']['fries']->id)->update(['system_paused_at' => now()]);
    DB::table('branch_product')->where('product_id', $w['products']['soda']->id)->update(['track_stock' => true, 'quantity' => 0]);

    expect($ids($service->suggest($w['company']->id, $w['branch']->id, [$w['products']['burger']->id])))
        ->toBe([$w['products']['dessert']->id]);

    // Produto com escolha de opções não é sugerido (não dá para adicionar com um toque).
    $group = \App\Models\ProductOptionGroup::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'name' => 'Sabor', 'total_qty' => 1, 'min_qty' => 1]);
    $w['products']['dessert']->optionGroups()->attach($group->id, ['sort_order' => 1]);

    expect($service->suggest($w['company']->id, $w['branch']->id, [$w['products']['burger']->id]))->toBeEmpty();
});

test('pares de uma empresa não aparecem em outra', function () {
    $a = upsellWorld('a');
    foreach (range(1, 3) as $i) {
        upsellOrder($a, ['burger', 'fries']);
    }
    app(CartUpsellService::class)->computeBranch($a['company']->id, $a['branch']->id);

    $b = upsellWorld('b');

    expect(app(CartUpsellService::class)->suggest($b['company']->id, $b['branch']->id, [$a['products']['burger']->id]))->toBeEmpty()
        ->and(app(CartUpsellService::class)->suggest($b['company']->id, $b['branch']->id, [$b['products']['burger']->id]))->toBeEmpty();
});

test('job recalcula só empresas liberadas', function () {
    $a = upsellWorld('a');
    $b = upsellWorld('b');
    foreach ([$a, $b] as $w) {
        foreach (range(1, 2) as $i) {
            upsellOrder($w, ['burger', 'fries']);
        }
    }

    config(['catalog.upsell.company_ids' => [$a['company']->id]]);
    (new ComputeBranchProductPairingsJob)->handle(app(CartUpsellService::class));

    expect(DB::table('branch_product_pairings')->where('company_id', $a['company']->id)->count())->toBe(2)
        ->and(DB::table('branch_product_pairings')->where('company_id', $b['company']->id)->count())->toBe(0);
});

test('carrinho mostra a sugestão, o toque adiciona marcado e registra o aceite', function () {
    $w = upsellWorld();
    foreach (range(1, 2) as $i) {
        upsellOrder($w, ['burger', 'fries']);
    }
    app(CartUpsellService::class)->computeBranch($w['company']->id, $w['branch']->id);

    $chat = upsellChat($w, ['burger']);
    $fries = $w['products']['fries'];

    expect($chat->upsellSuggestions()->pluck('id')->all())->toContain($fries->id);

    // Produto que não está sendo sugerido não entra pelo botão.
    $chat->addUpsellProduct($w['products']['dessert']->id + 999);
    expect($chat->cart)->toHaveCount(1);

    $chat->addUpsellProduct($fries->id);

    expect($chat->cart[(string) $fries->id]['via_upsell'])->toBeTrue()
        ->and(DB::table('chat_upsell_events')->where('action', 'shown')->where('suggested_product_id', $fries->id)->count())->toBe(1)
        ->and(DB::table('chat_upsell_events')->where('action', 'accepted')->where('suggested_product_id', $fries->id)->count())->toBe(1);

    // O pedido grava o item como vindo da sugestão.
    $order = app(OrderService::class)->createOrder(
        customerId: $w['customer']->id, branchId: $w['branch']->id, cart: $chat->cart,
        notes: '', paymentMethod: 'PIX', orderType: 'delivery',
    );
    $items = $order->items->keyBy('product_id');

    expect($items[$fries->id]->added_via_upsell)->toBeTrue()
        ->and($items[$w['products']['burger']->id]->added_via_upsell)->toBeFalse();

    $order->update(['status' => 'delivered']);
    $stats = app(CartUpsellService::class)->stats($w['company']->id, $w['branch']->id, now()->subDay(), now()->addDay());
    expect($stats)->toMatchArray(['shown' => 1, 'accepted' => 1, 'rate' => 100.0, 'items' => 1, 'revenue' => 12.0]);
});

test('desligado ou fora da revisão do carrinho não sugere', function () {
    $w = upsellWorld();
    foreach (range(1, 2) as $i) {
        upsellOrder($w, ['burger', 'fries']);
    }
    app(CartUpsellService::class)->computeBranch($w['company']->id, $w['branch']->id);

    expect(upsellChat($w, ['burger'], 'MENU_BROWSE')->upsellSuggestions())->toBeEmpty();

    config(['catalog.upsell.enabled' => false]);
    expect(upsellChat($w, ['burger'])->upsellSuggestions())->toBeEmpty();
});
