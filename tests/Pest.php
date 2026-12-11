<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/*
|--------------------------------------------------------------------------
| PDV helpers
|--------------------------------------------------------------------------
|
| Compartilhados entre TerminalTest (venda direta) e TabTerminalTest
| (mesa/comanda) — cada arquivo precisa rodar isoladamente, então os
| helpers ficam aqui em vez de redeclarados em cada um.
|
*/

function pdvContext(): array
{
    $company = \App\Models\Company::create([
        'name' => 'PDV Teste',
        'slug' => 'pdv-teste-'.uniqid(),
        'order_prefix' => 'PDV',
        'active' => true,
        'plan' => 'pro',
        'pdv_module_enabled' => true,
        'waiter_module_enabled' => true,
    ]);

    app()->instance('current.company', $company);

    $branch = \App\Models\Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Balcão',
        'address' => 'Rua A, 1',
        'city' => 'SP',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $category = \App\Models\ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Salgados',
        'active' => true,
        'sort_order' => 1,
    ]);

    $product = \App\Models\Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Coxinha',
        'price' => 8.00,
        'active' => true,
        'sort_order' => 1,
    ]);

    \Illuminate\Support\Facades\DB::table('branch_product')->insert([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'available' => 1,
    ]);

    $admin = \App\Models\User::factory()->create(['is_super_admin' => true]);

    \App\Models\PdvCashSession::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'user_id' => $admin->id,
        'opening_amount' => 0,
    ]);

    return compact('company', 'branch', 'category', 'product', 'admin');
}

/** Usuário com papel garçom: só `pdv.waiter_operate`, sem `pdv.operate`, restrito à filial informada. */
function makeWaiter(\App\Models\Company $company, \App\Models\Branch $branch): \App\Models\User
{
    $permission = \App\Models\Permission::firstOrCreate(
        ['name' => 'pdv.waiter_operate'],
        ['group' => 'pdv', 'label' => 'Operar PDV (garçom — mesas e comandas)']
    );

    $waiter = \App\Models\User::factory()->create();

    $waiter->companies()->attach($company->id, [
        'role' => 'garcom',
        'branch_id' => $branch->id,
    ]);

    \App\Models\UserPermission::create([
        'user_id' => $waiter->id,
        'company_id' => $company->id,
        'permission_id' => $permission->id,
        'granted' => true,
    ]);

    return $waiter;
}

/** Mesa registrada de antemão — abrir comanda no PDV agora exige mesa cadastrada. */
function openTable(\App\Models\Company $company, \App\Models\Branch $branch, int $number = 5): \App\Models\RestaurantTable
{
    return \App\Models\RestaurantTable::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'number' => $number,
        'active' => true,
    ]);
}

/*
|--------------------------------------------------------------------------
| iFood helpers
|--------------------------------------------------------------------------
|
| Compartilhados entre os testes de webhook/polling/mapper/job da integração
| iFood — empresa + filial + produto já mapeado (branch_product.ifood_item_id)
| + IfoodIntegration prontos para uso.
|
*/

function ifoodContext(string $suffix = 'A'): array
{
    $company = \App\Models\Company::create([
        'name' => "Empresa iFood {$suffix}",
        'slug' => "empresa-ifood-ctx-{$suffix}-".uniqid(),
        'order_prefix' => 'IFC'.strtoupper(substr($suffix, 0, 1)),
        'active' => true,
    ]);

    app()->instance('current.company', $company);

    $branch = \App\Models\Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => "Filial {$suffix}",
        'address' => 'Rua X, 1',
        'city' => 'SP',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $category = \App\Models\ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Salgados',
        'active' => true,
        'sort_order' => 1,
    ]);

    $product = \App\Models\Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Coxinha',
        'price' => 8.00,
        'active' => true,
        'available_in_ifood' => true,
        'sort_order' => 1,
    ]);

    \Illuminate\Support\Facades\DB::table('branch_product')->insert([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'available' => 1,
        'ifood_item_id' => "ifood-item-coxinha-{$suffix}",
    ]);

    $integration = \App\Models\IfoodIntegration::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'merchant_id' => "merchant-ctx-{$suffix}",
        'access_token' => "access-ctx-{$suffix}",
        'refresh_token' => "refresh-ctx-{$suffix}",
        'token_expires_at' => now()->addHours(6),
        'status' => 'active',
        // Loja já conectada e com cardápio publicado: os syncs automáticos valem pra ela.
        'catalog_published_at' => now(),
    ]);

    return compact('company', 'branch', 'category', 'product', 'integration');
}

/** Pedido iFood mínimo pra testar ações de admin (accept/reject/cancel) sobre um ifoodContext(). */
function ifoodKanbanOrder(array $ctx, string $status = 'paid', string $externalOrderId = 'ifood-kanban-1'): \App\Models\Order
{
    return \App\Models\Order::create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'customer_id' => \App\Models\Customer::withoutGlobalScopes()->create([
            'company_id' => $ctx['company']->id,
            'name' => 'Cliente iFood',
            'phone' => '11999990000',
        ])->id,
        'subtotal' => 20.00,
        'delivery_fee' => 5.00,
        'total' => 25.00,
        'discount' => 0,
        'fee' => 0,
        'net_value' => 25.00,
        'status' => $status,
        'payment_method' => 'ifood',
        'order_type' => 'delivery',
        'channel' => 'ifood',
        'external_order_id' => $externalOrderId,
    ]);
}

/** API do iFood falsa: token + detalhes do pedido. */
function fakeIfoodApi(array $orderDetails): void
{
    \Illuminate\Support\Facades\Http::fake([
        '*/authentication/v1.0/oauth/token' => \Illuminate\Support\Facades\Http::response(['accessToken' => 'tok-test', 'expiresIn' => 3600], 200),
        '*/order/v1.0/orders/*' => \Illuminate\Support\Facades\Http::response($orderDetails, 200),
    ]);
}

/** Roda ProcessIfoodOrderJob direto (sem fila), como o polling faz. */
function runIfoodOrderJob(int $eventId): void
{
    (new \App\Jobs\ProcessIfoodOrderJob($eventId))->handle(
        app(\App\Contracts\IfoodGatewayContract::class),
        app(\App\Services\Ifood\IfoodOrderMapper::class),
        app(\App\Contracts\OrderServiceInterface::class),
        app(\App\Services\Payment\PaymentOrchestrator::class),
    );
}

/** Payload de detalhes de pedido (GET /order/v1.0/orders/{id}) — 1 item, sem complemento. */
function ifoodOrderDetailsPayload(string $ifoodOrderId, string $merchantId, string $ifoodItemId, int $quantity = 2): array
{
    return [
        'id' => $ifoodOrderId,
        'displayId' => '1234',
        'merchant' => ['id' => $merchantId],
        'orderType' => 'DELIVERY',
        'createdAt' => now()->toIso8601String(),
        'customer' => [
            'name' => 'Cliente iFood',
            'phone' => ['number' => '11988887777'],
        ],
        'delivery' => [
            'deliveryAddress' => [
                'streetName' => 'Rua das Coxinhas',
                'streetNumber' => '100',
                'neighborhood' => 'Centro',
                'city' => 'São Paulo',
                'state' => 'SP',
                'postalCode' => '01000-000',
                'coordinates' => ['latitude' => -23.55, 'longitude' => -46.63],
            ],
        ],
        'items' => [
            [
                'id' => $ifoodItemId,
                'name' => 'Coxinha',
                'quantity' => $quantity,
                'unitPrice' => 8.00,
                'options' => [],
            ],
        ],
        'payments' => ['methods' => [['type' => 'PREPAID']]],
        'total' => [
            'subTotal' => 8.00 * $quantity,
            'deliveryFee' => 5.00,
            'discount' => 0.00,
            'orderAmount' => (8.00 * $quantity) + 5.00,
        ],
    ];
}

/*
|--------------------------------------------------------------------------
| WhatsApp helpers
|--------------------------------------------------------------------------
|
| Compartilhados pelos testes de tests/Feature/WhatsApp — cada arquivo precisa
| rodar isoladamente, então os helpers ficam aqui.
|
*/

/**
 * Empresa com WhatsApp ligado, cliente com opt-in e um pedido de entrega do chat.
 * Por padrão a empresa tem conexão ativa com todos os templates aprovados.
 *
 * @param  array<string, mixed>  $orderAttributes
 * @return array{company: \App\Models\Company, branch: \App\Models\Branch, customer: \App\Models\Customer, order: \App\Models\Order, connection: ?\App\Models\WhatsAppConnection, settings: \App\Models\WhatsAppSetting}
 */
function whatsappOrderContext(array $orderAttributes = [], bool $withConnection = true, bool $optedIn = true, string $phone = '11999990001'): array
{
    $company = \App\Models\Company::create([
        'name' => 'Restaurante '.uniqid(),
        'slug' => 'restaurante-'.uniqid(),
        'order_prefix' => 'WPP',
        'active' => true,
        'status' => 'ACTIVE',
    ]);

    app()->instance('current.company', $company);

    $branch = \App\Models\Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial Central',
        'address' => 'Rua A, 1',
        'city' => 'SP',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $customer = \App\Models\Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Maria Silva',
        'phone' => $phone,
        'whatsapp_opt_in_at' => $optedIn ? now() : null,
    ]);

    $settings = \App\Models\WhatsAppSetting::create(['company_id' => $company->id, 'enabled' => true]);

    $connection = null;
    if ($withConnection) {
        $connection = \App\Models\WhatsAppConnection::factory()->forCompany($company)->create();

        foreach (array_keys(config('whatsapp_templates.templates')) as $event) {
            \App\Models\WhatsAppTemplate::factory()->forEvent($event)->create(['whatsapp_connection_id' => $connection->id]);
        }
    }

    $order = \App\Models\Order::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'subtotal' => 50.00,
        'total' => 50.00,
        'status' => 'preparing',
        'payment_method' => 'pix',
        'order_type' => 'delivery',
    ], $orderAttributes));

    return compact('company', 'branch', 'customer', 'order', 'connection', 'settings');
}

/** Resposta de sucesso da Graph API para POST /{phone_number_id}/messages. */
function whatsappSendSuccess(string $wamid = 'wamid.HBgLNTUxMTk5OTk5MDAwMRUCABEYEjk'): \GuzzleHttp\Promise\PromiseInterface
{
    return \Illuminate\Support\Facades\Http::response([
        'messaging_product' => 'whatsapp',
        'contacts' => [['input' => '5511999990001', 'wa_id' => '5511999990001']],
        'messages' => [['id' => $wamid]],
    ], 200);
}

/** Resposta de erro da Graph API. */
function whatsappGraphError(int $code, int $status = 400, string $message = 'Erro de teste'): \GuzzleHttp\Promise\PromiseInterface
{
    return \Illuminate\Support\Facades\Http::response([
        'error' => [
            'message' => $message,
            'type' => 'OAuthException',
            'code' => $code,
            'fbtrace_id' => 'AbCdEf123',
        ],
    ], $status);
}

/*
| Webhook WhatsApp: builders de payload no formato da Cloud API e POST assinado.
*/

/** @param  array<int, array<string, mixed>>  $changes */
function whatsappWebhookPayload(string $wabaId, array $changes): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => [['id' => $wabaId, 'changes' => $changes]],
    ];
}

function whatsappMetadata(string $phoneNumberId): array
{
    return ['display_phone_number' => '551199990001', 'phone_number_id' => $phoneNumberId];
}

/** @param  array<string, mixed>  $extra */
function whatsappStatusChange(string $phoneNumberId, string $wamid, string $status, ?int $timestamp = null, array $extra = []): array
{
    return [
        'field' => 'messages',
        'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => whatsappMetadata($phoneNumberId),
            'statuses' => [array_merge([
                'id' => $wamid,
                'status' => $status,
                'timestamp' => (string) ($timestamp ?? time()),
                'recipient_id' => '5511999990001',
            ], $extra)],
        ],
    ];
}

function whatsappIncomingChange(string $phoneNumberId, string $from, string $body, string $type = 'text'): array
{
    $message = ['from' => $from, 'id' => 'wamid.IN'.uniqid(), 'timestamp' => (string) time(), 'type' => $type];

    if ($type === 'text') {
        $message['text'] = ['body' => $body];
    }

    return [
        'field' => 'messages',
        'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => whatsappMetadata($phoneNumberId),
            'contacts' => [['profile' => ['name' => 'Cliente'], 'wa_id' => $from]],
            'messages' => [$message],
        ],
    ];
}

function whatsappTemplateChange(string $event, string $name, string $language = 'pt_BR', string $reason = 'NONE', int $templateId = 990001): array
{
    return [
        'field' => 'message_template_status_update',
        'value' => [
            'event' => $event,
            'message_template_id' => $templateId,
            'message_template_name' => $name,
            'message_template_language' => $language,
            'reason' => $reason,
        ],
    ];
}

/** Evento sem metadata (nível WABA), como account_update e phone_number_quality_update. */
function whatsappWabaChange(string $field, array $value): array
{
    return ['field' => $field, 'value' => $value];
}

/** Processa o payload de forma síncrona, como o job faria na fila. */
function processWhatsAppWebhook(array $payload): void
{
    (new \App\Jobs\ProcessWhatsAppWebhook($payload))->handle(app(\App\Services\Messaging\WhatsAppWebhookProcessor::class));
}

/** POST assinado no webhook (o corpo enviado é exatamente o que foi assinado). */
function whatsappSignedPost(\Tests\TestCase $test, array $payload, ?string $signature = null, string $secret = 'app-secret-teste'): \Illuminate\Testing\TestResponse
{
    $body = json_encode($payload);
    $signature ??= 'sha256='.hash_hmac('sha256', $body, $secret);

    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    if ($signature !== '') {
        $server['HTTP_X_HUB_SIGNATURE_256'] = $signature;
    }

    return $test->call('POST', '/webhooks/whatsapp', [], [], [], $server, $body);
}

function whatsappCustomer(\App\Models\Company $company, string $phone = '11999990001', bool $optedIn = true): \App\Models\Customer
{
    return \App\Models\Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Cliente '.$phone,
        'phone' => $phone,
        'whatsapp_opt_in_at' => $optedIn ? now() : null,
    ]);
}

/** Mensagem já enviada (com wamid) por uma conexão; sem pedido, para não depender de Order. */
function whatsappSentMessage(?\App\Models\WhatsAppConnection $connection, string $wamid, ?int $companyId = null, string $toPhone = '5511999990001'): \App\Models\WhatsAppMessage
{
    return \App\Models\WhatsAppMessage::factory()->sent()->create([
        'company_id' => $connection?->company_id ?? $companyId,
        'whatsapp_connection_id' => $connection?->id,
        'wamid' => $wamid,
        'to_phone' => $toPhone,
    ]);
}

/** Captura o que for logado no canal whatsapp (para provar que segredos e textos de clientes não vazam). */
function whatsappCaptureLogs(): \Monolog\Handler\TestHandler
{
    config(['logging.channels.whatsapp' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\TestHandler::class]]);
    \Illuminate\Support\Facades\Log::forgetChannel('whatsapp');

    return \Illuminate\Support\Facades\Log::channel('whatsapp')->getLogger()->getHandlers()[0];
}

/** Captura o que for logado no canal discord (erros críticos que a equipe da plataforma precisa ver). */
function whatsappCaptureDiscord(): \Monolog\Handler\TestHandler
{
    config(['logging.channels.discord' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\TestHandler::class]]);
    \Illuminate\Support\Facades\Log::forgetChannel('discord');

    return \Illuminate\Support\Facades\Log::channel('discord')->getLogger()->getHandlers()[0];
}

/*
| Onboarding/templates: Graph API falsa com roteador por "MÉTODO rota". Rota não mockada
| (ou chamada inesperada) devolve 404, então o teste falha alto em vez de passar por engano.
*/

/**
 * @param  array<string, mixed>  $handlers  Sobrescreve respostas: array (JSON 200), resposta Http::response() ou Closure(Request).
 *                                          Chaves: 'GET oauth/access_token', 'GET debug_token', 'POST subscribed_apps',
 *                                          'DELETE subscribed_apps', 'GET phone_numbers', 'POST register', 'GET phone',
 *                                          'GET message_templates', 'POST message_templates', 'POST messages'.
 */
function whatsappFakeMeta(array $handlers = [], string $wabaId = '1000000000001', string $phoneId = '2000000000001'): void
{
    // Fábrica nova a cada chamada: fakes se acumulam (o primeiro que casa vence) e o histórico de
    // requisições também, então chamar de novo no mesmo teste sem isso ignoraria as novas respostas.
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
    \Illuminate\Support\Facades\Http::preventStrayRequests();

    config([
        'services.meta.app_id' => '111222333',
        'services.meta.app_secret' => 'app-secret-teste',
        'services.meta.graph_version' => 'v25.0',
    ]);

    $defaults = [
        'GET oauth/access_token' => ['access_token' => 'EAAB-token-do-restaurante', 'token_type' => 'bearer'],
        'GET debug_token' => ['data' => [
            'app_id' => '111222333',
            'type' => 'SYSTEM_USER',
            'is_valid' => true,
            'expires_at' => 0,
            'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'],
            'granular_scopes' => [
                ['scope' => 'whatsapp_business_management', 'target_ids' => [$wabaId]],
                ['scope' => 'whatsapp_business_messaging', 'target_ids' => [$wabaId]],
            ],
        ]],
        'POST subscribed_apps' => ['success' => true],
        'DELETE subscribed_apps' => ['success' => true],
        'GET phone_numbers' => ['data' => [[
            'id' => $phoneId, 'display_phone_number' => '+55 11 99999-0001',
            'verified_name' => 'Restaurante Teste', 'quality_rating' => 'GREEN',
        ]]],
        'POST register' => ['success' => true],
        'GET phone' => [
            'id' => $phoneId, 'verified_name' => 'Restaurante Teste', 'display_phone_number' => '+55 11 99999-0001',
            'quality_rating' => 'GREEN', 'messaging_limit_tier' => 'TIER_250',
        ],
        'GET message_templates' => ['data' => []],
        'POST message_templates' => fn () => ['id' => (string) random_int(10 ** 14, 10 ** 15), 'status' => 'PENDING', 'category' => 'UTILITY'],
        'POST messages' => ['messages' => [['id' => 'wamid.TESTE']]],
    ];

    $routes = array_merge($defaults, $handlers);

    \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $request) use ($routes, $phoneId) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $method = $request->method();

        $route = match (true) {
            str_ends_with($path, '/oauth/access_token') => 'oauth/access_token',
            str_ends_with($path, '/debug_token') => 'debug_token',
            str_ends_with($path, '/subscribed_apps') => 'subscribed_apps',
            str_ends_with($path, '/phone_numbers') => 'phone_numbers',
            str_ends_with($path, '/register') => 'register',
            str_ends_with($path, '/message_templates') => 'message_templates',
            str_ends_with($path, '/messages') => 'messages',
            str_ends_with($path, '/'.$phoneId) => 'phone',
            default => $path,
        };

        $handler = $routes["{$method} {$route}"] ?? null;

        if ($handler === null) {
            return \Illuminate\Support\Facades\Http::response(['error' => ['message' => "Rota não mockada: {$method} {$path}", 'code' => 1]], 404);
        }

        $response = $handler instanceof \Closure ? $handler($request) : $handler;

        return is_array($response) ? \Illuminate\Support\Facades\Http::response($response, 200) : $response;
    });
}

/** Chamadas feitas à Graph API, na ordem, como "MÉTODO rota" (ex.: "POST register"). */
function whatsappMetaCalls(): array
{
    return \Illuminate\Support\Facades\Http::recorded()
        ->map(function (array $pair) {
            $path = (string) parse_url($pair[0]->url(), PHP_URL_PATH);
            $segments = explode('/', trim($path, '/'));

            // /v25.0/{id}/rota  ou  /v25.0/rota  ou  /v25.0/{id}
            $last = end($segments);

            $route = match (true) {
                count($segments) === 2 && ctype_digit($last) => 'phone',
                $last === 'access_token' => 'oauth/access_token',
                default => $last,
            };

            return $pair[0]->method().' '.$route;
        })
        ->values()
        ->all();
}

/** Corpo/consulta das requisições recorded cujo método+rota casam. */
function whatsappMetaRequests(string $methodAndRoute): \Illuminate\Support\Collection
{
    return \Illuminate\Support\Facades\Http::recorded()
        ->map(fn (array $pair) => $pair[0])
        ->filter(function (\Illuminate\Http\Client\Request $request) use ($methodAndRoute) {
            [$method, $route] = explode(' ', $methodAndRoute, 2);
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return $request->method() === $method && str_ends_with($path, '/'.$route);
        })
        ->values();
}

/** Explicitly establish a verified checkout fixture for business-rule tests. */
function verifiedChatFixture(\App\Livewire\Chat\OrderChat $chat, \App\Models\Customer $customer): void
{
    app(\App\Services\Chat\ChatAccess::class)->verify($customer->company_id, $customer->phone);
    $chat->checkoutReady = true;
    $chat->useSavedProfile = true;
    $chat->phone = $customer->phone;
    $chat->name = $customer->name;
    $chat->email = $customer->email ?? '';
    $chat->address = $customer->address ?? 'Rua de Teste';
    $chat->number = $customer->number ?? '10';
    $chat->neighborhood = $customer->neighborhood ?? 'Centro';
    $chat->city = $customer->city ?? 'São Paulo';
    $chat->cep = $customer->cep ?? '01001000';
}

/*
|--------------------------------------------------------------------------
| E-mail marketing helpers
|--------------------------------------------------------------------------
*/

/** Config mínima para o checklist passar e o provedor fake no lugar do real. */
function marketingSetup(): \Tests\Fakes\FakeEmailMarketingProvider
{
    config([
        'marketing.verified_domains' => ['news.veddi.com.br'],
        'marketing.legal' => ['company_name' => 'Veddi Tecnologia LTDA', 'document' => '00.000.000/0001-00', 'address' => 'Rua Teste, 1'],
        'marketing.require_opt_in' => true,
        'marketing.sending.daily_limit' => 0,
        'marketing.sending.rate_per_second' => 0,
    ]);

    $fake = new \Tests\Fakes\FakeEmailMarketingProvider;
    app()->instance(\App\Contracts\EmailMarketingProviderInterface::class, $fake);

    return $fake;
}

function marketingSuperAdmin(): \App\Models\User
{
    return \App\Models\User::factory()->create(['is_super_admin' => true]);
}

/**
 * Usuário vinculado a uma empresa (público do e-mail marketing), com opt-in por padrão.
 *
 * @param  array<string, mixed>  $company
 * @param  array<string, mixed>  $user
 */
function marketingMember(array $company = [], string $role = 'company_admin', array $user = []): \App\Models\User
{
    $companyModel = $company['model'] ?? \App\Models\Company::create(array_merge([
        'name' => 'Empresa '.uniqid(),
        'slug' => 'mkt-'.uniqid(),
        'order_prefix' => 'MKT',
        'active' => true,
        'plan' => 'pro',
        'status' => 'ACTIVE',
    ], \Illuminate\Support\Arr::except($company, ['model'])));

    $member = \App\Models\User::factory()->create(\Illuminate\Support\Arr::except($user, ['marketing_opt_in_at', 'marketing_opt_out_at']));
    $member->forceFill([
        'marketing_opt_in_at' => array_key_exists('marketing_opt_in_at', $user) ? $user['marketing_opt_in_at'] : now()->subDay(),
        'marketing_opt_out_at' => $user['marketing_opt_out_at'] ?? null,
    ])->save();

    $companyModel->users()->attach($member->id, ['role' => $role]);

    return $member;
}

/*
|--------------------------------------------------------------------------
| 99Food helpers
|--------------------------------------------------------------------------
|
| Empresa + filial + produto + Food99Integration ativa (token válido e cardápio
| publicado), espelhando ifoodContext().
|
*/

const FOOD99_TEST_APP_ID = '3458764573578035295';
const FOOD99_TEST_APP_SECRET = '87b69bab1a1548c1516189a5fb75e705';

function food99Config(array $overrides = []): void
{
    config(array_merge([
        'food99.enabled' => true,
        'food99.app_id' => FOOD99_TEST_APP_ID,
        'food99.app_secret' => FOOD99_TEST_APP_SECRET,
        'food99.api_base_url' => 'https://openapi.99food.test',
    ], $overrides));
}

function food99Context(string $suffix = 'A', array $integration = []): array
{
    food99Config();

    $company = \App\Models\Company::create([
        'name' => "Empresa 99 {$suffix}",
        'slug' => "empresa-99-ctx-{$suffix}-".uniqid(),
        'order_prefix' => 'N9'.strtoupper(substr($suffix, 0, 1)),
        'active' => true,
    ]);

    app()->instance('current.company', $company);

    $branch = \App\Models\Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => "Filial {$suffix}",
        'address' => 'Rua X, 1',
        'city' => 'SP',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $category = \App\Models\ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Salgados',
        'active' => true,
        'sort_order' => 1,
    ]);

    $product = \App\Models\Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Coxinha',
        'price' => 8.00,
        'active' => true,
        'available_in_99food' => true,
        'sort_order' => 1,
    ]);

    \Illuminate\Support\Facades\DB::table('branch_product')->insert([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'available' => 1,
    ]);

    $integration = \App\Models\Food99Integration::create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'app_shop_id' => \App\Models\Food99Integration::appShopIdFor($company->id, $branch->id),
        'shop_id' => '57630'.str_pad((string) (ord($suffix) * 1000 + $branch->id), 14, '0', STR_PAD_LEFT),
        'shop_name' => "Loja 99 {$suffix}",
        'auth_token' => "token-99-{$suffix}",
        'token_expires_at' => now()->addHours(6),
        'status' => 'active',
        'catalog_published_at' => now(),
    ], $integration));

    return compact('company', 'branch', 'category', 'product', 'integration');
}

/** Envelope de sucesso da 99Food. */
function food99Ok(mixed $data = null, string $requestId = 'req-test'): array
{
    return ['errno' => 0, 'errmsg' => 'ok', 'requestId' => $requestId, 'time' => now()->getTimestamp(), 'data' => $data];
}

/** Envelope de erro da 99Food. */
function food99Error(int $errno, string $errmsg = 'erro', string $requestId = 'req-err'): array
{
    return ['errno' => $errno, 'errmsg' => $errmsg, 'requestId' => $requestId, 'time' => now()->getTimestamp(), 'data' => null];
}

/** POST assinado no callback da 99Food (corpo bruto + didi-header-sign). */
function postFood99Webhook(\Illuminate\Foundation\Testing\TestCase $test, array|string $payload, ?string $signature = null): \Illuminate\Testing\TestResponse
{
    $raw = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE);

    return $test->call('POST', '/webhooks/99food', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_DIDI_HEADER_SIGN' => $signature ?? md5($raw.config('food99.app_secret')),
    ], $raw);
}

/** Envelope de callback da 99Food pra uma integração. */
function food99Callback(?\App\Models\Food99Integration $integration, string $type, array $data, array $overrides = []): array
{
    return array_merge([
        'app_id' => FOOD99_TEST_APP_ID,
        'app_shop_id' => $integration?->app_shop_id,
        'type' => $type,
        'timestamp' => now()->getTimestamp(),
        'data' => $data,
    ], $overrides);
}

/** order_info de fixture (tests/Fixtures/food99/{name}.json) com o produto do contexto. */
function food99OrderInfo(array $ctx, string $fixture = 'order-platform-delivery', array $overrides = []): array
{
    $raw = file_get_contents(base_path("tests/Fixtures/food99/{$fixture}.json"));
    $raw = str_replace('{PRODUCT_ID}', (string) $ctx['product']->id, $raw);
    $info = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
    $info['create_time'] = now()->subMinute()->getTimestamp();
    unset($info['pay_time']);

    return array_replace_recursive($info, $overrides);
}

/** Recebe um orderNew pelo webhook e roda o job (fila sync nos testes). */
function receiveFood99Order(\Illuminate\Foundation\Testing\TestCase $test, array $ctx, array $info): \App\Models\Order
{
    postFood99Webhook($test, food99Callback($ctx['integration'], 'orderNew', [
        'order_id' => $info['order_id'],
        'order_info' => $info,
    ]))->assertOk()->assertJson(['errno' => 0]);

    return \App\Models\Order::withoutGlobalScopes()
        ->where('channel', '99food')
        ->where('external_order_id', (string) $info['order_id'])
        ->firstOrFail();
}

/** API da 99Food falsa: tudo responde errno 0; o detalhe devolve $detail (ou o próprio pedido). */
function fakeFood99Api(array $detail = [], array $extra = []): void
{
    \Illuminate\Support\Facades\Http::fake(array_merge($extra, [
        '*/v1/order/order/detail*' => \Illuminate\Support\Facades\Http::response(food99Ok($detail), 200),
        '*' => \Illuminate\Support\Facades\Http::response(food99Ok(), 200),
    ]));
}

/** Caminhos chamados na API da 99Food (na ordem). */
function food99Calls(): array
{
    return collect(\Illuminate\Support\Facades\Http::recorded())
        ->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))
        ->values()->all();
}

/*
|--------------------------------------------------------------------------
| Keeta helpers
|--------------------------------------------------------------------------
|
| Empresa + filial + produto + KeetaIntegration ativa (loja ligada e cardápio publicado),
| espelhando food99Context(). O token é do app e vem do fake de /oauth/token.
|
*/

const KEETA_TEST_CLIENT_ID = '2666245991';
const KEETA_TEST_CLIENT_SECRET = 'keeta-test-secret-0123456789';

function keetaConfig(array $overrides = []): void
{
    config(array_merge([
        'keeta.enabled' => true,
        'keeta.client_id' => KEETA_TEST_CLIENT_ID,
        'keeta.client_secret' => KEETA_TEST_CLIENT_SECRET,
        'keeta.app_id' => 'keeta-app',
        'keeta.api_base_url' => 'https://open.keeta.test/api/open/opendelivery',
        'keeta.auto_accept_default' => false,
    ], $overrides));
}

function keetaContext(string $suffix = 'A', array $integration = []): array
{
    keetaConfig();

    $company = \App\Models\Company::create([
        'name' => "Empresa Keeta {$suffix}",
        'slug' => "empresa-keeta-ctx-{$suffix}-".uniqid(),
        'order_prefix' => 'K'.strtoupper(substr($suffix, 0, 1)),
        'active' => true,
    ]);

    app()->instance('current.company', $company);

    $branch = \App\Models\Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => "Filial {$suffix}",
        'address' => 'Rua X, 1',
        'city' => 'SP',
        'phone' => '11988887777',
        'active' => true,
        'opens_at' => '10:00:00',
        'closes_at' => '22:00:00',
    ]);

    $category = \App\Models\ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Salgados',
        'active' => true,
        'sort_order' => 1,
    ]);

    $product = \App\Models\Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Coxinha',
        'price' => 8.00,
        'active' => true,
        'available_in_keeta' => true,
        'sort_order' => 1,
    ]);

    \Illuminate\Support\Facades\DB::table('branch_product')->insert([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'available' => 1,
    ]);

    $integration = \App\Models\KeetaIntegration::create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'merchant_ref' => \App\Models\KeetaIntegration::merchantRefFor($company->id, $branch->id),
        'keeta_merchant_id' => (string) (478000 + ord($suffix) * 100 + $branch->id),
        'shop_name' => "Loja Keeta {$suffix}",
        'menu_api_key' => "menu-key-{$suffix}",
        'status' => 'active',
        'activated_at' => now(),
        'auto_accept' => false,
        'catalog_published_at' => now(),
    ], $integration));

    return compact('company', 'branch', 'category', 'product', 'integration');
}

/** Pedido de fixture (tests/Fixtures/keeta/{name}.json) com produto e loja do contexto. */
function keetaOrder(array $ctx, array $overrides = [], string $fixture = 'order-delivery'): array
{
    $raw = file_get_contents(base_path("tests/Fixtures/keeta/{$fixture}.json"));
    $raw = str_replace(
        ['{PRODUCT_ID}', '{MERCHANT_REF}', '{CREATED_AT}'],
        [(string) $ctx['product']->id, $ctx['integration']->merchant_ref, now()->subMinute()->utc()->format('Y-m-d\TH:i:s.v\Z')],
        $raw,
    );

    return array_replace_recursive(json_decode($raw, true, 512, JSON_BIGINT_AS_STRING), $overrides);
}

/** API da Keeta falsa: token, detalhe do pedido ($order) e 202 vazio no resto. */
function fakeKeetaApi(array $order = [], array $extra = []): void
{
    \Illuminate\Support\Facades\Cache::forget('keeta:app_token');

    $defaults = [
        '*/oauth/token' => \Illuminate\Support\Facades\Http::response(['access_token' => 'keeta-token', 'token_type' => 'bearer', 'expires_in' => 7200], 200),
        '*/v1/orders/*/confirm' => \Illuminate\Support\Facades\Http::response('', 202),
        '*/v1/orders/*/readyForPickup' => \Illuminate\Support\Facades\Http::response('', 202),
        '*/v1/orders/*/requestCancellation' => \Illuminate\Support\Facades\Http::response('', 202),
        '*/v1/orders/*/acceptRefund' => \Illuminate\Support\Facades\Http::response('', 204),
        '*/v1/orders/*/rejectRefund' => \Illuminate\Support\Facades\Http::response('', 204),
        '*/v1/orders/*' => \Illuminate\Support\Facades\Http::response($order, 200),
        '*/v1/batchDecrypt' => \Illuminate\Support\Facades\Http::response(['plainInfos' => []], 200),
        '*' => \Illuminate\Support\Facades\Http::response('', 204),
    ];

    // Fake novo a cada chamada (os stubs acumulam entre fakes); os do teste vêm antes (o fake
    // casa na ordem) e substituem o padrão de mesma chave.
    \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
    \Illuminate\Support\Facades\Http::fake(array_merge($extra, array_diff_key($defaults, $extra)));
}

/** Evento de pedido da Keeta. */
function keetaEvent(string $type, string $orderId, array $overrides = []): array
{
    return array_merge([
        'eventId' => (string) \Illuminate\Support\Str::uuid(),
        'eventType' => $type,
        'orderId' => $orderId,
        'orderURL' => "https://open.keeta.test/api/open/opendelivery/v1/orders/{$orderId}",
        'createdAt' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        'sourceAppId' => 'keeta-app',
    ], $overrides);
}

/** POST assinado no webhook de pedidos da Keeta (HMAC-SHA256 base64 do corpo). */
function postKeetaWebhook(\Illuminate\Foundation\Testing\TestCase $test, array|string $payload, ?string $merchantRef, ?string $signature = null, string $uri = '/webhooks/keeta/orders'): \Illuminate\Testing\TestResponse
{
    $raw = is_string($payload) ? $payload : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return $test->call('POST', $uri, [], [], [], array_filter([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_APP_ID' => 'keeta-app',
        'HTTP_X_APP_MERCHANTID' => $merchantRef,
        'HTTP_X_APP_SIGNATURE' => $signature ?? base64_encode(hash_hmac('sha256', $raw, KEETA_TEST_CLIENT_SECRET, true)),
    ], fn ($value) => $value !== null), $raw);
}

/** Recebe o CREATED pelo webhook e roda o job (fila sync nos testes). */
function receiveKeetaOrder(\Illuminate\Foundation\Testing\TestCase $test, array $ctx, array $order): \App\Models\Order
{
    fakeKeetaApi($order);

    postKeetaWebhook($test, keetaEvent('CREATED', $order['id']), $ctx['integration']->merchant_ref)->assertNoContent();

    return \App\Models\Order::withoutGlobalScopes()
        ->where('channel', 'keeta')
        ->where('external_order_id', (string) $order['id'])
        ->firstOrFail();
}

/** Caminhos chamados na API da Keeta (na ordem), sem o token. */
function keetaCalls(): array
{
    return collect(\Illuminate\Support\Facades\Http::recorded())
        ->map(fn ($pair) => $pair[0]->method().' '.str_replace('/api/open/opendelivery', '', (string) parse_url($pair[0]->url(), PHP_URL_PATH)))
        ->reject(fn (string $call) => str_ends_with($call, '/oauth/token'))
        ->values()->all();
}

// ── PDV com maquininha integrada (ConnectTEF) ──

const PDV_CT_DOC = '12345678000199';

/** PDV com uma maquininha ativa no ConnectTEF. */
function pdvIntegratedSetup(array $companyAttributes = []): array
{
    $ctx = pdvContext();
    $company = $ctx['company'];
    $company->update(array_merge([
        'owner_cpf_cnpj' => PDV_CT_DOC,
    ], $companyAttributes));

    $customer = \App\Models\CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'provider' => 'connecttef',
        'document' => PDV_CT_DOC,
        'request_identifier' => "veddi-company-{$company->id}",
        'active' => true,
    ]);

    $terminal = \App\Models\PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'card_terminal_customer_id' => $customer->id,
        'name' => 'Balcão',
        'mode' => 'connecttef',
        'status' => 'active',
        'external_terminal_id' => 'SP-1',
        'identification_reference' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    return $ctx + ['terminal' => $terminal];
}

function pdvAcceptedResponse(): array
{
    return ['referencia' => 'ack', 'status' => 'processando', 'mensagem' => 'ok', 'targets' => [['smartposId' => 'SP-1', 'status' => 'enviado']]];
}

function pdvWebhookEvent(string $tipo, array $dados, string $id): \App\Models\CardTerminalEvent
{
    return \App\Models\CardTerminalEvent::create([
        'provider' => 'connecttef',
        'event_id' => $id,
        'type' => $tipo,
        'payload' => ['id' => $id, 'tipo' => $tipo, 'dados' => $dados],
        'received_at' => now(),
    ]);
}

/** Filial principal da empresa, criada na hora se o teste ainda não tiver nenhuma. */
function moduleBranch(App\Models\Company $company): App\Models\Branch
{
    return App\Models\Branch::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('id')->first()
        ?? App\Models\Branch::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Matriz', 'active' => true]);
}
