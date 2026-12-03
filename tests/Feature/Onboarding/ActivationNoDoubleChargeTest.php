<?php

use App\Jobs\CreateAsaasSubscription;
use App\Jobs\ProcessAsaasWebhook;
use App\Livewire\Admin\Settings\ActivationPayment;
use App\Models\Company;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Company\ActivationPaymentService;
use App\Services\Company\CompanyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Asaas falso com memória (cobranças e assinaturas), atrás do AsaasService de verdade. `$asaas->fail` simula
 * falhas por operação, antes ou depois de o Asaas registrar.
 */
function statefulAsaas(): stdClass
{
    config(['services.asaas.base_url' => 'https://asaas.test/v3', 'services.asaas.api_key' => 'k']);
    $asaas = (object) ['payments' => [], 'subscriptions' => [], 'charged' => 0, 'fail' => []];

    Http::fake(function (Request $request) use ($asaas) {
        $path = trim(str_replace('/v3', '', (string) parse_url($request->url(), PHP_URL_PATH)), '/');
        $method = $request->method();
        $data = $request->data();

        if ($method === 'GET') {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if (($asaas->fail['lookup'] ?? false) && isset($query['externalReference'])) {
                return Http::response([], 500);
            }

            // Ignora o filtro de propósito: o sistema precisa conferir a referência do lado dele.
            return Http::response(['data' => array_values($path === 'payments' ? $asaas->payments : $asaas->subscriptions)]);
        }

        if ($method === 'POST' && $path === 'subscriptions') {
            $id = 'sub_'.(count($asaas->subscriptions) + 1);
            $asaas->subscriptions[$id] = [
                'id' => $id, 'status' => 'ACTIVE', 'deleted' => false, 'value' => $data['value'], 'customer' => $data['customer'],
                'externalReference' => $data['externalReference'] ?? null, 'nextDueDate' => $data['nextDueDate'],
            ];

            if (($asaas->fail['subscription'] ?? null) === 'timeout') {
                unset($asaas->fail['subscription']);
                throw new ConnectionException('timeout');
            }

            return Http::response($asaas->subscriptions[$id]);
        }

        if ($method === 'POST' && $path === 'payments') {
            $mode = $asaas->fail['charge'] ?? null;
            unset($asaas->fail['charge']);

            if ($mode === 'declined') {
                return Http::response(['errors' => [['description' => 'Transação não autorizada']]], 400);
            }

            if ($mode === 'lost') {
                throw new ConnectionException('timeout');
            }

            $id = 'pay_'.(++$asaas->charged);
            $asaas->payments[$id] = [
                'id' => $id, 'status' => 'CONFIRMED', 'value' => $data['value'], 'customer' => $data['customer'],
                'externalReference' => $data['externalReference'], 'creditCard' => ['creditCardToken' => 'tok_1'],
            ];

            if ($mode === 'timeout') {
                throw new ConnectionException('timeout');
            }

            return Http::response($asaas->payments[$id]);
        }

        if ($method === 'DELETE' && str_starts_with($path, 'subscriptions/')) {
            $id = substr($path, strlen('subscriptions/'));
            $asaas->subscriptions[$id]['status'] = 'INACTIVE';
            $asaas->subscriptions[$id]['deleted'] = true;

            return Http::response(['deleted' => true]);
        }

        return Http::response(['errors' => [['description' => "rota não prevista {$method} {$path}"]]], 404);
    });

    return $asaas;
}

function activationPending(array $overrides = []): Company
{
    $company = Company::create($overrides + [
        'name' => 'Loja Pendente', 'slug' => 'loja-'.uniqid(), 'order_prefix' => 'PEN', 'plan' => 'essencial',
        'status' => 'PENDING_PAYMENT', 'active' => false, 'asaas_customer_id' => 'cus_1',
        'owner_cpf_cnpj' => '52998224725', 'subscription_payment_method' => 'CREDIT_CARD',
    ]);
    $admin = User::factory()->create();
    $company->users()->attach($admin->id, ['role' => 'company_admin', 'branch_id' => null]);
    test()->actingAs($admin);
    app()->instance('current.company', $company);

    return $company;
}

function activationScreen(): Testable
{
    return Livewire::test(ActivationPayment::class)
        ->set('cardHolderName', 'FULANO ADMIN')
        ->set('cardCpfCnpj', '529.982.247-25')
        ->set('cardPostalCode', '01001-000')
        ->set('cardAddressNumber', '1');
}

function submitActivation(Testable $screen): Testable
{
    return $screen->call('submitCard', ['number' => '4539 6560 4839 2220', 'expiry' => '12/35', 'cvv' => '123']);
}

function activeSubscriptions(stdClass $asaas): array
{
    return array_values(array_filter($asaas->subscriptions, fn ($s) => $s['status'] === 'ACTIVE'));
}

function failPersistOnce(): void
{
    $failed = false;
    Subscription::creating(function () use (&$failed) {
        if (! $failed) {
            $failed = true;
            throw new RuntimeException('banco indisponível');
        }
    });
}

test('caminho normal: uma cobrança, uma assinatura para o mês seguinte', function () {
    $asaas = statefulAsaas();
    $company = activationPending();

    submitActivation(activationScreen())->assertSet('cardError', null);

    expect($asaas->charged)->toBe(1)
        ->and(activeSubscriptions($asaas))->toHaveCount(1)
        ->and(activeSubscriptions($asaas)[0]['nextDueDate'])->toBe(now()->addMonthNoOverflow()->toDateString())
        ->and($company->fresh()->status)->toBe('ACTIVE')
        ->and($company->fresh()->asaas_setup_charge_id)->toBe('pay_1');
});

test('gravação falha depois de cobrar: a nova tentativa reaproveita cobrança e assinatura', function () {
    $asaas = statefulAsaas();
    $company = activationPending();
    failPersistOnce();
    $screen = activationScreen();

    submitActivation($screen);
    expect($screen->get('cardError'))->toContain('não será cobrado outra vez')
        ->and($company->fresh()->setup_fee_paid_at)->toBeNull()
        ->and($company->fresh()->asaas_subscription_id)->toBeNull()
        ->and($company->fresh()->status)->toBe('PENDING_PAYMENT');

    submitActivation($screen)->assertSet('cardError', null);

    expect($asaas->charged)->toBe(1)
        ->and($asaas->subscriptions)->toHaveCount(1)
        ->and($company->fresh()->status)->toBe('ACTIVE')
        ->and($company->fresh()->asaas_setup_charge_id)->toBe('pay_1')
        ->and($company->fresh()->asaas_subscription_id)->toBe('sub_1')
        ->and(Subscription::where('company_id', $company->id)->count())->toBe(1);
});

test('plano sem mensalidade: gravação falha e a nova tentativa não cobra de novo', function () {
    config(['plans.essencial.has_monthly_subscription' => false]);
    $asaas = statefulAsaas();
    $company = activationPending();
    $failed = false;
    Company::updating(function (Company $model) use (&$failed) {
        if (! $failed && $model->isDirty('setup_fee_paid_at')) {
            $failed = true;
            throw new RuntimeException('banco indisponível');
        }
    });
    $screen = activationScreen();

    submitActivation($screen);
    submitActivation($screen)->assertSet('cardError', null);

    expect($asaas->charged)->toBe(1)->and($asaas->subscriptions)->toBe([])->and($company->fresh()->status)->toBe('ACTIVE');
});

test('resposta perdida depois de o Asaas cobrar: não cobra de novo e fica uma só assinatura', function () {
    $asaas = statefulAsaas();
    $company = activationPending();
    $asaas->fail['charge'] = 'timeout';
    $screen = activationScreen();

    submitActivation($screen);
    expect($screen->get('cardError'))->toContain('Erro ao processar');

    submitActivation($screen)->assertSet('cardError', null);

    expect($asaas->charged)->toBe(1)
        ->and(activeSubscriptions($asaas))->toHaveCount(1)
        ->and($company->fresh()->status)->toBe('ACTIVE')
        ->and($company->fresh()->asaas_subscription_id)->toBe(activeSubscriptions($asaas)[0]['id']);
});

test('resposta perdida e cobrança ainda não aparece: espera alguns minutos antes de cobrar', function () {
    $asaas = statefulAsaas();
    $company = activationPending();
    $asaas->fail['charge'] = 'lost';
    $screen = activationScreen();

    submitActivation($screen);
    submitActivation($screen);
    expect($screen->get('cardError'))->toContain('ainda está sendo confirmado')->and($asaas->charged)->toBe(0);

    $this->travel(4)->minutes();
    submitActivation($screen)->assertSet('cardError', null);

    expect($asaas->charged)->toBe(1)->and(activeSubscriptions($asaas))->toHaveCount(1)->and($company->fresh()->status)->toBe('ACTIVE');
});

test('resposta perdida ao criar a assinatura: a sobra é cancelada e não ficam duas mensalidades', function () {
    $asaas = statefulAsaas();
    $company = activationPending();
    $asaas->fail['subscription'] = 'timeout';
    $screen = activationScreen();

    submitActivation($screen);
    expect($asaas->charged)->toBe(0);

    $this->travel(4)->minutes();
    submitActivation($screen)->assertSet('cardError', null);

    expect($asaas->charged)->toBe(1)
        ->and($asaas->subscriptions)->toHaveCount(2)
        ->and(activeSubscriptions($asaas))->toHaveCount(1)
        ->and($company->fresh()->asaas_subscription_id)->toBe('sub_2');
});

test('cartão recusado não trava: pode tentar outro cartão na hora', function () {
    $asaas = statefulAsaas();
    $company = activationPending();
    $asaas->fail['charge'] = 'declined';
    $screen = activationScreen();

    submitActivation($screen);
    submitActivation($screen)->assertSet('cardError', null);

    expect($asaas->charged)->toBe(1)->and(activeSubscriptions($asaas))->toHaveCount(1)->and($company->fresh()->status)->toBe('ACTIVE');
});

test('cobrança já existente no Asaas que impede nova cobrança', function (array $charge, string $message) {
    $asaas = statefulAsaas();
    $company = activationPending();
    $asaas->payments['pay_old'] = $charge + ['id' => 'pay_old', 'customer' => 'cus_1', 'externalReference' => "setup_fee_{$company->id}"];
    $screen = activationScreen();

    submitActivation($screen);

    expect($screen->get('cardError'))->toContain($message)
        ->and($asaas->charged)->toBe(0)
        ->and($asaas->subscriptions)->toBe([])
        ->and($company->fresh()->status)->toBe('PENDING_PAYMENT');
})->with([
    'em análise' => [['status' => 'AWAITING_RISK_ANALYSIS', 'value' => 158.0], 'em análise'],
    'paga com valor menor' => [['status' => 'CONFIRMED', 'value' => 50.0], 'em conferência'],
]);

test('cobrança estornada, de outra empresa ou não paga não vale como pagamento', function (array $charge) {
    $asaas = statefulAsaas();
    $company = activationPending();
    $asaas->payments['pay_old'] = $charge + ['id' => 'pay_old', 'customer' => 'cus_1', 'status' => 'CONFIRMED', 'value' => 158.0, 'externalReference' => "setup_fee_{$company->id}"];

    submitActivation(activationScreen())->assertSet('cardError', null);

    expect($asaas->charged)->toBe(1)->and($company->fresh()->asaas_setup_charge_id)->toBe('pay_1');
})->with([
    'estornada' => [['status' => 'REFUNDED']],
    'com estorno' => [['refunds' => [['status' => 'DONE']]]],
    'apagada' => [['deleted' => true]],
    'pendente' => [['status' => 'PENDING']],
    'outra empresa no mesmo cliente Asaas' => [['externalReference' => 'setup_fee_999999']],
]);

test('sem conseguir consultar o Asaas, não cobra', function () {
    $asaas = statefulAsaas();
    $company = activationPending();
    $asaas->fail['lookup'] = true;
    $screen = activationScreen();

    submitActivation($screen);

    expect($screen->get('cardError'))->toContain('Erro ao processar')
        ->and($asaas->charged)->toBe(0)
        ->and($company->fresh()->status)->toBe('PENDING_PAYMENT');
});

test('gravação falha e o webhook confirma: ativa e adota a assinatura, sem criar outra', function () {
    Queue::fake([CreateAsaasSubscription::class]);
    $asaas = statefulAsaas();
    $company = activationPending();
    failPersistOnce();
    submitActivation(activationScreen());

    (new ProcessAsaasWebhook('PAYMENT_CONFIRMED', ['payment' => ['id' => 'pay_1', 'customer' => 'cus_1', 'subscription' => null, 'externalReference' => "setup_fee_{$company->id}"]]))
        ->handle(app(CompanyService::class));

    expect($company->fresh()->status)->toBe('ACTIVE');
    $job = Queue::pushed(CreateAsaasSubscription::class)->sole();
    expect($job->fromActivation)->toBeTrue()->and($job->nextDueDate)->toBe(now()->addMonthNoOverflow()->toDateString());
    app()->call([$job, 'handle']);

    expect($asaas->charged)->toBe(1)
        ->and($asaas->subscriptions)->toHaveCount(1)
        ->and($company->fresh()->asaas_subscription_id)->toBe('sub_1')
        ->and(Subscription::where('company_id', $company->id)->count())->toBe(1);
});

test('assinatura criada pelo webhook começa no mês seguinte: o 1º mês está na taxa', function () {
    Queue::fake([CreateAsaasSubscription::class]);
    $asaas = statefulAsaas();
    $company = activationPending(['asaas_setup_charge_id' => 'pay_pix', 'subscription_payment_method' => 'PIX']);

    (new ProcessAsaasWebhook('PAYMENT_RECEIVED', ['payment' => ['id' => 'pay_pix', 'customer' => 'cus_1']]))->handle(app(CompanyService::class));
    app()->call([Queue::pushed(CreateAsaasSubscription::class)->sole(), 'handle']);

    expect(activeSubscriptions($asaas))->toHaveCount(1)
        ->and(activeSubscriptions($asaas)[0]['nextDueDate'])->toBe(now()->addMonthNoOverflow()->toDateString())
        ->and($asaas->charged)->toBe(0);
});

test('com o checkout ainda rodando, o job da assinatura espera em vez de criar outra', function () {
    $asaas = statefulAsaas();
    $company = activationPending();
    $lock = Cache::lock(ActivationPaymentService::lockKey($company), 30);
    $lock->get();
    $job = (new CreateAsaasSubscription($company, now()->addMonth()->toDateString(), true))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $job->assertReleased();
    expect($asaas->subscriptions)->toBe([]);
    $lock->release();
});
