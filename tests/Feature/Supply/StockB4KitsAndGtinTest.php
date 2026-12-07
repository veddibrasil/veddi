<?php

use App\Contracts\GtinLookupInterface;
use App\Livewire\Admin\Stock\Entries;
use App\Livewire\Admin\Stock\Items;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\GtinLookup;
use App\Models\OrderSupplyRule;
use App\Models\StockItem;
use App\Models\User;
use App\Services\Company\UserPermissionService;
use App\Services\Supply\CompositeGtinLookup;
use App\Services\Supply\GtinQuantityParser;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function b4World(): array
{
    config(['stock.enabled' => true, 'stock.company_ids' => [], 'stock.gtin_lookup_enabled' => true, 'stock.cosmos_token' => '']);
    test()->seed(PermissionSeeder::class);

    $company = Company::create([
        'name' => 'B4 Co '.uniqid(),
        'slug' => 'b4-co-'.uniqid(),
        'order_prefix' => 'B4C',
        'active' => true,
        'plan' => 'pro',
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Matriz',
        'active' => true,
    ]);

    $admin = User::factory()->create();
    $admin->companies()->attach($company->id, ['role' => 'company_admin']);
    UserPermissionService::assignRolePermissions($admin, $company, 'company_admin');

    return compact('company', 'branch', 'admin');
}

test('Starter Kit importa itens e regras de embalagem de forma idempotente', function () {
    $w = b4World();
    app()->instance('current.company', $w['company']);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openStarterKits', 'delivery_packaging')
        ->call('installSelectedKit')
        ->assertDispatched('modal-close', name: 'starter-kits');

    $firstCount = StockItem::withoutGlobalScopes()->where('company_id', $w['company']->id)->count();
    $firstRules = OrderSupplyRule::withoutGlobalScopes()->where('company_id', $w['company']->id)->count();
    $locationsSet = BranchStockItem::withoutGlobalScopes()
        ->where('company_id', $w['company']->id)
        ->where('location', 'Embalagens')
        ->count();

    expect($firstCount)->toBe(10)
        ->and($firstRules)->toBe(2)
        ->and($locationsSet)->toBe(10);

    // Rodar de novo não duplica nenhum item nem nenhuma regra
    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openStarterKits', 'delivery_packaging')
        ->call('installSelectedKit');

    expect(StockItem::withoutGlobalScopes()->where('company_id', $w['company']->id)->count())->toBe(10)
        ->and(OrderSupplyRule::withoutGlobalScopes()->where('company_id', $w['company']->id)->count())->toBe(2);
});

test('GtinQuantityParser converte pesos e volumes brasileiros para unidade base', function () {
    expect(GtinQuantityParser::parse('500 g'))->toBe(['unit' => 'g', 'quantity_value' => 500.0, 'purchase_unit_name' => 'pacote 500g'])
        ->and(GtinQuantityParser::parse('1 kg'))->toBe(['unit' => 'g', 'quantity_value' => 1000.0, 'purchase_unit_name' => 'kg'])
        ->and(GtinQuantityParser::parse('350 ml'))->toBe(['unit' => 'ml', 'quantity_value' => 350.0, 'purchase_unit_name' => 'emb. 350ml'])
        ->and(GtinQuantityParser::parse('1,5 L'))->toBe(['unit' => 'ml', 'quantity_value' => 1500.0, 'purchase_unit_name' => 'garrafa 1,5L'])
        ->and(GtinQuantityParser::parse('12 un'))->toBe(['unit' => 'un', 'quantity_value' => 12.0, 'purchase_unit_name' => 'pacote 12']);
});

test('CompositeGtinLookup consulta Open Food Facts, grava cache 30 dias e degrada graciosamente em erro', function () {
    $w = b4World();

    Http::fake([
        'https://br.openfoodfacts.org/api/v2/product/7891000100103.json*' => Http::response([
            'status' => 1,
            'product' => [
                'product_name_pt' => 'Leite Condensado',
                'brands' => 'Moça',
                'quantity' => '395 g',
            ],
        ], 200),
        'https://br.openfoodfacts.org/api/v2/product/7890000000404.json*' => Http::response(['status' => 0], 404),
    ]);

    $service = app(CompositeGtinLookup::class);

    // 1a chamada bate no Open Food Facts e grava cache local
    $first = $service->find('7891000100103', $w['company']->id);
    expect($first)->not->toBeNull()
        ->and($first['name'])->toBe('Leite Condensado Moça')
        ->and($first['unit'])->toBe('g')
        ->and($first['quantity_value'])->toBe(395.0)
        ->and(GtinLookup::where('gtin', '7891000100103')->exists())->toBeTrue();

    // 2a chamada vem do cache (sem nova requisição HTTP)
    $second = $service->find('7891000100103', $w['company']->id);
    expect($second['name'])->toBe('Leite Condensado Moça');
    Http::assertSentCount(1);

    // 404 retorna null sem exceção
    expect($service->find('7890000000404', $w['company']->id))->toBeNull();

    // Feature flag desligada retorna null imediatamente
    config(['stock.gtin_lookup_enabled' => false]);
    expect($service->find('7891000100103', $w['company']->id))->toBeNull();
});

test('Items e Entries usam GtinLookupInterface para sugerir cadastro pelo codigo de barras', function () {
    $w = b4World();
    app()->instance('current.company', $w['company']);

    $mock = Mockery::mock(GtinLookupInterface::class);
    $mock->shouldReceive('find')
        ->twice()
        ->with('7894900011517', $w['company']->id)
        ->andReturn([
            'gtin' => '7894900011517',
            'name' => 'Refrigerante Cola 350ml',
            'brand' => 'Cola',
            'unit' => 'ml',
            'quantity_value' => 350.0,
            'purchase_unit_name' => 'emb. 350ml',
            'source' => 'openfoodfacts',
        ]);
    app()->instance(GtinLookupInterface::class, $mock);

    Livewire::actingAs($w['admin'])
        ->test(Items::class)
        ->call('openCreateWithBarcode', '7894900011517')
        ->assertSet('form_name', 'Refrigerante Cola 350ml')
        ->assertSet('form_unit', 'ml')
        ->assertSet('form_purchase_unit_factor', '350')
        ->assertSet('form_purchase_unit_name', 'emb. 350ml');

    Livewire::actingAs($w['admin'])
        ->test(Entries::class)
        ->call('openCreate')
        ->call('handleBarcodeScan', '7894900011517')
        ->assertSet('showBarcodeLinkModal', true)
        ->assertSet('quickItemName', 'Refrigerante Cola 350ml')
        ->assertSet('quickItemUnit', 'ml');
});
