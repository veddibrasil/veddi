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
    $company = sgCompany(['plan' => 'free']);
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
