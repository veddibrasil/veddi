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
        ->and($steps['empresa']['done'])->toBeFalse()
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

test('sem módulo PDV o passo Operação não oferece telas que dariam 403', function () {
    $company = sgCompany();
    $branch = sgComplete($company);

    $this->actingAs(sgUser($company))
        ->get(route('admin.setup', ['passo' => 'operacao']))
        ->assertOk()
        ->assertSee('Prazo de aceite e agendamento')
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
