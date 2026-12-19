<?php

use App\Livewire\Admin\Products\ChannelPrices;
use App\Models\Branch;
use App\Models\ChannelPriceRule;
use App\Models\Company;
use App\Models\Customer;
use App\Models\PriceSchedule;
use App\Models\PriceScheduleItem;
use App\Models\Product;
use App\Models\ProductChannelPrice;
use App\Services\Catalog\ProductPriceResolver;
use App\Services\Order\OrderService;
use App\Support\Catalog\PriceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function enableChannelPrices(array $companyIds = []): void
{
    config(['catalog.channel_prices.enabled' => true, 'catalog.channel_prices.company_ids' => $companyIds]);
    ProductPriceResolver::flushAll();
}

function resolver(): ProductPriceResolver
{
    ProductPriceResolver::flushAll();

    return app(ProductPriceResolver::class);
}

function chatCustomer(Company $company): Customer
{
    return Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Cliente',
        'phone' => '11999990001',
        'email' => 'cliente@teste.com',
    ]);
}

afterEach(fn () => PriceContext::clear());

test('roundUp sobe até o próximo degrau sem float', function (int $cents, string $mode, int $expected) {
    expect(ProductPriceResolver::roundUp($cents, $mode))->toBe($expected);
})->with([
    [920, 'none', 920],
    [921, '0.10', 930],
    [920, '0.10', 920],
    [901, '0.50', 950],
    [951, '0.50', 1000],
    [920, '0.90', 990],
    [990, '0.90', 990],
    [991, '0.90', 1090],
    [850, '0.90', 890],
    [1001, '1.00', 1100],
    [1000, '1.00', 1000],
    [0, '0.90', 0],
]);

test('desligado: preço de sempre em qualquer canal', function () {
    ['company' => $company, 'branch' => $branch, 'product' => $product] = pdvContext();
    config(['catalog.channel_prices.enabled' => false]);

    ChannelPriceRule::create(['branch_id' => null, 'channel' => 'pdv', 'markup_pct' => 20, 'round_to' => 'none', 'active' => true]);

    $resolved = resolver()->resolve($product, $branch->id, 'pdv');
    expect($resolved->finalCents)->toBe(800)
        ->and(PriceContext::using('pdv', $branch->id, fn () => $product->fresh()->effective_price))->toBe(8.0);
});

test('allowlist: empresa fora da lista não muda preço', function () {
    ['company' => $company, 'branch' => $branch, 'product' => $product] = pdvContext();
    enableChannelPrices([$company->id + 999]);

    ChannelPriceRule::create(['branch_id' => null, 'channel' => 'pdv', 'markup_pct' => 20, 'round_to' => 'none', 'active' => true]);

    expect(resolver()->resolve($product, $branch->id, 'pdv')->finalCents)->toBe(800);
});

test('precedência: override do produto > regra do canal > promoção > base, filial vence empresa', function () {
    ['company' => $company, 'branch' => $branch, 'product' => $product] = pdvContext();
    enableChannelPrices();

    expect(resolver()->resolve($product, $branch->id, 'pdv')->source)->toBe('base');

    ChannelPriceRule::create(['branch_id' => null, 'channel' => 'pdv', 'markup_pct' => 10, 'round_to' => '0.90', 'active' => true]);
    $byRule = resolver()->resolve($product, $branch->id, 'pdv');
    expect($byRule->finalCents)->toBe(890)->and($byRule->source)->toBe('channel_rule');

    // Outro canal não é afetado.
    expect(resolver()->resolve($product, $branch->id, 'chat')->finalCents)->toBe(800);

    ProductChannelPrice::create(['branch_id' => null, 'product_id' => $product->id, 'channel' => 'pdv', 'mode' => 'fixed', 'value' => 9.50, 'round_to' => 'none']);
    expect(resolver()->resolve($product, $branch->id, 'pdv')->finalCents)->toBe(950);

    ProductChannelPrice::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'channel' => 'pdv', 'mode' => 'markup_fixed', 'value' => 1.00, 'round_to' => 'none']);
    $byBranch = resolver()->resolve($product, $branch->id, 'pdv');
    expect($byBranch->finalCents)->toBe(900)->and($byBranch->source)->toBe('channel_override');

    // Outra filial cai na linha da empresa.
    expect(resolver()->resolve($product, $branch->id + 999, 'pdv')->finalCents)->toBe(950);
});

test('happy hour só vale dentro da janela, só barateia e atravessa a meia-noite', function () {
    ['company' => $company, 'branch' => $branch, 'product' => $product] = pdvContext();
    enableChannelPrices();

    $schedule = PriceSchedule::create([
        'branch_id' => null,
        'name' => 'Madrugada',
        'days_of_week' => [5], // sexta
        'starts_at' => '22:00',
        'ends_at' => '02:00',
        'channels' => null,
        'active' => true,
    ]);
    PriceScheduleItem::create(['price_schedule_id' => $schedule->id, 'product_id' => $product->id, 'promo_type' => 'percent_off', 'promo_value' => 25]);

    $friday = Carbon::parse('2026-12-18 23:00:00'); // sexta
    $saturdayEarly = Carbon::parse('2026-12-19 01:30:00'); // ainda a janela de sexta
    $saturdayNight = Carbon::parse('2026-12-19 23:00:00');
    $fridayAfternoon = Carbon::parse('2026-12-18 15:00:00');

    $inWindow = resolver()->resolve($product, $branch->id, 'chat', $friday);
    expect($inWindow->finalCents)->toBe(600)
        ->and($inWindow->source)->toBe('schedule')
        ->and($inWindow->scheduleName)->toBe('Madrugada');

    expect(resolver()->resolve($product, $branch->id, 'pdv', $saturdayEarly)->finalCents)->toBe(600)
        ->and(resolver()->resolve($product, $branch->id, 'chat', $saturdayNight)->finalCents)->toBe(800)
        ->and(resolver()->resolve($product, $branch->id, 'chat', $fridayAfternoon)->finalCents)->toBe(800);

    // Marketplace nunca recebe happy hour.
    expect(resolver()->resolve($product, $branch->id, 'ifood', $friday)->finalCents)->toBe(800);

    // Preço fixo mais caro que o atual não se aplica.
    $schedule->items()->update(['promo_type' => 'fixed', 'promo_value' => 9.00]);
    expect(resolver()->resolve($product, $branch->id, 'chat', $friday)->finalCents)->toBe(800);
});

test('happy hour restrito a canais não vale para os demais', function () {
    ['branch' => $branch, 'product' => $product] = pdvContext();
    enableChannelPrices();

    $schedule = PriceSchedule::create([
        'name' => 'Balcão',
        'days_of_week' => [0, 1, 2, 3, 4, 5, 6],
        'starts_at' => '00:00',
        'ends_at' => '23:59',
        'channels' => ['pdv'],
        'active' => true,
    ]);
    PriceScheduleItem::create(['price_schedule_id' => $schedule->id, 'product_id' => $product->id, 'promo_type' => 'fixed', 'promo_value' => 5.00]);

    $at = Carbon::parse('2026-12-18 12:00:00');
    expect(resolver()->resolve($product, $branch->id, 'pdv', $at)->finalCents)->toBe(500)
        ->and(resolver()->resolve($product, $branch->id, 'chat', $at)->finalCents)->toBe(800);
});

test('pedido grava o preço do canal em que nasce (chat e PDV)', function () {
    ['company' => $company, 'branch' => $branch, 'product' => $product] = pdvContext();
    enableChannelPrices();
    $customer = chatCustomer($company);

    ChannelPriceRule::create(['branch_id' => null, 'channel' => 'chat', 'markup_pct' => 25, 'round_to' => 'none', 'active' => true]);
    ProductChannelPrice::create(['branch_id' => null, 'product_id' => $product->id, 'channel' => 'pdv', 'mode' => 'fixed', 'value' => 7.00, 'round_to' => 'none']);

    $service = app(OrderService::class);
    $cart = [$product->id => ['qty' => 2, 'name' => $product->name, 'price' => 0.01]];

    $chatOrder = $service->createOrder(customerId: $customer->id, branchId: $branch->id, cart: $cart, notes: '', paymentMethod: 'PIX', orderType: 'delivery');
    expect((float) $chatOrder->items->first()->unit_price)->toBe(10.0)
        ->and((float) $chatOrder->subtotal)->toBe(20.0);

    $pdvOrder = $service->createOrder(customerId: $customer->id, branchId: $branch->id, cart: $cart, notes: '', paymentMethod: '', orderType: 'pdv');
    expect((float) $pdvOrder->items->first()->unit_price)->toBe(7.0)
        ->and((float) $pdvOrder->subtotal)->toBe(14.0);

    // Contexto não vaza depois do pedido.
    expect(PriceContext::current())->toBeNull()
        ->and($product->fresh()->effective_price)->toBe(8.0);
});

test('marketplace não é reprecificado no pedido e usa preço do canal no cardápio', function () {
    ['branch' => $branch, 'product' => $product] = pdvContext();
    enableChannelPrices();

    expect(PriceContext::channelForOrder('ifood', 'delivery'))->toBeNull()
        ->and(PriceContext::channelForOrder('99food', 'delivery'))->toBeNull()
        ->and(PriceContext::channelForOrder('keeta', 'delivery'))->toBeNull()
        ->and(PriceContext::channelForOrder('chat', 'pdv'))->toBe('pdv')
        ->and(PriceContext::channelForOrder('chat', 'delivery'))->toBe('chat')
        ->and(PriceContext::channelForOrder('totem', 'pickup'))->toBe('totem')
        ->and(PriceContext::channelForOrder('whatsapp', 'delivery'))->toBe('whatsapp');

    $product->update(['promo_price_enabled' => true, 'promo_price_type' => 'fixed', 'promo_price_value' => 7.00]);
    $product->refresh();
    $withoutRule = resolver()->marketplacePrices($product, $branch->id, 'ifood');

    ChannelPriceRule::create(['branch_id' => null, 'channel' => 'ifood', 'markup_pct' => 30, 'round_to' => '0.90', 'active' => true]);
    $withRule = resolver()->marketplacePrices($product, $branch->id, 'ifood');

    expect($withRule)->toBe(['list' => 10.9, 'sale' => 10.9])
        ->and($withoutRule)->toBe(['list' => 8.0, 'sale' => 7.0]);
});

test('regras de uma empresa não afetam outra', function () {
    ['company' => $companyA, 'branch' => $branchA, 'product' => $productA] = pdvContext();
    enableChannelPrices();

    ChannelPriceRule::create(['branch_id' => null, 'channel' => 'pdv', 'markup_pct' => 50, 'round_to' => 'none', 'active' => true]);

    $companyB = Company::create(['name' => 'Outra', 'slug' => 'outra-'.uniqid(), 'order_prefix' => 'OUT', 'active' => true]);
    $categoryB = \App\Models\ProductCategory::withoutGlobalScopes()->create(['company_id' => $companyB->id, 'name' => 'Pastéis', 'active' => true, 'sort_order' => 1]);
    $productB = Product::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'product_category_id' => $categoryB->id,
        'name' => 'Pastel',
        'price' => 10.00,
        'active' => true,
        'sort_order' => 1,
    ]);

    expect(resolver()->resolve($productA, $branchA->id, 'pdv')->finalCents)->toBe(1200)
        ->and(resolver()->resolve($productB, null, 'pdv')->finalCents)->toBe(1000);
});

test('tela salva regra, preço do produto e happy hour', function () {
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'admin' => $admin] = pdvContext();
    enableChannelPrices();

    Livewire::actingAs($admin)
        ->test(ChannelPrices::class)
        ->set('rules.pdv.markup_pct', '10')
        ->set('rules.pdv.round_to', '0.90')
        ->call('saveRules')
        ->assertHasNoErrors();

    expect(ChannelPriceRule::withoutGlobalScopes()->where('company_id', $company->id)->where('channel', 'pdv')->value('markup_pct'))->toEqual('10.00');

    Livewire::actingAs($admin)
        ->test(ChannelPrices::class)
        ->call('selectProduct', $product->id)
        ->set('overrideChannel', 'chat')
        ->set('overrideMode', 'fixed')
        ->set('overrideValue', '9,90')
        ->call('saveOverride')
        ->assertHasNoErrors();

    expect((float) ProductChannelPrice::withoutGlobalScopes()->where('product_id', $product->id)->where('channel', 'chat')->value('value'))->toBe(9.9);

    Livewire::actingAs($admin)
        ->test(ChannelPrices::class)
        ->call('newSchedule')
        ->set('scheduleName', 'Happy Hour')
        ->set('scheduleDays', ['1', '2', '3', '4', '5'])
        ->set('scheduleStart', '17:00')
        ->set('scheduleEnd', '19:00')
        ->set('scheduleChannels', ['pdv'])
        ->set('scheduleItems', [['product_id' => (string) $product->id, 'promo_type' => 'percent_off', 'promo_value' => '150']])
        ->call('saveSchedule')
        ->assertHasErrors('scheduleItems.0.promo_value')
        ->set('scheduleItems', [['product_id' => (string) $product->id, 'promo_type' => 'percent_off', 'promo_value' => '20']])
        ->call('saveSchedule')
        ->assertHasNoErrors();

    $schedule = PriceSchedule::withoutGlobalScopes()->where('company_id', $company->id)->with('items')->sole();
    expect($schedule->channels)->toBe(['pdv'])
        ->and($schedule->items)->toHaveCount(1)
        ->and(resolver()->resolve($product, $branch->id, 'pdv', Carbon::parse('2026-12-18 18:00:00'))->finalCents)->toBe(712); // 890 (regra) - 20%
});

test('tela: 403 sem permissão e 404 com recurso desligado', function () {
    ['company' => $company, 'admin' => $admin] = pdvContext();

    config(['catalog.channel_prices.enabled' => false]);
    Livewire::actingAs($admin)->test(ChannelPrices::class)->assertStatus(404);

    enableChannelPrices();
    $waiter = makeWaiter($company, Branch::withoutGlobalScopes()->where('company_id', $company->id)->first());
    Livewire::actingAs($waiter)->test(ChannelPrices::class)->assertStatus(403);
});
