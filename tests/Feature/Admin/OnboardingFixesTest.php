<?php

use App\Livewire\Admin\Branches\DeliverySettings;
use App\Livewire\Admin\Branches\Form as BranchForm;
use App\Livewire\Admin\Fiscal\Config as FiscalConfig;
use App\Livewire\Onboarding\RegisterForm;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DeliverySetting;
use App\Models\PdvCashSession;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function ofCompany(array $overrides = []): Company
{
    $company = Company::create(array_merge([
        'name' => 'Correções '.uniqid(),
        'slug' => 'correcoes-'.uniqid(),
        'order_prefix' => 'COR',
        'active' => true,
        'plan' => 'pro',
    ], $overrides));

    app()->instance('current.company', $company);

    return $company;
}

function ofBranch(Company $company, array $overrides = []): Branch
{
    return Branch::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id,
        'name' => 'Centro',
        'address' => 'Rua A',
        'city' => 'Maringá',
        'state' => 'PR',
        'cep' => '87013-000',
        'active' => true,
    ], $overrides));
}

function ofAdmin(Company $company): User
{
    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);

    return $admin;
}

function ofProduct(Company $company, bool $inPdv): Product
{
    $category = ProductCategory::create(['company_id' => $company->id, 'name' => 'Salgados '.uniqid(), 'active' => true, 'sort_order' => 0]);

    return Product::create([
        'company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Coxinha '.uniqid(),
        'price' => 8, 'active' => true, 'available_in_pdv' => $inPdv,
    ]);
}

// ─── Frete ───────────────────────────────────────────────────────────────────

test('filial anterior sem frete configurado continua entregando; filial nova não', function () {
    $company = ofCompany();

    $legacy = ofBranch($company);
    $new = ofBranch($company, ['name' => 'Nova', 'requires_delivery_config' => true]);

    expect($legacy->fresh()->canDeliver())->toBeTrue()
        ->and($new->fresh()->canDeliver())->toBeFalse();

    DeliverySetting::create(['company_id' => $company->id, 'branch_id' => $new->id, 'fee_type' => 'flat', 'flat_fee' => 0, 'active' => true]);

    expect($new->fresh()->canDeliver())->toBeTrue();
});

test('filial criada pela tela só entrega depois do frete', function () {
    $company = ofCompany();

    Livewire::actingAs(ofAdmin($company))->test(BranchForm::class)
        ->set('name', 'Filial Nova')
        ->set('address', 'Rua B')
        ->set('city', 'Maringá')
        ->set('state', 'PR')
        ->set('cep', '87013-000')
        ->call('save')
        ->assertHasNoErrors();

    $branch = Branch::where('name', 'Filial Nova')->firstOrFail();

    expect($branch->requires_delivery_config)->toBeTrue()->and($branch->canDeliver())->toBeFalse();
});

test('salvar a tela de entrega desativada em filial antiga deixa de oferecer entrega', function () {
    $company = ofCompany();
    $branch = ofBranch($company);
    $admin = ofAdmin($company);

    Livewire::actingAs($admin)->test(DeliverySettings::class, ['branch' => $branch])
        ->assertSee('frete R$ 0,00')
        ->set('active', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($branch->fresh()->canDeliver())->toBeFalse();
});

test('relatório lista as filiais antigas que ainda entregam sem frete', function () {
    $company = ofCompany();
    ofBranch($company, ['name' => 'Antiga Gratis']);
    ofBranch($company, ['name' => 'Nova', 'requires_delivery_config' => true]);

    $this->artisan('onboarding:setup-report')
        ->expectsOutputToContain('Filiais entregando com frete R$ 0,00 por falta de configuração: 1')
        ->assertSuccessful();
});

// ─── PDV ─────────────────────────────────────────────────────────────────────

test('ativar o PDV pela primeira vez libera o cardápio no terminal, só da própria empresa', function () {
    $other = ofCompany(['pdv_module_enabled' => false]);
    $foreign = ofProduct($other, false);

    $company = ofCompany(['pdv_module_enabled' => false]);
    $product = ofProduct($company, false);

    $company->update(['pdv_module_enabled' => true]);

    expect(Product::withoutGlobalScopes()->find($product->id)->available_in_pdv)->toBeTrue()
        ->and(Product::withoutGlobalScopes()->find($foreign->id)->available_in_pdv)->toBeFalse();
});

test('reativar o PDV de quem já usou não desfaz a escolha de produtos', function () {
    $company = ofCompany(['pdv_module_enabled' => false]);
    $branch = ofBranch($company);
    $product = ofProduct($company, false);
    PdvCashSession::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'user_id' => ofAdmin($company)->id, 'opening_amount' => 0]);

    $company->update(['pdv_module_enabled' => true]);

    expect($product->fresh()->available_in_pdv)->toBeFalse();
});

// ─── Fiscal ──────────────────────────────────────────────────────────────────

test('dados fiscais recusam CNPJ com dígito verificador errado', function (string $cnpj) {
    $company = ofCompany(['fiscal_notes_enabled' => true]);
    $branch = ofBranch($company);

    Livewire::actingAs(User::factory()->create(['is_super_admin' => true]))->test(FiscalConfig::class)
        ->set('legalName', 'Loja LTDA')
        ->set('branchCnpj', $cnpj)
        ->call('save')
        ->assertHasErrors('branchCnpj');

    expect($branch->fresh()->cnpj)->toBeNull();
})->with(['11.111.111/1111-11', '11.222.333/0001-99']);

// ─── Termos no cadastro ──────────────────────────────────────────────────────

function ofSignup(string $plan)
{
    return Livewire::test(RegisterForm::class)
        ->set('companyName', 'Loja Termos')
        ->set('slug', 'loja-termos-'.uniqid())
        ->set('branchName', 'Matriz')
        ->set('branchPhone', '(11) 91234-5678')
        ->set('userName', 'Fulano')
        ->set('userEmail', 'termos-'.uniqid().'@example.com')
        ->set('userPassword', 'SenhaForte1!')
        ->set('plan', $plan)
        ->set('paymentMethod', 'CREDIT_CARD')
        ->set('asaasCpfCnpj', '529.982.247-25');
}

test('plano pago não cria conta sem aceitar os termos', function () {
    ofSignup('essencial')->call('submit')->assertHasErrors(['termsAccepted' => 'accepted']);

    expect(Company::where('name', 'Loja Termos')->exists())->toBeFalse();
});

test('aceite dos termos fica registrado na empresa', function () {
    Queue::fake();
    Http::fake(['*' => Http::response(['id' => 'cus_1', 'data' => []])]);

    ofSignup('essencial')->set('termsAccepted', true)->call('submit')->assertHasNoErrors();

    $company = Company::where('name', 'Loja Termos')->firstOrFail();

    expect($company->terms_accepted_at)->not->toBeNull()
        ->and($company->terms_accepted_by_user_id)->toBe($company->users()->first()->id);
});

test('o POST de cadastro também exige os termos no plano pago', function () {
    $this->post(route('register.store'), ['plan' => 'pro'])->assertSessionHasErrors('terms_accepted');
    $this->post(route('register.store'), ['plan' => 'free'])->assertSessionDoesntHaveErrors('terms_accepted');
});

// ─── Página 404 ──────────────────────────────────────────────────────────────

test('a página 404 não carrega o JavaScript do painel', function () {
    $html = view('errors.404')->render();

    expect($html)->toContain('Página não encontrada')->not->toContain('app.js')->not->toMatch('/<script[^>]+type="module"[^>]+app-/');
});
