<?php

use App\Jobs\SendApiWebhookJob;
use App\Models\ApiWebhookDelivery;
use App\Models\BranchPause;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Services\ExternalApi\ApiCredentialService;
use App\Services\ExternalApi\WebhookDispatcher;
use App\Services\ExternalApi\WebhookSigner;
use App\Services\ExternalApi\WebhookUrlGuard;
use App\Services\Order\ChatOrderAcceptance;
use App\Services\Order\MenuCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

/** Fixture com webhook configurado; devolve também o segredo. */
function apiWithWebhook(string $suffix = 'a', string $url = 'https://hooks.example.com/veddi'): array
{
    $ctx = apiFixture($suffix);
    $secret = app(ApiCredentialService::class)->updateWebhookUrl($ctx['credential'], $url);

    return $ctx + ['secret' => $secret];
}

function apiDeliveries(?string $event = null)
{
    return ApiWebhookDelivery::withoutGlobalScopes()->when($event, fn ($q) => $q->where('event', $event))->orderBy('id')->get();
}

function apiRunDelivery(ApiWebhookDelivery $delivery): void
{
    (new SendApiWebhookJob($delivery->id))->handle(app(WebhookUrlGuard::class));
}

test('pedido criado gera order.created assinado com HMAC sobre timestamp e corpo', function () {
    Queue::fake();
    Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
    $ctx = apiWithWebhook();

    $created = $this->postJson('/api/v1/orders', apiOrderBody($ctx), apiHeaders($ctx, ['Idempotency-Key' => 'pedido-0001']))->assertStatus(201);

    $delivery = apiDeliveries('order.created')->sole();
    Queue::assertPushed(SendApiWebhookJob::class, fn ($job) => $job->deliveryId === $delivery->id);
    apiRunDelivery($delivery);

    Http::assertSent(function (HttpRequest $request) use ($ctx, $created) {
        $timestamp = (int) $request->header('X-Veddi-Timestamp')[0];
        $payload = json_decode($request->body(), true);

        return $request->header('X-Veddi-Event')[0] === 'order.created'
            && WebhookSigner::verify($ctx['secret'], $timestamp, $request->body(), $request->header('X-Veddi-Signature')[0])
            && $payload['data']['order']['id'] === $created->json('data.id')
            && $payload['data']['order']['totals']['total'] == 59;
    });
    expect($delivery->fresh()->status)->toBe('sent')->and($delivery->fresh()->response_code)->toBe(204);
});

test('aceite, etapas e cancelamento geram um evento cada, sem duplicar', function () {
    Queue::fake();
    $ctx = apiWithWebhook();
    $id = $this->postJson('/api/v1/orders', apiOrderBody($ctx), apiHeaders($ctx, ['Idempotency-Key' => 'pedido-0001']))->json('data.id');
    $order = Order::withoutGlobalScopes()->findOrFail($id);

    app(ChatOrderAcceptance::class)->accept($order, User::factory()->create(['is_super_admin' => true]));
    $order->refresh()->update(['status' => 'ready']);
    $order->update(['status' => 'out_for_delivery']);
    $order->update(['status' => 'delivered']);
    // Mesmo status de novo não gera outro envio.
    app(WebhookDispatcher::class)->forOrder($order, 'order.status_changed');

    expect(apiDeliveries()->pluck('event')->filter(fn ($e) => str_starts_with($e, 'order.'))->values()->all())->toBe([
        'order.created', 'order.accepted', 'order.status_changed', 'order.status_changed', 'order.status_changed',
    ]);

    $second = $this->postJson('/api/v1/orders', apiOrderBody($ctx), apiHeaders($ctx, ['Idempotency-Key' => 'pedido-0002']))->json('data.id');
    $this->postJson("/api/v1/orders/{$second}/cancel", [], apiHeaders($ctx))->assertOk();

    expect(apiDeliveries('order.cancelled')->sole()->payload['data']['order']['status'])->toBe('cancelled');
});

test('5xx e falta de conexão reenviam depois; 4xx marca falha sem retentar', function () {
    Queue::fake();
    $ctx = apiWithWebhook();
    $delivery = app(WebhookDispatcher::class)->ping($ctx['credential']);

    Http::fake(['hooks.example.com/*' => Http::sequence()->push('erro', 503)->push('não', 410)]);
    expect(fn () => apiRunDelivery($delivery))->toThrow(RuntimeException::class);
    expect($delivery->fresh())->status->toBe('pending')->response_code->toBe(503)->attempts->toBe(1)
        ->and($delivery->fresh()->next_attempt_at)->not->toBeNull();

    $other = app(WebhookDispatcher::class)->ping($ctx['credential']);
    apiRunDelivery($other);
    expect($other->fresh())->status->toBe('failed')->response_code->toBe(410);
});

test('só pedidos do canal whatsapp e só com webhook configurado', function () {
    Queue::fake();
    $ctx = apiFixture();

    $this->postJson('/api/v1/orders', apiOrderBody($ctx), apiHeaders($ctx, ['Idempotency-Key' => 'pedido-0001']))->assertStatus(201);
    expect(apiDeliveries())->toHaveCount(0);

    app(ApiCredentialService::class)->updateWebhookUrl($ctx['credential'], 'https://hooks.example.com/veddi');
    $id = $this->postJson('/api/v1/orders', apiOrderBody($ctx), apiHeaders($ctx, ['Idempotency-Key' => 'pedido-0002']))->json('data.id');
    Order::withoutGlobalScopes()->whereKey($id)->update(['channel' => 'chat']);
    Order::withoutGlobalScopes()->findOrFail($id)->update(['status' => 'delivered']);

    expect(apiDeliveries()->pluck('event')->filter(fn ($e) => str_starts_with($e, 'order.'))->values()->all())->toBe(['order.created']);
});

test('SSRF: em produção só https público; IP interno e nome que resolve para rede interna são recusados', function () {
    config(['external_api.webhooks.allow_private_hosts' => false]);
    $guard = new class extends WebhookUrlGuard
    {
        protected function resolve(string $host): array
        {
            return $host === 'interno.example.com' ? ['10.0.0.5'] : ['93.184.216.34'];
        }
    };

    expect($guard->refusal('http://hooks.example.com/x'))->toBe('Use uma URL https.')
        ->and($guard->refusal('https://127.0.0.1/x'))->toBe('A URL aponta para um endereço interno.')
        ->and($guard->refusal('https://169.254.169.254/latest'))->toBe('A URL aponta para um endereço interno.')
        ->and($guard->refusal('https://interno.example.com/x'))->toBe('A URL aponta para um endereço interno.')
        ->and($guard->refusal('https://user:pass@hooks.example.com/x'))->not->toBeNull()
        ->and($guard->refusal('https://hooks.example.com/x'))->toBeNull();

    // O envio confere de novo (o DNS pode ter mudado depois de salvar).
    Queue::fake();
    $ctx = apiWithWebhook('a', 'https://127.0.0.1/hook');
    $delivery = app(WebhookDispatcher::class)->ping($ctx['credential']);
    Http::fake();
    apiRunDelivery($delivery);

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe('failed');
});

test('cardápio, cupom e pausa da filial geram eventos de empresa agrupados', function () {
    Queue::fake();
    $ctx = apiWithWebhook();

    app(MenuCache::class)->forgetBranch($ctx['branch']->id);
    app(MenuCache::class)->forgetBranch($ctx['branch']->id);

    Coupon::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'code' => 'NOVO', 'name' => 'Novo', 'type' => 'fixed', 'discount_value' => 5, 'active' => true,
    ]);

    BranchPause::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id,
        'reason' => 'Falta de gás', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(),
    ]);

    $events = apiDeliveries()->pluck('event');
    expect($events->filter(fn ($e) => $e === 'catalog.updated'))->toHaveCount(1)
        ->and($events->all())->toContain('coupon.updated', 'branch.paused')
        ->and(apiDeliveries('catalog.updated')->sole()->payload['data']['branch_id'])->toBe($ctx['branch']->id);

    // Venda que só baixa o estoque (o produto segue vendável) não vira catalog.updated.
    $this->travel(2)->minutes();
    \Illuminate\Support\Facades\DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['track_stock' => 1, 'quantity' => 9]);
    app(MenuCache::class)->forgetBranch($ctx['branch']->id);
    $this->travel(2)->minutes();
    \Illuminate\Support\Facades\DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['quantity' => 8]);
    app(MenuCache::class)->forgetBranch($ctx['branch']->id);
    expect(apiDeliveries('catalog.updated'))->toHaveCount(2);

    // Acabou o estoque: some do cardápio, avisa.
    $this->travel(2)->minutes();
    \Illuminate\Support\Facades\DB::table('branch_product')->where('product_id', $ctx['product']->id)->update(['quantity' => 0]);
    app(MenuCache::class)->forgetBranch($ctx['branch']->id);
    expect(apiDeliveries('catalog.updated'))->toHaveCount(3);

    // Outra empresa sem webhook não recebe nada.
    $b = apiFixture('b');
    app(MenuCache::class)->forgetBranch($b['branch']->id);
    expect(apiDeliveries()->where('company_id', $b['company']->id))->toHaveCount(0);
});

test('depois que o parceiro leu o cardápio, invalidar o cache sem mudança não gera catalog.updated', function () {
    Queue::fake();
    $ctx = apiWithWebhook('c');

    $this->getJson("/api/v1/branches/{$ctx['branch']->id}/catalog", apiHeaders($ctx))->assertOk();
    app(MenuCache::class)->forgetBranch($ctx['branch']->id);
    expect(apiDeliveries('catalog.updated'))->toHaveCount(0);

    $this->travel(2)->minutes();
    $ctx['product']->update(['price' => 27.0]);
    app(MenuCache::class)->forgetBranch($ctx['branch']->id);
    expect(apiDeliveries('catalog.updated'))->toHaveCount(1);
});
