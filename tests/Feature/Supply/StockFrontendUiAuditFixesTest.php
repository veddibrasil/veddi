<?php

use App\Livewire\Admin\Products\Recipe;
use App\Livewire\Admin\Stock\CostReports;
use App\Livewire\Admin\Stock\Count;
use App\Livewire\Admin\Stock\Coverage;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Index as ResaleStockIndex;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\Losses;
use App\Livewire\Admin\Stock\Quotes;
use App\Livewire\Admin\Stock\Settings;
use App\Livewire\Admin\Stock\ShoppingList;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSupplyRule;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockCount;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemLot;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function stockUiAuditWorld(bool $stockEnabled = true): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'UI Audit '.uniqid(),
        'slug' => 'ui-audit-'.uniqid(),
        'order_prefix' => 'UIA',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => $stockEnabled,
        'stock_module_enabled_at' => $stockEnabled ? now()->subDay() : null,
    ]);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'address' => 'Rua Teste, 10',
        'city' => 'Curitiba',
        'active' => true,
        'opens_at' => '00:00:00',
        'closes_at' => '23:59:59',
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Lanches',
        'active' => true,
        'sort_order' => 1,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Coxinha Especial',
        'price' => 10.00,
        'active' => true,
        'sort_order' => 1,
    ])->fresh();

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    app()->instance('current.company', $company);

    return compact('company', 'branch', 'category', 'product', 'admin');
}

test('Entries modal de detalhe calcula total da linha por quantity * unit_cost e exibe supplier_name', function () {
    $w = stockUiAuditWorld();

    $entry = StockEntry::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'entry_date' => now()->toDateString(),
        'status' => 'posted',
        'source' => 'xml',
        'total' => 75.50,
    ]);

    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'supplier_name' => 'Farinha Especial XML 5kg',
        'purchase_unit_name' => 'sc',
        'purchase_unit_factor' => 5,
        'quantity' => 3,
        'unit_cost' => 25.17,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openView', $entry->id)
        ->assertSee('Farinha Especial XML 5kg')
        ->assertSee('R$ 75,51')
        ->assertDontSee('R$ 0,00');
});

test('Entries aplica blur antes de saveDraft no Enter, ARIA valido no picker e alvo de barcode no modal rapido', function () {
    $w = stockUiAuditWorld();

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->assertSeeHtml('x-enter-next="document.activeElement?.blur(); $nextTick(() => $wire.saveDraft())"')
        ->assertSeeHtml('role="listbox" aria-label="Insumos e produtos disponíveis"')
        ->assertSeeHtml('role="option"')
        ->assertSeeHtml('wire:target="importXml,xmlFile"')
        ->assertSeeHtml('data-modal-barcode-target');
});

test('Count usa blur no Enter sem wire:keydown.enter duplicado e flex-wrap nos filtros', function () {
    $w = stockUiAuditWorld();

    $item = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Farinha de Trigo',
        'kind' => 'ingredient',
        'unit' => 'g',
        'active' => true,
    ]);

    $count = StockCount::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'status' => 'open',
        'blind' => false,
    ]);

    $line = $count->lines()->create([
        'stock_item_id' => $item->id,
        'expected' => 1000,
    ]);

    $component = Livewire::actingAs($w['admin'])
        ->test(Count::class)
        ->call('openCount', $count->id);

    $html = $component->html();

    expect($html)
        ->toContain('x-enter-next="document.activeElement?.blur()"')
        ->not->toContain("wire:keydown.enter=\"saveLine({$line->id})\"")
        ->toContain("wire:target=\"confirmExpected({$line->id})\"")
        ->toContain("wire:target=\"saveLine({$line->id})\"")
        ->toContain('inline-flex flex-wrap rounded-lg');
});

test('Settings oculta secoes de configuracao quando estoque geral esta desligado e exibe erro de insumo quando ligado', function () {
    $disabled = stockUiAuditWorld(stockEnabled: false);

    Livewire::actingAs($disabled['admin'])
        ->test(Settings::class)
        ->assertSee('Ative o Estoque Geral para configurar regras avançadas')
        ->assertDontSeeHtml('wire:click="openCreateRule"')
        ->assertDontSeeHtml('wire:change="saveCounterContext')
        ->assertDontSeeHtml('wire:click="toggleReceivedNfe')
        ->assertDontSee('Nova regra')
        ->assertSee('Leitor de código de barras');

    $enabled = stockUiAuditWorld(stockEnabled: true);

    $item = StockItem::create([
        'company_id' => $enabled['company']->id,
        'name' => 'Sacola P',
        'kind' => 'packaging',
        'unit' => 'un',
        'active' => true,
    ]);

    OrderSupplyRule::create([
        'company_id' => $enabled['company']->id,
        'stock_item_id' => $item->id,
        'quantity' => 1,
        'context' => 'to_go',
    ]);

    Livewire::actingAs($enabled['admin'])
        ->test(Settings::class)
        ->assertSee('Embalagem por pedido')
        ->assertSee('A regra de embalagem será removida.')
        ->assertDontSee('A regra de alerta será removida.')
        ->call('openCreateRule')
        ->set('rule_stock_item_id', null)
        ->call('saveRule')
        ->assertHasErrors(['rule_stock_item_id'])
        ->assertSee('Selecione o insumo.');
});

test('Losses exibe erro de form_stock_item_id, confirmacao de descarte de lote e data-modal-barcode-target', function () {
    $w = stockUiAuditWorld();

    $item = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Leite Integral',
        'kind' => 'ingredient',
        'unit' => 'ml',
        'track_expiration' => true,
        'expiration_alert_days' => 7,
        'active' => true,
    ]);

    StockItemLot::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'stock_item_id' => $item->id,
        'lot_code' => 'L-01',
        'initial_quantity' => 500,
        'remaining_quantity' => 500,
        'unit_cost' => 0.01,
        'expires_at' => now()->addDays(2),
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Losses::class)
        ->assertSeeHtml('data-confirm-title="Descartar lote?"')
        ->assertSeeHtml('data-confirm-variant="danger"')
        ->call('openForm')
        ->set('form_stock_item_id', '')
        ->set('form_quantity', '10')
        ->set('form_reason', 'Vencido')
        ->call('saveLoss')
        ->assertHasErrors(['form_stock_item_id'])
        ->assertSeeHtml('role="alert"')
        ->assertSeeHtml('data-modal-barcode-target');
});

test('Coverage exibe erro de linkStockItemId e copy correta para remocao de vinculo de insumo', function () {
    $w = stockUiAuditWorld();

    $item = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Molho Barbecue',
        'kind' => 'ingredient',
        'unit' => 'g',
        'active' => true,
    ]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'order_number' => 'UIA-001',
        'channel' => 'ifood',
        'status' => 'completed',
        'payment_status' => 'paid',
        'subtotal' => 20,
        'total' => 20,
    ]);

    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => null,
        'product_name' => 'Molho Externo iFood',
        'quantity' => 2,
        'unit_price' => 10,
        'subtotal' => 20,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Coverage::class)
        ->call('openLinkModal', 'ifood', 'Molho Externo iFood')
        ->set('linkStockItemId', '')
        ->call('saveLink')
        ->assertHasErrors(['linkStockItemId'])
        ->assertSeeHtml('role="alert"')
        ->set('linkStockItemId', (string) $item->id)
        ->set('linkQty', '1')
        ->call('saveLink')
        ->assertSee('O vínculo entre este item externo e o insumo será removido.')
        ->assertDontSee('entre este item externo e o produto');
});

test('Index e ShoppingList exibem flash de erro e ShoppingList abre WhatsApp de forma sincrona com target por fornecedor', function () {
    $w = stockUiAuditWorld();

    $supplier = Supplier::create([
        'company_id' => $w['company']->id,
        'name' => 'Distribuidora Zap',
        'phone' => '(41) 99999-8888',
    ]);

    $item = StockItem::create([
        'company_id' => $w['company']->id,
        'name' => 'Queijo Mussarela',
        'kind' => 'ingredient',
        'unit' => 'g',
        'default_supplier_id' => $supplier->id,
        'active' => true,
    ]);

    BranchStockItem::create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branch']->id,
        'stock_item_id' => $item->id,
        'quantity' => 50,
        'min_quantity' => 500,
        'par_quantity' => 1000,
    ]);

    session()->flash('error', 'Erro teste revenda');
    Livewire::actingAs($w['admin'])
        ->test(ResaleStockIndex::class)
        ->assertSee('Erro teste revenda');

    session()->flash('error', 'Erro teste compras');
    Livewire::actingAs($w['admin'])
        ->test(ShoppingList::class)
        ->assertSee('Erro teste compras')
        ->assertSeeHtml("window.open('about:blank', '_blank')")
        ->assertSeeHtml("wire:target=\"createDraftEntry({$supplier->id}, false)\"");
});

test('Items, Quotes, CostReports e Recipe aplicam fixes de rotulos, acessibilidade e botoes seguros', function () {
    $w = stockUiAuditWorld();

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->assertSee('aba Fichas pendentes')
        ->assertDontSee('aba Cobertura')
        ->assertDontSeeHtml('list="stock-location-suggestions"')
        ->assertSeeHtml('wire:target="importCsv,csvFile"');

    Livewire::actingAs($w['admin'])
        ->test(CostReports::class)
        ->assertSee('Fichas pendentes')
        ->assertDontSee('Cobertura de fichas');

    Livewire::actingAs($w['admin'])
        ->test(Recipe::class, ['product' => $w['product']])
        ->assertSee('Fichas pendentes')
        ->call('openCreate')
        ->set('form_stock_item_id', null)
        ->call('saveLine')
        ->assertHasErrors(['form_stock_item_id'])
        ->assertSeeHtml('role="alert"');

    $htmlQuotes = Livewire::actingAs($w['admin'])
        ->test(Quotes::class)
        ->html();

    expect($htmlQuotes)->toContain('Cotações de compra');

    $quotesView = file_get_contents(resource_path('views/livewire/admin/stock/quotes.blade.php'));
    expect($quotesView)
        ->toContain('wire:target="convertToSupplier,convertBestToEntries"')
        ->toContain('data-confirm-title="Gerar entradas dos menores preços?"')
        ->toContain('.catch(() => { copyError = true;');
});

test('Componentes compartilhados barcode-bar, camera-scanner-modal e tab-nav possuem correcoes de responsividade e A11y', function () {
    $barcodeBar = file_get_contents(resource_path('views/components/admin/barcode-bar.blade.php'));
    $cameraModal = file_get_contents(resource_path('views/components/admin/camera-scanner-modal.blade.php'));
    $tabNav = file_get_contents(resource_path('views/components/admin/tab-nav.blade.php'));
    $appCss = file_get_contents(resource_path('css/app.css'));

    expect($barcodeBar)
        ->toContain('left-0 sm:left-auto sm:right-0')
        ->toContain('w-[min(20rem,calc(100vw-2rem))]')
        ->toContain('focus-visible:ring-brand-500');

    expect($cameraModal)
        ->toContain('max-h-[90dvh] overflow-y-auto')
        ->toContain('x-bind:aria-pressed="!continuous ? \'true\' : \'false\'"')
        ->toContain('x-bind:aria-pressed="continuous ? \'true\' : \'false\'"')
        ->toContain('focus-visible:ring-brand-500');

    expect($tabNav)
        ->toContain('[aria-current=page], [aria-current=true]')
        ->toContain('prefers-reduced-motion: reduce');

    expect($appCss)
        ->toContain('flex-wrap: wrap;')
        ->toContain('.table-stack tfoot td:empty');
});
