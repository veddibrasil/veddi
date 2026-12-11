<?php

use App\Jobs\PauseProductsBySupplyJob;
use App\Livewire\Admin\Settings\BillingSettings;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Items;
use App\Livewire\Admin\Stock\Settings;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\StockEntry;
use App\Models\StockEntryLine;
use App\Models\StockItem;
use App\Models\User;
use App\Services\Company\BranchMenuCopier;
use App\Services\Company\UserPermissionService;
use App\Services\Order\StockService;
use App\Services\Supply\StockEntryService;
use App\Support\Stock\OrderSupplyCancelPolicy;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function p0StockWorld(bool $stockEnabled = true): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => []]);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'P0 Co '.uniqid(),
        'slug' => 'p0-co-'.uniqid(),
        'order_prefix' => 'P0C',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => $stockEnabled,
        'stock_module_enabled_at' => $stockEnabled ? now()->subDay() : null,
    ]);

    $branchA = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'active' => true,
    ]);

    $branchB = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial 2',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Lanches',
        'active' => true,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'X-Burger',
        'price' => 25.00,
        'active' => true,
    ]);

    DB::table('branch_product')->insert([
        'branch_id' => $branchA->id,
        'product_id' => $product->id,
        'available' => true,
        'track_stock' => false,
        'quantity' => 0,
        'min_quantity' => 0,
    ]);

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Pão Brioche',
        'kind' => 'ingredient',
        'unit' => 'un',
        'purchase_unit_name' => 'pacote',
        'purchase_unit_factor' => 10,
        'active' => true,
    ]);

    return compact('company', 'branchA', 'branchB', 'admin', 'category', 'product', 'item');
}

test('rotas pagas do Estoque Geral retornam 403 quando stock_module_enabled=false ou feature flag desligada', function () {
    $w = p0StockWorld(stockEnabled: false);

    $routes = [
        route('admin.stock.entries'),
        route('admin.stock.suppliers'),
        route('admin.stock.coverage'),
        route('admin.stock.shopping'),
        route('admin.stock.cost-reports'),
        route('admin.stock.counts'),
        route('admin.stock.losses'),
        route('admin.stock.movements'),
        route('admin.products.recipe', $w['product']),
    ];

    foreach ($routes as $url) {
        $this->actingAs($w['admin'])
            ->withSession(['current_company_id' => $w['company']->id])
            ->get($url)
            ->assertForbidden();
    }

    // Mesmo com stock_module_enabled=true, se config('stock.enabled')=false deve retornar 403.
    $w['company']->update(['stock_module_enabled' => true]);
    config(['stock.enabled' => false]);

    $this->actingAs($w['admin'])
        ->withSession(['current_company_id' => $w['company']->id])
        ->get(route('admin.stock.entries'))
        ->assertForbidden();
});

test('BillingSettings bloqueia ativação do Estoque Geral quando feature flag está desligada', function () {
    $w = p0StockWorld(stockEnabled: false);
    $w['company']->update(['pdv_module_enabled' => true, 'fiscal_notes_enabled' => true]);
    config(['stock.enabled' => false]);
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(BillingSettings::class)
        ->call('confirmModuleActivation', 'stock', moduleBranch($w['company'])->id)
        ->assertSet('confirmingModuleActivation', false)
        ->assertDontSeeHtml('id="modulo-stock"');

    expect($w['company']->fresh()->stock_module_enabled)->toBeFalse();
});

test('PauseProductsBySupplyJob desbloqueia produtos órfãos quando auto-pausa é desmarcada ou insumo arquivado', function () {
    $w = p0StockWorld(stockEnabled: true);

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => $w['product']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 1,
        'context' => 'always',
    ]);

    $pivot = BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 0,
        'pause_products_when_empty' => true,
    ]);

    (new PauseProductsBySupplyJob($w['branchA']->id, $w['company']->id))->handle(app(StockService::class));

    $bp = DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['product']->id)
        ->first();
    expect((bool) $bp->available)->toBeFalse()
        ->and($bp->supply_blocked_at)->not->toBeNull();

    // Desmarcar auto-pausa deve desbloquear o produto mesmo sem nenhum outro insumo pausando.
    $pivot->update(['pause_products_when_empty' => false]);
    (new PauseProductsBySupplyJob($w['branchA']->id, $w['company']->id))->handle(app(StockService::class));

    $bpAfter = DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['product']->id)
        ->first();
    expect((bool) $bpAfter->available)->toBeTrue()
        ->and($bpAfter->supply_blocked_at)->toBeNull();
});

test('unblockAllBySupplyForCompany desbloqueia produtos ao desligar o módulo', function () {
    $w = p0StockWorld(stockEnabled: true);

    DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['product']->id)
        ->update(['available' => false, 'supply_blocked_at' => now()]);

    app(StockService::class)->unblockAllBySupplyForCompany($w['company']->id);

    $bp = DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['product']->id)
        ->first();
    expect((bool) $bp->available)->toBeTrue()
        ->and($bp->supply_blocked_at)->toBeNull();
});

test('BranchMenuCopier não propaga bloqueio temporário por falta de insumo para nova filial', function () {
    $w = p0StockWorld(stockEnabled: true);

    DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['product']->id)
        ->update(['available' => false, 'supply_blocked_at' => now()]);

    app(BranchMenuCopier::class)->copy($w['branchA'], $w['branchB']);

    $copied = DB::table('branch_product')
        ->where('branch_id', $w['branchB']->id)
        ->where('product_id', $w['product']->id)
        ->first();

    expect((bool) $copied->available)->toBeTrue()
        ->and($copied->supply_blocked_at)->toBeNull();
});

test('estornar entrada de NF-e libera access_key e preserva original_access_key; excluir rascunho faz forceDelete', function () {
    $w = p0StockWorld(stockEnabled: true);
    $key = str_repeat('5', 44);

    $entry = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => now()->toDateString(),
        'status' => 'draft',
        'source' => 'xml',
        'access_key' => $key,
        'created_by' => $w['admin']->id,
    ]);

    StockEntryLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'stock_entry_id' => $entry->id,
        'stock_item_id' => $w['item']->id,
        'quantity' => 2,
        'purchase_unit_name' => 'pacote',
        'purchase_unit_factor' => 10,
        'unit_cost' => 15.00,
        'total_cost' => 30.00,
    ]);

    $service = app(StockEntryService::class);
    $service->post($entry, $w['admin']->id);
    $service->reverse($entry->fresh(), $w['admin']->id);

    $reversed = $entry->fresh();
    expect($reversed->status)->toBe('reversed')
        ->and($reversed->access_key)->toBeNull()
        ->and($reversed->original_access_key)->toBe($key);

    // Agora pode criar novo rascunho com a mesma access_key e excluir definitivamente.
    $draft2 = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => now()->toDateString(),
        'status' => 'draft',
        'source' => 'xml',
        'access_key' => $key,
        'created_by' => $w['admin']->id,
    ]);

    app()->instance('current.company', $w['company']);
    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('deleteDraft', $draft2->id);

    expect(StockEntry::withoutGlobalScopes()->withTrashed()->find($draft2->id))->toBeNull();
});

test('OrderSupplyCancelPolicy cobre prompt de produção para delivery, totem e comanda', function () {
    $w = p0StockWorld(stockEnabled: true);

    $make = function (array $attrs) use ($w): Order {
        $order = new Order($attrs);
        $order->setRelation('company', $w['company']);

        return $order;
    };

    $preparing = $make(['status' => 'preparing', 'order_type' => 'delivery']);
    $paid = $make(['status' => 'paid', 'order_type' => 'delivery']);
    $ready = $make(['status' => 'ready', 'order_type' => 'delivery']);
    $kioskReleased = $make(['status' => 'paid', 'order_type' => 'kiosk', 'kiosk_released_at' => now()]);
    $tabSent = $make(['status' => 'pending', 'order_type' => 'pdv', 'production_sent_at' => now()]);

    expect(OrderSupplyCancelPolicy::requiresProductionPrompt($preparing))->toBeTrue()
        ->and(OrderSupplyCancelPolicy::requiresProductionPrompt($paid))->toBeFalse()
        ->and(OrderSupplyCancelPolicy::requiresProductionPrompt($ready))->toBeFalse()
        ->and(OrderSupplyCancelPolicy::requiresProductionPrompt($kioskReleased))->toBeTrue()
        ->and(OrderSupplyCancelPolicy::requiresProductionPrompt($tabSent))->toBeTrue()
        ->and(OrderSupplyCancelPolicy::defaultKeepOnCancel($preparing, 'preparing'))->toBeTrue()
        ->and(OrderSupplyCancelPolicy::defaultKeepOnCancel($paid, 'paid'))->toBeFalse()
        ->and(OrderSupplyCancelPolicy::defaultKeepOnCancel($ready, 'ready'))->toBeTrue()
        ->and(OrderSupplyCancelPolicy::defaultKeepOnCancel($kioskReleased, 'paid'))->toBeTrue()
        ->and(OrderSupplyCancelPolicy::defaultKeepOnCancel($tabSent, 'pending'))->toBeTrue();
});

test('Settings rejeita item ou filial de outra empresa na regra de embalagem', function () {
    $w = p0StockWorld(stockEnabled: true);
    $otherCompany = Company::create([
        'name' => 'Outra Co',
        'slug' => 'outra-co-'.uniqid(),
        'order_prefix' => 'OTC',
        'active' => true,
        'plan' => 'pro',
    ]);
    $otherItem = StockItem::withoutGlobalScopes()->create([
        'company_id' => $otherCompany->id,
        'name' => 'Insumo Alheio',
        'kind' => 'packaging',
        'unit' => 'un',
        'purchase_unit_factor' => 1,
        'active' => true,
    ]);

    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Settings::class)
        ->set('rule_stock_item_id', $otherItem->id)
        ->set('rule_quantity', '1')
        ->set('rule_context', 'to_go')
        ->call('saveRule')
        ->assertNotFound();
});

test('Items permite arquivar e restaurar insumo sem erro de duplicidade', function () {
    $w = p0StockWorld(stockEnabled: true);
    app()->instance('current.company', $w['company']);

    // Cria um movimento para forçar soft delete ao arquivar.
    \App\Models\StockItemMovement::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $w['item']->id,
        'type' => \App\Models\StockItemMovement::TYPE_ADJUST,
        'quantity' => 5,
        'quantity_after' => 5,
    ]);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('archive', $w['item']->id);

    expect(StockItem::withoutGlobalScopes()->withTrashed()->find($w['item']->id)->trashed())->toBeTrue();

    // Tentar criar com mesmo nome dá erro de validação amigável (não 500).
    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openCreate')
        ->set('form_name', 'Pão Brioche')
        ->set('form_kind', 'ingredient')
        ->set('form_unit', 'un')
        ->set('form_purchase_unit_factor', '1')
        ->call('save')
        ->assertHasErrors(['form_name']);

    // Restaurar funciona
    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->set('showArchived', true)
        ->call('restore', $w['item']->id);

    expect($w['item']->fresh()->trashed())->toBeFalse();
});
