<?php

use App\Livewire\Admin\Branches\DeliverySettings;
use App\Livewire\Admin\Branches\PaymentSettings;
use App\Livewire\Admin\Categories\Index as Categories;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\Setup\Wizard;
use App\Livewire\Chat\OrderChat;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DeliverySetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Company\SetupProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function sgCompany(array $overrides = []): Company
{
    $company = Company::create(array_merge([
        'name' => 'Guia '.uniqid(),
        'slug' => 'guia-'.uniqid(),
        'order_prefix' => 'GUI',
        'active' => true,
        'plan' => 'pro',
    ], $overrides));

    app()->instance('current.company', $company);

    return $company;
}

/** Filial como o cadastro público cria: sem endereço e sem horários. */
function sgBranch(Company $company, array $overrides = []): Branch
{
    return Branch::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id,
        'name' => 'Centro',
        'address' => '',
        'city' => '',
        'active' => true,
    ], $overrides));
}

function sgUser(Company $company, string $role = 'company_admin', ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => $role, 'branch_id' => $branch?->id]);

    return $user;
}

function sgComplete(Company $company): Branch
{
    $company->update(['email' => 'financeiro@loja.test']);

    $branch = sgBranch($company, [
        'address' => 'Rua A', 'city' => 'Maringá', 'state' => 'PR', 'cep' => '87013-000',
        'business_hours' => [1 => ['opens_at' => '08:00', 'closes_at' => '20:00']],
        'payment_methods' => ['chat' => ['delivery' => ['cash'], 'pickup' => ['cash']]],
    ]);

    DeliverySetting::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'fee_type' => 'flat', 'flat_fee' => 5, 'active' => true]);

    $category = ProductCategory::create(['company_id' => $company->id, 'name' => 'Salgados', 'active' => true, 'sort_order' => 0]);
    $product = Product::create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Coxinha', 'price' => 8, 'active' => true, 'available_in_delivery' => true]);
    $product->branches()->attach($branch->id, ['available' => true]);

    return $branch->fresh();
}

function sgSteps(Company $company): array
{
    return app(SetupProgress::class)->steps($company->fresh());
}

test('empresa recém-cadastrada tem os obrigatórios pendentes, mesmo com a filial criada', function () {
    $company = sgCompany();
    sgBranch($company);

    $steps = sgSteps($company);

    expect(app(SetupProgress::class)->isReady($steps))->toBeFalse()
        ->and($steps['filial']['missing'])->toContain('CEP', 'UF', 'Confirmar dias e horários de funcionamento')
        ->and($steps['entrega']['done'])->toBeFalse()
        ->and($steps['pagamentos']['done'])->toBeFalse()
        ->and($steps['produtos']['done'])->toBeFalse()
        ->and($steps['empresa']['done'])->toBeTrue()
        // Agendamento vem ligado por padrão: não pode marcar "Operação" como feita.
        ->and($steps['operacao']['done'])->toBeFalse();
});

test('com os obrigatórios preenchidos a loja fica pronta e o logo não é exigido', function () {
    $company = sgCompany(['plan' => 'essencial']);
    sgComplete($company);

    expect(app(SetupProgress::class)->isReady(sgSteps($company)))->toBeTrue();
});

test('dinheiro nas duas modalidades dispensa o e-mail da Vindi', function () {
    $company = sgCompany();
    sgComplete($company);
    $company->update(['email' => null]);

    expect(sgSteps($company)['empresa']['done'])->toBeTrue();
});

test('entrega inativa fica pendente; filial sem entrega fica resolvida', function () {
    $company = sgCompany();
    $branch = sgComplete($company);
    DeliverySetting::withoutGlobalScopes()->where('branch_id', $branch->id)->update(['active' => false]);

    expect(sgSteps($company)['entrega']['done'])->toBeFalse();

    $branch->update(['offers_delivery' => false]);

    expect(sgSteps($company)['entrega']['done'])->toBeTrue();
});

test('dados de outra empresa não contam como progresso', function () {
    sgComplete(sgCompany());
    $company = sgCompany();
    sgBranch($company);

    $steps = sgSteps($company);

    expect($steps['categorias']['done'])->toBeFalse()
        ->and($steps['produtos']['done'])->toBeFalse();
});

test('venda do PDV não conta como pedido de teste', function () {
    $company = sgCompany();
    $branch = sgComplete($company);
    $order = fn (string $type) => Order::create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'channel' => 'chat', 'order_type' => $type,
        'status' => 'delivered', 'subtotal' => 8, 'total' => 8, 'payment_method' => 'CASH',
    ]);

    $order('pdv');
    expect(sgSteps($company)['teste']['done'])->toBeFalse();

    $order('pickup');
    expect(sgSteps($company)['teste']['done'])->toBeTrue();
});

test('o guia abre no primeiro passo pendente', function () {
    $company = sgCompany(['email' => 'a@b.test']);
    sgBranch($company);

    $this->actingAs(sgUser($company))
        ->get(route('admin.setup'))
        ->assertOk()
        ->assertSee('Primeiros passos')
        ->assertSee('Confirmar dias e horários de funcionamento');
});

test('cada passo do guia renderiza', function () {
    $company = sgCompany(['pdv_module_enabled' => true, 'fiscal_notes_enabled' => true, 'kiosk_module_enabled' => true]);
    sgComplete($company);
    $admin = sgUser($company);

    foreach (array_keys(sgSteps($company)) as $step) {
        $this->actingAs($admin)->get(route('admin.setup', ['passo' => $step]))->assertOk();
    }
});

test('sem módulo PDV o passo Operação embute prazo/agendamento e não oferece mesas/taxas', function () {
    $company = sgCompany();
    $branch = sgComplete($company);

    $this->actingAs(sgUser($company))
        ->get(route('admin.setup', ['passo' => 'operacao']))
        ->assertOk()
        ->assertSee('Prazo para aceitar pedidos do chat')
        ->assertSee('Agendamento de Pedidos')
        ->assertDontSee('Mesas e comandas')
        ->assertDontSee('Taxa de serviço e gorjetas')
        ->assertDontSee(route('admin.branches.tables', $branch))
        ->assertDontSee(route('admin.branches.service-charges', $branch));
});

test('passo do PDV avisa quando nenhum produto está liberado para o terminal', function () {
    $company = sgCompany(['pdv_module_enabled' => true]);
    sgComplete($company);
    Product::withoutGlobalScopes()->where('company_id', $company->id)->update(['available_in_pdv' => false]);

    expect(implode(' ', sgSteps($company)['pdv']['missing']))->toContain('Disponível no PDV');

    Product::withoutGlobalScopes()->where('company_id', $company->id)->update(['available_in_pdv' => true]);

    expect(implode(' ', sgSteps($company)['pdv']['missing']))->not->toContain('Disponível no PDV');
});

test('só o administrador abre o guia', function () {
    $company = sgCompany();
    $branch = sgBranch($company);

    foreach (['branch_manager', 'caixa', 'cozinha'] as $role) {
        $this->actingAs(sgUser($company, $role, $branch))->get(route('admin.setup'))->assertForbidden();
    }
});

test('filial de outra empresa na URL é ignorada', function () {
    $foreign = sgBranch(sgCompany(), ['name' => 'Filial Alheia']);
    $company = sgCompany();
    $own = sgBranch($company);

    $this->actingAs(sgUser($company))
        ->get(route('admin.setup', ['passo' => 'entrega', 'filial' => $foreign->id]))
        ->assertOk()
        ->assertDontSee('Filial Alheia');

    expect($own->fresh()->offers_delivery)->toBeTrue();
});

test('filial incompleta selecionada não esconde que a loja já pode vender', function () {
    $company = sgCompany();
    sgComplete($company);
    $new = sgBranch($company, ['name' => 'Filial Norte']);

    $this->actingAs(sgUser($company))
        ->get(route('admin.setup', ['passo' => 'entrega', 'filial' => $new->id]))
        ->assertSee('Sua loja já pode vender. A filial Filial Norte ainda não');
});

test('"Fazer depois" só vale para passo opcional', function () {
    $company = sgCompany();
    sgBranch($company);
    $admin = sgUser($company);

    Livewire::actingAs($admin)->withQueryParams(['passo' => 'impressora'])->test(Wizard::class)
        ->call('skip')
        ->assertRedirect();

    expect($company->fresh()->setup_state['skipped'])->toBe(['impressora']);

    Livewire::actingAs($admin)->withQueryParams(['passo' => 'entrega'])->test(Wizard::class)
        ->call('skip')
        ->assertForbidden();
});

test('tela embutida volta para o guia ao salvar', function () {
    $company = sgCompany();
    $branch = sgBranch($company);
    $admin = sgUser($company);

    Livewire::actingAs($admin)->test(PaymentSettings::class, ['branch' => $branch, 'setupStep' => 'pagamentos'])
        ->call('save')
        ->assertRedirect(route('admin.setup', ['passo' => 'pagamentos', 'filial' => $branch->id]));

    Livewire::actingAs($admin)->test(Categories::class, ['setupStep' => 'categorias'])
        ->set('name', 'Bebidas')
        ->call('save')
        ->assertRedirect(route('admin.setup', ['passo' => 'categorias']));
});

test('marcar que a filial não entrega não exige dados de frete', function () {
    $company = sgCompany();
    $branch = sgBranch($company);

    Livewire::actingAs(sgUser($company))->test(DeliverySettings::class, ['branch' => $branch])
        ->set('offers_delivery', false)
        ->set('fee_type', 'neighborhood')
        ->call('save')
        ->assertHasNoErrors();

    expect($branch->fresh()->offers_delivery)->toBeFalse();
});

test('chat de filial sem entrega recusa entrega e aceita retirada', function () {
    $company = sgCompany();
    $branch = sgComplete($company);
    $branch->update(['offers_delivery' => false]);

    $chat = new OrderChat;
    $chat->companyId = $company->id;
    $chat->selectedBranchId = $branch->id;

    $chat->selectOrderType('delivery');

    expect($chat->deliveryOffered)->toBeFalse()
        ->and($chat->step)->toBe('CHECKOUT_ORDER_TYPE')
        ->and($chat->orderTypeChosen)->toBeFalse();

    $chat->selectOrderType('pickup');

    expect($chat->orderType)->toBe('pickup')->and($chat->orderTypeChosen)->toBeTrue();
});

test('primeiro acesso de empresa nova vai para o guia uma única vez', function () {
    $company = sgCompany();
    $company->forceFill(['setup_state' => ['redirect' => true]])->save();
    sgBranch($company);
    $admin = sgUser($company);

    Livewire::actingAs($admin)->test(Dashboard::class)->assertRedirect(route('admin.setup'));
    Livewire::actingAs($admin)->test(Dashboard::class)->assertNoRedirect();
});

test('aviso fixo só aparece para empresa nova que ainda não ficou pronta', function () {
    $old = sgCompany();
    sgBranch($old);
    expect(app(SetupProgress::class)->shouldWarn($old))->toBeFalse();

    $new = sgCompany();
    $new->forceFill(['setup_state' => ['redirect' => false]])->save();
    sgBranch($new);
    $this->actingAs(sgUser($new))->get(route('admin.categories.index'))->assertSee('ainda não está pronta');
});

test('relatório agrupa as empresas pelo passo em que pararam', function () {
    $company = sgCompany(['email' => 'a@b.test']);
    $company->forceFill(['setup_state' => ['redirect' => false]])->save();
    sgBranch($company);

    $this->artisan('onboarding:setup-report')
        ->expectsOutputToContain('Empresas: 1 | prontas: 0')
        ->assertSuccessful();
});

test('passo de módulos explica cada módulo e leva à assinatura', function () {
    $company = sgCompany();
    sgBranch($company);

    expect(sgSteps($company)['modulos']['done'])->toBeFalse();

    Livewire::actingAs(sgUser($company))->withQueryParams(['passo' => 'modulos'])->test(Wizard::class)
        ->assertSee('PDV (balcão, mesas e comandas)')
        ->assertSee('Totem de autoatendimento')
        ->assertSee('Ative antes o módulo PDV')
        ->assertSee('Seguir sem módulos')
        ->assertSee('Voltar aos opcionais')
        ->assertSeeHtml('origem=guia#modulo-pdv')
        ->assertDontSeeHtml('#modulo-waiter')
        ->assertDontSee('Falta:');
});

test('com módulo contratado o passo de módulos fica concluído', function () {
    $company = sgCompany(['pdv_module_enabled' => true]);
    sgBranch($company);

    expect(sgSteps($company)['modulos']['done'])->toBeTrue();

    Livewire::actingAs(sgUser($company))->withQueryParams(['passo' => 'modulos'])->test(Wizard::class)
        ->assertSeeHtml('#modulo-waiter')
        ->assertDontSeeHtml('#modulo-pdv');
});

test('os opcionais ficam juntos em um único item do guia', function () {
    $company = sgCompany();
    $branch = sgComplete($company);
    $admin = sgUser($company);

    // Obrigatórios prontos: o guia abre na tela que reúne os opcionais.
    Livewire::actingAs($admin)->test(Wizard::class)
        ->assertSet('step', 'opcionais')
        ->assertSee('Passo 7 de 8')
        ->assertSee('Ajustes opcionais')
        ->assertSee('Impressora')
        ->assertSee('Módulos extras')
        ->assertDontSee('Falta:');

    Livewire::actingAs($admin)->withQueryParams(['passo' => 'impressora'])->test(Wizard::class)
        ->assertSee('Passo 7 de 8 · Ajustes opcionais')
        ->call('skip')
        ->assertRedirect(route('admin.setup', ['passo' => 'opcionais', 'filial' => $branch->id]));
});

test('sem pagamento online o chat abre sem o e-mail da Vindi; com online ele continua exigindo', function () {
    $company = sgCompany(['status' => 'ACTIVE']);
    $branch = sgComplete($company);
    $company->update(['email' => null]);

    expect($company->fresh()->lacksPayoutEmail())->toBeFalse();
    $this->get(route('chat.company', $company->slug))->assertOk()->assertDontSee('Atendimento indisponível');

    $branch->update(['payment_methods' => ['chat' => ['delivery' => ['cash', 'pix_online'], 'pickup' => ['cash']]]]);

    expect($company->fresh()->lacksPayoutEmail())->toBeTrue();
    $this->get(route('chat.company', $company->slug))->assertOk()->assertSee('Atendimento indisponível');
});

// --- Bloqueio de venda em loja nova ---

function sgNewStore(): array
{
    $company = sgCompany(['status' => 'ACTIVE']);
    $branch = sgComplete($company);
    $company->forceFill(['setup_state' => ['redirect' => false]])->save();

    return [$company->fresh(), $branch];
}

test('loja nova não vende enquanto a filial não tem endereço e horários', function () {
    [$company, $branch] = sgNewStore();
    $branch->update(['business_hours' => null]);
    Illuminate\Support\Facades\Cache::flush();

    $this->get(route('chat.company', $company->slug))->assertOk()->assertSee('Atendimento indisponível');

    $branch->update(['business_hours' => array_fill(0, 7, ['opens_at' => '00:00', 'closes_at' => '23:59']), 'opens_at' => '00:00', 'closes_at' => '23:59']);
    session()->flush();
    Illuminate\Support\Facades\Cache::flush();

    $this->get(route('chat.company', $company->slug))->assertOk()->assertDontSee('Atendimento indisponível');
});

test('loja anterior ao cadastro com guia segue vendendo sem endereço, mesmo depois de visitar o guia', function () {
    $company = sgCompany(['status' => 'ACTIVE', 'email' => 'a@b.test']);
    sgBranch($company);
    app(SetupProgress::class)->skip($company, 'impressora');

    expect($company->fresh()->requiresCompleteBranch())->toBeFalse();
    $this->get(route('chat.company', $company->slug))->assertOk()->assertDontSee('Atendimento indisponível');
});

test('loja nova com duas filiais só oferece a completa e recusa a outra', function () {
    [$company, $branch] = sgNewStore();
    $incomplete = sgBranch($company, ['name' => 'Filial Sem Endereço']);
    Illuminate\Support\Facades\Cache::flush();

    $chat = new OrderChat;
    $chat->companyId = $company->id;

    expect($chat->getBranchesProperty()->pluck('id')->all())->toBe([$branch->id]);

    $chat->selectBranch($incomplete->id);

    expect($chat->selectedBranchId)->toBeNull();
});

// --- Guia: entrada, tela final e critérios ---

test('menu mostra os primeiros passos até o guia ser concluído, só para o administrador', function () {
    $company = sgCompany();
    $branch = sgComplete($company);
    $company->forceFill(['setup_state' => ['redirect' => true]])->save();

    $this->actingAs(sgUser($company))->get(route('admin.dashboard'))->assertSee(route('admin.setup'));
    $this->actingAs(sgUser($company, 'branch_manager', $branch))->get(route('admin.dashboard'))->assertDontSee(route('admin.setup'));

    $company->forceFill(['setup_state' => ['completed_at' => now()->toDateTimeString()]])->save();

    $this->actingAs(sgUser($company))->get(route('admin.dashboard'))->assertDontSee(route('admin.setup'));
});

test('tela final oferece módulos e marketplaces; com loja incompleta não abre', function () {
    $company = sgCompany(['plan' => 'essencial']);
    sgComplete($company);

    Livewire::actingAs(sgUser($company))->withQueryParams(['passo' => 'pronto'])->test(Wizard::class)
        ->assertSet('step', 'pronto')
        ->assertSee('Sua loja está pronta')
        ->assertSee('Totem de autoatendimento')
        ->assertSee('Pedidos do iFood')
        ->assertSee('Ir para o painel')
        ->assertSeeHtml('volta=pronto')
        ->assertDontSee('Passo 0');

    $other = sgCompany();
    sgBranch($other);
    app()->instance('current.company', $other->fresh());

    Livewire::actingAs(sgUser($other))->withQueryParams(['passo' => 'pronto'])->test(Wizard::class)
        ->assertNotSet('step', 'pronto');
});

test('título dos marketplaces lista só o que está ligado', function () {
    config(['food99.enabled' => false, 'keeta.enabled' => false]);
    $company = sgCompany(['pdv_module_enabled' => true]);
    sgComplete($company);

    expect(sgSteps($company)['integracoes']['title'])->toBe('iFood');

    config(['keeta.enabled' => true, 'keeta.company_ids' => []]);

    expect(sgSteps($company)['integracoes']['title'])->toBe('iFood e Keeta');
});

test('garçom tem passo próprio, concluído com um usuário do tipo', function () {
    $this->seed(Database\Seeders\PermissionSeeder::class);
    $company = sgCompany(['pdv_module_enabled' => true, 'waiter_module_enabled' => true]);
    $branch = sgComplete($company);
    sgUser($company, 'caixa', $branch);

    expect(sgSteps($company)['garcom']['done'])->toBeFalse();

    sgUser($company, 'garcom', $branch);

    expect(sgSteps($company)['garcom']['done'])->toBeTrue();
});

test('totem só conclui com aparelho pareado e produto liberado', function () {
    $company = sgCompany(['kiosk_module_enabled' => true]);
    $branch = sgComplete($company);
    $kiosk = App\Models\Kiosk::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Totem 1']);

    expect(sgSteps($company)['totem']['missing'])->toBe(['Liberar produtos em "Disponível no totem"', 'Parear o aparelho']);

    Product::withoutGlobalScopes()->where('company_id', $company->id)->update(['available_in_totem' => true]);
    App\Models\KioskDeviceToken::create(['company_id' => $company->id, 'kiosk_id' => $kiosk->id, 'token_hash' => hash('sha256', 'x')]);

    expect(sgSteps($company)['totem']['done'])->toBeTrue();
});

test('tela aberta pelo guia mostra a volta ao mesmo passo', function () {
    $company = sgCompany();
    sgComplete($company);
    $admin = sgUser($company);

    $this->actingAs($admin)->get(route('admin.users.index', ['origem' => 'guia', 'passo' => 'equipe']))
        ->assertSee('Voltar ao guia');
    $this->actingAs($admin)->get(route('admin.users.index'))->assertDontSee('Voltar ao guia');
});

test('CPF do dono não é sugerido como CNPJ da filial', function () {
    $company = sgCompany(['fiscal_notes_enabled' => true, 'owner_cpf_cnpj' => '52998224725']);
    sgComplete($company);

    Livewire::actingAs(sgUser($company))->test(App\Livewire\Admin\Fiscal\Config::class)
        ->assertSet('branchCnpj', '');
});

test('empresa que já pagou vê a mensalidade', function () {
    $company = sgCompany(['plan' => 'essencial', 'status' => 'ACTIVE', 'pdv_module_enabled' => true]);
    sgComplete($company);
    $company->forceFill(['setup_fee_paid_at' => now(), 'asaas_subscription_id' => 'sub_x'])->save();
    App\Models\Subscription::create(['company_id' => $company->id, 'asaas_subscription_id' => 'sub_x', 'status' => 'active', 'amount' => 99, 'next_due_date' => now()->addMonth(), 'plan' => 'essencial', 'billing_type' => 'CREDIT_CARD']);
    Illuminate\Support\Facades\Http::fake(['*' => Illuminate\Support\Facades\Http::response(['data' => []])]);

    Livewire::actingAs(sgUser($company))->test(App\Livewire\Admin\Settings\BillingSettings::class)
        ->assertSee('Valor mensal')
        ->assertSee('99,00');
});

test('dados fiscais do produto só aparecem com o módulo de nota', function () {
    $company = sgCompany();
    sgComplete($company);
    $admin = sgUser($company);

    $this->actingAs($admin)->get(route('admin.products.create'))->assertOk()->assertDontSee('Dados fiscais do produto');

    $company->update(['fiscal_notes_enabled' => true]);

    $this->actingAs($admin)->get(route('admin.products.create'))->assertSee('Dados fiscais do produto');
});

test('estoque geral só aparece no guia quando liberado para a empresa', function () {
    $company = sgCompany();
    sgBranch($company);
    $admin = sgUser($company);
    $open = fn () => Livewire::actingAs($admin)->withQueryParams(['passo' => 'modulos'])->test(Wizard::class);

    config(['stock.enabled' => false]);
    $open()->assertDontSee('Controle de estoque geral')->assertDontSeeHtml('#modulo-stock');

    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    $open()->assertSee('Controle de estoque geral')->assertSeeHtml('#modulo-stock');
});

test('categorias e produtos embutem a importação completa sem sair do guia e preservam a filial', function () {
    config(['ai.menu_import_enabled' => true, 'catalog.channel_prices.enabled' => true, 'catalog.channel_prices.company_ids' => []]);
    $company = sgCompany();
    $other = sgBranch($company);
    $branch = sgBranch($company, ['name' => 'Jardins']);
    $admin = sgUser($company);
    $this->actingAs($admin);

    foreach (['produtos', 'categorias'] as $step) {
        $params = ['passo' => $step, 'filial' => $branch->id];
        $inlineParams = $params + ['sub' => 'importar'];
        $origin = ['origem' => 'guia'] + $params;
        $this->get(route('admin.setup', $params))->assertOk()
            ->assertSee('Importar cardápio')
            ->assertSee(route('admin.setup', $inlineParams))
            ->assertDontSee(route('admin.products.import', $origin));
        $this->get(route('admin.setup', $inlineParams))->assertOk()
            ->assertSee('Jardins')
            ->assertSee('Voltar ao cadastro manual');
        // Rota direta com ?origem=guia segue funcionando para links externos/favoritos.
        $this->get(route('admin.products.import', $origin))->assertOk()
            ->assertSee('Jardins')->assertSee(route('admin.setup', $params));
    }

    $job = \App\Models\MenuImportJob::create([
        'company_id' => $company->id, 'user_id' => $admin->id, 'source_type' => 'text', 'source_ref' => 'menu.txt',
        'status' => \App\Models\MenuImportJob::STATUS_READY_FOR_REVIEW,
        'extracted_payload' => ['categories' => [
            ['name' => 'Lanches', 'products' => [['name' => 'Bauru', 'price' => 20]]],
            ['name' => 'Bebidas', 'products' => [['name' => 'Suco', 'price' => 10]]],
        ]],
    ]);
    Livewire::actingAs($admin)->test(\App\Livewire\Admin\Products\Import::class, [
        'branchId' => $branch->id,
        'setupStep' => 'produtos',
        'setupBranchId' => $branch->id,
        'setupTab' => 'importar',
    ])
        ->call('selectJob', $job->id)->assertSee('Edição em massa')
        ->set('bulkField', 'channel_prices.chat')->set('bulkValue', '25')->call('applyBulk')
        ->call('applyImport')->assertHasNoErrors()
        ->assertRedirect(route('admin.setup', ['passo' => 'produtos', 'filial' => $branch->id]));
    $progress = app(SetupProgress::class);
    $steps = $progress->steps($company, $branch);
    expect($steps['categorias']['done'])->toBeTrue()
        ->and($steps['produtos']['done'])->toBeTrue()
        ->and($progress->steps($company, $other)['produtos']['done'])->toBeFalse()
        ->and(Product::count())->toBe(2)
        ->and(\App\Models\ProductChannelPrice::where('branch_id', $branch->id)->count())->toBe(2);
});

test('importação no guia respeita a configuração e recusa filial de outra empresa', function () {
    $foreign = sgBranch(sgCompany());
    $company = sgCompany();
    $branch = sgBranch($company);
    $this->actingAs(sgUser($company));
    config(['ai.menu_import_enabled' => true]);
    $this->get(route('admin.products.import', ['origem' => 'guia', 'passo' => 'categorias', 'filial' => $foreign->id]))->assertNotFound();

    config(['ai.menu_import_enabled' => false]);
    foreach (['categorias', 'produtos'] as $step) {
        $this->get(route('admin.setup', ['passo' => $step, 'filial' => $branch->id]))
            ->assertOk()->assertDontSee('Importar cardápio');
    }
});

test('todos os passos opcionais e de módulos renderizam embutidos com suas sub-abas sem redirecionar', function () {
    config(['stock.enabled' => true, 'stock.company_ids' => [], 'food99.enabled' => true, 'food99.company_ids' => [], 'keeta.enabled' => true, 'keeta.company_ids' => []]);
    $company = sgCompany([
        'pdv_module_enabled' => true,
        'waiter_module_enabled' => true,
        'fiscal_notes_enabled' => true,
        'kiosk_module_enabled' => true,
        'stock_module_enabled' => true,
    ]);
    $branch = sgComplete($company);
    foreach (['pdv', 'fiscal', 'waiter', 'kiosk', 'stock'] as $module) {
        \App\Models\BranchModule::updateOrCreate(
            ['branch_id' => $branch->id, 'module' => $module],
            ['company_id' => $company->id, 'status' => 'active'],
        );
    }
    $admin = sgUser($company);

    $matrix = [
        ['operacao', 'prazo'],
        ['operacao', 'mesas'],
        ['operacao', 'taxas'],
        ['equipe', 'usuarios'],
        ['equipe', 'tipos'],
        ['garcom', null],
        ['maquininha', null],
        ['fiscal', 'dados'],
        ['fiscal', 'lote'],
        ['totem', 'totens'],
        ['totem', 'produtos'],
        ['pdv', null],
        ['estoque', 'itens'],
        ['estoque', 'entradas'],
        ['estoque', 'contagem'],
        ['estoque', 'fichas'],
        ['integracoes', 'ifood'],
        ['integracoes', 'food99'],
        ['integracoes', 'keeta'],
    ];

    foreach ($matrix as [$step, $sub]) {
        $this->actingAs($admin)
            ->get(route('admin.setup', array_filter(['passo' => $step, 'filial' => $branch->id, 'sub' => $sub])))
            ->assertOk();
    }
});

test('dados da empresa não exige e-mail da Vindi, mas exibe o aviso de que será necessário', function () {
    $company = sgCompany(['email' => null]);
    $branch = sgBranch($company);
    $admin = sgUser($company);

    expect(sgSteps($company)['empresa']['done'])->toBeTrue()
        ->and($company->fresh()->lacksPayoutEmail())->toBeTrue();

    Livewire::actingAs($admin)->withQueryParams(['passo' => 'empresa', 'filial' => $branch->id])->test(Wizard::class)
        ->assertSee('Vai receber Pix ou cartão pelo chat?')
        ->assertSee('Crie sua conta na Vindi')
        ->call('disableOnlinePayments')
        ->assertRedirect(route('admin.setup', ['passo' => 'empresa', 'filial' => $branch->id]));

    expect($company->fresh()->lacksPayoutEmail())->toBeFalse()
        ->and(sgSteps($company)['empresa']['done'])->toBeTrue();

    Livewire::actingAs($admin)->test(\App\Livewire\Admin\Settings\CompanySettings::class)
        ->set('email', '')
        ->call('save')
        ->assertHasNoErrors();
});

test('sem filial cadastrada o guia embute o formulário de criação de filial sem sair do guia', function () {
    $company = sgCompany(['email' => 'loja@teste.com']);
    $admin = sgUser($company);

    Livewire::actingAs($admin)->withQueryParams(['passo' => 'filial'])->test(Wizard::class)
        ->assertDontSee(route('admin.branches.create'))
        ->assertSee('Dados da filial');
});

test('pular pedido de teste com obrigatórios pendentes mantém usuário dentro do guia', function () {
    $company = sgCompany(['email' => 'loja@teste.com']);
    $branch = sgBranch($company);
    $admin = sgUser($company);

    Livewire::actingAs($admin)->withQueryParams(['passo' => 'teste', 'filial' => $branch->id])->test(Wizard::class)
        ->call('skip')
        ->assertRedirect(route('admin.setup', ['passo' => 'filial', 'filial' => $branch->id]));
});

test('pedido de teste do chat pode ser aceito direto no guia sem abrir a tela de pedidos', function () {
    $company = sgCompany(['status' => 'ACTIVE']);
    $branch = sgComplete($company);
    $admin = sgUser($company);

    $order = Order::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'order_number' => 'GUI-0001',
        'channel' => 'chat',
        'order_type' => 'pickup',
        'status' => 'awaiting_payment',
        'payment_on_delivery' => true,
        'payment_method' => 'CASH',
        'subtotal' => 15,
        'total' => 15,
    ]);

    expect(sgSteps($company)['teste']['done'])->toBeFalse();

    Livewire::actingAs($admin)->withQueryParams(['passo' => 'teste', 'filial' => $branch->id])->test(Wizard::class)
        ->assertSee($order->order_number)
        ->assertSee('Aceitar pedido de teste')
        ->call('acceptTestOrder', $order->id)
        ->assertRedirect(route('admin.setup', ['passo' => 'teste', 'filial' => $branch->id]));

    expect($order->fresh()->status)->toBe('preparing')
        ->and(sgSteps($company)['teste']['done'])->toBeTrue();
});

test('salvar produto no guia preserva a filial selecionada na volta', function () {
    $company = sgCompany();
    sgBranch($company, ['name' => 'Matriz']);
    $branch2 = sgBranch($company, ['name' => 'Filial 2']);
    $category = ProductCategory::create(['company_id' => $company->id, 'name' => 'Salgados', 'active' => true, 'sort_order' => 0]);
    $admin = sgUser($company);

    Livewire::actingAs($admin)->test(\App\Livewire\Admin\Products\Form::class, [
        'setupStep' => 'produtos',
        'setupBranchId' => $branch2->id,
    ])
        ->assertSet('selectedBranches', [(string) $branch2->id])
        ->set('product_category_id', $category->id)
        ->set('name', 'Kibe')
        ->set('price', '10.00')
        ->call('save')
        ->assertRedirect(route('admin.setup', ['passo' => 'produtos', 'filial' => $branch2->id]));
});

test('salvar operação no passo Operação embutido conclui o passo sem exigir dados de identidade', function () {
    $company = sgCompany(['email' => null]);
    $branch = sgBranch($company);
    $admin = sgUser($company);

    expect(sgSteps($company)['operacao']['done'])->toBeFalse();

    Livewire::actingAs($admin)->test(\App\Livewire\Admin\Settings\CompanySettings::class, [
        'setupStep' => 'operacao',
        'setupBranchId' => $branch->id,
        'setupTab' => 'prazo',
        'setupSection' => 'operation',
    ])
        ->set('chatAcceptanceEnabled', true)
        ->set('chatAcceptanceMinutes', 15)
        ->call('save')
        ->assertRedirect(route('admin.setup', ['passo' => 'operacao', 'filial' => $branch->id, 'sub' => 'prazo']));

    expect($company->fresh()->chat_acceptance_timeout_minutes)->toBe(15)
        ->and(sgSteps($company)['operacao']['done'])->toBeTrue();
});

test('aba fichas pendentes no estoque embutido lista produtos ativos mesmo com zero vendas', function () {
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    $company = sgCompany(['stock_module_enabled' => true]);
    $branch = sgComplete($company);
    \App\Models\BranchModule::updateOrCreate(
        ['branch_id' => $branch->id, 'module' => 'stock'],
        ['company_id' => $company->id, 'status' => 'active'],
    );
    $admin = sgUser($company);

    $this->actingAs($admin)
        ->get(route('admin.setup', ['passo' => 'estoque', 'filial' => $branch->id, 'sub' => 'fichas']))
        ->assertOk()
        ->assertSee('Coxinha')
        ->assertSee('Cadastrar ficha');
});

test('setup-return preserva filial e sub-aba ao voltar para o guia', function () {
    $company = sgCompany();
    $branch = sgComplete($company);
    $admin = sgUser($company);

    $this->actingAs($admin)
        ->get(route('admin.users.index', ['origem' => 'guia', 'passo' => 'estoque', 'filial' => $branch->id, 'sub' => 'fichas']))
        ->assertOk()
        ->assertSee('Voltar ao guia')
        ->assertSee(route('admin.setup', ['passo' => 'estoque', 'filial' => $branch->id, 'sub' => 'fichas']));
});

test('componentes de estoque embutidos bloqueiam ação após módulo de estoque ser desativado', function () {
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    $company = sgCompany(['stock_module_enabled' => true]);
    sgComplete($company);
    $admin = sgUser($company);

    $test = Livewire::actingAs($admin)->test(\App\Livewire\Admin\Stock\Items::class, ['setupStep' => 'estoque']);
    $company->update(['stock_module_enabled' => false]);
    app()->instance('current.company', $company->fresh());

    $test->call('openCreate')->assertForbidden();
});
