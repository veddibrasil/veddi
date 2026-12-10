<?php

use App\Livewire\Admin\Settings\ApiIntegrationSettings;
use App\Models\ApiCredential;
use App\Models\ApiWebhookDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

require_once __DIR__.'/helpers.php';

function apiAdmin(array $ctx, string $role = 'company_admin'): User
{
    $user = User::factory()->create();
    $user->companies()->attach($ctx['company']->id, ['role' => $role, 'branch_id' => $role === 'company_admin' ? null : $ctx['branch']->id]);

    return $user;
}

test('só company_admin abre a tela; com a API desligada ela some', function () {
    $ctx = apiFixture();

    $this->actingAs(apiAdmin($ctx))->get(route('admin.settings.api'))->assertOk()->assertSee('API de pedidos (WhatsApp)');
    $this->actingAs(apiAdmin($ctx, 'branch_manager'))->get(route('admin.settings.api'))->assertForbidden();

    config(['external_api.enabled' => false]);
    $this->actingAs(apiAdmin($ctx))->get(route('admin.settings.api'))->assertNotFound();
});

test('gerar mostra a chave uma vez; no banco só o hash; a chave funciona na API', function () {
    $ctx = apiFixture();
    app(\App\Services\ExternalApi\ApiCredentialService::class)->revokeAll($ctx['company']);
    $this->actingAs(apiAdmin($ctx));

    $component = Livewire::test(ApiIntegrationSettings::class)->call('generate');
    $token = $component->get('plainToken');

    expect($token)->toStartWith('vdk_')
        ->and(DB::table('api_credentials')->where('token_hash', hash('sha256', $token))->exists())->toBeTrue()
        ->and(DB::table('api_credentials')->get()->toJson())->not->toContain($token);
    $component->assertSee($token);

    // Nova visita à tela: a chave não aparece mais.
    Livewire::test(ApiIntegrationSettings::class)->assertDontSee($token)->assertSee(substr($token, 0, 12));

    $this->getJson('/api/v1/company', ['Authorization' => 'Bearer '.$token])->assertOk();
});

test('revogar corta o acesso', function () {
    $ctx = apiFixture();
    $this->actingAs(apiAdmin($ctx));

    Livewire::test(ApiIntegrationSettings::class)->call('revoke')->assertSee('Sem chave');

    $this->getJson('/api/v1/company', apiHeaders($ctx))->assertStatus(401);
});

test('webhook: recusa URL insegura em produção, mostra o segredo uma vez e envia teste', function () {
    Queue::fake();
    $ctx = apiFixture();
    $this->actingAs(apiAdmin($ctx));

    config(['external_api.webhooks.allow_private_hosts' => false]);
    Livewire::test(ApiIntegrationSettings::class)
        ->set('webhookUrl', 'http://127.0.0.1/hook')->call('saveWebhook')->assertHasErrors('webhookUrl');

    config(['external_api.webhooks.allow_private_hosts' => true]);
    $component = Livewire::test(ApiIntegrationSettings::class)
        ->set('webhookUrl', 'https://hooks.example.com/veddi')->call('saveWebhook')->assertHasNoErrors();
    $secret = $component->get('plainSecret');

    expect($secret)->not->toBeEmpty()
        ->and(DB::table('api_credentials')->value('webhook_secret'))->not->toBe($secret)
        ->and(ApiCredential::withoutGlobalScopes()->first()->webhook_secret)->toBe($secret);

    $component->call('sendPing');
    expect(ApiWebhookDelivery::withoutGlobalScopes()->where('event', 'ping')->count())->toBe(1);
    $component->assertSee('ping');
});

test('reenviar só alcança envios da própria empresa', function () {
    Queue::fake();
    $a = apiFixture('a');
    $b = apiFixture('b');
    $other = ApiWebhookDelivery::withoutGlobalScopes()->create([
        'api_credential_id' => $b['credential']->id, 'company_id' => $b['company']->id, 'event' => 'ping',
        'event_key' => 'ping:x', 'delivery_id' => (string) Str::uuid(), 'payload' => [], 'status' => 'failed',
    ]);

    app()->instance('current.company', $a['company']);
    $this->actingAs(apiAdmin($a));
    Livewire::test(ApiIntegrationSettings::class)->call('retry', $other->id);

    expect($other->fresh()->status)->toBe('failed');
    Queue::assertNothingPushed();
});

test('card da API aparece no hub de integrações', function () {
    $ctx = apiFixture();

    $this->actingAs(apiAdmin($ctx))->get(route('admin.integrations.index'))->assertOk()
        ->assertSee('API de pedidos (WhatsApp)')->assertSee('Chave ativa');
});
