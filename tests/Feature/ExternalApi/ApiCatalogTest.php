<?php

use App\Models\Coupon;
use App\Models\Product;
use App\Services\Order\CartOptionPricing;
use App\Services\Order\MenuCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

// ─── Cardápio ─────────────────────────────────────────────────────────────────

test('cardápio da filial traz categorias, produtos vendáveis e grupos de opção', function () {
    $ctx = apiFixture();

    $menu = $this->getJson('/api/v1/branches/'.$ctx['branch']->id.'/catalog', apiHeaders($ctx))->assertOk()->json('data');
    $products = collect($menu['categories'][0]['products']);
    $combo = $products->firstWhere('id', $ctx['combo']->id);

    expect($menu['categories'])->toHaveCount(1)
        ->and($products->pluck('id')->all())->toBe([$ctx['product']->id, $ctx['combo']->id])
        ->and($combo['option_groups'][0]['required'])->toBeTrue()
        ->and(collect($combo['option_groups'][0]['options'])->pluck('price')->all())->toBe([4, 0]);
});

test('pausado, sem estoque, inativo e fora da entrega ficam fora do cardápio', function () {
    $ctx = apiFixture();
    $extra = fn (string $name, array $attrs = [], array $pivot = []) => tap(Product::withoutGlobalScopes()->create(array_merge([
        'company_id' => $ctx['company']->id, 'product_category_id' => $ctx['category']->id,
        'name' => $name, 'price' => 10, 'active' => true, 'available_in_delivery' => true,
    ], $attrs)), fn ($p) => DB::table('branch_product')->insert(array_merge(['branch_id' => $ctx['branch']->id, 'product_id' => $p->id, 'available' => 1], $pivot)));

    $extra('Pausado', [], ['available' => 0, 'paused_at' => now()]);
    $extra('Sem estoque', [], ['track_stock' => 1, 'quantity' => 0]);
    $extra('Inativo', ['active' => false]);
    $internal = $extra('Só PDV', ['available_in_delivery' => false]);

    $ids = collect($this->getJson('/api/v1/branches/'.$ctx['branch']->id.'/catalog', apiHeaders($ctx))->json('data.categories.0.products'))->pluck('id');

    expect($ids->all())->toBe([$ctx['product']->id, $ctx['combo']->id]);
    $this->getJson('/api/v1/products/'.$internal->id, apiHeaders($ctx))->assertStatus(404);

    // /products lista os ativos com o motivo, para o bot explicar "acabou hoje".
    $listed = collect($this->getJson('/api/v1/products?branch_id='.$ctx['branch']->id, apiHeaders($ctx))->json('data'));
    expect($listed->firstWhere('name', 'Pausado')['availability']['paused'])->toBeTrue()
        ->and($listed->firstWhere('name', 'Sem estoque')['availability']['sellable'])->toBeFalse()
        ->and($listed->pluck('name')->all())->not->toContain('Inativo', 'Só PDV');

    $available = collect($this->getJson('/api/v1/products?available=true&branch_id='.$ctx['branch']->id, apiHeaders($ctx))->json('data'))->pluck('name');
    expect($available->all())->toBe(['Burger a', 'Combo a']);
});

test('cardápio devolve ETag e 304 sem mudança; mudança no cardápio troca a versão', function () {
    $ctx = apiFixture();
    $url = '/api/v1/branches/'.$ctx['branch']->id.'/catalog';

    $first = $this->getJson($url, apiHeaders($ctx))->assertOk();
    $etag = $first->headers->get('ETag');
    expect($etag)->not->toBeEmpty();

    $this->getJson($url, apiHeaders($ctx, ['If-None-Match' => $etag]))->assertStatus(304);

    $ctx['product']->update(['price' => 27]);
    app(MenuCache::class)->forgetBranch($ctx['branch']->id);

    $second = $this->getJson($url, apiHeaders($ctx, ['If-None-Match' => $etag]))->assertOk();
    expect($second->headers->get('ETag'))->not->toBe($etag)
        ->and($second->json('data.categories.0.products.0.effective_price'))->toEqual(27);
});

test('busca, categorias com contagem e produto com grupos', function () {
    $ctx = apiFixture();

    $this->getJson('/api/v1/branches/'.$ctx['branch']->id.'/catalog?q=combo', apiHeaders($ctx))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ctx['combo']->id);

    $this->getJson('/api/v1/categories?branch_id='.$ctx['branch']->id, apiHeaders($ctx))
        ->assertOk()->assertJsonPath('data.0.available_products', 2);

    $this->getJson('/api/v1/categories/'.$ctx['category']->id.'?branch_id='.$ctx['branch']->id, apiHeaders($ctx))
        ->assertOk()->assertJsonCount(2, 'data.products');

    $this->getJson('/api/v1/products/'.$ctx['combo']->id.'/option-groups', apiHeaders($ctx))
        ->assertOk()->assertJsonPath('data.0.id', $ctx['group']->id);

    $this->getJson('/api/v1/products/'.$ctx['combo']->id.'/availability', apiHeaders($ctx))
        ->assertOk()->assertJsonPath('data.0.branch_id', $ctx['branch']->id);
});

test('preço das opções no cardápio é o mesmo do servidor ao montar o carrinho', function () {
    $ctx = apiFixture();
    $ctx['group']->update(['fixed' => true]);
    $ctx['coke']->update(['default_qty' => 1]);

    $groups = $this->getJson('/api/v1/products/'.$ctx['combo']->id.'/option-groups', apiHeaders($ctx))->json('data');
    $quote = $this->postJson('/api/v1/branches/'.$ctx['branch']->id.'/quote', apiOrderBody($ctx, [
        'items' => [1 => ['options' => []]],
    ]), apiHeaders($ctx))->json('data');

    // Grupo fixo: opção inclusa, sem custo, e o servidor ignora o que o cliente mandar.
    expect($groups[0]['options'][0]['price'])->toEqual(0)
        ->and(collect($quote['items'])->firstWhere('product_id', $ctx['combo']->id)['unit_price'])->toEqual(30)
        ->and(app(CartOptionPricing::class))->toBeInstanceOf(CartOptionPricing::class);
});

// ─── Cupons ───────────────────────────────────────────────────────────────────

function apiCoupon(array $ctx, array $attrs = []): Coupon
{
    return Coupon::withoutGlobalScopes()->create(array_merge([
        'company_id' => $ctx['company']->id, 'code' => 'BEMVINDO', 'name' => 'Boas-vindas',
        'type' => 'percentage', 'discount_value' => 10, 'active' => true,
    ], $attrs));
}

test('cupons: só vigentes; vencido ou esgotado responde 404', function () {
    $ctx = apiFixture();
    apiCoupon($ctx);
    apiCoupon($ctx, ['code' => 'VENCIDO', 'expires_at' => now()->subDay()]);
    apiCoupon($ctx, ['code' => 'FUTURO', 'starts_at' => now()->addDay()]);
    apiCoupon($ctx, ['code' => 'DESLIGADO', 'active' => false]);

    $codes = collect($this->getJson('/api/v1/coupons', apiHeaders($ctx))->assertOk()->json('data'))->pluck('code');
    expect($codes->all())->toBe(['BEMVINDO']);

    $this->getJson('/api/v1/coupons/bemvindo', apiHeaders($ctx))->assertOk()->assertJsonPath('data.value', 10);
    $this->getJson('/api/v1/coupons/VENCIDO', apiHeaders($ctx))->assertStatus(404)->assertJsonPath('error.code', 'coupon_invalid');

    $b = apiFixture('b');
    $this->getJson('/api/v1/coupons/BEMVINDO', apiHeaders($b))->assertStatus(404);
});

test('validar cupom calcula o mesmo desconto aplicado no pedido', function () {
    $ctx = apiFixture();
    apiCoupon($ctx);
    $body = apiOrderBody($ctx, ['coupon_code' => 'BEMVINDO']);

    $validated = $this->postJson('/api/v1/coupons/validate', $body, apiHeaders($ctx))->assertOk()->json('data');
    expect($validated['valid'])->toBeTrue()->and($validated['discount'])->toEqual(5.9);

    $order = $this->postJson('/api/v1/orders', $body, apiHeaders($ctx, ['Idempotency-Key' => 'cupom-0001']))->assertStatus(201)->json('data');
    expect($order['totals']['discount'])->toEqual(5.9)->and($order['totals']['total'])->toEqual(53.1)
        ->and($order['coupon_code'])->toBe('BEMVINDO');
});

test('cupom de outra forma de pagamento é recusado na cotação', function () {
    $ctx = apiFixture();
    apiCoupon($ctx, ['payment_method' => 'PIX']);

    $this->postJson('/api/v1/branches/'.$ctx['branch']->id.'/quote', apiOrderBody($ctx, ['coupon_code' => 'BEMVINDO']), apiHeaders($ctx))
        ->assertOk()->assertJsonPath('data.valid', false)->assertJsonPath('data.errors.0.code', 'coupon_invalid');
});
