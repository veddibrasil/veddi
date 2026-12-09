<?php

use App\Jobs\ProvisionCardTerminalCustomer;
use App\Livewire\Admin\Settings\CardTerminalSettings;
use App\Models\Branch;
use App\Models\CardTerminalCustomer;
use App\Models\Company;
use App\Models\PaymentTerminal;
use App\Models\User;
use App\Services\Payment\Terminal\CardTerminalLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function settingsTerminalBranch(Company $company, string $name = 'Filial Centro'): Branch
{
    return Branch::withoutGlobalScopes()->firstOrCreate(
        ['company_id' => $company->id, 'name' => $name],
        ['active' => true],
    );
}

function settingsTerminalCompany(array $attributes = []): Company
{
    $company = Company::create(array_merge([
        'name' => 'Empresa Vínculo', 'slug' => 'vinc-'.uniqid(), 'order_prefix' => 'VNC', 'active' => true,
        'status' => 'ACTIVE', 'plan' => 'essencial', 'owner_cpf_cnpj' => '12345678000199',
        'pdv_module_enabled' => true, 'card_terminal_provisioned_at' => now(),
    ], $attributes))->fresh();

    CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'provider' => 'connecttef', 'document' => preg_replace('/\D/', '', $company->owner_cpf_cnpj),
        'request_identifier' => "veddi-company-{$company->id}", 'active' => true,
    ]);

    return $company;
}

function settingsTerminalAdmin(Company $company, string $role = 'company_admin'): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role]);

    return $user;
}

test('admin gera o QR de vínculo e a tela sai do estado de espera quando a maquininha é confirmada', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR-PAYLOAD', 'referencia' => 'x', 'expiresAt' => now()->addMinutes(5)->timestamp], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $admin = settingsTerminalAdmin($company);

    $component = Livewire::actingAs($admin)
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertHasNoErrors()
        ->assertSet('qrCode', 'QR-PAYLOAD');

    $terminal = PaymentTerminal::withoutGlobalScopes()->firstOrFail();
    expect($terminal->status)->toBe('pending_identification');

    // ConnectTEF confirma o vínculo (smartpos.identificado já processado).
    $terminal->update(['status' => 'active', 'external_terminal_id' => 'SP-5']);

    $component->call('checkLinking')
        ->assertSet('qrCode', null)
        ->assertSee('vinculada ao PDV');
});

test('nome obrigatório para abrir o vínculo', function () {
    Http::fake();
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->set('name', '')
        ->call('startLinking')
        ->assertHasErrors(['name']);

    Http::assertNothingSent();
});

test('empresa pode vincular várias maquininhas gratuitamente', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR', 'referencia' => 'x', 'expiresAt' => now()->addMinutes(5)->timestamp], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $admin = settingsTerminalAdmin($company);

    Livewire::actingAs($admin)->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])->set('name', 'Caixa 1')->call('startLinking');

    Livewire::actingAs($admin)
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->set('name', 'Caixa 2')
        ->call('startLinking')
        ->assertHasNoErrors();

    expect(PaymentTerminal::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(2);
});

test('inativar maquininha a remove do PDV', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $customerId = CardTerminalCustomer::withoutGlobalScopes()->where('company_id', $company->id)->value('id');
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => settingsTerminalBranch($company)->id, 'card_terminal_customer_id' => $customerId, 'name' => 'Caixa 1',
        'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'SP-1',
        'identification_reference' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->call('deactivate', $terminal->id);

    expect($terminal->refresh()->status)->toBe('inactive');
});

test('papel que não é admin não abre nem inativa maquininha', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR', 'referencia' => 'x', 'expiresAt' => now()->addMinutes(5)->timestamp], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $manager = settingsTerminalAdmin($company, 'branch_manager');

    Livewire::actingAs($manager)
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->assertForbidden();

    expect(PaymentTerminal::withoutGlobalScopes()->count())->toBe(0);
});

test('vínculo grava a filial e mostra as etapas de ativação e uso no PDV', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR-FILIAL', 'expiresAt' => now()->addMinutes(5)->timestamp], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $branch = settingsTerminalBranch($company);
    CardTerminalCustomer::query()->firstOrFail()->update(['activation_code' => 'ATIVACAO-123']);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => $branch])
        ->assertSee('ATIVACAO-123')
        ->assertSeeHtml('href="'.route('admin.branches.payments', $branch).'"')
        ->assertSeeHtml('href="'.route('admin.pdv').'"')
        ->set('name', '  Caixa Centro  ')
        ->call('startLinking')
        ->assertHasNoErrors()
        ->assertSet('qrCode', 'QR-FILIAL');

    expect(PaymentTerminal::query()->firstOrFail())
        ->branch_id->toBe($branch->id)
        ->name->toBe('Caixa Centro');
});

test('lista e inativação ficam isoladas por filial da mesma empresa', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $own = settingsTerminalBranch($company);
    $other = settingsTerminalBranch($company, 'Filial Jardim');
    $terminal = PaymentTerminal::create([
        'company_id' => $company->id, 'branch_id' => $other->id,
        'name' => 'Máquina exclusiva Jardim', 'mode' => 'connecttef', 'status' => 'active',
    ]);

    $component = Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => $own])
        ->assertDontSee('Máquina exclusiva Jardim');
    expect(fn () => $component->call('deactivate', $terminal->id))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

    expect($terminal->refresh()->status)->toBe('active');
});

test('maquininhas de outra filial não limitam novos vínculos', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR-LIVRE', 'expiresAt' => now()->addMinutes(5)->timestamp], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    PaymentTerminal::create([
        'company_id' => $company->id, 'branch_id' => settingsTerminalBranch($company, 'Outra')->id,
        'name' => 'Outra filial', 'mode' => 'connecttef', 'status' => 'active',
    ]);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->assertSee('1 maquininha vinculada')
        ->assertSee('Uso gratuito, sem limite de maquininhas')
        ->set('name', 'Novo caixa')
        ->call('startLinking')
        ->assertHasNoErrors()
        ->assertSet('qrCode', 'QR-LIVRE');

    expect(PaymentTerminal::query()->licensed()->count())->toBe(2);
});

test('maquininhas não exigem contratação na assinatura', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR-GRATIS', 'expiresAt' => now()->addMinutes(5)->timestamp], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->assertSee('Grátis')
        ->assertDontSee('Gerenciar licenças')
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertHasNoErrors()
        ->assertSet('qrCode', 'QR-GRATIS');
});

test('cancelamento e expiração do QR encerram a tentativa e não aceitam identificação atrasada', function (bool $expire) {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'QR', 'expiresAt' => now()->addMinutes(5)->timestamp], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $component = Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->set('name', 'Caixa 1')->call('startLinking');
    $terminal = PaymentTerminal::query()->firstOrFail();

    if ($expire) {
        $this->travel(6)->minutes();
        $component->call('checkLinking')->assertSee('expirou');
    } else {
        $component->call('cancelLinking');
    }
    $component->assertSet('qrCode', null)->assertSet('pendingTerminalId', null);
    expect($terminal->refresh()->status)->toBe('inactive');
    expect(fn () => app(\App\Services\Payment\Terminal\CardTerminalLinkService::class)->completeIdentification([
        'referencia' => $terminal->identification_reference,
        'documentoCliente' => '12345678000199', 'smartposId' => 'SP-ATRASADO',
    ]))->toThrow(\App\Exceptions\CardTerminalEventRejected::class, 'cancelado');
    expect($terminal->refresh()->status)->toBe('inactive');
})->with([false, true]);

test('visita posterior permite substituir o QR pendente', function () {
    Http::fake(['*/qrcode' => Http::response(['qrCode' => 'NOVO-QR', 'expiresAt' => now()->addMinutes(5)->timestamp], 201)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $branch = settingsTerminalBranch($company);
    $terminal = app(\App\Services\Payment\Terminal\CardTerminalLinkService::class)->startLinking($company, 'Caixa 1', $branch->id)['terminal'];

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => $branch])
        ->assertSee('Gerar novo QR')
        ->call('restartLinking', $terminal->id)
        ->assertHasNoErrors()
        ->assertSet('qrCode', 'NOVO-QR');

    expect($terminal->refresh()->status)->toBe('inactive');
    expect(PaymentTerminal::query()->licensed()->count())->toBe(1);
    expect(PaymentTerminal::query()->licensed()->firstOrFail()->branch_id)->toBe($branch->id);
});

test('filial de outra empresa não pode ser aberta nem usada pelo serviço de vínculo', function () {
    Http::fake();
    $company = settingsTerminalCompany();
    $other = settingsTerminalCompany(['owner_cpf_cnpj' => '99887766000155']);
    $branch = settingsTerminalBranch($other);
    app()->instance('current.company', $company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => $branch])
        ->assertForbidden();
    expect(fn () => app(\App\Services\Payment\Terminal\CardTerminalLinkService::class)->startLinking($company, 'Caixa', $branch->id))
        ->toThrow(\App\Exceptions\PdvPaymentException::class, 'filial');
    Http::assertNothingSent();
});

test('maquininha antiga sem filial pode ser atribuída uma única vez', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $own = settingsTerminalBranch($company);
    $other = settingsTerminalBranch($company, 'Outra');
    $terminal = PaymentTerminal::create([
        'company_id' => $company->id, 'name' => 'Caixa legado', 'mode' => 'connecttef', 'status' => 'active',
    ]);
    $admin = settingsTerminalAdmin($company);

    Livewire::actingAs($admin)->test(CardTerminalSettings::class, ['branch' => $own])
        ->assertSee('Maquininhas sem filial')
        ->call('assignToBranch', $terminal->id)
        ->assertSee('associada a Filial Centro');
    expect($terminal->refresh()->branch_id)->toBe($own->id);
    expect(PaymentTerminal::query()->licensed()->count())->toBe(1);

    $component = Livewire::actingAs($admin)->test(CardTerminalSettings::class, ['branch' => $other])
        ->assertDontSee('Caixa legado');
    expect(fn () => $component->call('assignToBranch', $terminal->id))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect($terminal->refresh()->branch_id)->toBe($own->id);
});

test('rotas e navegação ligam filiais, pagamentos e maquininhas e preservam o link antigo', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $branch = settingsTerminalBranch($company);
    $this->actingAs(settingsTerminalAdmin($company));

    $this->get(route('admin.branches.index'))->assertOk()->assertSee(route('admin.branches.card-terminals', $branch), false);
    $this->get(route('admin.branches.card-terminals', $branch))->assertOk()->assertSee('Maquininhas — Filial Centro');
    $this->get(route('admin.branches.payments', $branch))->assertOk()->assertSee('configure as maquininhas desta filial');
    $this->get(route('admin.settings.card-terminals'))->assertRedirect(route('admin.branches.index'));
});

test('gerente não vê link de maquininhas nem acessa a rota diretamente', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $branch = settingsTerminalBranch($company);
    $manager = settingsTerminalAdmin($company, 'branch_manager');
    $manager->companies()->updateExistingPivot($company->id, ['branch_id' => $branch->id]);

    $this->actingAs($manager)->get(route('admin.branches.edit', $branch))
        ->assertOk()->assertDontSee(route('admin.branches.card-terminals', $branch), false);
    $this->get(route('admin.branches.card-terminals', $branch))->assertForbidden();
});

test('falha do provedor mostra erro recuperável e encerra a tentativa da filial', function () {
    Http::fake(['*/qrcode' => Http::response(['erro' => ['codigo' => 'SMARTPOS_INDISPONIVEL']], 404)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertHasErrors('name')
        ->assertSet('pendingTerminalId', null)
        ->assertSet('qrCode', null)
        ->assertSee('Não foi possível gerar o QR');
    expect(PaymentTerminal::query()->licensed()->count())->toBe(0);
});

test('cadastro prévio indisponível ou já feito no portal não impede o QR', function (int $status, string $code, bool $marksProvisioned) {
    Http::fake([
        '*/v1/customers' => Http::response(['erro' => ['codigo' => $code, 'mensagem' => 'Recusado.']], $status),
        '*/qrcode' => Http::response(['qrCode' => 'QR-PORTAL', 'expiresAt' => now()->addMinutes(10)->timestamp], 201),
    ]);
    $company = settingsTerminalCompany(['card_terminal_provisioned_at' => null]);
    app()->instance('current.company', $company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertHasNoErrors()
        ->assertSet('qrCode', 'QR-PORTAL');

    expect($company->fresh()->card_terminal_provisioned_at !== null)->toBe($marksProvisioned);
})->with([
    'chave de homologação' => [403, 'AMBIENTE_NAO_PERMITIDO', false],
    'cliente criado no portal' => [409, 'CLIENTE_JA_CADASTRADO', true],
    'identificador já usado' => [409, 'IDENTIFICADOR_REQUISICAO_REUTILIZADO', false],
]);

test('maquininha aguardando o QR não conta como vinculada', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    PaymentTerminal::create([
        'company_id' => $company->id, 'branch_id' => settingsTerminalBranch($company)->id,
        'name' => 'Pendente', 'mode' => 'connecttef', 'status' => 'pending_identification',
    ]);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->assertSee('0 maquininhas vinculadas');
});

test('cada documento da empresa usa um identificador de cadastro próprio', function () {
    $company = settingsTerminalCompany();
    $links = app(\App\Services\Payment\Terminal\CardTerminalLinkService::class);
    $company->update(['owner_cpf_cnpj' => '98765432000100']);
    $first = $links->ensureCustomer($company)->request_identifier;
    $company->update(['owner_cpf_cnpj' => '11222333000181']);

    expect($links->ensureCustomer($company)->request_identifier)->not->toBe($first);
});

test('recusa do ConnectTEF no QR mostra o motivo em vez de pedir nova tentativa', function () {
    Http::fake(['*/qrcode' => Http::response(['mensagem' => 'Cliente inativo'], 403)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertHasErrors('name')
        ->assertSee('Cliente inativo. Fale com o suporte.')
        ->assertDontSee('Tente novamente');
});

test('instabilidade do ConnectTEF no QR pede nova tentativa', function () {
    Http::fake(['*/qrcode' => Http::response(['erro' => ['codigo' => 'ERRO_INTERNO']], 500)]);
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)])
        ->set('name', 'Caixa 1')
        ->call('startLinking')
        ->assertHasErrors('name')
        ->assertSee('Tente novamente em instantes.');
});

test('navegador não pode trocar a filial nem o vínculo pendente', function (string $property) {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $component = Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => settingsTerminalBranch($company)]);

    expect(fn () => $component->set($property, 999))
        ->toThrow(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
})->with(['branch.id', 'pendingTerminalId']);

test('maquininha criada na filial aparece somente no PDV daquela filial', function () {
    $ctx = pdvContext();
    $company = $ctx['company'];
    app()->instance('current.company', $company);
    $other = settingsTerminalBranch($company, 'Outra filial');
    $terminal = PaymentTerminal::create([
        'company_id' => $company->id, 'branch_id' => $ctx['branch']->id,
        'name' => 'Caixa próprio', 'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'SP-FILIAL',
    ]);
    $otherTerminal = PaymentTerminal::create([
        'company_id' => $company->id, 'branch_id' => $other->id,
        'name' => 'Caixa de outra filial', 'mode' => 'connecttef', 'status' => 'active', 'external_terminal_id' => 'SP-OUTRA',
    ]);

    $component = Livewire::actingAs($ctx['admin'])->test(\App\Livewire\Admin\Pdv\Terminal::class);
    expect($component->instance()->integratedTerminals()->pluck('id')->all())->toBe([$terminal->id]);

    $component->set('selectedBranchId', $other->id);
    expect($component->instance()->integratedTerminals()->pluck('id')->all())->toBe([$otherTerminal->id]);
});

test('documento de teste vale no vínculo fora de produção e é ignorado em produção', function (string $environment, string $expected) {
    config(['connecttef.test_document' => '111.444.777-35']);
    $company = settingsTerminalCompany();
    app()->detectEnvironment(fn () => $environment);

    expect(app(CardTerminalLinkService::class)->documentFor($company))->toBe($expected)
        ->and($company->fresh()->owner_cpf_cnpj)->toBe('12345678000199');
})->with([
    'local' => ['local', '11144477735'],
    'staging' => ['staging', '11144477735'],
    'produção' => ['production', '12345678000199'],
]);

function settingsTerminalCompanyWithoutDocument(array $attributes = []): Company
{
    return Company::create(array_merge([
        'name' => 'Empresa Sem Documento', 'slug' => 'semdoc-'.uniqid(), 'order_prefix' => 'SDC', 'active' => true,
        'status' => 'ACTIVE', 'plan' => 'essencial', 'pdv_module_enabled' => true,
    ], $attributes))->fresh();
}

test('sem documento a tela pede o CPF ou CNPJ da filial e libera o vínculo depois de salvo', function (string $typed, string $stored) {
    Queue::fake();
    Http::fake([
        '*/qrcode' => Http::response(['qrCode' => 'QR-PAYLOAD', 'referencia' => 'x', 'expiresAt' => now()->addMinutes(5)->timestamp], 201),
        '*' => Http::response([], 201),
    ]);
    $company = settingsTerminalCompanyWithoutDocument();
    app()->instance('current.company', $company);
    $branch = settingsTerminalBranch($company);

    $component = Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => $branch])
        ->assertSee('cadastre o CPF ou CNPJ')
        ->assertDontSee('Gerar QR de vínculo');

    Queue::assertNothingPushed();

    $component->set('branchDocument', $typed)
        ->call('saveDocument')
        ->assertHasNoErrors()
        ->assertSee('Gerar QR de vínculo');

    expect($branch->fresh()->card_terminal_document)->toBe($stored)
        ->and($branch->fresh()->cnpj)->toBeNull()
        ->and($company->fresh()->owner_cpf_cnpj)->toBeNull();
    Queue::assertPushed(ProvisionCardTerminalCustomer::class, fn ($job) => $job->branchId === $branch->id);

    $component->set('name', 'Caixa 1')->call('startLinking')->assertHasNoErrors()->assertSet('qrCode', 'QR-PAYLOAD');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/qrcode') && str_contains($request->body(), $stored));
    expect(CardTerminalCustomer::withoutGlobalScopes()->where('company_id', $company->id)->value('document'))->toBe($stored);
})->with([
    'CPF com pontuação' => ['111.444.777-35', '11144477735'],
    'CNPJ' => ['11.222.333/0001-81', '11222333000181'],
]);

test('documento inválido ou de outra empresa não é salvo', function (string $typed) {
    Queue::fake();
    Http::fake();
    settingsTerminalCompany(['owner_cpf_cnpj' => '11222333000181']);
    $company = settingsTerminalCompanyWithoutDocument();
    app()->instance('current.company', $company);
    $branch = settingsTerminalBranch($company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => $branch])
        ->set('branchDocument', $typed)
        ->call('saveDocument')
        ->assertHasErrors('branchDocument');

    expect($branch->fresh()->card_terminal_document)->toBeNull();
    Http::assertNothingSent();
})->with([
    'vazio' => [''],
    'curto' => ['123'],
    'CPF com dígito errado' => ['111.444.777-00'],
    'letras' => ['abc11144477735'],
    'de outra empresa' => ['11222333000181'],
]);

test('com documento da empresa a filial não informa outro', function () {
    Queue::fake();
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $branch = settingsTerminalBranch($company);

    Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => $branch])
        ->assertDontSee('CPF ou CNPJ da filial')
        ->set('branchDocument', '111.444.777-35')
        ->call('saveDocument')
        ->assertForbidden();

    expect($branch->fresh()->card_terminal_document)->toBeNull();
});

test('documento da filial: informado na tela vale sobre o fiscal e perde para o da empresa', function () {
    $links = app(CardTerminalLinkService::class);
    $company = settingsTerminalCompanyWithoutDocument();
    $branch = settingsTerminalBranch($company);

    $branch->update(['cnpj' => '11222333000181']);
    expect($links->documentFor($company, $branch))->toBe('11222333000181');

    $branch->update(['card_terminal_document' => '11144477735']);
    expect($links->documentFor($company, $branch))->toBe('11144477735');

    $company->update(['owner_cpf_cnpj' => '12345678000199']);
    expect($links->documentFor($company, $branch))->toBe('12345678000199');
});

test('documento de filial de outra empresa nunca é usado', function () {
    $other = settingsTerminalCompanyWithoutDocument();
    $branch = settingsTerminalBranch($other);
    $branch->update(['card_terminal_document' => '11144477735']);

    expect(fn () => app(CardTerminalLinkService::class)->documentFor(settingsTerminalCompanyWithoutDocument(), $branch))
        ->toThrow(\App\Exceptions\PdvPaymentException::class);
});

test('job de cadastro sem documento termina sem erro e sem chamar o provedor', function () {
    Http::fake();
    $company = settingsTerminalCompanyWithoutDocument();

    (new ProvisionCardTerminalCustomer($company->id))->handle(app(CardTerminalLinkService::class));

    Http::assertNothingSent();
    expect(CardTerminalCustomer::withoutGlobalScopes()->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// Mover maquininha entre filiais e liberar do totem
// ---------------------------------------------------------------------------

test('admin move maquininha ativa para outra filial', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $admin = settingsTerminalAdmin($company);

    $branchA = settingsTerminalBranch($company, 'Filial A');
    $branchB = settingsTerminalBranch($company, 'Filial B');

    $customer = \App\Models\CardTerminalCustomer::withoutGlobalScopes()
        ->where('company_id', $company->id)->first();

    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchA->id,
        'card_terminal_customer_id' => $customer->id,
        'name' => 'Caixa 1', 'mode' => PaymentTerminal::MODE_CONNECTTEF,
        'status' => PaymentTerminal::STATUS_ACTIVE,
        'identification_reference' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    Livewire::actingAs($admin)
        ->test(CardTerminalSettings::class, ['branch' => $branchA])
        ->call('openMove', $terminal->id)
        ->set('targetBranchId', $branchB->id)
        ->call('moveToBranch')
        ->assertHasNoErrors();

    expect($terminal->fresh()->branch_id)->toBe($branchB->id);
});

test('mover bloqueia quando há cobrança em andamento', function (string $state) {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $admin = settingsTerminalAdmin($company);

    $branchA = settingsTerminalBranch($company, 'Filial A');
    $branchB = settingsTerminalBranch($company, 'Filial B');

    $customer = \App\Models\CardTerminalCustomer::withoutGlobalScopes()
        ->where('company_id', $company->id)->first();

    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchA->id,
        'card_terminal_customer_id' => $customer->id,
        'name' => 'Caixa 2', 'mode' => PaymentTerminal::MODE_CONNECTTEF,
        'status' => PaymentTerminal::STATUS_ACTIVE,
        'identification_reference' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    $order = \App\Models\Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchA->id,
        'subtotal' => 10.00, 'total' => 10.00, 'delivery_fee' => 0,
        'discount' => 0, 'fee' => 0, 'net_value' => 0,
        'status' => 'pending', 'payment_method' => 'card',
        'order_type' => 'pickup', 'order_number' => 'TST-'.uniqid(),
    ]);
    \App\Models\Payment::withoutGlobalScopes()->create([
        'order_id' => $order->id, 'company_id' => $company->id,
        'payment_terminal_id' => $terminal->id,
        'payment_gateway' => 'connecttef', 'method' => 'card',
        'amount' => '10.00', 'status' => 'pending',
        'terminal_status' => $state,
    ]);

    Livewire::actingAs($admin)
        ->test(CardTerminalSettings::class, ['branch' => $branchA])
        ->call('openMove', $terminal->id)
        ->set('targetBranchId', $branchB->id)
        ->call('moveToBranch')
        ->assertHasErrors('targetBranchId');

    expect($terminal->fresh()->branch_id)->toBe($branchA->id);
})->with(\App\Services\Kiosk\KioskOrderService::OPEN_CHARGE_STATES);

test('mover libera maquininha do totem automaticamente', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $admin = settingsTerminalAdmin($company);

    $branchA = settingsTerminalBranch($company, 'Filial A');
    $branchB = settingsTerminalBranch($company, 'Filial B');

    $customer = \App\Models\CardTerminalCustomer::withoutGlobalScopes()
        ->where('company_id', $company->id)->first();

    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchA->id,
        'card_terminal_customer_id' => $customer->id,
        'name' => 'Caixa 3', 'mode' => PaymentTerminal::MODE_CONNECTTEF,
        'status' => PaymentTerminal::STATUS_ACTIVE,
        'identification_reference' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    $kiosk = \App\Models\Kiosk::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchA->id,
        'payment_terminal_id' => $terminal->id,
        'name' => 'Totem A', 'status' => \App\Models\Kiosk::STATUS_ACTIVE,
        'payment_methods' => ['card'],
    ]);

    Livewire::actingAs($admin)
        ->test(CardTerminalSettings::class, ['branch' => $branchA])
        ->call('openMove', $terminal->id)
        ->set('targetBranchId', $branchB->id)
        ->call('moveToBranch')
        ->assertHasNoErrors();

    expect($terminal->fresh()->branch_id)->toBe($branchB->id);
    expect($kiosk->fresh()->payment_terminal_id)->toBeNull();
});

test('admin libera maquininha do totem sem mover de filial', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $admin = settingsTerminalAdmin($company);

    $branch = settingsTerminalBranch($company);

    $customer = \App\Models\CardTerminalCustomer::withoutGlobalScopes()
        ->where('company_id', $company->id)->first();

    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id,
        'card_terminal_customer_id' => $customer->id,
        'name' => 'Caixa 4', 'mode' => PaymentTerminal::MODE_CONNECTTEF,
        'status' => PaymentTerminal::STATUS_ACTIVE,
        'identification_reference' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    $kiosk = \App\Models\Kiosk::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id,
        'payment_terminal_id' => $terminal->id,
        'name' => 'Totem B', 'status' => \App\Models\Kiosk::STATUS_ACTIVE,
        'payment_methods' => ['card'],
    ]);

    Livewire::actingAs($admin)
        ->test(CardTerminalSettings::class, ['branch' => $branch])
        ->call('releaseFromKiosk', $terminal->id)
        ->assertHasNoErrors();

    expect($kiosk->fresh()->payment_terminal_id)->toBeNull();
    expect($terminal->fresh()->branch_id)->toBe($branch->id);
});

test('mover para mesma filial retorna erro', function () {
    $company = settingsTerminalCompany();
    app()->instance('current.company', $company);
    $admin = settingsTerminalAdmin($company);

    $branch = settingsTerminalBranch($company);

    $customer = \App\Models\CardTerminalCustomer::withoutGlobalScopes()
        ->where('company_id', $company->id)->first();

    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branch->id,
        'card_terminal_customer_id' => $customer->id,
        'name' => 'Caixa 5', 'mode' => PaymentTerminal::MODE_CONNECTTEF,
        'status' => PaymentTerminal::STATUS_ACTIVE,
        'identification_reference' => (string) \Illuminate\Support\Str::uuid(),
    ]);

    Livewire::actingAs($admin)
        ->test(CardTerminalSettings::class, ['branch' => $branch])
        ->call('openMove', $terminal->id)
        ->set('targetBranchId', $branch->id)
        ->call('moveToBranch')
        ->assertHasErrors('targetBranchId');
});

test('mover recusa filial com CPF/CNPJ diferente do vínculo e aceita a de mesmo documento', function (string $targetDocument, bool $moves) {
    // Sem documento na empresa, cada filial usa o seu.
    $company = Company::create([
        'name' => 'Por filial', 'slug' => 'filial-doc-'.uniqid(), 'order_prefix' => 'FDC', 'active' => true,
        'status' => 'ACTIVE', 'plan' => 'essencial', 'pdv_module_enabled' => true, 'card_terminal_provisioned_at' => now(),
    ]);
    app()->instance('current.company', $company);
    $branchA = settingsTerminalBranch($company, 'Filial A');
    $branchB = settingsTerminalBranch($company, 'Filial B');
    $branchA->update(['card_terminal_document' => '12345678000195']);
    $branchB->update(['card_terminal_document' => $targetDocument ?: null]);

    $customer = CardTerminalCustomer::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'provider' => 'connecttef', 'document' => '12345678000195',
        'request_identifier' => 'veddi-filial-a', 'active' => true,
    ]);
    $terminal = PaymentTerminal::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $branchA->id, 'card_terminal_customer_id' => $customer->id,
        'name' => 'Caixa', 'mode' => PaymentTerminal::MODE_CONNECTTEF, 'status' => PaymentTerminal::STATUS_ACTIVE,
    ]);

    $component = Livewire::actingAs(settingsTerminalAdmin($company))
        ->test(CardTerminalSettings::class, ['branch' => $branchA])
        ->call('openMove', $terminal->id)
        ->set('targetBranchId', $branchB->id)
        ->call('moveToBranch');

    $moves ? $component->assertHasNoErrors() : $component->assertHasErrors('targetBranchId');
    expect($terminal->fresh()->branch_id)->toBe($moves ? $branchB->id : $branchA->id);
})->with([
    'mesmo documento' => ['12345678000195', true],
    'outro documento' => ['11222333000181', false],
    'sem documento' => ['', false],
]);
