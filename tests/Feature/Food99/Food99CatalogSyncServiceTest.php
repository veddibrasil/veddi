<?php

use App\Jobs\CheckFood99CatalogTaskJob;
use App\Jobs\SetFood99ItemStatusJob;
use App\Jobs\SyncFood99CatalogJob;
use App\Models\CompanyNotification;
use App\Models\Food99WebhookEvent;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Services\Food99\Food99CatalogSyncService;
use App\Services\Order\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function food99OptionGroup(Product $product, array $attributes = [], array $options = [['name' => 'Catupiry', 'additional_price' => 2.5, 'max_qty' => 1]]): ProductOptionGroup
{
    $group = ProductOptionGroup::create(array_merge([
        'company_id' => $product->company_id,
        'name' => 'Recheio extra',
        'total_qty' => 2,
        'min_qty' => 1,
        'fixed' => false,
        'allow_skip' => false,
        'sort_order' => 1,
    ], $attributes));
    DB::table('option_group_product')->insert(['product_id' => $product->id, 'product_option_group_id' => $group->id]);

    foreach ($options as $i => $option) {
        ProductOption::create(array_merge(['product_option_group_id' => $group->id, 'active' => true, 'default_qty' => 0, 'sort_order' => $i + 1], $option));
    }

    return $group;
}

function food99Catalog(): Food99CatalogSyncService
{
    return app(Food99CatalogSyncService::class);
}

it('monta o cardápio V3 com ids determinísticos, centavos e complementos como itens', function () {
    $ctx = food99Context();
    $ctx['product']->update(['description' => '<p>Massa <b>crocante</b></p>', 'promo_price_enabled' => true, 'promo_price_type' => 'fixed', 'promo_price_value' => 7.00]);
    $group = food99OptionGroup($ctx['product']);
    $option = $group->options()->first();

    $built = food99Catalog()->buildMenu($ctx['integration']);
    $menu = $built['menu'];
    $items = collect($menu['items'])->keyBy('app_item_id');

    expect($built['issues'])->toBe([])
        ->and($menu['menus'][0]['app_menu_id'])->toBe('veddi-m'.$ctx['branch']->id)
        ->and($menu['categories'][0])->toMatchArray(['app_category_id' => 'veddi-c'.$ctx['category']->id, 'category_name' => 'Salgados', 'app_item_ids' => ['veddi-p'.$ctx['product']->id]])
        ->and($items['veddi-p'.$ctx['product']->id])->toMatchArray([
            'item_name' => 'Coxinha',
            'short_desc' => 'Massa crocante',
            'price' => 800,
            'activity_price' => 700,
            'status' => 1,
            'is_sold_separately' => true,
            'app_modifier_group_ids' => ['veddi-g'.$group->id],
        ])
        ->and($items['veddi-o'.$option->id])->toMatchArray(['item_name' => 'Catupiry', 'price' => 250, 'is_sold_separately' => false])
        ->and($menu['modifier_groups'][0])->toMatchArray([
            'app_modifier_group_id' => 'veddi-g'.$group->id,
            'is_required' => 1,
            'quantity_min_permitted' => 1,
            'quantity_max_permitted' => 2,
            'buy_mode' => 0,
            'app_mg_items' => [['app_item_id' => 'veddi-o'.$option->id, 'price' => 250, 'purchase_limit' => 1]],
        ]);
});

it('deixa fora o produto com pendência e marca indisponível o sem estoque', function () {
    $ctx = food99Context();
    $nomeLongo = Product::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'product_category_id' => $ctx['category']->id, 'name' => str_repeat('a', 181), 'price' => 5, 'active' => true, 'available_in_99food' => true,
    ]);
    DB::table('branch_product')->insert(['branch_id' => $ctx['branch']->id, 'product_id' => $nomeLongo->id, 'available' => 1]);
    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['track_stock' => true, 'quantity' => 0]);
    $foraDoCanal = Product::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'product_category_id' => $ctx['category']->id, 'name' => 'Só no chat', 'price' => 5, 'active' => true, 'available_in_99food' => false,
    ]);
    DB::table('branch_product')->insert(['branch_id' => $ctx['branch']->id, 'product_id' => $foraDoCanal->id, 'available' => 1]);

    $built = food99Catalog()->buildMenu($ctx['integration']);

    expect($built['issues'][$nomeLongo->id])->toContain('180 caracteres')
        ->and($built['products'])->toBe([$ctx['product']->id])
        ->and(collect($built['menu']['items'])->firstWhere('app_item_id', 'veddi-p'.$ctx['product']->id)['status'])->toBe(2);
});

it('envia o cardápio e aplica o resultado da task recebido no callback', function () {
    // A URL da foto vem do disco s3; sem isto o resultado muda conforme o .env (o CI não tem AWS_URL).
    config(['filesystems.disks.s3.url' => 'https://veddi.s3.amazonaws.com']);
    $ctx = food99Context();
    $outro = Product::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'product_category_id' => $ctx['category']->id, 'name' => 'Kibe', 'price' => 6, 'active' => true, 'available_in_99food' => true, 'image_path' => 'produtos/kibe.webp',
    ]);
    DB::table('branch_product')->insert(['branch_id' => $ctx['branch']->id, 'product_id' => $outro->id, 'available' => 1]);
    Http::fake(['*/v3/item/item/upload' => Http::response(food99Ok(['taskID' => 9100000000000000001]), 200)]);

    $result = food99Catalog()->upload($ctx['integration']);

    expect($result['task_id'])->toBe('9100000000000000001')
        ->and($ctx['integration']->fresh()->catalog_sync_status)->toBe('running')
        ->and(DB::table('branch_product')->where('product_id', $outro->id)->value('food99_sync_error'))->toContain('JPG ou PNG');

    postFood99Webhook($this, food99Callback($ctx['integration'], 'uploadMenuTaskStatus', [
        'taskID' => 9100000000000000001,
        'status' => 5,
        'operationList' => [
            ['operationType' => 'itemUpdate', 'successList' => [['appItemID' => 'veddi-p'.$ctx['product']->id]], 'failedList' => [['appItemID' => 'veddi-p'.$outro->id, 'reason' => 'price invalid']]],
        ],
    ]))->assertOk();

    $integration = $ctx['integration']->fresh();
    expect($integration->catalog_sync_status)->toBe('partial')
        ->and($integration->catalog_synced_at)->not->toBeNull()
        ->and(DB::table('branch_product')->where('product_id', $ctx['product']->id)->value('food99_sync_status'))->toBe('synced')
        ->and(DB::table('branch_product')->where('product_id', $outro->id)->value('food99_sync_status'))->toBe('failed')
        ->and(DB::table('branch_product')->where('product_id', $outro->id)->value('food99_sync_error'))->toContain('price invalid')
        ->and(Food99WebhookEvent::sole()->status)->toBe('processed');
});

it('ignora resultado de task antiga', function () {
    $ctx = food99Context(integration: ['catalog_task_id' => '2']);

    expect(food99Catalog()->applyTaskResult($ctx['integration'], '1', 1, []))->toBeFalse()
        ->and($ctx['integration']->fresh()->catalog_sync_status)->toBeNull();
});

it('ignora a task consultada quando um upload novo saiu no meio da consulta', function () {
    $ctx = food99Context(integration: ['catalog_task_id' => '1', 'catalog_sync_status' => 'running']);
    $consultada = $ctx['integration']->fresh();
    $ctx['integration']->update(['catalog_task_id' => '2']);

    expect(food99Catalog()->applyTaskResult($consultada, '1', 1, []))->toBeFalse()
        ->and($ctx['integration']->fresh()->catalog_sync_status)->toBe('running');
});

it('aplica o resultado da task pela consulta agendada', function () {
    $ctx = food99Context(integration: ['catalog_task_id' => '1', 'catalog_sync_status' => 'running', 'catalog_queued_at' => now()->subMinutes(2)]);
    Http::fake(['*' => Http::response(food99Ok(['status' => 1, 'operationList' => []]), 200)]);

    (new CheckFood99CatalogTaskJob($ctx['integration']->id))->handle(food99Catalog());

    expect($ctx['integration']->fresh()->catalog_sync_status)->toBe('success');
});

it('mantém o upload em andamento dentro do prazo', function () {
    $ctx = food99Context(integration: ['catalog_task_id' => '1', 'catalog_sync_status' => 'running', 'catalog_queued_at' => now()->subMinutes(29)]);
    Http::fake(['*' => Http::response(food99Ok(['status' => 0]), 200)]);

    (new CheckFood99CatalogTaskJob($ctx['integration']->id))->handle(food99Catalog());

    expect($ctx['integration']->fresh()->catalog_sync_status)->toBe('running')
        ->and($ctx['integration']->fresh()->isCatalogSyncing())->toBeTrue();
});

it('encerra o upload sem resultado no prazo, liberando o envio e avisando a loja', function (array $resposta) {
    $ctx = food99Context(integration: ['catalog_task_id' => '1', 'catalog_sync_status' => 'running', 'catalog_queued_at' => now()->subMinutes(31)]);
    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['food99_sync_status' => 'pending']);
    Http::fake(['*' => Http::response(...$resposta)]);

    (new CheckFood99CatalogTaskJob($ctx['integration']->id))->handle(food99Catalog());

    $integration = $ctx['integration']->fresh();
    expect($integration->catalog_sync_status)->toBe('failed')
        ->and($integration->isCatalogSyncing())->toBeFalse()
        ->and(DB::table('branch_product')->where('product_id', $ctx['product']->id)->value('food99_sync_status'))->toBe('failed')
        ->and(CompanyNotification::withoutGlobalScopes()->where('company_id', $ctx['company']->id)->where('type', 'food99_alert')->exists())->toBeTrue();
})->with([
    'a 99 segue dizendo que processa' => [[['errno' => 0, 'errmsg' => 'ok', 'data' => ['status' => 0]], 200]],
    'a consulta falha' => [[['errno' => 10001, 'errmsg' => 'erro'], 200]],
]);

it('só envia automaticamente depois que o restaurante publica o cardápio', function () {
    $ctx = food99Context(integration: ['catalog_published_at' => null]);
    Http::fake(['*' => Http::response(food99Ok(['taskID' => 1]), 200)]);

    (new SyncFood99CatalogJob($ctx['branch']->id))->handle(food99Catalog());
    Http::assertNothingSent();

    (new SyncFood99CatalogJob($ctx['branch']->id, publish: true))->handle(food99Catalog());
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v3/item/item/upload'));
    expect($ctx['integration']->fresh()->catalog_published_at)->not->toBeNull();
});

it('pausa o item na 99 em tempo real quando o produto é desativado', function () {
    $ctx = food99Context();
    Http::fake(['*' => Http::response(food99Ok(), 200)]);

    $ctx['product']->update(['active' => false]);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v3/item/item/updateItemStatus')
        && $r['app_item_ids'] === ['veddi-p'.$ctx['product']->id] && $r['status'] === 2);
});

it('tenta de novo com o status atual quando a 99Food recusa o item apesar do errno zero', function () {
    $ctx = food99Context();
    $itemId = 'veddi-p'.$ctx['product']->id;
    $pivot = DB::table('branch_product')->where('branch_id', $ctx['branch']->id)->where('product_id', $ctx['product']->id);
    $pivot->update(['available' => false, 'paused_at' => now()]);

    Http::fake([
        '*/v3/item/item/updateItemStatus' => Http::sequence()
            ->push(food99Ok(['success' => [], 'failed' => [$itemId]]))
            ->push(food99Ok(['success' => [$itemId], 'failed' => []])),
    ]);
    $job = new SetFood99ItemStatusJob($ctx['branch']->id, [$ctx['product']->id]);

    expect(fn () => $job->handle(food99Catalog()))
        ->toThrow(\App\Exceptions\Food99ApiException::class, $itemId);

    $pivot->update(['available' => true, 'paused_at' => null]);
    $job->handle(food99Catalog());

    expect(Http::recorded()->map(fn ($pair) => $pair[0]['status'])->all())->toBe([2, 1]);
});

it('tira o item de venda quando o estoque zera pelo pedido', function () {
    $ctx = food99Context();
    DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['track_stock' => true, 'quantity' => 2]);
    Http::fake(['*' => Http::response(food99Ok(), 200)]);

    app(StockService::class)->setQuantity($ctx['branch'], $ctx['product'], 0, 'Contagem');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v3/item/item/updateItemStatus') && $r['status'] === 2);
});

it('99Food respeita a pausa própria nos dois envios e continua vendendo na pausa só do sistema', function () {
    $ctx = food99Context();
    $pivot = DB::table('branch_product')->where('branch_id', $ctx['branch']->id)->where('product_id', $ctx['product']->id);
    $pivot->update(['system_paused_at' => now(), 'food99_paused_at' => now()]);
    Http::fake(['*' => Http::response(food99Ok(), 200)]);

    $catalog = food99Catalog();
    expect($catalog->buildMenu($ctx['integration'])['menu']['items'][0]['status'])->toBe(2);
    $job = new SetFood99ItemStatusJob($ctx['branch']->id, [$ctx['product']->id]);
    $job->handle($catalog);
    $pivot->update(['food99_paused_at' => null]);
    $job->handle($catalog);

    expect(Http::recorded()->map(fn ($pair) => $pair[0]['status'])->all())->toBe([2, 1]);
});

it('não mexe na 99 de outra empresa ao pausar produto', function () {
    $a = food99Context('A');
    $b = food99Context('B');
    Http::fake(['*' => Http::response(food99Ok(), 200)]);

    $a['product']->update(['active' => false]);

    Http::assertSent(fn (Request $r) => $r['auth_token'] === 'token-99-A');
    Http::assertNotSent(fn (Request $r) => $r['auth_token'] === 'token-99-B');
});

it('pausa o item na 99 na hora quando o produto sai do canal e volta a vender ao retornar', function () {
    $ctx = food99Context();
    // O upload completo (debounce) é de reforço e roda à parte; aqui só o status em tempo real.
    \Illuminate\Support\Facades\Queue::fake([SyncFood99CatalogJob::class]);
    Http::fake(['*' => Http::response(food99Ok(), 200)]);

    $ctx['product']->update(['available_in_99food' => false]);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v3/item/item/updateItemStatus')
        && $r['app_item_ids'] === ['veddi-p'.$ctx['product']->id] && $r['status'] === 2);

    $ctx['product']->update(['available_in_99food' => true]);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v3/item/item/updateItemStatus')
        && $r['app_item_ids'] === ['veddi-p'.$ctx['product']->id] && $r['status'] === 1);
});

it('o formulário do produto pausa na 99 na hora ao desativar ou tirar do canal', function () {
    $ctx = food99Context();
    $admin = \App\Models\User::factory()->create();
    $ctx['company']->users()->attach($admin->id, ['role' => 'company_admin']);
    \Illuminate\Support\Facades\Queue::fake();

    \Livewire\Livewire::actingAs($admin)->test(\App\Livewire\Admin\Products\Form::class, ['product' => $ctx['product']->fresh()])
        ->set('available_in_99food', false)
        ->call('save')->assertHasNoErrors();

    \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SetFood99ItemStatusJob::class, fn ($job) => $job->branchId === $ctx['branch']->id && $job->productIds === [$ctx['product']->id] && ! $job->disable);
});
