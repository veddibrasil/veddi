<?php

use App\Livewire\Admin\Fiscal\Templates;
use App\Livewire\Admin\Products\Form as ProductForm;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\Customer;
use App\Models\FiscalTemplate;
use App\Models\FiscalTemplateApplication;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\Fiscal\FiscalNoteService;
use App\Services\Fiscal\FiscalTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function ibscbsContext(int $crt = 1, array $productFiscalData = []): array
{
    $company = Company::create([
        'name' => 'Simples Cozinha',
        'slug' => 'simples-cozinha-'.uniqid(),
        'order_prefix' => 'SIM',
        'active' => true,
        'status' => 'ACTIVE',
        'owner_cpf_cnpj' => '12345678000100',
        'fiscal_notes_enabled' => true,
    ]);

    config(['fiscal.focus_nfe.token' => 'token_homolog']);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'cnpj' => '12345678000100',
        'address' => 'Rua Central',
        'number' => '100',
        'neighborhood' => 'Centro',
        'city' => 'Curitiba',
        'state' => 'PR',
        'cep' => '80010000',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $config = CompanyFiscalConfig::create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'issuer_cnpj' => '12345678000100',
        'legal_name' => 'Simples Cozinha Ltda',
        'emission_environment' => 'homologacao',
        'is_default' => true,
        'enabled' => true,
        'crt' => $crt,
        'nfe_enabled' => true,
        'nfe_serie' => 1,
        'nfce_serie' => 1,
    ]);

    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Maria Silva',
        'phone' => '41999990001',
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Salgados',
        'active' => true,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Coxinha de Frango',
        'price' => 12.00,
        'active' => true,
        'fiscal_data' => $productFiscalData,
    ])->refresh();
    $product->branches()->attach($branch->id, ['available' => true]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'subtotal' => 24.00,
        'delivery_fee' => 0,
        'total' => 24.00,
        'fee' => 0,
        'net_value' => 24.00,
        'status' => 'paid',
        'payment_method' => 'PIX',
        'order_type' => 'pickup',
    ]);

    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_name' => $product->name,
        'unit_price' => 12.00,
        'quantity' => 2,
        'subtotal' => 24.00,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    foreach (['products.create', 'products.update', 'products.view'] as $permName) {
        $perm = Permission::firstOrCreate(['name' => $permName], ['group' => 'products', 'label' => $permName]);
        UserPermission::create(['user_id' => $admin->id, 'company_id' => $company->id, 'permission_id' => $perm->id, 'granted' => true]);
    }

    return compact('company', 'branch', 'config', 'category', 'product', 'order', 'admin');
}

test('NFC-e do Simples Nacional (CRT 1) e MEI (CRT 4) envia IBS/CBS explícito na Focus NFe', function (int $crt) {
    ['order' => $order] = ibscbsContext($crt, [
        'ncm' => '19059090',
        'cfop' => '5102',
        'icms_situation' => '102',
        'origin' => '0',
        'unit' => 'UN',
        'pis_situation' => '49',
        'cofins_situation' => '49',
        'ibs_cbs_cst' => '200',
        'ibs_cbs_class_trib' => '200047',
    ]);

    Http::fake([
        '*/v2/nfce*' => Http::response(['status' => 'autorizado', 'chave_nfe' => str_repeat('1', 44)], 200),
    ]);

    $note = app(FiscalNoteService::class)->issue($order);

    expect($note->status)->toBe('authorized');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/v2/nfce')
        && $request['items'][0]['ibs_cbs_situacao_tributaria'] === '200'
        && $request['items'][0]['ibs_cbs_classificacao_tributaria'] === '200047');
})->with([
    'Simples Nacional (CRT 1)' => 1,
    'MEI (CRT 4)' => 4,
]);

test('NFC-e sem IBS/CBS preenchido só usa padrão pelo NCM quando fallback está ativo', function (bool $enabled) {
    config(['fiscal.ibscbs.fallback_by_ncm' => $enabled]);
    ['order' => $order] = ibscbsContext(1, [
        'ncm' => '22021000',
        'cfop' => '5102',
        'icms_situation' => '102',
    ]);

    Http::fake([
        '*/v2/nfce*' => Http::response(['status' => 'autorizado', 'chave_nfe' => str_repeat('2', 44)], 200),
    ]);

    $note = app(FiscalNoteService::class)->issue($order);

    expect($note->status)->toBe('authorized');
    if (! $enabled) {
        Http::assertSent(fn ($request) => ! array_key_exists('ibs_cbs_situacao_tributaria', $request['items'][0])
            && ! array_key_exists('ibs_cbs_classificacao_tributaria', $request['items'][0]));

        return;
    }

    Http::assertSent(fn ($request) => $request['items'][0]['ibs_cbs_situacao_tributaria'] === '000'
        && $request['items'][0]['ibs_cbs_classificacao_tributaria'] === '000001');
})->with([false, true]);

test('NF-e modelo 55 também inclui IBS/CBS no payload enviado à Focus NFe', function () {
    ['order' => $order] = ibscbsContext(1, [
        'ncm' => '19059090',
        'cfop' => '5102',
        'icms_situation' => '102',
        'origin' => '0',
        'unit' => 'UN',
        'pis_situation' => '49',
        'cofins_situation' => '49',
        'ibs_cbs_cst' => '200',
        'ibs_cbs_class_trib' => '200047',
    ]);

    $order->update([
        'fiscal_recipient' => [
            'document' => '11222333000181',
            'name' => 'Cliente PJ Ltda',
            'ie_indicator' => '9',
            'street' => 'Av Paulista',
            'number' => '500',
            'neighborhood' => 'Centro',
            'city' => 'Curitiba',
            'state' => 'PR',
            'zip' => '80010000',
        ],
    ]);

    Http::fake([
        '*/v2/nfe*' => Http::response(['status' => 'autorizado', 'chave_nfe' => str_repeat('3', 44)], 200),
    ]);

    $note = app(FiscalNoteService::class)->issue($order->fresh());

    expect($note->model)->toBe('55')
        ->and($note->status)->toBe('authorized');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/v2/nfe')
        && $request['items'][0]['ibs_cbs_situacao_tributaria'] === '200'
        && $request['items'][0]['ibs_cbs_classificacao_tributaria'] === '200047');
});

test('pré-checagem bloqueia IBS/CBS incompleto ou inválido e exige quando enforce_required sem fallback', function () {
    ['order' => $order, 'product' => $product] = ibscbsContext(1, [
        'ncm' => '19059090',
        'cfop' => '5102',
        'icms_situation' => '102',
        'ibs_cbs_cst' => '200',
    ]);

    $checkPartial = app(FiscalNoteService::class)->check($order);
    expect($checkPartial['issues'])->not->toBeEmpty()
        ->and($checkPartial['issues'][0]['message'])->toContain('cClassTrib IBS/CBS');

    $product->update(['fiscal_data' => [
        'ncm' => '19059090',
        'cfop' => '5102',
        'icms_situation' => '102',
        'ibs_cbs_cst' => '20',
        'ibs_cbs_class_trib' => '200047',
    ]]);
    $checkInvalid = app(FiscalNoteService::class)->check($order->fresh());
    expect($checkInvalid['issues'])->not->toBeEmpty()
        ->and($checkInvalid['issues'][0]['message'])->toContain('CST IBS/CBS 20 inválido');

    $product->update(['fiscal_data' => ['ncm' => '19059090', 'cfop' => '5102', 'icms_situation' => '102']]);
    config(['fiscal.ibscbs.fallback_by_ncm' => false, 'fiscal.ibscbs.enforce_required' => true]);

    $checkStrict = app(FiscalNoteService::class)->check($order->fresh());
    expect($checkStrict['issues'])->not->toBeEmpty()
        ->and($checkStrict['issues'][0]['message'])->toContain('CST IBS/CBS')
        ->and($checkStrict['issues'][0]['message'])->toContain('cClassTrib IBS/CBS');
});

test('formulário de produto e modelos fiscais preenchem IBS/CBS pelo NCM e aplicam em lote', function () {
    ['product' => $product, 'admin' => $admin] = ibscbsContext(1, ['ncm' => '19059090']);

    Livewire::actingAs($admin)
        ->test(ProductForm::class, ['product' => $product])
        ->call('fillIbscbsFromNcm')
        ->assertSet('fiscalData.ibs_cbs_cst', '200')
        ->assertSet('fiscalData.ibs_cbs_class_trib', '200047')
        ->call('save')
        ->assertHasNoErrors();

    expect($product->fresh()->fiscal_data)->toMatchArray([
        'ibs_cbs_cst' => '200',
        'ibs_cbs_class_trib' => '200047',
    ]);

    Livewire::actingAs($admin)
        ->test(Templates::class)
        ->call('newTemplate')
        ->set('name', 'MEI Salgados PR')
        ->set('crt', '4')
        ->set('fields.ncm', '19059090')
        ->set('fields.icms_situation', '102')
        ->call('fillIbscbsFromNcm')
        ->assertSet('fields.ibs_cbs_cst', '200')
        ->assertSet('fields.ibs_cbs_class_trib', '200047')
        ->call('saveTemplate')
        ->assertHasNoErrors();

    $template = FiscalTemplate::where('name', 'MEI Salgados PR')->firstOrFail();
    expect($template->crt)->toBe(4)
        ->and($template->data)->toMatchArray(['ibs_cbs_cst' => '200', 'ibs_cbs_class_trib' => '200047']);
});

test('comando fiscal:backfill-ibscbs preenche vazios pelo NCM, preserva existentes e permite desfazer', function () {
    ['company' => $company, 'category' => $category, 'product' => $product, 'admin' => $admin] = ibscbsContext(1, [
        'ncm' => '19059090',
        'cfop' => '5102',
    ]);

    $alreadySet = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Refrigerante Lata',
        'price' => 6.00,
        'active' => true,
        'fiscal_data' => [
            'ncm' => '22021000',
            'ibs_cbs_cst' => '410',
            'ibs_cbs_class_trib' => '410001',
        ],
    ]);

    $this->artisan('fiscal:backfill-ibscbs', ['company' => $company->id, '--dry-run' => true])
        ->assertSuccessful();
    expect($product->fresh()->fiscal_data)->not->toHaveKey('ibs_cbs_cst');

    $this->artisan('fiscal:backfill-ibscbs', ['company' => $company->id])
        ->assertSuccessful();

    expect($product->fresh()->fiscal_data)->toMatchArray([
        'ncm' => '19059090',
        'ibs_cbs_cst' => '200',
        'ibs_cbs_class_trib' => '200047',
    ])->and($alreadySet->fresh()->fiscal_data)->toMatchArray([
        'ibs_cbs_cst' => '410',
        'ibs_cbs_class_trib' => '410001',
    ]);

    $application = FiscalTemplateApplication::withoutGlobalScopes()->where('company_id', $company->id)->sole();
    expect($application->products_count)->toBe(1);

    $reverted = app(FiscalTemplateService::class)->revert($application, $admin);
    expect($reverted['restored'])->toBe(1)
        ->and($product->fresh()->fiscal_data)->not->toHaveKey('ibs_cbs_cst');
});
