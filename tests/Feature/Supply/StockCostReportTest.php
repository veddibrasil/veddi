<?php

use App\Livewire\Admin\Stock\CostReports;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderSupplyLine;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\StockCount;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Supply\StockCostReport;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function costReportWorld(string $slug = 'relatorio'): array
{
    $company = Company::create([
        'name' => $slug, 'slug' => $slug, 'order_prefix' => 'CMV',
        'active' => true, 'stock_module_enabled' => true,
    ]);
    $branch = Branch::create(['company_id' => $company->id, 'name' => "Filial {$slug}", 'active' => true]);
    $category = ProductCategory::create(['company_id' => $company->id, 'name' => 'Balcão']);
    $product = Product::create([
        'company_id' => $company->id, 'product_category_id' => $category->id,
        'name' => 'Preço atual do cardápio', 'price' => 200,
    ]);
    $customer = Customer::create(['company_id' => $company->id, 'name' => 'Cliente', 'phone' => '41999990000']);
    $item = StockItem::create(['company_id' => $company->id, 'name' => "Insumo {$slug}", 'kind' => 'ingredient', 'unit' => 'un']);

    return compact('company', 'branch', 'product', 'customer', 'item');
}

function costReportSale(array $world, string $date, array $attributes = []): Order
{
    $order = Order::forceCreate(array_replace([
        'company_id' => $world['company']->id, 'branch_id' => $world['branch']->id, 'customer_id' => $world['customer']->id,
        'subtotal' => 30, 'delivery_fee' => 0, 'discount' => 5, 'total' => 25, 'fee' => 1, 'net_value' => 24,
        'status' => 'delivered', 'payment_method' => 'pix', 'order_type' => 'pdv', 'created_at' => $date,
    ], $attributes));
    $order->items()->create([
        'product_id' => $world['product']->id, 'product_name' => 'Nome vendido',
        'quantity' => 2, 'unit_price' => 15, 'subtotal' => 30,
    ]);

    return $order;
}

function costReportMovement(array $world, string $date, string $type, float $quantity, array $attributes = []): StockItemMovement
{
    return StockItemMovement::forceCreate(array_replace([
        'company_id' => $world['company']->id, 'branch_id' => $world['branch']->id, 'stock_item_id' => $world['item']->id,
        'type' => $type, 'quantity' => $quantity, 'unit_cost' => 2, 'created_at' => $date,
    ], $attributes));
}

function costReportFor(array $world): array
{
    return app(StockCostReport::class)->build(
        $world['company']->id, $world['branch']->id,
        CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-01-01'),
    );
}

it('calcula consumo líquido, perdas por motivo original e consumo mantido em cancelamento', function () {
    $world = costReportWorld();
    $others = costReportWorld('outra');
    $cancelled = costReportSale($world, '2026-12-04', ['status' => 'cancelled', 'supply_kept_on_cancel' => true]);
    $valid = costReportSale($world, '2026-12-04');

    costReportMovement($world, '2026-12-04', StockItemMovement::TYPE_SALE, -7, ['order_id' => $valid->id]);
    costReportMovement($world, '2026-12-04', StockItemMovement::TYPE_SALE_RESTORE, 2, ['order_id' => $valid->id]);
    costReportMovement($world, '2026-12-04', StockItemMovement::TYPE_SALE, -3, ['order_id' => $cancelled->id]);
    costReportMovement($world, '2026-12-04', StockItemMovement::TYPE_LOSS, -4, ['reason' => 'Vencimento']);
    $loss = costReportMovement($world, '2026-11-30', StockItemMovement::TYPE_LOSS, -1, ['reason' => 'Vencimento']);
    costReportMovement($world, '2026-12-06', StockItemMovement::TYPE_LOSS_REVERSAL, 1, ['reason' => "Estorno da perda #{$loss->id}"]);
    costReportMovement($world, '2026-12-06', StockItemMovement::TYPE_LOSS, -1, ['reason' => 'Avaria', 'unit_cost' => 0]);
    costReportMovement($world, '2027-01-01', StockItemMovement::TYPE_SALE, -100);
    costReportMovement($others, '2026-12-04', StockItemMovement::TYPE_SALE, -100);

    $report = costReportFor($world);
    $losses = $report['losses']->keyBy('reason');
    expect($report['consumption'])->toHaveCount(1)
        ->and($report['consumption']->first())->toMatchArray(['quantity' => 5.0, 'cost' => 10.0])
        ->and($losses['Vencimento'])->toMatchArray(['quantity' => 3.0, 'cost' => 6.0])
        ->and($losses['Cancelamento com consumo mantido'])->toMatchArray(['quantity' => 3.0, 'cost' => 6.0])
        ->and($losses['Avaria']['cost'])->toBeNull();
});

it('calcula margem bruta com fotografia de insumo e estima o CMV de revenda pelo custo de entrada', function () {
    $world = costReportWorld();
    $sale = costReportSale($world, '2026-12-06');
    OrderSupplyLine::create([
        'company_id' => $world['company']->id, 'order_id' => $sale->id,
        'order_item_id' => $sale->items()->first()->id, 'stock_item_id' => $world['item']->id,
        'quantity_per_unit' => 1.5, 'units' => 2,
    ]);
    costReportMovement($world, '2026-12-06', StockItemMovement::TYPE_SALE, -3, ['order_id' => $sale->id]);
    costReportSale($world, '2026-12-06', ['status' => 'cancelled']);
    costReportSale($world, '2026-12-06', ['status' => 'refunded']);

    $product = $world['product']->replicate()->fill(['name' => 'Refrigerante']);
    $product->save();
    $resale = costReportSale(array_replace($world, ['product' => $product]), '2026-12-06');
    StockMovement::create([
        'company_id' => $world['company']->id, 'branch_id' => $world['branch']->id,
        'product_id' => $product->id, 'order_id' => $resale->id, 'quantity' => -2,
        'quantity_before' => 8, 'quantity_after' => 6, 'type' => StockMovement::TYPE_ORDER_DEDUCTION,
    ]);
    foreach ([
        ['2026-12-02', 'posted', 13],
        ['2026-12-03', 'reversed', 40],
        ['2026-12-04', 'draft', 40],
        ['2026-12-10', 'posted', 40],
    ] as [$date, $status, $cost]) {
        $entry = StockEntry::forceCreate([
            'company_id' => $world['company']->id, 'branch_id' => $world['branch']->id,
            'status' => $status, 'entry_date' => $date, 'updated_at' => $date,
        ]);
        $entry->lines()->create([
            'company_id' => $world['company']->id, 'product_id' => $product->id,
            'quantity' => 1, 'purchase_unit_factor' => 4, 'unit_cost' => $cost,
        ]);
    }

    $missing = $world['product']->replicate()->fill(['name' => 'Sem ficha']);
    $missing->save();
    costReportSale(array_replace($world, ['product' => $missing]), '2026-12-06');

    $report = costReportFor($world);
    expect($report['margins'][$world['product']->id])->toMatchArray([
        'name' => 'Nome vendido', 'quantity' => 2, 'revenue' => 30.0, 'cost' => 6.0, 'margin' => 24.0, 'margin_percent' => 80.0,
    ])->and($report['margins'][$product->id])->toMatchArray(['cost' => 6.5, 'margin' => 23.5])
        ->and($report['margins'][$missing->id]['margin'])->toBeNull()
        ->and($report['resaleCost'])->toBe(6.5);

    // Engenharia de cardápio lê só a margem: mesmo resultado do relatório completo.
    $marginsOnly = app(StockCostReport::class)->productMargins(
        $world['company']->id, $world['branch']->id,
        CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-01-01'),
    );
    expect($marginsOnly->all())->toEqual($report['margins']->all());
});

it('compara CMV de insumos só entre duas contagens fechadas válidas na mesma filial', function () {
    $world = costReportWorld();
    $otherBranch = Branch::create(['company_id' => $world['company']->id, 'name' => 'Outra filial', 'active' => true]);
    $count = function (Branch $branch, string $date, string $status, int $quantity) use ($world) {
        $stockCount = StockCount::create([
            'company_id' => $world['company']->id,
            'branch_id' => $branch->id,
            'status' => $status,
            'closed_at' => $date,
        ]);
        costReportMovement(array_replace($world, ['branch' => $branch]), $date, StockItemMovement::TYPE_COUNT, 0, [
            'stock_count_id' => $stockCount->id, 'quantity_after' => $quantity,
        ]);
    };

    $count($world['branch'], '2026-11-29', 'closed', 1);
    $count($world['branch'], '2026-12-02', 'closed', 10);
    $count($world['branch'], '2026-12-03', 'open', 100);
    $count($otherBranch, '2026-12-03', 'closed', 100);
    expect(costReportFor($world)['comparison'])->toBeEmpty();

    $sold = costReportSale($world, '2026-12-05');
    $cancelled = costReportSale($world, '2026-12-05', ['status' => 'refunded', 'supply_kept_on_cancel' => true]);
    costReportMovement($world, '2026-12-05', StockItemMovement::TYPE_PURCHASE, 5);
    costReportMovement($world, '2026-12-05', StockItemMovement::TYPE_PURCHASE_REVERSAL, -1);
    costReportMovement($world, '2026-12-06', StockItemMovement::TYPE_SALE, -4, ['order_id' => $sold->id]);
    costReportMovement($world, '2026-12-06', StockItemMovement::TYPE_SALE_RESTORE, 1, ['order_id' => $sold->id]);
    costReportMovement($world, '2026-12-06', StockItemMovement::TYPE_SALE, -1, ['order_id' => $cancelled->id]);
    $count($world['branch'], '2026-12-09', 'closed', 9);
    costReportMovement($world, '2026-12-10', StockItemMovement::TYPE_SALE, -100, ['order_id' => $sold->id]);

    expect(costReportFor($world)['comparison']->first())->toMatchArray(['real' => 10.0, 'theoretical' => 6.0]);
});

it('protege a rota e o filtro pelo módulo, pela permissão de custo e pela filial do usuário', function () {
    config(['stock.enabled' => true]);
    $this->seed(PermissionSeeder::class);
    $world = costReportWorld();
    $other = costReportWorld('outra-empresa');
    $otherBranch = Branch::create(['company_id' => $world['company']->id, 'name' => 'Outra filial', 'active' => true]);
    $company = $world['company'];
    $branch = $world['branch'];
    $manager = User::factory()->create();
    $manager->companies()->attach($company, ['role' => 'branch_manager', 'branch_id' => $branch->id]);

    costReportMovement($world, today()->toDateString(), StockItemMovement::TYPE_LOSS, -10, ['reason' => 'Perda visível']);
    costReportMovement($other, today()->toDateString(), StockItemMovement::TYPE_LOSS, -10, ['reason' => 'Perda de outra empresa']);
    costReportMovement(array_replace($world, ['branch' => $otherBranch]), today()->toDateString(), StockItemMovement::TYPE_LOSS, -10, ['reason' => 'Perda de outra filial']);

    $route = route('admin.stock.cost-reports');
    $this->actingAs($manager)->get($route)->assertOk()->assertSee('Perda visível')
        ->assertSee('10 un')->assertSee('São necessárias duas contagens fechadas')
        ->assertDontSee('Perda de outra empresa')->assertDontSee('Perda de outra filial');

    app()->instance('current.company', $company);
    Livewire::test(CostReports::class)
        ->assertSet('branchFilter', (string) $branch->id)
        ->set('branchFilter', (string) $otherBranch->id)
        ->call('applyFilters')->assertHasErrors('branchFilter')
        ->assertDontSee('Perda de outra filial')
        ->set('branchFilter', (string) $other['branch']->id)
        ->call('applyFilters')->assertHasErrors('branchFilter')
        ->assertDontSee('Perda de outra empresa');

    $role = Role::create(['name' => 'Consulta', 'slug' => 'consulta-estoque', 'company_id' => $company->id]);
    $role->permissions()->attach(\App\Models\Permission::where('name', 'supplies.view')->value('id'));
    $viewer = User::factory()->create();
    $viewer->companies()->attach($company, ['role' => $role->slug]);
    $this->actingAs($viewer)->get($route)->assertForbidden();

    config(['stock.enabled' => false]);
    $this->actingAs($manager)->get($route)->assertForbidden();
});
