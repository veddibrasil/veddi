<?php

use App\Jobs\PauseProductsBySupplyJob;
use App\Livewire\Admin\Products\Recipe;
use App\Livewire\Admin\Stock\Count;
use App\Livewire\Admin\Stock\Coverage;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Index as StockIndex;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\Losses;
use App\Livewire\Admin\Stock\Movements;
use App\Livewire\Admin\Stock\Quotes;
use App\Livewire\Admin\Stock\Settings;
use App\Livewire\Admin\Stock\ShoppingList;
use App\Livewire\Admin\Stock\Suppliers;
use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\Customer;
use App\Models\MarketplaceItemLink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSupplyRule;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\RecipeLine;
use App\Models\StockCount;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemLot;
use App\Models\StockItemMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Supply\FocusReceivedNfeService;
use App\Services\Supply\StockEntryService;
use App\Services\Supply\StockLotService;
use App\Support\Modules\ModuleAccess;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function stockAuditWorld(bool $stockEnabled = true): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => [], 'stock.quotes_enabled' => true, 'stock.fefo_enabled' => true]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'Audit Stock '.uniqid(),
        'slug' => 'audit-stock-'.uniqid(),
        'order_prefix' => 'AST',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => $stockEnabled,
        'stock_module_enabled_at' => $stockEnabled ? now()->subDay() : null,
    ]);

    $branchA = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial A',
        'cnpj' => '11222333000181',
        'active' => true,
    ]);

    $branchB = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial B',
        'cnpj' => '22333444000199',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $managerB = User::factory()->create();
    $managerB->companies()->attach($company->id, ['role' => 'branch_manager', 'branch_id' => $branchB->id]);
    UserPermissionService::assignRolePermissions($managerB, $company, 'branch_manager');

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Lanches',
        'active' => true,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Burger Audit',
        'barcode' => '7890009998887',
        'price' => 25.00,
        'active' => true,
    ]);

    DB::table('branch_product')->insert([
        [
            'branch_id' => $branchA->id,
            'product_id' => $product->id,
            'available' => true,
            'track_stock' => true,
            'quantity' => 10,
            'min_quantity' => 2,
        ],
        [
            'branch_id' => $branchB->id,
            'product_id' => $product->id,
            'available' => true,
            'track_stock' => true,
            'quantity' => 5,
            'min_quantity' => 2,
        ],
    ]);

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Farinha Audit',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'active' => true,
    ]);

    app()->instance('current.company', $company);
    app(ModuleAccess::class)->flush();

    return compact('company', 'branchA', 'branchB', 'admin', 'managerB', 'category', 'product', 'item');
}

// =========================================================================
// 1. Items.php
// =========================================================================

test('Items exportCsv usa BOM UTF-8, separador ponto-e-virgula, escapa formulas com tab/cr e aplica filtros ativos', function () {
    $w = stockAuditWorld();

    $supplier = Supplier::create([
        'company_id' => $w['company']->id,
        'name' => 'Fornecedor CSV',
    ]);

    StockItem::create([
        'company_id' => $w['company']->id,
        'name' => "\t=SUM(A1:A2)",
        'kind' => 'packaging',
        'unit' => 'un',
        'purchase_unit_factor' => 1,
        'default_supplier_id' => $supplier->id,
        'active' => true,
    ]);

    StockItem::create([
        'company_id' => $w['company']->id,
        'name' => "\r+CMD",
        'kind' => 'cleaning',
        'unit' => 'ml',
        'purchase_unit_factor' => 1,
        'active' => true,
    ]);

    $component = Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->set('kindFilter', 'packaging')
        ->set('supplierFilter', $supplier->id)
        ->call('exportCsv')
        ->assertFileDownloaded('itens-estoque.csv');

    $download = $component->effects['download'] ?? [];
    $csv = base64_decode($download['content'] ?? '');

    expect(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeTrue()
        ->and($csv)->toContain('nome;tipo;unidade;unidade_compra;fator_compra')
        ->and($csv)->toContain("'\t=SUM(A1:A2)")
        ->and($csv)->not->toContain('Farinha Audit')
        ->and($csv)->not->toContain('+CMD');

    // Também escapa \r sem filtros
    $allComponent = Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('exportCsv');
    $allCsv = base64_decode($allComponent->effects['download']['content'] ?? '');
    expect($allCsv)->toContain("'\r+CMD");
});

test('Items importCsv aceita tipos PT e EN, converte ISO-8859-1, ajusta kg/l, trava fator invalido e reporta ignoradas', function () {
    $w = stockAuditWorld();

    // CSV em ISO-8859-1 (Windows-1252) com acento, tipos EN/PT, fator negativo, kg com fator 1 e linha inválida
    $utf8Csv = implode("\n", [
        'nome;tipo;unidade;unidade_compra;fator_compra;codigo_barras;fornecedor',
        'Açúcar Refinado;ingredient;kg;;1;;',
        'Caixa Pizza;packaging;un;fardo;-5;;',
        'Detergente Neutro;limpeza;l;;0;;',
        'Copo Térmico;disposable;un;;10;;',
        ';ingredient;un;;1;;', // nome vazio -> ignorada
        'Linha Quebrada;so_duas_colunas', // colunas diferentes -> ignorada
    ]);
    $latin1Csv = mb_convert_encoding($utf8Csv, 'Windows-1252', 'UTF-8');

    $file = UploadedFile::fake()->createWithContent('import.csv', $latin1Csv);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->set('csvFile', $file)
        ->call('importCsv')
        ->assertSet('csvError', '')
        ->assertSet('csvSuccess', '4 itens importados/atualizados. 2 linha(s) ignorada(s).');

    $acucar = StockItem::where('company_id', $w['company']->id)->where('name', 'Açúcar Refinado')->firstOrFail();
    expect($acucar->kind)->toBe('ingredient')
        ->and($acucar->unit)->toBe('g')
        ->and((float) $acucar->purchase_unit_factor)->toBe(1000.0)
        ->and($acucar->purchase_unit_name)->toBe('kg');

    $caixa = StockItem::where('company_id', $w['company']->id)->where('name', 'Caixa Pizza')->firstOrFail();
    expect($caixa->kind)->toBe('packaging')
        ->and((float) $caixa->purchase_unit_factor)->toBe(1.0);

    $detergente = StockItem::where('company_id', $w['company']->id)->where('name', 'Detergente Neutro')->firstOrFail();
    expect($detergente->kind)->toBe('cleaning')
        ->and($detergente->unit)->toBe('ml')
        ->and((float) $detergente->purchase_unit_factor)->toBe(1000.0)
        ->and($detergente->purchase_unit_name)->toBe('L');

    $copo = StockItem::where('company_id', $w['company']->id)->where('name', 'Copo Térmico')->firstOrFail();
    expect($copo->kind)->toBe('disposable')
        ->and((float) $copo->purchase_unit_factor)->toBe(10.0);
});

test('Items normaliza CNPJ duplicado no fornecedor rapido, limpa gtinFeedback em edit e despacha PauseProductsBySupplyJob ao desativar', function () {
    Queue::fake();
    $w = stockAuditWorld();

    Supplier::create([
        'company_id' => $w['company']->id,
        'name' => 'Fornecedor Original',
        'document' => '11.222.333/0001-81',
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openCreate')
        ->call('toggleInlineSupplierForm')
        ->set('quickSupplierName', 'Outro Nome')
        ->set('quickSupplierDocument', '11222333000181')
        ->call('saveInlineSupplier')
        ->assertHasErrors(['quickSupplierDocument']);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->set('gtinFeedback', 'Feedback antigo')
        ->call('edit', $w['item']->id)
        ->assertSet('gtinFeedback', '')
        ->set('form_active', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($w['item']->fresh()->active)->toBeFalse();
    Queue::assertPushed(PauseProductsBySupplyJob::class, 2);
});

// =========================================================================
// 2. Entries.php
// =========================================================================

test('Entries loadLastFromSupplier inclui base_unit, valida duplicidade de barcode/nome e CNPJ e corrige flash copy', function () {
    $w = stockAuditWorld();

    $supplier = Supplier::create([
        'company_id' => $w['company']->id,
        'name' => 'Fornecedor Entradas',
        'document' => '33444555000177',
    ]);

    $posted = StockEntry::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'supplier_id' => $supplier->id,
        'entry_date' => now()->subDay()->toDateString(),
        'status' => 'draft',
        'source' => 'manual',
    ]);
    $posted->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $w['item']->id,
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'quantity' => 3,
        'unit_cost' => 12.50,
    ]);
    app(StockEntryService::class)->post($posted);

    // 1. loadLastFromSupplier preenche base_unit = 'g'
    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->set('form_supplier_id', (string) $supplier->id)
        ->call('loadLastFromSupplier')
        ->assertSet('lines.0.base_unit', 'g');

    // 2. quickCreateBarcodeItem valida nome duplicado e barcode já em uso em produto
    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->set('unknownBarcode', '7890001112223')
        ->set('quickItemName', 'Farinha Audit')
        ->call('quickCreateBarcodeItem')
        ->assertHasErrors(['quickItemName']);

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->set('unknownBarcode', $w['product']->barcode)
        ->set('quickItemName', 'Insumo Novo Conflito')
        ->call('quickCreateBarcodeItem')
        ->assertHasErrors(['quickItemName']);

    // 3. linkUnknownBarcode detecta conflito com barcode de produto existente
    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->set('unknownBarcode', $w['product']->barcode)
        ->set('linkTarget', 'item:'.$w['item']->id)
        ->call('linkUnknownBarcode')
        ->assertHasErrors(['linkTarget']);

    // 4. saveQuickSupplier detecta CNPJ duplicado com formatação diferente
    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openQuickSupplierModal')
        ->set('quickSupplierName', 'Fornecedor Duplicado')
        ->set('quickSupplierDocument', '33.444.555/0001-77')
        ->call('saveQuickSupplier')
        ->assertHasErrors(['quickSupplierDocument']);
});

test('Entries syncFocusNfes nao sincroniza config sem branch_id que resolve para outra filial quando usuario e branch-locked', function () {
    $w = stockAuditWorld();

    // Config com branch_id = null cujo issuer_cnpj bate com Filial A (11222333000181)
    $configA = CompanyFiscalConfig::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => null,
        'issuer_cnpj' => '11222333000181',
        'received_nfe_enabled' => true,
        'focus_nfe_company_id' => 'focus-a',
    ]);

    // Mock do serviço: não deve ser chamado para managerB (preso à Filial B)
    $mock = Mockery::mock(FocusReceivedNfeService::class);
    $mock->shouldNotReceive('syncForConfig');
    app()->instance(FocusReceivedNfeService::class, $mock);

    Livewire::actingAs($w['managerB'])
        ->test(Entries::class)
        ->assertViewHas('hasFocusReceivedNfe', false)
        ->call('syncFocusNfes');

    // Mas se a config null-branch resolver para Filial B, deve sincronizar
    $configA->update(['issuer_cnpj' => '22333444000199']);
    $mockB = Mockery::mock(FocusReceivedNfeService::class);
    $mockB->shouldReceive('syncForConfig')->once()->andReturn(1);
    app()->instance(FocusReceivedNfeService::class, $mockB);

    Livewire::actingAs($w['managerB'])
        ->test(Entries::class)
        ->assertViewHas('hasFocusReceivedNfe', true)
        ->call('syncFocusNfes');
});

// =========================================================================
// 3. Count.php
// =========================================================================

test('Count bloqueia contagem duplicada aberta, corrige confirmExpected negativo, protege contagem fechada e permite limpar/salvar valor direto', function () {
    $w = stockAuditWorld();

    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => -5.5,
    ]);

    // 1. Cria primeira contagem aberta
    $component = Livewire::actingAs($w['admin'])
        ->test(Count::class)
        ->set('new_branch_id', (string) $w['branchA']->id)
        ->set('new_scope', '')
        ->set('new_blind', false)
        ->call('createCount')
        ->assertHasNoErrors();

    $count = StockCount::withoutGlobalScopes()->where('company_id', $w['company']->id)->firstOrFail();
    $line = $count->lines()->firstOrFail();

    // 2. Segunda contagem concorrente para mesma filial/escopo/modo falha com erro amigável
    Livewire::actingAs($w['admin'])
        ->test(Count::class)
        ->set('new_branch_id', (string) $w['branchA']->id)
        ->set('new_scope', '')
        ->set('new_blind', false)
        ->call('createCount')
        ->assertHasErrors(['new_scope']);

    expect(StockCount::withoutGlobalScopes()->where('company_id', $w['company']->id)->count())->toBe(1);

    // 3. confirmExpected com saldo negativo mantém expected = counted = -5.5 (diff = 0)
    $component->call('confirmExpected', $line->id);
    $line->refresh();
    expect((float) $line->expected)->toBe(-5.5)
        ->and((float) $line->counted)->toBe(-5.5)
        ->and($line->counted_at)->not->toBeNull();

    // 4. saveLine aceita valor diretamente (Enter key) e limpar campo descarta a contagem da linha
    $component->call('saveLine', $line->id, '14.25');
    expect((float) $line->fresh()->counted)->toBe(14.25);

    $component->set("counted.{$line->id}", '');
    expect($line->fresh()->counted)->toBeNull()
        ->and($line->fresh()->counted_at)->toBeNull();

    // 5. Fechar contagem e tentar openCount abre modal somente leitura, nunca countOpen = true
    $component->call('saveLine', $line->id, '10');
    $component->call('closeCount');
    expect($count->fresh()->status)->toBe('closed');

    Livewire::actingAs($w['admin'])
        ->test(Count::class)
        ->call('openCount', $count->id)
        ->assertSet('countOpen', false)
        ->assertSet('showViewModal', true)
        ->assertSet('viewingCountId', $count->id);
});

// =========================================================================
// 4. Losses.php
// =========================================================================

test('Losses exige stock_module_enabled, restaura lote no reverseLoss e filtra expiringLots por item ativo e filial com modulo', function () {
    $wOff = stockAuditWorld(stockEnabled: false);
    Livewire::actingAs($wOff['admin'])
        ->test(Losses::class)
        ->assertForbidden();

    $w = stockAuditWorld(stockEnabled: true);
    $w['item']->update(['track_expiration' => true, 'expiration_alert_days' => 10]);

    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 500,
    ]);

    $futureLot = StockItemLot::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'lot_code' => 'LOTE-FUT',
        'expires_at' => now()->addDays(5)->toDateString(),
        'initial_quantity' => 500,
        'remaining_quantity' => 500,
        'unit_cost' => 0.02,
        'status' => StockItemLot::STATUS_OPEN,
    ]);

    $expiredLot = StockItemLot::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'lot_code' => 'LOTE-EXP',
        'expires_at' => now()->subDays(2)->toDateString(),
        'initial_quantity' => 100,
        'remaining_quantity' => 100,
        'unit_cost' => 0.02,
        'status' => StockItemLot::STATUS_EXPIRED,
    ]);

    // Descarta ambos via StockLotService
    app(StockLotService::class)->discardLot($futureLot, $w['admin']->id);
    app(StockLotService::class)->discardLot($expiredLot, $w['admin']->id);

    $futureLoss = StockItemMovement::where('stock_item_lot_id', $futureLot->id)->where('type', StockItemMovement::TYPE_LOSS)->firstOrFail();
    $expiredLoss = StockItemMovement::where('stock_item_lot_id', $expiredLot->id)->where('type', StockItemMovement::TYPE_LOSS)->firstOrFail();

    // Estorna ambos via Losses::reverseLoss()
    Livewire::actingAs($w['admin'])
        ->test(Losses::class)
        ->call('reverseLoss', $futureLoss->id)
        ->call('reverseLoss', $expiredLoss->id);

    expect($futureLot->fresh()->status)->toBe(StockItemLot::STATUS_OPEN)
        ->and((float) $futureLot->fresh()->remaining_quantity)->toBe(500.0)
        ->and($expiredLot->fresh()->status)->toBe(StockItemLot::STATUS_EXPIRED)
        ->and((float) $expiredLot->fresh()->remaining_quantity)->toBe(100.0);

    $reversalFuture = StockItemMovement::where('type', StockItemMovement::TYPE_LOSS_REVERSAL)
        ->where('stock_item_lot_id', $futureLot->id)
        ->first();
    expect($reversalFuture)->not->toBeNull();

    // Lote de item inativo e lote de filial sem módulo stock não aparecem em expiringLots
    $inactiveItem = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Inativo Lote',
        'kind' => 'ingredient',
        'unit' => 'un',
        'active' => false,
        'track_expiration' => true,
        'expiration_alert_days' => 15,
    ]);
    StockItemLot::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $inactiveItem->id,
        'lot_code' => 'LOTE-INATIVO',
        'expires_at' => now()->addDays(2)->toDateString(),
        'initial_quantity' => 10,
        'remaining_quantity' => 10,
        'status' => StockItemLot::STATUS_OPEN,
    ]);

    // Remove módulo stock da branchB
    BranchModule::withoutGlobalScopes()->where('branch_id', $w['branchB']->id)->delete();
    app(ModuleAccess::class)->flush();

    StockItemLot::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchB']->id,
        'stock_item_id' => $w['item']->id,
        'lot_code' => 'LOTE-SEM-MODULO',
        'expires_at' => now()->addDays(2)->toDateString(),
        'initial_quantity' => 10,
        'remaining_quantity' => 10,
        'status' => StockItemLot::STATUS_OPEN,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Losses::class)
        ->assertViewHas('expiringLots', function ($lots) {
            $codes = $lots->pluck('lot_code')->all();

            return in_array('LOTE-FUT', $codes, true)
                && ! in_array('LOTE-INATIVO', $codes, true)
                && ! in_array('LOTE-SEM-MODULO', $codes, true);
        });
});

// =========================================================================
// 5. Movements.php
// =========================================================================

test('Movements exige stock_module_enabled e ignora datas invalidas em fromFilter/toFilter sem erro', function () {
    $wOff = stockAuditWorld(stockEnabled: false);
    Livewire::actingAs($wOff['admin'])
        ->test(Movements::class)
        ->assertForbidden();

    $w = stockAuditWorld(stockEnabled: true);

    StockItemMovement::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'type' => StockItemMovement::TYPE_ADJUST,
        'quantity' => 10,
        'quantity_after' => 10,
        'reason' => "\t=HYPERLINK()",
        'user_id' => $w['admin']->id,
    ]);

    $component = Livewire::actingAs($w['admin'])
        ->test(Movements::class)
        ->set('fromFilter', '2026-99-99')
        ->set('toFilter', 'not-a-date')
        ->assertOk()
        ->assertSee('Farinha Audit')
        ->call('exportCsv')
        ->assertFileDownloaded('extrato-estoque.csv');

    $csv = base64_decode($component->effects['download']['content'] ?? '');
    expect($csv)->toContain("'\t=HYPERLINK()");
});

// =========================================================================
// 6. ShoppingList.php
// =========================================================================

test('ShoppingList exige stock_module_enabled, filtra filiais ativas com modulo, evita bug 1000x sem purchase_unit_name e pula needed <= 0', function () {
    $wOff = stockAuditWorld(stockEnabled: false);
    Livewire::actingAs($wOff['admin'])
        ->test(ShoppingList::class)
        ->assertForbidden();

    $w = stockAuditWorld(stockEnabled: true);

    // Desativa módulo stock na Filial B e cria filial inativa
    BranchModule::withoutGlobalScopes()->where('branch_id', $w['branchB']->id)->delete();
    $inactiveBranch = Branch::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Filial Inativa',
        'active' => false,
    ]);
    app(ModuleAccess::class)->flush();

    $supplier = Supplier::create([
        'company_id' => $w['company']->id,
        'name' => 'Fornecedor Compras',
    ]);

    // Item sem purchase_unit_name mas com purchase_unit_factor = 1000 residual
    $bugItem = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Sal Fino',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => null,
        'purchase_unit_factor' => 1000,
        'default_supplier_id' => $supplier->id,
        'active' => true,
    ]);

    // Item no limite exato (quantity == min_quantity, par_quantity == null -> needed == 0)
    $zeroNeededItem = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Orégano Limite',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => null,
        'purchase_unit_factor' => 1,
        'default_supplier_id' => $supplier->id,
        'active' => true,
    ]);

    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $bugItem->id,
        'quantity' => 200,
        'min_quantity' => 500,
        'par_quantity' => 1000, // precisa 800g
    ]);

    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $zeroNeededItem->id,
        'quantity' => 100,
        'min_quantity' => 100, // quantity <= min, mas needed = 0
        'par_quantity' => null,
    ]);

    // Registros em filial sem módulo e filial inativa (não devem aparecer)
    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchB']->id,
        'stock_item_id' => $bugItem->id,
        'quantity' => 0,
        'min_quantity' => 100,
    ]);
    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $inactiveBranch->id,
        'stock_item_id' => $bugItem->id,
        'quantity' => 0,
        'min_quantity' => 100,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(ShoppingList::class)
        ->call('createDraftEntry', $supplier->id, false)
        ->assertRedirect();

    $entries = StockEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('status', 'draft')->get();
    expect($entries)->toHaveCount(1)
        ->and($entries->first()->branch_id)->toBe($w['branchA']->id);

    $lines = $entries->first()->lines;
    // Apenas Sal Fino (Orégano com needed=0 foi pulado), com factor = 1 e qty = 800 (não 800 * 1000!)
    expect($lines)->toHaveCount(1)
        ->and($lines->first()->stock_item_id)->toBe($bugItem->id)
        ->and((float) $lines->first()->quantity)->toBe(800.0)
        ->and((float) $lines->first()->purchase_unit_factor)->toBe(1.0);
});

// =========================================================================
// 7. Quotes.php
// =========================================================================

test('Quotes exige stock_module_enabled e filtra filiais por lockedBranchId e modulo stock', function () {
    $wOff = stockAuditWorld(stockEnabled: false);
    Livewire::actingAs($wOff['admin'])
        ->test(Quotes::class)
        ->assertForbidden();

    $w = stockAuditWorld(stockEnabled: true);

    // Remove módulo stock da Filial A; mantém apenas Filial B
    BranchModule::withoutGlobalScopes()->where('branch_id', $w['branchA']->id)->delete();
    app(ModuleAccess::class)->flush();

    Livewire::actingAs($w['admin'])
        ->test(Quotes::class)
        ->assertSet('branchId', $w['branchB']->id)
        ->assertViewHas('branches', fn ($b) => $b->pluck('id')->all() === [$w['branchB']->id]);

    // Gerente preso à Filial B só vê Filial B mesmo tentando trocar branchId
    Livewire::actingAs($w['managerB'])
        ->test(Quotes::class)
        ->set('branchId', $w['branchA']->id)
        ->assertViewHas('branches', fn ($b) => $b->pluck('id')->all() === [$w['branchB']->id]);
});

// =========================================================================
// 8. Suppliers.php
// =========================================================================

test('Suppliers exige stock_module_enabled, limpa cnpjFeedback no edit e valida CNPJ normalizado duplicado', function () {
    $wOff = stockAuditWorld(stockEnabled: false);
    Livewire::actingAs($wOff['admin'])
        ->test(Suppliers::class)
        ->assertForbidden();

    $w = stockAuditWorld(stockEnabled: true);

    $supA = Supplier::create([
        'company_id' => $w['company']->id,
        'name' => 'Fornecedor Alpha',
        'document' => '44.555.666/0001-22',
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Suppliers::class)
        ->set('cnpjFeedback', 'Mensagem antiga')
        ->call('edit', $supA->id)
        ->assertSet('cnpjFeedback', '');

    // Tentar criar outro com mesmo CNPJ sem pontuação -> erro em form_document
    Livewire::actingAs($w['admin'])
        ->test(Suppliers::class)
        ->call('openCreate')
        ->set('form_name', 'Fornecedor Beta')
        ->set('form_document', '44555666000122')
        ->call('save')
        ->assertHasErrors(['form_document']);

    // Criar com CNPJ novo salva normalizado em dígitos
    Livewire::actingAs($w['admin'])
        ->test(Suppliers::class)
        ->call('openCreate')
        ->set('form_name', 'Fornecedor Gama')
        ->set('form_document', '55.666.777/0001-33')
        ->call('save')
        ->assertHasNoErrors();

    $gama = Supplier::where('company_id', $w['company']->id)->where('name', 'Fornecedor Gama')->firstOrFail();
    expect($gama->document)->toBe('55666777000133');
});

// =========================================================================
// 9. Settings.php
// =========================================================================

test('Settings filtra fiscalConfigs de filiais sem modulo stock, bloqueia toggleReceivedNfe nelas e reseta showInlineItemForm em editRule', function () {
    $w = stockAuditWorld(stockEnabled: true);

    // Remove módulo stock da Filial B
    BranchModule::withoutGlobalScopes()->where('branch_id', $w['branchB']->id)->delete();
    app(ModuleAccess::class)->flush();

    $configA = CompanyFiscalConfig::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'issuer_cnpj' => '11222333000181',
        'received_nfe_enabled' => false,
    ]);

    $configB = CompanyFiscalConfig::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchB']->id,
        'issuer_cnpj' => '22333444000199',
        'received_nfe_enabled' => false,
    ]);

    $rule = OrderSupplyRule::create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 1,
        'context' => 'to_go',
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Settings::class)
        ->assertViewHas('fiscalConfigs', fn ($configs) => $configs->pluck('id')->all() === [$configA->id])
        ->set('showInlineItemForm', true)
        ->call('editRule', $rule->id)
        ->assertSet('showInlineItemForm', false)
        ->call('toggleReceivedNfe', $configB->id)
        ->assertForbidden();
});

// =========================================================================
// 10. Index.php
// =========================================================================

test('Stock Index dispara highlightSelector com productId e branchId e valida adjustMode', function () {
    $w = stockAuditWorld(stockEnabled: true);

    Livewire::actingAs($w['admin'])
        ->test(StockIndex::class)
        ->set('branchFilter', $w['branchA']->id)
        ->call('handleBarcodeScan', $w['product']->barcode)
        ->assertDispatched(
            'stock-scan-feedback',
            status: 'ok',
            highlightSelector: "#stock-product-row-{$w['product']->id}-{$w['branchA']->id}"
        );

    Livewire::actingAs($w['admin'])
        ->test(StockIndex::class)
        ->call('openAdjustModal', $w['product']->id, $w['branchA']->id)
        ->set('adjustMode', 'invalid_mode')
        ->set('adjustQuantity', '5')
        ->set('adjustNotes', 'Teste validacao')
        ->call('applyAdjustment')
        ->assertHasErrors(['adjustMode']);
});

// =========================================================================
// 11. Coverage.php
// =========================================================================

test('Coverage detecta produto so com receita de opcional, normaliza MarketplaceItemLink e valida datas', function () {
    $w = stockAuditWorld(stockEnabled: true);

    // Desativa track_stock do produto para ser avaliado em Fichas Pendentes
    DB::table('branch_product')->where('product_id', $w['product']->id)->update(['track_stock' => false]);

    $group = ProductOptionGroup::create([
        'company_id' => $w['company']->id,
        'name' => 'Extras',
        'min_qty' => 0,
        'total_qty' => 5,
    ]);
    $option = ProductOption::create([
        'product_option_group_id' => $group->id,
        'name' => 'Bacon Extra',
        'additional_price' => 4,
    ]);

    // Receita SOMENTE de opcional (product_option_id != null) — não cobre a ficha base!
    RecipeLine::create([
        'company_id' => $w['company']->id,
        'product_id' => $w['product']->id,
        'product_option_id' => $option->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 50,
        'context' => 'always',
    ]);

    $customer = Customer::create([
        'company_id' => $w['company']->id,
        'name' => 'Cliente Cov',
        'phone' => '41999998888',
    ]);

    $order = Order::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $customer->id,
        'subtotal' => 25,
        'total' => 25,
        'status' => 'paid',
        'payment_method' => 'pix',
        'order_type' => 'delivery',
    ]);
    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $w['product']->id,
        'product_name' => $w['product']->name,
        'quantity' => 2,
        'unit_price' => 25,
        'subtotal' => 50,
    ]);

    // 1. Produto aparece sem ficha base + datas inválidas não quebram render
    Livewire::actingAs($w['admin'])
        ->test(Coverage::class)
        ->set('dateFrom', 'invalida')
        ->set('dateTo', '2026-99-99')
        ->assertOk()
        ->assertViewHas('productsWithoutRecipe', fn ($list) => $list->pluck('id')->contains($w['product']->id));

    // 2. saveLink normaliza external_name e removeLink remove case-insensitively
    Livewire::actingAs($w['admin'])
        ->test(Coverage::class)
        ->call('openLinkModal', 'ifood', '  Molho Especial  ')
        ->set('linkStockItemId', (string) $w['item']->id)
        ->set('linkQty', '2')
        ->call('saveLink');

    $link = MarketplaceItemLink::withoutGlobalScopes()->where('company_id', $w['company']->id)->firstOrFail();
    expect($link->external_name)->toBe('molho especial');

    Livewire::actingAs($w['admin'])
        ->test(Coverage::class)
        ->call('removeLink', 'ifood', 'MOLHO ESPECIAL');

    expect(MarketplaceItemLink::withoutGlobalScopes()->where('company_id', $w['company']->id)->count())->toBe(0);
});

// =========================================================================
// 12. Recipe.php
// =========================================================================

test('Recipe despacha PauseProductsBySupplyJob em saveLine e quickAddLine e preserva linhas de opcional no applyBatchCopy', function () {
    Queue::fake();
    $w = stockAuditWorld(stockEnabled: true);

    DB::table('branch_product')->where('product_id', $w['product']->id)->update(['track_stock' => false]);

    $otherItem = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Queijo Audit',
        'kind' => 'ingredient',
        'unit' => 'g',
        'active' => true,
    ]);

    $targetProduct = Product::create([
        'company_id' => $w['company']->id,
        'product_category_id' => $w['category']->id,
        'name' => 'Burger Alvo',
        'price' => 28.00,
        'active' => true,
    ]);

    $group = ProductOptionGroup::create([
        'company_id' => $w['company']->id,
        'name' => 'Adicionais Alvo',
        'min_qty' => 0,
        'total_qty' => 3,
    ]);
    $option = ProductOption::create([
        'product_option_group_id' => $group->id,
        'name' => 'Cheddar Extra',
        'additional_price' => 5,
    ]);

    // Target já tem linha base antiga + linha específica de opcional
    RecipeLine::create([
        'company_id' => $w['company']->id,
        'product_id' => $targetProduct->id,
        'product_option_id' => null,
        'stock_item_id' => $otherItem->id,
        'quantity' => 10,
        'context' => 'always',
    ]);
    $optionLine = RecipeLine::create([
        'company_id' => $w['company']->id,
        'product_id' => $targetProduct->id,
        'product_option_id' => $option->id,
        'stock_item_id' => $otherItem->id,
        'quantity' => 30,
        'context' => 'always',
    ]);

    // 1. saveLine despacha PauseProductsBySupplyJob
    Livewire::actingAs($w['admin'])
        ->test(Recipe::class, ['product' => $w['product']])
        ->call('openCreate')
        ->set('form_stock_item_id', $w['item']->id)
        ->set('form_quantity', '100')
        ->call('saveLine')
        ->assertHasNoErrors();

    Queue::assertPushed(PauseProductsBySupplyJob::class, 2);

    // 2. quickAddLine despacha PauseProductsBySupplyJob
    Livewire::actingAs($w['admin'])
        ->test(Recipe::class, ['product' => $w['product']])
        ->set('quick_stock_item_id', $otherItem->id)
        ->set('quick_quantity', '50')
        ->call('quickAddLine')
        ->assertHasNoErrors();

    Queue::assertPushed(PauseProductsBySupplyJob::class, 4);

    // 3. applyBatchCopy substitui linhas base mas preserva linha de opcional no targetProduct
    Livewire::actingAs($w['admin'])
        ->test(Recipe::class, ['product' => $w['product']])
        ->set('batchTargetProductIds', [$targetProduct->id])
        ->call('applyBatchCopy')
        ->assertHasNoErrors();

    expect(RecipeLine::withoutGlobalScopes()->whereKey($optionLine->id)->exists())->toBeTrue()
        ->and(RecipeLine::withoutGlobalScopes()->where('product_id', $targetProduct->id)->whereNull('product_option_id')->count())->toBe(2)
        ->and(RecipeLine::withoutGlobalScopes()->where('product_id', $targetProduct->id)->where('stock_item_id', $w['item']->id)->exists())->toBeTrue();
});
