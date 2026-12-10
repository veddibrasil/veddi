<?php

use App\Services\ExternalApi\ApiMeta;
use App\Services\ExternalApi\WebhookDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

uses(RefreshDatabase::class);

function openApiSpec(): array
{
    return Yaml::parseFile(base_path('docs/openapi/api-v1.yaml'));
}

/** @return list<string> "GET /orders/{order}" */
function apiRouteSignatures(): array
{
    $signatures = [];

    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }

        $path = '/'.substr($route->uri(), strlen('api/v1/'));

        foreach ($route->methods() as $method) {
            if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                continue;
            }
            $signatures[] = $method.' '.$path;
        }
    }

    sort($signatures);

    return array_values(array_unique($signatures));
}

/** @return list<string> */
function openApiSignatures(array $spec): array
{
    $signatures = [];

    foreach ($spec['paths'] as $path => $item) {
        foreach (array_keys($item) as $method) {
            if (in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                $signatures[] = strtoupper($method).' '.$path;
            }
        }
    }

    sort($signatures);

    return $signatures;
}

it('documents every api route in the OpenAPI spec and nothing else', function () {
    expect(openApiSignatures(openApiSpec()))->toBe(apiRouteSignatures());
});

it('keeps OpenAPI references resolvable', function () {
    $spec = openApiSpec();
    $raw = file_get_contents(base_path('docs/openapi/api-v1.yaml'));

    preg_match_all("~\\\$ref: '?#/components/(\\w+)/([\\w.-]+)'?~", $raw, $matches, PREG_SET_ORDER);

    expect($matches)->not->toBeEmpty();

    foreach ($matches as [, $section, $name]) {
        expect($spec['components'][$section] ?? [])->toHaveKey($name);
    }
});

it('lists every error code and webhook event in the spec', function () {
    $raw = file_get_contents(base_path('docs/openapi/api-v1.yaml'));

    foreach (array_keys(ApiMeta::ERROR_CODES) as $code) {
        expect($raw)->toContain($code);
    }

    foreach (array_keys(WebhookDispatcher::EVENTS) as $event) {
        expect($raw)->toContain($event);
    }
});

it('serves the public docs page without login', function () {
    $this->get('/docs/api')
        ->assertOk()
        ->assertSee('API de pedidos para atendimento por WhatsApp')
        ->assertSee('price_changed')
        ->assertSee('order.accepted')
        ->assertSee(url('/api/v1'));
});

it('serves the OpenAPI spec without a key', function () {
    $response = $this->get('/api/v1/openapi.yaml')->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('yaml');
    expect(Yaml::parse($response->getContent())['openapi'])->toStartWith('3.1');
});
