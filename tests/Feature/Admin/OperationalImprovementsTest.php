<?php

use App\Livewire\Admin\Finance\ChannelResults;
use App\Livewire\Admin\Products\BulkEdit;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Catalog\ProductBulkUpdateService;
use App\Services\Finance\ChannelProfitabilityService;
use App\Services\Fiscal\FiscalRejectionSummaryService;
use App\Services\Order\PrepTimeEstimator;
use App\Support\Chat\OrderTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('preparo usa o produto mesmo sem relações carregadas e atualiza a previsão na saída', function () {
    $this->travelTo(now()->startOfDay()->addHours(12));
    ['order' => $order, 'branch' => $branch, 'company' => $company] = whatsappOrderContext(['status' => 'paid'], false);
    $branch->update(['default_delivery_time_minutes' => 15]);
    $category = ProductCategory::create(['company_id' => $company->id, 'name' => 'Massas']);
    $product = Product::create(['company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Pizza', 'price' => 50, 'prep_time_minutes' => 40]);
    OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => 'Pizza', 'quantity' => 1, 'unit_price' => 50, 'subtotal' => 50]);

    $order->refresh()->update(['status' => 'preparing']);
    expect(OrderTracking::for($order)['eta'])->toBe('entre 12:50 e 13:05');
    $this->travel(31)->minutes();
    expect(PrepTimeEstimator::progress($order)['tone'])->toBe('warn');
    $order->update(['status' => 'ready']);
    $this->travel(15)->minutes();
    expect(PrepTimeEstimator::progress($order)['elapsed_minutes'])->toBe(31);
    $order->update(['status' => 'out_for_delivery']);
    expect(OrderTracking::for($order)['eta'])->toBe('entre 12:56 e 13:11');
    $this->travel(16)->minutes();
    expect(PrepTimeEstimator::progress($order)['delayed'])->toBeTrue();
    $order->update(['status' => 'delivered']);
    expect(OrderTracking::for($order)['eta'])->toBeNull();
});

test('retirada pronta não exibe previsão futura', function () {
    ['order' => $order] = whatsappOrderContext(['order_type' => 'pickup'], false);
    expect(OrderTracking::for($order)['eta'])->not->toBeNull();
    $order->update(['status' => 'ready']);
    expect(OrderTracking::for($order)['eta'])->toBeNull();
});

test('resultado por canal desconta taxa uma vez e respeita a filial', function () {
    ['order' => $order, 'company' => $company, 'branch' => $branch] = whatsappOrderContext(['fee' => 2.35, 'channel' => 'whatsapp'], false);
    $service = app(ChannelProfitabilityService::class);
    $report = $service->build($company, now(), now(), $branch->id);
    expect($report['rows'][0]['channel'])->toBe('whatsapp')
        ->and($report['totals']['contribution_margin_cents'])->toBe(4765)
        ->and($service->build($company, now(), now(), $branch->id + 1)['rows'])->toBe([]);
});

test('relatório por canal permite exportar CSV', function () {
    ['admin' => $admin] = pdvContext();
    Livewire::actingAs($admin)->test(ChannelResults::class)->call('exportCsv')->assertFileDownloaded();
});

test('edição em massa respeita empresa, filial e arredondamento', function () {
    $other = pdvContext();
    ['company' => $company, 'branch' => $branch, 'product' => $product, 'admin' => $admin] = pdvContext();
    $service = app(ProductBulkUpdateService::class);
    $changes = [$other['product']->id => ['price' => 1], $product->id => ['price' => 12]];
    expect($service->apply($company, $changes, $other['branch']->id)['updated'])->toBe(0)
        ->and($service->apply($company, $changes, $branch->id)['ids'])->toBe([$product->id])
        ->and((float) $other['product']->fresh()->price)->toBe(8.0);
    Livewire::actingAs($admin)->test(BulkEdit::class)->call('selectAllOnPage')
        ->set('priceAmount', '10,5')->call('applyBulkPrice')->call('save')->assertHasNoErrors();
    expect((float) $product->fresh()->price)->toBe(13.26);
});

test('painel agrupa rejeições de NCM somente da filial indicada', function () {
    ['company' => $company, 'branch' => $branch, 'order' => $order] = whatsappOrderContext([], false);
    $order->forceFill(['fiscal_error' => 'Rejeição 778: NCM inválido'])->save();
    $service = app(FiscalRejectionSummaryService::class);
    expect($service->summarize($company->id, $branch->id)[0]['key'])->toBe('invalid_ncm')
        ->and($service->summarize($company->id, $branch->id + 1))->toBe([]);
});

test('mediana de preparo ignora amostras antigas e separa empresas no cache', function () {
    ['order' => $order, 'branch' => $branch, 'company' => $company] = whatsappOrderContext(['status' => 'paid'], false);
    foreach ([10, 20, 30, 60, 90] as $minutes) {
        $ready = $minutes === 90 ? now()->subHours(3) : now();
        $copy = $order->replicate();
        $copy->ready_at = $ready;
        $copy->preparing_started_at = $ready->copy()->subMinutes($minutes);
        $copy->status = 'ready';
        $copy->save();
    }

    expect(PrepTimeEstimator::recentBranchMedianPrepMinutes($branch->id, $company->id))->toBe(25)
        ->and(PrepTimeEstimator::recentBranchMedianPrepMinutes($branch->id, $company->id + 1))->toBeNull();
});

test('formulários carregam prazos cadastrados e rejeitam valores fora dos limites', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch] = pdvContext();
    $product->update(['prep_time_minutes' => 37]);
    $branch->update(['default_prep_time_minutes' => 29, 'default_delivery_time_minutes' => 41]);

    Livewire::actingAs($admin)->test(\App\Livewire\Admin\Branches\Form::class, ['branch' => $branch])
        ->assertSet('default_prep_time_minutes', 29)->assertSet('default_delivery_time_minutes', 41)
        ->set('default_prep_time_minutes', 0)->set('default_delivery_time_minutes', 1441)
        ->call('save')->assertHasErrors(['default_prep_time_minutes', 'default_delivery_time_minutes']);

    Livewire::actingAs($admin)->test(\App\Livewire\Admin\Products\Form::class, ['product' => $product->fresh()])
        ->assertSet('prep_time_minutes', 37)
        ->set('prep_time_minutes', -1)->call('save')->assertHasErrors(['prep_time_minutes']);
});
