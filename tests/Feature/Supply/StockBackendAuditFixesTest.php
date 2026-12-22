<?php

use App\Jobs\PauseProductsBySupplyJob;
use App\Livewire\Public\PurchaseQuoteForm;
use App\Models\Branch;
use App\Models\BranchModule;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\CompanyNotification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\RecipeLine;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemLot;
use App\Models\StockItemMovement;
use App\Models\StockItemSupplier;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Company\BranchModuleService;
use App\Services\Order\StockService;
use App\Services\Supply\BarcodeResolver;
use App\Services\Supply\FocusReceivedNfeService;
use App\Services\Supply\NfeXmlParser;
use App\Services\Supply\PurchaseQuoteService;
use App\Services\Supply\StockCostReport;
use App\Services\Supply\StockEntryService;
use App\Services\Supply\StockLotService;
use App\Services\Supply\StockTransferService;
use App\Services\Supply\SupplyStockService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function auditFixWorld(string $suffix = 'a'): array
{
    config([
        'stock.enabled' => true,
        'stock.company_ids' => [],
        'stock.fefo_enabled' => true,
        'stock.quotes_enabled' => true,
        'fiscal.environment' => 'homologacao',
        'fiscal.focus_nfe.token' => 'integrator-token',
    ]);

    $company = Company::create([
        'name' => "Audit Fix Co {$suffix} ".uniqid(),
        'slug' => "audit-fix-{$suffix}-".uniqid(),
        'order_prefix' => 'AFX',
        'active' => true,
        'status' => 'ACTIVE',
        'plan' => 'pro',
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);
    app()->instance('current.company', $company);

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

    foreach ([$branchA, $branchB] as $branch) {
        BranchModule::withoutGlobalScopes()->firstOrCreate(
            ['branch_id' => $branch->id, 'module' => 'stock'],
            ['company_id' => $company->id, 'complimentary' => false, 'enabled_at' => now()]
        );
    }

    $user = User::factory()->create();
    $user->companies()->attach($company->id, ['role' => 'company_admin']);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Geral',
        'active' => true,
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'Produto Teste',
        'price' => 20.00,
        'active' => true,
    ]);

    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Cliente Teste',
        'phone' => '11999990001',
    ]);

    return compact('company', 'branchA', 'branchB', 'user', 'category', 'product', 'customer');
}

// ─── 1. StockEntryService ─────────────────────────────────────────────────────

test('StockEntryService: post nao dilui custo medio quando avg_cost anterior e null e saldo > 0', function () {
    $w = auditFixWorld();

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Farinha',
        'kind' => 'ingredient',
        'unit' => 'kg',
        'active' => true,
    ]);

    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item->id,
        'quantity' => 10.0,
        'avg_cost' => null,
    ]);

    $entry = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => today(),
        'status' => 'draft',
        'source' => 'manual',
        'total' => 50.0,
    ]);
    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $item->id,
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1.0,
        'quantity' => 10.0,
        'unit_cost' => 5.00,
    ]);

    app(StockEntryService::class)->post($entry);

    $pivot = BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branchA']->id)
        ->where('stock_item_id', $item->id)
        ->first();

    expect((float) $pivot->quantity)->toBe(20.0)
        ->and((float) $pivot->avg_cost)->toBe(5.0);
});

test('StockEntryService: importFromXml casa fornecedor por CNPJ normalizado sem duplicar, rejeita 0 itens e ignora supplier_code vazio', function () {
    $w = auditFixWorld();

    $existing = Supplier::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Distribuidora Manual',
        'document' => '12.345.678/0001-95',
    ]);

    $service = app(StockEntryService::class);

    // 0 itens -> rejeita
    expect(fn () => $service->importFromXml($w['branchA'], [
        'access_key' => str_repeat('1', 44),
        'number' => '10',
        'issued_at' => today()->toDateString(),
        'total' => 0.0,
        'supplier' => ['document' => '12345678000195', 'name' => 'Outro Nome XML'],
        'items' => [],
    ]))->toThrow(RuntimeException::class);

    // CNPJ sem pontuacao encontra fornecedor cadastrado com pontuacao; supplier_code vazio nao cria StockItemSupplier
    $entry = $service->importFromXml($w['branchA'], [
        'access_key' => str_repeat('2', 44),
        'number' => '11',
        'issued_at' => today()->toDateString(),
        'total' => 100.0,
        'supplier' => ['document' => '12345678000195', 'name' => 'Nome Diferente No XML'],
        'items' => [[
            'supplier_code' => '',
            'supplier_name' => 'Produto Sem Codigo',
            'ean' => null,
            'unit' => 'UN',
            'quantity' => 5.0,
            'unit_cost' => 20.0,
        ]],
    ]);

    expect($entry->supplier_id)->toBe($existing->id)
        ->and(Supplier::withoutGlobalScopes()->where('company_id', $w['company']->id)->count())->toBe(1)
        ->and(StockItemSupplier::withoutGlobalScopes()->where('company_id', $w['company']->id)->count())->toBe(0);
});

test('StockEntryService: post rejeita linha sem vinculo, quantidade <= 0 e fator <= 0', function () {
    $w = auditFixWorld();
    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Sal',
        'kind' => 'ingredient',
        'unit' => 'g',
        'active' => true,
    ]);

    $service = app(StockEntryService::class);

    // 1. Sem vínculo
    $unlinked = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => today(),
        'status' => 'draft',
    ]);
    $unlinked->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => null,
        'product_id' => null,
        'purchase_unit_factor' => 1,
        'quantity' => 5,
        'unit_cost' => 10,
    ]);
    expect(fn () => $service->post($unlinked))->toThrow(DomainException::class);
    expect($unlinked->fresh()->status)->toBe('draft');

    // 2. Quantidade <= 0
    $zeroQty = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => today(),
        'status' => 'draft',
    ]);
    $zeroQty->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $item->id,
        'purchase_unit_factor' => 1,
        'quantity' => 0,
        'unit_cost' => 10,
    ]);
    expect(fn () => $service->post($zeroQty))->toThrow(DomainException::class);

    // 3. Fator <= 0
    $zeroFactor = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => today(),
        'status' => 'draft',
    ]);
    $zeroFactor->lines()->create([
        'company_id' => $w['company']->id,
        'stock_item_id' => $item->id,
        'purchase_unit_factor' => 0,
        'quantity' => 5,
        'unit_cost' => 10,
    ]);
    expect(fn () => $service->post($zeroFactor))->toThrow(DomainException::class);
});

test('StockEntryService: correct preserva supplier_code, supplier_name e supplier_ean; post/reverse de produto grava user_id', function () {
    $w = auditFixWorld();
    $this->actingAs($w['user']);

    DB::table('branch_product')->insert([
        'branch_id' => $w['branchA']->id,
        'product_id' => $w['product']->id,
        'available' => true,
        'track_stock' => true,
        'quantity' => 10,
        'min_quantity' => 1,
    ]);

    $entry = StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'entry_date' => today(),
        'status' => 'draft',
        'total' => 50,
    ]);
    $entry->lines()->create([
        'company_id' => $w['company']->id,
        'product_id' => $w['product']->id,
        'supplier_code' => 'SUP-123',
        'supplier_name' => 'Produto NF',
        'supplier_ean' => '7891234567895',
        'purchase_unit_name' => 'un',
        'purchase_unit_factor' => 1,
        'quantity' => 5,
        'unit_cost' => 10,
    ]);

    $service = app(StockEntryService::class);
    $service->post($entry);

    $postMove = StockMovement::withoutGlobalScopes()
        ->where('product_id', $w['product']->id)
        ->where('type', StockMovement::TYPE_MANUAL_ADD)
        ->first();
    expect($postMove)->not->toBeNull()
        ->and($postMove->user_id)->toBe($w['user']->id);

    $corrected = $service->correct($entry->fresh());

    $revMove = StockMovement::withoutGlobalScopes()
        ->where('product_id', $w['product']->id)
        ->where('type', StockMovement::TYPE_MANUAL_REMOVE)
        ->first();
    expect($revMove)->not->toBeNull()
        ->and($revMove->user_id)->toBe($w['user']->id);

    $clonedLine = $corrected->lines()->first();
    expect($clonedLine->supplier_code)->toBe('SUP-123')
        ->and($clonedLine->supplier_name)->toBe('Produto NF')
        ->and($clonedLine->supplier_ean)->toBe('7891234567895');
});

// ─── 2. NfeXmlParser ──────────────────────────────────────────────────────────

test('NfeXmlParser faz fallback corretamente quando XML nao tem namespace', function () {
    $w = auditFixWorld();

    $xmlNoNs = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc>
  <NFe>
    <infNFe Id="NFe43261212345678000195650010000000991234567890">
      <ide>
        <nNF>99</nNF>
        <dhEmi>2026-12-20T12:00:00-03:00</dhEmi>
      </ide>
      <emit>
        <CNPJ>12345678000195</CNPJ>
        <xNome>Sem Namespace Ltda</xNome>
      </emit>
      <dest>
        <CNPJ>11222333000181</CNPJ>
      </dest>
      <det nItem="1">
        <prod>
          <cProd>ITEM-01</cProd>
          <xProd>Arroz 5kg</xProd>
          <uCom>PC</uCom>
          <qCom>4.000</qCom>
          <vProd>100.00</vProd>
        </prod>
      </det>
      <total>
        <ICMSTot><vNF>100.00</vNF></ICMSTot>
      </total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    $parsed = app(NfeXmlParser::class)->parse($xmlNoNs, $w['branchA']);

    expect($parsed['number'])->toBe('99')
        ->and($parsed['supplier']['document'])->toBe('12345678000195')
        ->and($parsed['items'])->toHaveCount(1)
        ->and($parsed['items'][0]['supplier_code'])->toBe('ITEM-01')
        ->and($parsed['items'][0]['quantity'])->toBe(4.0)
        ->and($parsed['items'][0]['unit_cost'])->toBe(25.0);
});

// ─── 3. StockLotService ───────────────────────────────────────────────────────

test('StockLotService: restoreFefo limita restauracoes parciais repetidas e mantem lote vencendo hoje como open', function () {
    $w = auditFixWorld();

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Iogurte',
        'kind' => 'ingredient',
        'unit' => 'un',
        'track_expiration' => true,
        'active' => true,
    ]);

    $lotToday = StockItemLot::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item->id,
        'lot_code' => 'L-HOJE',
        'expires_at' => today()->toDateString(),
        'initial_quantity' => 3,
        'remaining_quantity' => 3,
        'unit_cost' => 5.0,
        'status' => StockItemLot::STATUS_OPEN,
    ]);

    $lotLater = StockItemLot::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item->id,
        'lot_code' => 'L-FUTURO',
        'expires_at' => today()->addDays(10)->toDateString(),
        'initial_quantity' => 5,
        'remaining_quantity' => 5,
        'unit_cost' => 6.0,
        'status' => StockItemLot::STATUS_OPEN,
    ]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'status' => 'paid',
        'order_type' => 'delivery',
        'subtotal' => 40,
        'total' => 40,
    ]);

    $lotService = app(StockLotService::class);
    // Consome 4: 3 de L-HOJE (zera) + 1 de L-FUTURO (fica 4).
    $lotService->consumeFefo($w['company']->id, $w['branchA']->id, $item->id, 4, $order->id, 5.0);

    expect((float) $lotToday->fresh()->remaining_quantity)->toBe(0.0)
        ->and((float) $lotLater->fresh()->remaining_quantity)->toBe(4.0);

    // Duas restauracoes parciais de 2 unidades cada (total 4):
    $lotService->restoreFefo($w['company']->id, $w['branchA']->id, $item->id, 2, $order->id, 5.0);
    $lotService->restoreFefo($w['company']->id, $w['branchA']->id, $item->id, 2, $order->id, 5.0);

    // Uma 3a tentativa excedente nao pode inflar nenhum lote acima da quantidade inicial.
    $lotService->restoreFefo($w['company']->id, $w['branchA']->id, $item->id, 2, $order->id, 5.0);

    expect((float) $lotLater->fresh()->remaining_quantity)->toBe(5.0)
        ->and((float) $lotToday->fresh()->remaining_quantity)->toBe(3.0)
        ->and($lotToday->fresh()->status)->toBe(StockItemLot::STATUS_OPEN);
});

test('StockLotService: discardLot cria pivot ausente e despacha PauseProductsBySupplyJob', function () {
    Queue::fake();
    $w = auditFixWorld();

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Creme de Leite',
        'kind' => 'ingredient',
        'unit' => 'un',
        'track_expiration' => true,
        'active' => true,
    ]);

    $lot = StockItemLot::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item->id,
        'lot_code' => 'L-DESC',
        'expires_at' => today()->subDay()->toDateString(),
        'initial_quantity' => 4,
        'remaining_quantity' => 4,
        'unit_cost' => 3.5,
        'status' => StockItemLot::STATUS_EXPIRED,
    ]);

    app(StockLotService::class)->discardLot($lot, $w['user']->id, 'Vencido');

    $pivot = BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branchA']->id)
        ->where('stock_item_id', $item->id)
        ->first();

    expect($pivot)->not->toBeNull()
        ->and((float) $pivot->quantity)->toBe(-4.0)
        ->and($lot->fresh()->status)->toBe(StockItemLot::STATUS_DISCARDED);

    Queue::assertPushed(
        PauseProductsBySupplyJob::class,
        fn (PauseProductsBySupplyJob $job) => $job->branchId === $w['branchA']->id && $job->companyId === $w['company']->id
    );
});

test('StockLotService: checkExpiringLots notifica apenas empresas/filiais com estoque ativo', function () {
    $enabled = auditFixWorld('on');
    $disabledCompany = auditFixWorld('off');
    $disabledCompany['company']->update(['stock_module_enabled' => false]);

    // Remove modulo stock da branchB da empresa habilitada.
    BranchModule::withoutGlobalScopes()
        ->where('branch_id', $enabled['branchB']->id)
        ->where('module', 'stock')
        ->delete();

    $itemOn = StockItem::withoutGlobalScopes()->create([
        'company_id' => $enabled['company']->id,
        'name' => 'Leite On',
        'kind' => 'ingredient',
        'unit' => 'un',
        'track_expiration' => true,
        'expiration_alert_days' => 7,
        'active' => true,
    ]);

    // Lote na branchA (tem stock) e lote na branchB (sem stock)
    StockItemLot::withoutGlobalScopes()->create([
        'company_id' => $enabled['company']->id,
        'branch_id' => $enabled['branchA']->id,
        'stock_item_id' => $itemOn->id,
        'lot_code' => 'L-A',
        'expires_at' => today()->addDays(2)->toDateString(),
        'initial_quantity' => 2,
        'remaining_quantity' => 2,
        'unit_cost' => 4,
        'status' => StockItemLot::STATUS_OPEN,
    ]);
    StockItemLot::withoutGlobalScopes()->create([
        'company_id' => $enabled['company']->id,
        'branch_id' => $enabled['branchB']->id,
        'stock_item_id' => $itemOn->id,
        'lot_code' => 'L-B',
        'expires_at' => today()->addDays(2)->toDateString(),
        'initial_quantity' => 2,
        'remaining_quantity' => 2,
        'unit_cost' => 4,
        'status' => StockItemLot::STATUS_OPEN,
    ]);

    $itemOff = StockItem::withoutGlobalScopes()->create([
        'company_id' => $disabledCompany['company']->id,
        'name' => 'Leite Off',
        'kind' => 'ingredient',
        'unit' => 'un',
        'track_expiration' => true,
        'expiration_alert_days' => 7,
        'active' => true,
    ]);
    StockItemLot::withoutGlobalScopes()->create([
        'company_id' => $disabledCompany['company']->id,
        'branch_id' => $disabledCompany['branchA']->id,
        'stock_item_id' => $itemOff->id,
        'lot_code' => 'L-OFF',
        'expires_at' => today()->addDays(2)->toDateString(),
        'initial_quantity' => 2,
        'remaining_quantity' => 2,
        'unit_cost' => 4,
        'status' => StockItemLot::STATUS_OPEN,
    ]);

    $stats = app(StockLotService::class)->checkExpiringLots();

    expect($stats['alerted_companies'])->toBe(1);

    $notifOn = CompanyNotification::where('company_id', $enabled['company']->id)
        ->where('type', 'stock_lots_expiring')
        ->first();
    expect($notifOn)->not->toBeNull()
        ->and($notifOn->title)->toContain('1 lote(s)');

    expect(CompanyNotification::where('company_id', $disabledCompany['company']->id)->exists())->toBeFalse();
});

// ─── 4. StockTransferService + FEFO lots ──────────────────────────────────────

test('StockTransferService ordena linhas e sincroniza lotes FEFO entre filiais', function () {
    $w = auditFixWorld();

    $item1 = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Item 1',
        'kind' => 'ingredient',
        'unit' => 'un',
        'track_expiration' => true,
        'active' => true,
    ]);
    $item2 = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Item 2',
        'kind' => 'ingredient',
        'unit' => 'un',
        'track_expiration' => false,
        'active' => true,
    ]);

    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item1->id,
        'quantity' => 10,
        'avg_cost' => 5.0,
    ]);
    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item2->id,
        'quantity' => 10,
        'avg_cost' => 2.0,
    ]);

    $lotEarly = StockItemLot::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item1->id,
        'lot_code' => 'L-CEDO',
        'expires_at' => today()->addDays(5)->toDateString(),
        'initial_quantity' => 3,
        'remaining_quantity' => 3,
        'unit_cost' => 4.5,
        'status' => StockItemLot::STATUS_OPEN,
    ]);
    $lotLate = StockItemLot::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item1->id,
        'lot_code' => 'L-TARDE',
        'expires_at' => today()->addDays(20)->toDateString(),
        'initial_quantity' => 7,
        'remaining_quantity' => 7,
        'unit_cost' => 5.2,
        'status' => StockItemLot::STATUS_OPEN,
    ]);

    // Passa em ordem decrescente de stock_item_id para exercitar a ordenacao deterministica.
    app(StockTransferService::class)->transfer(
        $w['company']->id,
        $w['branchA']->id,
        $w['branchB']->id,
        [
            ['stock_item_id' => $item2->id, 'quantity' => 2],
            ['stock_item_id' => $item1->id, 'quantity' => 5],
        ],
        $w['user']->id,
    );

    // Origem: L-CEDO zerado (depleted), L-TARDE com 5 restantes.
    expect((float) $lotEarly->fresh()->remaining_quantity)->toBe(0.0)
        ->and($lotEarly->fresh()->status)->toBe(StockItemLot::STATUS_DEPLETED)
        ->and((float) $lotLate->fresh()->remaining_quantity)->toBe(5.0);

    // Destino: 2 lotes criados preservando lot_code, expires_at e unit_cost.
    $destLots = StockItemLot::withoutGlobalScopes()
        ->where('branch_id', $w['branchB']->id)
        ->where('stock_item_id', $item1->id)
        ->orderBy('expires_at')
        ->get();

    expect($destLots)->toHaveCount(2)
        ->and($destLots[0]->lot_code)->toBe('L-CEDO')
        ->and((float) $destLots[0]->remaining_quantity)->toBe(3.0)
        ->and((float) $destLots[0]->unit_cost)->toBe(4.5)
        ->and($destLots[0]->expires_at->toDateString())->toBe(today()->addDays(5)->toDateString())
        ->and($destLots[1]->lot_code)->toBe('L-TARDE')
        ->and((float) $destLots[1]->remaining_quantity)->toBe(2.0)
        ->and((float) $destLots[1]->unit_cost)->toBe(5.2);
});

// ─── 5. SupplyStockService ────────────────────────────────────────────────────

test('SupplyStockService soma contextos de receita de opcoes, respeita canUseSupplyStock e cria pivot ausente com seguranca', function () {
    $w = auditFixWorld();

    $sauce = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Molho',
        'kind' => 'ingredient',
        'unit' => 'ml',
        'active' => true,
    ]);

    $group = ProductOptionGroup::create([
        'company_id' => $w['company']->id,
        'name' => 'Molhos',
        'min_qty' => 0,
        'total_qty' => 3,
    ]);
    $opt = ProductOption::create([
        'product_option_group_id' => $group->id,
        'name' => 'Molho Extra',
        'additional_price' => 3,
    ]);

    // Dois contextos compativeis com delivery (always + to_go) para a mesma opcao e insumo: devem SOMAR (20 + 10 = 30).
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => null,
        'product_option_id' => $opt->id,
        'stock_item_id' => $sauce->id,
        'quantity' => 20,
        'context' => 'always',
    ]);
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'product_id' => null,
        'product_option_id' => $opt->id,
        'stock_item_id' => $sauce->id,
        'quantity' => 10,
        'context' => 'to_go',
    ]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'status' => 'paid',
        'channel' => 'chat',
        'order_type' => 'delivery',
        'subtotal' => 23,
        'total' => 23,
    ]);
    OrderItem::withoutGlobalScopes()->create([
        'order_id' => $order->id,
        'product_id' => $w['product']->id,
        'product_name' => $w['product']->name,
        'quantity' => 1,
        'unit_price' => 23,
        'subtotal' => 23,
        'options' => [
            $group->id => [
                'id' => $group->id,
                'selections' => [
                    $opt->id => ['id' => $opt->id, 'qty' => 1],
                ],
            ],
        ],
    ]);

    // Com feature flag desligada, sync nao deve baixar nada.
    config(['stock.enabled' => false]);
    app(SupplyStockService::class)->sync($order);
    expect(BranchStockItem::withoutGlobalScopes()->where('stock_item_id', $sauce->id)->exists())->toBeFalse();

    // Liga novamente: sem pivot previo, cria com seguranca e baixa 30ml (20 + 10).
    config(['stock.enabled' => true]);
    app(SupplyStockService::class)->sync($order->fresh());

    $pivot = BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $w['branchA']->id)
        ->where('stock_item_id', $sauce->id)
        ->first();

    expect($pivot)->not->toBeNull()
        ->and((float) $pivot->quantity)->toBe(-30.0);
});

// ─── 6. PurchaseQuoteService & PurchaseQuoteForm ──────────────────────────────

test('PurchaseQuoteService bloqueia conversao duplicada, inclui e rateia frete e bloqueia resposta em cotacao expirada/convertida', function () {
    $w = auditFixWorld();

    $itemA = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Farinha',
        'kind' => 'ingredient',
        'unit' => 'kg',
        'active' => true,
    ]);
    $itemB = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Acucar',
        'kind' => 'ingredient',
        'unit' => 'kg',
        'active' => true,
    ]);
    $supplier = Supplier::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Fornecedor X',
    ]);

    $svc = app(PurchaseQuoteService::class);
    $quote = $svc->createQuote(
        $w['branchA'],
        'Cotacao Frete',
        [
            ['stock_item_id' => $itemA->id, 'quantity' => 10],
            ['stock_item_id' => $itemB->id, 'quantity' => 5],
        ],
        [$supplier->id],
        now()->addDays(2),
        $w['user']->id,
    );

    $invite = $quote->invites->first();
    $qItemA = $quote->items->firstWhere('stock_item_id', $itemA->id);
    $qItemB = $quote->items->firstWhere('stock_item_id', $itemB->id);

    // Item A: 10 * R$10 = R$100; Item B: 5 * R$20 = R$100; Frete = R$20 -> Total = R$220
    $svc->submitResponse($invite, [
        $qItemA->id => ['unit_price_cents' => 1000, 'available' => true],
        $qItemB->id => ['unit_price_cents' => 2000, 'available' => true],
    ], freightCents: 2000);

    $entries = $svc->convertToDraftEntries($quote->fresh());
    expect($entries)->toHaveCount(1)
        ->and((float) $entries[0]->total)->toBe(220.0);

    $lineA = $entries[0]->lines()->where('stock_item_id', $itemA->id)->first();
    $lineB = $entries[0]->lines()->where('stock_item_id', $itemB->id)->first();
    // Frete R$20 rateado 50/50: A = (100+10)/10 = 11.00; B = (100+10)/5 = 22.00
    expect((float) $lineA->unit_cost)->toBe(11.0)
        ->and((float) $lineB->unit_cost)->toBe(22.0);

    // Segunda conversao deve falhar
    expect(fn () => $svc->convertToDraftEntries($quote->fresh()))
        ->toThrow(ValidationException::class);

    // Responder cotacao ja convertida deve falhar
    expect(fn () => $svc->submitResponse($invite->fresh(), [
        $qItemA->id => ['unit_price_cents' => 900, 'available' => true],
    ]))->toThrow(ValidationException::class);

    // Responder cotacao expirada deve falhar
    $expiredQuote = $svc->createQuote(
        $w['branchA'],
        'Cotacao Expirada',
        [['stock_item_id' => $itemA->id, 'quantity' => 2]],
        [$supplier->id],
        now()->subHour(),
        $w['user']->id,
    );
    expect(fn () => $svc->submitResponse($expiredQuote->invites->first(), [
        $expiredQuote->items->first()->id => ['unit_price_cents' => 1000, 'available' => true],
    ]))->toThrow(ValidationException::class);
});

test('PurchaseQuoteForm normaliza decimais PT-BR (25,00 e 1.250,50) antes da validacao', function () {
    $w = auditFixWorld();

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Carne',
        'kind' => 'ingredient',
        'unit' => 'kg',
        'active' => true,
    ]);
    $supplier = Supplier::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Frigorifico',
    ]);

    $svc = app(PurchaseQuoteService::class);
    $quote = $svc->createQuote(
        $w['branchA'],
        'Compra Carne',
        [['stock_item_id' => $item->id, 'quantity' => 10]],
        [$supplier->id],
        now()->addDays(2),
        $w['user']->id,
    );

    $invite = $quote->invites->first();
    $quoteItem = $quote->items->first();

    Livewire::test(PurchaseQuoteForm::class, ['token' => $invite->token_encrypted])
        ->set('freight', '25,00')
        ->set("prices.{$quoteItem->id}", '1.250,50')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('submitted', true);

    $invite->refresh();
    expect($invite->freight_cents)->toBe(2500)
        ->and($invite->responses()->first()->unit_price_cents)->toBe(125050);
});

// ─── 7. StockService & BranchModuleService ────────────────────────────────────

test('StockService: adjust grava delta clamped e adjust/setQuantity rejeitam pivot ausente sem criar movimento fantasma', function () {
    $w = auditFixWorld();
    $stockService = app(StockService::class);

    // Sem pivot: lanca DomainException e nao cria StockMovement
    expect(fn () => $stockService->adjust($w['branchA'], $w['product'], 5))
        ->toThrow(DomainException::class);
    expect(fn () => $stockService->setQuantity($w['branchA'], $w['product'], 5))
        ->toThrow(DomainException::class);
    expect(StockMovement::withoutGlobalScopes()->count())->toBe(0);

    // Com pivot qty = 3, adjust(-100) clamped para 0 -> movimento registra -3 (delta real)
    DB::table('branch_product')->insert([
        'branch_id' => $w['branchA']->id,
        'product_id' => $w['product']->id,
        'available' => true,
        'track_stock' => true,
        'quantity' => 3,
        'min_quantity' => 1,
    ]);

    $movement = $stockService->adjust($w['branchA'], $w['product'], -100, 'Quebra');

    expect($movement->quantity)->toBe(-3)
        ->and($movement->quantity_before)->toBe(3)
        ->and($movement->quantity_after)->toBe(0);
});

test('BranchModuleService: desligar stock de uma filial desbloqueia produtos dela mesmo quando outra filial mantem stock', function () {
    $w = auditFixWorld();

    foreach ([$w['branchA'], $w['branchB']] as $branch) {
        DB::table('branch_product')->insert([
            'branch_id' => $branch->id,
            'product_id' => $w['product']->id,
            'available' => false,
            'track_stock' => false,
            'quantity' => 0,
            'min_quantity' => 0,
            'supply_blocked_at' => now(),
        ]);
    }

    // Desliga stock APENAS na branchA; branchB continua com stock (company->stock_module_enabled segue true).
    app(BranchModuleService::class)->disable($w['branchA'], 'stock');

    expect($w['company']->fresh()->stock_module_enabled)->toBeTrue();

    $pivotA = DB::table('branch_product')
        ->where('branch_id', $w['branchA']->id)
        ->where('product_id', $w['product']->id)
        ->first();
    $pivotB = DB::table('branch_product')
        ->where('branch_id', $w['branchB']->id)
        ->where('product_id', $w['product']->id)
        ->first();

    expect($pivotA->supply_blocked_at)->toBeNull()
        ->and((bool) $pivotA->available)->toBeTrue()
        ->and($pivotB->supply_blocked_at)->not->toBeNull()
        ->and((bool) $pivotB->available)->toBeFalse();
});

// ─── 8. FocusReceivedNfeService ───────────────────────────────────────────────

test('FocusReceivedNfeService avanca versao diante de poison-pill permanente mas trava diante de erro transitorio', function () {
    $w = auditFixWorld();

    $config = CompanyFiscalConfig::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'issuer_cnpj' => '11222333000181',
        'environment' => 'homologacao',
        'focus_nfe_company_id' => 'focus-pp-1',
        'token_homologacao' => 'hml-token',
        'received_nfe_enabled' => true,
        'received_nfe_last_version' => 10,
    ]);

    $badKey = str_repeat('1', 44);
    $goodKey = str_repeat('2', 44);

    $wrongCnpjXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe{$badKey}" versao="4.00">
      <ide><nNF>101</nNF><dhEmi>2026-12-20T10:00:00-03:00</dhEmi></ide>
      <emit><CNPJ>99888777000166</CNPJ><xNome>Forn</xNome></emit>
      <dest><CNPJ>99999999000199</CNPJ></dest>
      <det nItem="1"><prod><cProd>A</cProd><xProd>Item</xProd><uCom>UN</uCom><qCom>1</qCom><vProd>10.00</vProd></prod></det>
      <total><ICMSTot><vNF>10.00</vNF></ICMSTot></total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    $validXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe{$goodKey}" versao="4.00">
      <ide><nNF>102</nNF><dhEmi>2026-12-20T10:00:00-03:00</dhEmi></ide>
      <emit><CNPJ>99888777000166</CNPJ><xNome>Forn</xNome></emit>
      <dest><CNPJ>11222333000181</CNPJ></dest>
      <det nItem="1"><prod><cProd>B</cProd><xProd>Item Ok</xProd><uCom>UN</uCom><qCom>2</qCom><vProd>20.00</vProd></prod></det>
      <total><ICMSTot><vNF>20.00</vNF></ICMSTot></total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    Http::fake([
        '*/v2/nfes_recebidas?cnpj=11222333000181*' => Http::response([
            ['chave_nfe' => $badKey, 'nfe_completa' => true, 'situacao' => 'autorizada'],
            ['chave_nfe' => $goodKey, 'nfe_completa' => true, 'situacao' => 'autorizada'],
        ], 200, ['X-Max-Version' => '25', 'X-Total-Count' => '2']),
        "*/v2/nfes_recebidas/{$badKey}.xml" => Http::response($wrongCnpjXml, 200),
        "*/v2/nfes_recebidas/{$goodKey}.xml" => Http::response($validXml, 200),
    ]);

    $created = app(FocusReceivedNfeService::class)->syncForConfig($config);

    expect($created)->toBe(1)
        ->and($config->fresh()->received_nfe_last_version)->toBe(25)
        ->and(StockEntry::withoutGlobalScopes()->where('access_key', $goodKey)->exists())->toBeTrue();

    // Erro transitorio (HTTP 500) NAO pode avancar a versao.
    $transientKey = str_repeat('3', 44);
    Http::fake([
        '*/v2/nfes_recebidas?cnpj=11222333000181*' => Http::response([
            ['chave_nfe' => $transientKey, 'nfe_completa' => true, 'situacao' => 'autorizada'],
        ], 200, ['X-Max-Version' => '30', 'X-Total-Count' => '1']),
        "*/v2/nfes_recebidas/{$transientKey}.xml" => Http::response(['mensagem' => 'Erro interno'], 500),
    ]);

    $createdTransient = app(FocusReceivedNfeService::class)->syncForConfig($config->fresh());

    expect($createdTransient)->toBe(0)
        ->and($config->fresh()->received_nfe_last_version)->toBe(25);
});

// ─── 9. StockCostReport ───────────────────────────────────────────────────────

test('StockCostReport::consumptionAndLosses exclui refeicoes de funcionarios (staff_user_id)', function () {
    $w = auditFixWorld();

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Arroz',
        'kind' => 'ingredient',
        'unit' => 'g',
        'active' => true,
    ]);

    $customerOrder = Order::forceCreate([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'staff_user_id' => null,
        'subtotal' => 20,
        'total' => 20,
        'status' => 'delivered',
        'order_type' => 'pdv',
        'created_at' => '2026-12-10 12:00:00',
    ]);

    $staffOrder = Order::forceCreate([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'customer_id' => $w['customer']->id,
        'staff_user_id' => $w['user']->id,
        'subtotal' => 0,
        'total' => 0,
        'status' => 'delivered',
        'order_type' => 'pdv',
        'created_at' => '2026-12-10 13:00:00',
    ]);

    StockItemMovement::forceCreate([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item->id,
        'order_id' => $customerOrder->id,
        'type' => StockItemMovement::TYPE_SALE,
        'quantity' => -100,
        'unit_cost' => 0.05,
        'created_at' => '2026-12-10 12:00:00',
    ]);

    StockItemMovement::forceCreate([
        'company_id' => $w['company']->id,
        'branch_id' => $w['branchA']->id,
        'stock_item_id' => $item->id,
        'order_id' => $staffOrder->id,
        'type' => StockItemMovement::TYPE_SALE,
        'quantity' => -250,
        'unit_cost' => 0.05,
        'created_at' => '2026-12-10 13:00:00',
    ]);

    $report = app(StockCostReport::class)->build(
        $w['company']->id,
        $w['branchA']->id,
        CarbonImmutable::parse('2026-12-01'),
        CarbonImmutable::parse('2027-01-01'),
    );

    expect($report['consumption'])->toHaveCount(1)
        ->and($report['consumption']->first()['quantity'])->toBe(100.0)
        ->and($report['consumption']->first()['cost'])->toBe(5.0);
});

// ─── 10. BarcodeResolver ──────────────────────────────────────────────────────

test('BarcodeResolver valida unicidade cross-table e equivalencia EAN-13/UPC-A de 12/13 digitos', function () {
    $w = auditFixWorld();

    $w['product']->update(['barcode' => '0123456789012']); // EAN-13 com zero a esquerda

    $stockItem = StockItem::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Bebida Insumo',
        'kind' => 'ingredient',
        'unit' => 'un',
        'barcode' => '789100010010', // 12 digitos (UPC-A)
        'active' => true,
    ]);

    $resolver = app(BarcodeResolver::class);

    // StockItem tentando usar barcode de Product (exato e equivalente 12 digitos) -> bloqueado!
    expect($resolver->isBarcodeTakenInCompany($w['company']->id, '0123456789012'))->toBeTrue()
        ->and($resolver->isBarcodeTakenInCompany($w['company']->id, '123456789012'))->toBeTrue();

    // Product tentando usar barcode de StockItem (exato e equivalente 13 digitos com 0) -> bloqueado!
    expect($resolver->isProductBarcodeTakenInCompany($w['company']->id, '789100010010'))->toBeTrue()
        ->and($resolver->isProductBarcodeTakenInCompany($w['company']->id, '0789100010010'))->toBeTrue();

    // Editar o proprio Product ou StockItem mantendo o proprio barcode -> permitido!
    expect($resolver->isProductBarcodeTakenInCompany($w['company']->id, '0123456789012', $w['product']->id))->toBeFalse()
        ->and($resolver->isProductBarcodeTakenInCompany($w['company']->id, '123456789012', $w['product']->id))->toBeFalse()
        ->and($resolver->isBarcodeTakenInCompany($w['company']->id, '789100010010', $stockItem->id))->toBeFalse()
        ->and($resolver->isBarcodeTakenInCompany($w['company']->id, '0789100010010', $stockItem->id))->toBeFalse();
});
