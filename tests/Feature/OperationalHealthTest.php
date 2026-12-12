<?php

use App\Jobs\RecordOperationalHeartbeat;
use App\Services\OperationalHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array', 'operations.enabled' => true, 'operations.queues' => ['critical', 'default']]);
    $this->freezeTime();
});

test('health rejects a missing or stopped worker even when the queue connection is available', function () {
    Cache::put('operations:scheduler', now()->timestamp);
    (new RecordOperationalHeartbeat('critical'))->handle();
    $this->getJson('/health')->assertStatus(503)->assertJsonPath('checks.worker_default', 'stale');
    (new RecordOperationalHeartbeat('default'))->handle();
    $this->getJson('/health')->assertOk()->assertJsonPath('checks.worker_default', 'ok');
    $this->travel(301)->seconds();
    $this->getJson('/health')->assertStatus(503)->assertJsonPath('checks.scheduler', 'stale')->assertJsonPath('checks.worker_critical', 'stale');
});

test('scheduler dispatches a real queued probe per configured queue', function () {
    Queue::fake();
    $this->artisan('operations:heartbeat')->assertSuccessful();
    expect(Cache::get('operations:scheduler'))->toBe(now()->timestamp);
    Queue::assertPushedOn('critical', RecordOperationalHeartbeat::class);
    Queue::assertPushedOn('default', RecordOperationalHeartbeat::class);
    Queue::assertPushed(RecordOperationalHeartbeat::class, 2);
    expect(Cache::get('operations:worker:critical'))->toBeNull();
});

test('stale alerts are throttled and a recovered worker can alert again', function () {
    config(['operations.queues' => ['critical']]);
    Cache::put('operations:scheduler', now()->timestamp);
    Log::spy();
    $health = app(OperationalHealth::class);
    $health->checks();
    $health->checks();
    Log::shouldHaveReceived('critical')->once();
    (new RecordOperationalHeartbeat('critical'))->handle();
    $health->checks();
    Cache::forget('operations:worker:critical');
    $health->checks();
    Log::shouldHaveReceived('critical')->twice();
});

test('monitoring remains opt in until deployment wiring is configured', function () {
    config(['operations.enabled' => false]);
    expect(app(OperationalHealth::class)->checks())->toBe([]);
    $this->getJson('/health')->assertOk()->assertJsonMissingPath('checks.scheduler');
});
