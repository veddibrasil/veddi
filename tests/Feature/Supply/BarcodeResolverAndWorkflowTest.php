<?php

use App\Livewire\Admin\Stock\Count;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Index as StockProductsIndex;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\Losses;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockCount;
use App\Models\StockItem;
use App\Models\StockItemBarcode;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Supply\BarcodeResolver;
use App\Services\Supply\NfeXmlParser;
use App\Services\Supply\StockEntryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function b1World(string $suffix = 'a'): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => "B1 Co {$suffix} ".uniqid(),
        'slug' => "b1-{$suffix}-".uniqid(),
        'order_prefix' => strtoupper(substr($suffix, 0, 1)).'B1',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'cnpj' => '11222333000181',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Bebidas',
        'active' => true,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Guaraná Lata 350ml',
        'barcode' => '7891991010856',
        'price' => 6.00,
        'active' => true,
    ]);

    DB::table('branch_product')->insert([
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'available' => true,
        'track_stock' => true,
        'quantity' => 5,
        'min_quantity' => 2,
    ]);

    $leite = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Leite Integral 1L',
        'kind' => 'ingredient',
        'unit' => 'un',
        'purchase_unit_name' => 'un',
        'purchase_unit_factor' => 1,
        'barcode' => '7891000100103',
        'active' => true,
    ]);

    $caixaLeite = StockItemBarcode::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'stock_item_id' => $leite->id,
        'barcode' => '17891000100100',
        'unit_label' => 'Caixa 12un',
        'factor_override' => 12,
    ]);

    $farinha = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Farinha',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'barcode' => null,
        'active' => true,
    ]);

    return compact('company', 'branch', 'admin', 'product', 'leite', 'caixaLeite', 'farinha');
}

test('BarcodeResolver resolve insumo, codigo adicional com factor_override, produto e isola empresas', function () {
    $a = b1World('a');
    $b = b1World('b');

    $resolver = app(BarcodeResolver::class);

    // 1. Insumo principal
    $r1 = $resolver->resolve($a['company'], '7891000100103', $a['branch']);
    expect($r1->found)->toBeTrue()
        ->and($r1->type)->toBe('stock_item')
        ->and($r1->stockItem->id)->toBe($a['leite']->id);

    // 2. Código adicional de caixa fechada (ITF-14) com factor_override = 12
    $r2 = $resolver->resolve($a['company'], '17891000100100', $a['branch']);
    expect($r2->found)->toBeTrue()
        ->and($r2->type)->toBe('stock_item_barcode')
        ->and($r2->stockItem->id)->toBe($a['leite']->id)
        ->and($r2->factorOverride)->toBe(12.0)
        ->and($r2->unitLabel)->toBe('Caixa 12un');

    // 3. Produto de revenda
    $r3 = $resolver->resolve($a['company'], '7891991010856', $a['branch']);
    expect($r3->found)->toBeTrue()
        ->and($r3->type)->toBe('product')
        ->and($r3->product->id)->toBe($a['product']->id)
        ->and($r3->tracksProductStock)->toBeTrue();

    // 4. Isolamento multi-tenant: código exclusivo da empresa A nunca resolve na empresa B
    $exclusivo = StockItem::withoutGlobalScopes()->create([
        'company_id' => $a['company']->id,
        'name' => 'Exclusivo A',
        'kind' => 'ingredient',
        'unit' => 'un',
        'barcode' => '7899999888877',
        'active' => true,
    ]);

    expect($resolver->resolve($a['company'], '7899999888877')->found)->toBeTrue()
        ->and($resolver->resolve($b['company'], '7899999888877')->found)->toBeFalse();
});

test('Items valida duplicidade de barcode na empresa e permite buscar/cadastrar via bipagem', function () {
    $w = b1World();
    app()->instance('current.company', $w['company']);

    // Duplicidade bloqueada (contra código principal e contra código adicional)
    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openCreate')
        ->set('form_name', 'Outro Leite')
        ->set('form_barcode', '7891000100103')
        ->call('save')
        ->assertHasErrors(['form_barcode']);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openCreate')
        ->set('form_name', 'Outro Leite 2')
        ->set('form_barcode', '17891000100100')
        ->call('save')
        ->assertHasErrors(['form_barcode']);

    // Bipagem encontrada filtra e dispara feedback ok
    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('handleBarcodeScan', '17891000100100')
        ->assertSet('search', '17891000100100')
        ->assertSee('Leite Integral 1L')
        ->assertDispatched('stock-scan-feedback', status: 'ok');

    // Bipagem desconhecida oferece cadastro com código preenchido
    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('handleBarcodeScan', '7895555444433')
        ->assertSet('unknownBarcode', '7895555444433')
        ->call('openCreateWithBarcode', '7895555444433')
        ->assertSet('form_barcode', '7895555444433');
});

test('NfeXmlParser extrai cEAN e importFromXml vincula item automaticamente na 1a nota sem StockItemSupplier', function () {
    $w = b1World();

    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe35261211222333000181550010000012341000012345">
      <ide><nNF>1234</nNF><dhEmi>2026-12-07T10:00:00-03:00</dhEmi></ide>
      <emit><CNPJ>22333444000199</CNPJ><xNome>Distribuidora Nova</xNome></emit>
      <dest><CNPJ>11222333000181</CNPJ></dest>
      <det nItem="1">
        <prod>
          <cProd>FORN-01</cProd>
          <cEAN>17891000100100</cEAN>
          <xProd>LEITE INTEGRAL CX 12</xProd>
          <uCom>CX</uCom>
          <qCom>3.0000</qCom>
          <vProd>180.00</vProd>
        </prod>
      </det>
      <det nItem="2">
        <prod>
          <cProd>FORN-02</cProd>
          <cEAN>SEM GTIN</cEAN>
          <xProd>FARINHA A GRANEL</xProd>
          <uCom>KG</uCom>
          <qCom>5.0000</qCom>
          <vProd>25.00</vProd>
        </prod>
      </det>
      <total><ICMSTot><vNF>205.00</vNF></ICMSTot></total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    $parsed = app(NfeXmlParser::class)->parse($xml, $w['branch']);
    expect($parsed['items'][0]['ean'])->toBe('17891000100100')
        ->and($parsed['items'][1]['ean'])->toBeNull();

    $entry = app(StockEntryService::class)->importFromXml($w['branch'], $parsed);
    $lines = $entry->lines()->orderBy('id')->get();

    // Linha 1 vinculada automaticamente pelo ITF-14 com factor_override = 12!
    expect($lines[0]->stock_item_id)->toBe($w['leite']->id)
        ->and((float) $lines[0]->purchase_unit_factor)->toBe(12.0)
        ->and($lines[0]->supplier_ean)->toBe('17891000100100');

    // Linha 2 com SEM GTIN fica sem vínculo aguardando o usuário
    expect($lines[1]->stock_item_id)->toBeNull()
        ->and($lines[1]->supplier_ean)->toBeNull();
});

test('Entries bipagem manual adiciona/+1, caixa usa factor_override e codigo desconhecido permite vinculo em 1 passo', function () {
    $w = b1World();
    app()->instance('current.company', $w['company']);

    $component = Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->call('handleBarcodeScan', '17891000100100')
        ->assertSet('lines.0.stock_item_id', $w['leite']->id)
        ->assertSet('lines.0.factor', '12')
        ->assertSet('lines.0.qty', '1')
        ->call('handleBarcodeScan', '17891000100100')
        ->assertSet('lines.0.qty', '2');

    // Código desconhecido abre modal e vincula à Farinha gravando o barcode
    $component
        ->call('handleBarcodeScan', '7890001112223')
        ->assertSet('showBarcodeLinkModal', true)
        ->set('linkTarget', 'item:'.$w['farinha']->id)
        ->call('linkUnknownBarcode')
        ->assertSet('showBarcodeLinkModal', false)
        ->assertSet('lines.1.stock_item_id', $w['farinha']->id);

    expect($w['farinha']->fresh()->barcode)->toBe('7890001112223');
});

test('Count bipagem no modo +1 soma factor_override da caixa e salva automaticamente', function () {
    $w = b1World();
    app()->instance('current.company', $w['company']);

    $component = Livewire::actingAs($w['admin'])
        ->test(Count::class)
        ->set('new_branch_id', (string) $w['branch']->id)
        ->call('createCount');

    $count = StockCount::withoutGlobalScopes()->where('company_id', $w['company']->id)->firstOrFail();
    $line = $count->lines()->where('stock_item_id', $w['leite']->id)->firstOrFail();

    // Bipa 1 caixa (fator 12) + 1 unidade (fator 1) = 13 un salvas automaticamente!
    $component
        ->call('handleBarcodeScan', '17891000100100')
        ->call('handleBarcodeScan', '7891000100103');

    expect((float) $line->fresh()->counted)->toBe(13.0)
        ->and($line->fresh()->counted_at)->not->toBeNull();
});

test('Losses e Stock Index respondem a bipagem de codigo de barras', function () {
    $w = b1World();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Losses::class)
        ->call('handleBarcodeScan', '7891000100103')
        ->assertSet('showForm', true)
        ->assertSet('form_stock_item_id', $w['leite']->id)
        ->assertSet('form_quantity', '1')
        ->call('handleBarcodeScan', '7891000100103')
        ->assertSet('form_quantity', '2');

    Livewire::actingAs($w['admin'])
        ->test(StockProductsIndex::class)
        ->call('handleBarcodeScan', '7891991010856')
        ->assertSet('search', '7891991010856')
        ->assertSet('adjustingProductId', $w['product']->id);
});
