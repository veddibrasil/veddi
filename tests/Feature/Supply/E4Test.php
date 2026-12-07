<?php

use App\Jobs\PauseProductsBySupplyJob;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\MarketplaceItemLink;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use App\Models\StockItemSupplier;
use App\Models\Supplier;
use App\Services\Order\StockService;
use App\Services\Supply\NfeXmlParser;
use App\Services\Supply\StockEntryService;
use App\Services\Supply\SupplyStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

// ─── helpers ──────────────────────────────────────────────────────────────────

function e4Context(): array
{
    $company = Company::create([
        'name' => 'E4 Empresa',
        'slug' => 'e4-empresa',
        'order_prefix' => 'E4',
        'active' => true,
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);

    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Filial E4',
        'cnpj' => '11222333000181',
        'active' => true,
        'counter_supply_context' => 'to_go',
    ]);

    $category = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Categoria',
    ]);

    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_category_id' => $category->id,
        'name' => 'X-Burguer',
        'price' => 20.00,
        'active' => true,
    ]);

    $product->branches()->attach($branch->id, [
        'available' => true,
        'quantity' => 0,
        'track_stock' => false,
        'paused_at' => null,
        'supply_blocked_at' => null,
    ]);

    $supplier = Supplier::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Fornecedor Teste',
        'document' => '12345678000195',
    ]);

    $stockItem = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Pão de Hamburguer',
        'kind' => 'ingredient',
        'unit' => 'un',
        'purchase_unit_name' => 'pacote',
        'purchase_unit_factor' => 12,
        'active' => true,
    ]);

    BranchStockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'stock_item_id' => $stockItem->id,
        'quantity' => 10,
        'avg_cost' => 1.50,
        'pause_products_when_empty' => true,
    ]);

    return compact('company', 'branch', 'product', 'supplier', 'stockItem');
}

// ─── NF-e XML Parser ──────────────────────────────────────────────────────────

test('parser extrai campos básicos de um XML NF-e mínimo', function () {
    ['branch' => $branch] = e4Context();

    // 44-digit NF-e access key
    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe43261212345678000195650010000000011234567890">
      <ide>
        <nNF>1</nNF>
        <dhEmi>2026-12-07T10:00:00-03:00</dhEmi>
      </ide>
      <emit>
        <CNPJ>12345678000195</CNPJ>
        <xNome>Fornecedor Teste</xNome>
      </emit>
      <dest>
        <CNPJ>11222333000181</CNPJ>
      </dest>
      <det nItem="1">
        <prod>
          <cProd>PAO001</cProd>
          <xProd>Pão de Hamburguer</xProd>
          <uCom>PACOTE</uCom>
          <qCom>10.000</qCom>
          <vProd>150.00</vProd>
          <vDesc>0.00</vDesc>
          <vFrete>10.00</vFrete>
        </prod>
      </det>
      <total>
        <ICMSTot>
          <vNF>160.00</vNF>
        </ICMSTot>
      </total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    $parser = new NfeXmlParser;
    $result = $parser->parse($xml, $branch);

    expect($result['supplier']['document'])->toBe('12345678000195')
        ->and($result['supplier']['name'])->toBe('Fornecedor Teste')
        ->and($result['number'])->toBe('1')
        ->and($result['total'])->toBe(160.0)
        ->and($result['items'])->toHaveCount(1)
        ->and($result['items'][0]['supplier_code'])->toBe('PAO001')
        ->and($result['items'][0]['quantity'])->toBe(10.0)
        ->and($result['items'][0]['line_total'])->toBe(160.0) // 150 + 10 frete
        ->and($result['items'][0]['unit_cost'])->toBe(16.0);
});

test('parser recusa CNPJ de destinatário diferente da filial', function () {
    ['branch' => $branch] = e4Context();

    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe43261212345678000195650010000000011234567891">
      <ide><nNF>2</nNF><dhEmi>2026-12-07T10:00:00-03:00</dhEmi></ide>
      <emit><CNPJ>12345678000195</CNPJ><xNome>Fornecedor</xNome></emit>
      <dest><CNPJ>99999999000199</CNPJ></dest>
      <det nItem="1">
        <prod><cProd>X</cProd><xProd>Item</xProd><uCom>UN</uCom><qCom>1</qCom><vProd>10.00</vProd></prod>
      </det>
      <total><ICMSTot><vNF>10.00</vNF></ICMSTot></total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    $parser = new NfeXmlParser;
    expect(fn () => $parser->parse($xml, $branch))->toThrow(RuntimeException::class, 'CNPJ');
});

test('parser recusa DOCTYPE (XXE)', function () {
    ['branch' => $branch] = e4Context();
    $xml = '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><root/>';

    $parser = new NfeXmlParser;
    expect(fn () => $parser->parse($xml, $branch))->toThrow(RuntimeException::class, 'DOCTYPE');
});

test('importFromXml cria rascunho, fornecedor e vínculo de item', function () {
    ['company' => $company, 'branch' => $branch, 'supplier' => $supplier, 'stockItem' => $stockItem] = e4Context();

    $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe43261212345678000195650010000000021234567892">
      <ide><nNF>42</nNF><dhEmi>2026-12-07T10:00:00-03:00</dhEmi></ide>
      <emit><CNPJ>12345678000195</CNPJ><xNome>Fornecedor Teste</xNome></emit>
      <dest><CNPJ>11222333000181</CNPJ></dest>
      <det nItem="1">
        <prod><cProd>PAO001</cProd><xProd>Pão de Hamburguer</xProd><uCom>PACOTE</uCom><qCom>5</qCom><vProd>75.00</vProd></prod>
      </det>
      <total><ICMSTot><vNF>75.00</vNF></ICMSTot></total>
    </infNFe>
  </NFe>
</nfeProc>
XML;

    // Vincula item ao código do fornecedor para o pré-preenchimento.
    StockItemSupplier::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'supplier_id' => $supplier->id,
        'supplier_code' => 'PAO001',
        'supplier_name' => 'Pão de Hamburguer',
        'stock_item_id' => $stockItem->id,
    ]);

    $parser = new NfeXmlParser;
    $parsed = $parser->parse($xml, $branch);

    $entry = app(StockEntryService::class)->importFromXml($branch, $parsed);

    expect($entry->source)->toBe('xml')
        ->and($entry->status)->toBe('draft')
        ->and($entry->reference_number)->toBe('42')
        ->and($entry->lines)->toHaveCount(1)
        ->and($entry->lines->first()->stock_item_id)->toBe($stockItem->id);
});

test('importFromXml recusa chave de acesso duplicada', function () {
    ['branch' => $branch] = e4Context();

    $key = str_repeat('1', 44);

    StockEntry::withoutGlobalScopes()->create([
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'access_key' => $key,
        'entry_date' => today(),
        'total' => 0,
        'status' => 'draft',
        'source' => 'manual',
    ]);

    $parsed = [
        'access_key' => $key,
        'number' => '1',
        'issued_at' => today()->toDateString(),
        'total' => 10.0,
        'supplier' => ['document' => '12345678000195', 'name' => 'Fornecedor'],
        'items' => [],
    ];

    expect(fn () => app(StockEntryService::class)->importFromXml($branch, $parsed))
        ->toThrow(RuntimeException::class, 'já foi importada');
});

// ─── Pausa por insumo ─────────────────────────────────────────────────────────

test('blockBySupply marca supply_blocked_at e torna produto indisponível', function () {
    ['branch' => $branch, 'product' => $product] = e4Context();

    app(StockService::class)->blockBySupply($branch->id, $product->id);

    $pivot = \Illuminate\Support\Facades\DB::table('branch_product')
        ->where('branch_id', $branch->id)
        ->where('product_id', $product->id)
        ->first();

    expect($pivot->supply_blocked_at)->not->toBeNull()
        ->and((bool) $pivot->available)->toBeFalse();
});

test('unblockBySupply remove supply_blocked_at e restaura disponibilidade', function () {
    ['branch' => $branch, 'product' => $product] = e4Context();

    $stockService = app(StockService::class);
    $stockService->blockBySupply($branch->id, $product->id);
    $stockService->unblockBySupply($branch->id, $product->id);

    $pivot = \Illuminate\Support\Facades\DB::table('branch_product')
        ->where('branch_id', $branch->id)
        ->where('product_id', $product->id)
        ->first();

    expect($pivot->supply_blocked_at)->toBeNull()
        ->and((bool) $pivot->available)->toBeTrue();
});

test('pausa manual não é removida pelo unblockBySupply', function () {
    ['branch' => $branch, 'product' => $product] = e4Context();

    // Pausa manual + bloqueio por insumo
    \Illuminate\Support\Facades\DB::table('branch_product')
        ->where('branch_id', $branch->id)
        ->where('product_id', $product->id)
        ->update(['paused_at' => now(), 'supply_blocked_at' => now(), 'available' => false]);

    app(StockService::class)->unblockBySupply($branch->id, $product->id);

    $pivot = \Illuminate\Support\Facades\DB::table('branch_product')
        ->where('branch_id', $branch->id)
        ->where('product_id', $product->id)
        ->first();

    // supply_blocked_at removido mas paused_at permanece → produto segue indisponível
    expect($pivot->supply_blocked_at)->toBeNull()
        ->and($pivot->paused_at)->not->toBeNull()
        ->and((bool) $pivot->available)->toBeFalse();
});

test('PauseProductsBySupplyJob bloqueia produto quando insumo cruza zero', function () {
    Queue::fake();

    ['branch' => $branch, 'company' => $company, 'product' => $product, 'stockItem' => $stockItem] = e4Context();

    // Vincula insumo ao produto via ficha
    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $stockItem->id,
        'quantity' => 1,
        'context' => 'always',
    ]);

    // Zera o insumo
    BranchStockItem::withoutGlobalScopes()
        ->where('branch_id', $branch->id)
        ->where('stock_item_id', $stockItem->id)
        ->update(['quantity' => 0]);

    // Roda o job diretamente
    (new PauseProductsBySupplyJob($branch->id, $company->id))->handle(app(StockService::class));

    $pivot = \Illuminate\Support\Facades\DB::table('branch_product')
        ->where('branch_id', $branch->id)
        ->where('product_id', $product->id)
        ->first();

    expect($pivot->supply_blocked_at)->not->toBeNull()
        ->and((bool) $pivot->available)->toBeFalse();
});

test('PauseProductsBySupplyJob desbloqueia produto quando insumo volta positivo', function () {
    Queue::fake();

    ['branch' => $branch, 'company' => $company, 'product' => $product, 'stockItem' => $stockItem] = e4Context();

    RecipeLine::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'stock_item_id' => $stockItem->id,
        'quantity' => 1,
        'context' => 'always',
    ]);

    // Bloqueia antes
    \Illuminate\Support\Facades\DB::table('branch_product')
        ->where('branch_id', $branch->id)
        ->where('product_id', $product->id)
        ->update(['supply_blocked_at' => now(), 'available' => false]);

    // Insumo > 0 (já está em 10 no setUp)
    (new PauseProductsBySupplyJob($branch->id, $company->id))->handle(app(StockService::class));

    $pivot = \Illuminate\Support\Facades\DB::table('branch_product')
        ->where('branch_id', $branch->id)
        ->where('product_id', $product->id)
        ->first();

    expect($pivot->supply_blocked_at)->toBeNull()
        ->and((bool) $pivot->available)->toBeTrue();
});

// ─── Vínculo avulso de marketplace ────────────────────────────────────────────

test('SupplyStockService baixa insumo via MarketplaceItemLink para item avulso', function () {
    Queue::fake();

    ['company' => $company, 'branch' => $branch, 'stockItem' => $stockItem] = e4Context();

    MarketplaceItemLink::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'channel' => 'ifood',
        'external_name' => 'Combo Especial',
        'stock_item_id' => $stockItem->id,
        'quantity_per_unit' => 2,
    ]);

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'channel' => 'ifood',
        'order_type' => 'delivery',
        'status' => 'paid',
        'order_number' => 9001,
        'subtotal' => 20,
        'total' => 20,
    ]);

    OrderItem::withoutGlobalScopes()->create([
        'order_id' => $order->id,
        'product_id' => null,
        'product_name' => 'Combo Especial',
        'unit_price' => 20,
        'quantity' => 3,
        'subtotal' => 60,
    ]);

    app(SupplyStockService::class)->sync($order);

    // Deve ter criado um movimento de saída de 6 unidades (2 × 3)
    $movement = StockItemMovement::withoutGlobalScopes()
        ->where('order_id', $order->id)
        ->where('stock_item_id', $stockItem->id)
        ->where('type', StockItemMovement::TYPE_SALE)
        ->first();

    expect($movement)->not->toBeNull()
        ->and((float) $movement->quantity)->toBe(-6.0);
});

test('SupplyStockService ignora avulso sem vínculo', function () {
    Queue::fake();

    ['company' => $company, 'branch' => $branch] = e4Context();

    $order = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'channel' => 'ifood',
        'order_type' => 'delivery',
        'status' => 'paid',
        'order_number' => 9002,
        'subtotal' => 20,
        'total' => 20,
    ]);

    OrderItem::withoutGlobalScopes()->create([
        'order_id' => $order->id,
        'product_id' => null,
        'product_name' => 'Item sem vínculo',
        'unit_price' => 20,
        'quantity' => 1,
        'subtotal' => 20,
    ]);

    app(SupplyStockService::class)->sync($order);

    $count = StockItemMovement::withoutGlobalScopes()
        ->where('order_id', $order->id)
        ->count();

    expect($count)->toBe(0);
});
