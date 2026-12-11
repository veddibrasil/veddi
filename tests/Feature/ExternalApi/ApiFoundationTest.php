<?php

use App\Models\ApiCredential;
use App\Models\BranchPause;
use App\Models\Order;
use App\Services\ExternalApi\ApiCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

// ─── Autenticação ─────────────────────────────────────────────────────────────

test('sem chave, chave errada ou revogada responde 401 em JSON', function () {
    $ctx = apiFixture();

    $this->getJson('/api/v1/company')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson('/api/v1/company', ['Authorization' => 'Bearer vdk_errada'])->assertStatus(401);

    app(ApiCredentialService::class)->revokeAll($ctx['company']);
    $this->getJson('/api/v1/company', apiHeaders($ctx))->assertStatus(401);
});

test('só o hash da chave fica no banco e a chave nova revoga a anterior', function () {
    $ctx = apiFixture();
    $row = DB::table('api_credentials')->where('id', $ctx['credential']->id)->first();

    expect($row->token_hash)->toBe(hash('sha256', $ctx['token']))
        ->and(json_encode($row))->not->toContain($ctx['token'])
        ->and($ctx['token'])->toStartWith('vdk_');

    $new = app(ApiCredentialService::class)->issue($ctx['company'], branch: $ctx['branch']);

    $this->getJson('/api/v1/company', apiHeaders($ctx))->assertStatus(401);
    $this->getJson('/api/v1/company', ['Authorization' => 'Bearer '.$new['token']])->assertOk();
    expect(ApiCredential::withoutGlobalScopes()->where('company_id', $ctx['company']->id)->whereNull('revoked_at')->count())->toBe(1);
});

test('API desligada, empresa fora da lista ou inativa responde 403', function () {
    $ctx = apiFixture();

    config(['external_api.enabled' => false]);
    $this->getJson('/api/v1/company', apiHeaders($ctx))->assertStatus(403)->assertJsonPath('error.code', 'forbidden');

    config(['external_api.enabled' => true, 'external_api.company_ids' => [999999]]);
    $this->getJson('/api/v1/company', apiHeaders($ctx))->assertStatus(403);

    config(['external_api.company_ids' => []]);
    $ctx['company']->update(['active' => false]);
    $this->getJson('/api/v1/company', apiHeaders($ctx))->assertStatus(403)->assertJsonPath('error.code', 'company_inactive');
});

test('rota inexistente e validação respondem no formato de erro da API', function () {
    $ctx = apiFixture();

    $this->getJson('/api/v1/nada', apiHeaders($ctx))->assertStatus(404)->assertJsonStructure(['error' => ['code', 'message']]);
    $this->postJson('/api/v1/branches/'.$ctx['branch']->id.'/quote', [], apiHeaders($ctx))
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
});

// ─── Multiempresa ─────────────────────────────────────────────────────────────

test('filial, produto, categoria e pedido de outra empresa respondem 404', function () {
    $a = apiFixture('a');
    $b = apiFixture('b');

    $this->getJson('/api/v1/branches/'.$b['branch']->id, apiHeaders($a))->assertStatus(404)->assertJsonPath('error.code', 'branch_not_found');
    $this->getJson('/api/v1/products/'.$b['product']->id, apiHeaders($a))->assertStatus(404);
    $this->getJson('/api/v1/categories/'.$b['category']->id, apiHeaders($a))->assertStatus(404);
    $this->getJson('/api/v1/branches/'.$b['branch']->id.'/catalog', apiHeaders($a))->assertStatus(404);

    $created = $this->postJson('/api/v1/orders', apiOrderBody($b), apiHeaders($b, ['Idempotency-Key' => 'pedido-b-0001']))->assertStatus(201);
    $this->getJson('/api/v1/orders/'.$created->json('data.id'), apiHeaders($a))->assertStatus(404);
    $this->getJson('/api/v1/orders', apiHeaders($a))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/branches', apiHeaders($a))->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $a['branch']->id);
});

test('pedido do chat da mesma empresa não aparece na API', function () {
    $ctx = apiFixture();
    $created = $this->postJson('/api/v1/orders', apiOrderBody($ctx), apiHeaders($ctx, ['Idempotency-Key' => 'pedido-0001']))->assertStatus(201);
    Order::withoutGlobalScopes()->whereKey($created->json('data.id'))->update(['channel' => 'chat']);

    $this->getJson('/api/v1/orders/'.$created->json('data.id'), apiHeaders($ctx))->assertStatus(404);
    $this->getJson('/api/v1/orders', apiHeaders($ctx))->assertJsonCount(0, 'data');
});

// ─── Loja ─────────────────────────────────────────────────────────────────────

test('loja, filial, status, horários, entrega e formas de pagamento', function () {
    $ctx = apiFixture();
    $branch = $ctx['branch']->id;

    $this->getJson('/api/v1/company', apiHeaders($ctx))->assertOk()
        ->assertJsonPath('data.name', 'Empresa a')->assertJsonPath('data.accepts_orders', true);
    $this->getJson("/api/v1/branches/{$branch}/status", apiHeaders($ctx))->assertOk()
        ->assertJsonPath('data.can_order_now', true)->assertJsonPath('data.paused', false);
    $this->getJson("/api/v1/branches/{$branch}/hours", apiHeaders($ctx))->assertOk();
    $this->getJson("/api/v1/branches/{$branch}/delivery", apiHeaders($ctx))->assertOk()
        ->assertJsonPath('data.fee_type', 'flat');
    $this->postJson("/api/v1/branches/{$branch}/delivery/fee", ['address' => ['street' => 'Rua B', 'number' => '2', 'neighborhood' => 'Centro', 'city' => 'Maringá', 'state' => 'PR']], apiHeaders($ctx))
        ->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.fee', 5);

    $methods = $this->getJson("/api/v1/branches/{$branch}/payment-methods?order_type=pickup", apiHeaders($ctx))->assertOk()
        ->json('data.order_types.pickup');
    expect(collect($methods)->pluck('code')->all())->toBe(['cash', 'card_on_receipt', 'pix_on_receipt', 'pix_online']);
});

test('pausa da filial aparece no status e recusa a cotação', function () {
    $ctx = apiFixture();
    BranchPause::withoutGlobalScopes()->create([
        'company_id' => $ctx['company']->id, 'branch_id' => $ctx['branch']->id,
        'reason' => 'Manutenção', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
    ]);

    $this->getJson('/api/v1/branches/'.$ctx['branch']->id.'/status', apiHeaders($ctx))
        ->assertJsonPath('data.paused', true)->assertJsonPath('data.can_order_now', false);
    $this->postJson('/api/v1/branches/'.$ctx['branch']->id.'/quote', apiOrderBody($ctx), apiHeaders($ctx))
        ->assertOk()->assertJsonPath('data.valid', false)->assertJsonPath('data.errors.0.code', 'branch_paused');
});

test('meta lista status, formas, erros e eventos', function () {
    $ctx = apiFixture();

    $meta = $this->getJson('/api/v1/meta', apiHeaders($ctx))->assertOk()->json('data');

    expect($meta['api_version'])->toBe('1.0.0')
        ->and(collect($meta['payment_methods'])->pluck('code')->all())->toContain('pix_online')
        ->and(collect($meta['error_codes'])->pluck('code')->all())->toContain('price_changed')
        ->and(collect($meta['statuses'])->firstWhere('code', 'delivered')['final'])->toBeTrue()
        ->and(collect($meta['webhook_events'])->pluck('event')->all())->toContain('order.accepted');
});

test('erro de negócio não vai pro log e erro inesperado não leva o corpo da requisição', function () {
    $ctx = apiFixture('log');
    \Illuminate\Support\Facades\Log::spy();

    $this->postJson('/api/v1/orders', apiOrderBody($ctx, ['expected_total' => 1]), apiHeaders($ctx, ['Idempotency-Key' => 'pedido-log-0001']))
        ->assertStatus(409);
    \Illuminate\Support\Facades\Log::shouldNotHaveReceived('error');

    $request = \Illuminate\Http\Request::create('/api/v1/orders', 'POST', ['customer' => ['name' => 'Ana', 'tax_id' => '12345678909']]);
    app()->instance('request', $request);
    $context = (fn () => $this->context())->call(app(\App\Exceptions\Handler::class));

    expect($context['input'])->toBe(['external_api' => '[redacted]']);
});
