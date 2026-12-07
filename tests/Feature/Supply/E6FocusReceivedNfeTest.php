<?php

use App\Jobs\ProcessFocusReceivedNfeJob;
use App\Livewire\Admin\Stock\Settings;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\StockEntry;
use App\Models\StockItem;
use App\Models\StockItemSupplier;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Supply\FocusReceivedNfeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function e6SampleXml(string $accessKey, string $destCnpj = '11222333000181', string $emitCnpj = '99888777000166'): string
{
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe">
  <NFe>
    <infNFe Id="NFe{$accessKey}" versao="4.00">
      <ide>
        <nNF>7788</nNF>
        <dhEmi>2026-12-07T10:00:00-03:00</dhEmi>
      </ide>
      <emit>
        <CNPJ>{$emitCnpj}</CNPJ>
        <xNome>Fornecedor Focus Ltda</xNome>
      </emit>
      <dest>
        <CNPJ>{$destCnpj}</CNPJ>
      </dest>
      <det nItem="1">
        <prod>
          <cProd>CARNE-01</cProd>
          <xProd>Carne Bovina Moída</xProd>
          <uCom>KG</uCom>
          <qCom>10.0000</qCom>
          <vProd>300.00</vProd>
          <vDesc>10.00</vDesc>
          <vFrete>15.00</vFrete>
        </prod>
        <imposto>
          <IPI><IPITrib><vIPI>5.00</vIPI></IPITrib></IPI>
        </imposto>
      </det>
      <total>
        <ICMSTot><vNF>310.00</vNF></ICMSTot>
      </total>
    </infNFe>
  </NFe>
</nfeProc>
XML;
}

function e6World(string $slug = 'e6', string $cnpj = '11222333000181', string $webhookToken = 'secret-focus-token-123'): array
{
    config([
        'stock.enabled' => true,
        'stock.company_ids' => [],
        'fiscal.environment' => 'homologacao',
        'fiscal.focus_nfe.token' => 'integrator-token',
        'fiscal.focus_nfe.webhook_token' => 'global-fallback-secret',
    ]);

    $company = Company::create([
        'name' => "Empresa {$slug}",
        'slug' => $slug.'-'.uniqid(),
        'order_prefix' => 'E6',
        'active' => true,
        'stock_module_enabled' => true,
        'stock_module_enabled_at' => now()->subDay(),
    ]);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => "Filial {$slug}",
        'cnpj' => $cnpj,
        'active' => true,
    ]);

    $fiscalConfig = CompanyFiscalConfig::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'issuer_cnpj' => $cnpj,
        'environment' => 'homologacao',
        'focus_nfe_company_id' => 'focus-co-'.$company->id,
        'token_homologacao' => 'branch-hml-token',
        'webhook_token' => $webhookToken,
        'received_nfe_enabled' => true,
    ]);

    $item = StockItem::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'name' => 'Carne Moída',
        'kind' => 'ingredient',
        'unit' => 'g',
        'purchase_unit_name' => 'kg',
        'purchase_unit_factor' => 1000,
        'active' => true,
    ]);

    return compact('company', 'branch', 'fiscalConfig', 'item');
}

it('recusa webhook de NF-e recebida com token inválido e enfileira job com token válido', function () {
    Queue::fake();
    $w = e6World();
    $key = str_repeat('4', 44);

    // Sem token → 401
    $this->postJson(route('webhook.fiscal.received'), [
        'cnpj_destinatario' => '11222333000181',
        'chave_nfe' => $key,
        'nfe_completa' => true,
    ])->assertUnauthorized();

    // Token errado → 401
    $this->postJson(route('webhook.fiscal.received'), [
        'cnpj_destinatario' => '11222333000181',
        'chave_nfe' => $key,
        'nfe_completa' => true,
    ], ['x-focus-nfe-token' => 'wrong'])->assertUnauthorized();

    // Chave inválida → 422
    $this->postJson(route('webhook.fiscal.received'), [
        'cnpj_destinatario' => '11222333000181',
        'chave_nfe' => '123',
    ], ['x-focus-nfe-token' => 'secret-focus-token-123'])->assertStatus(422);

    // Token válido → 200 e enfileira ProcessFocusReceivedNfeJob
    $this->postJson(route('webhook.fiscal.received'), [
        'cnpj_destinatario' => '11222333000181',
        'chave_nfe' => $key,
        'nfe_completa' => true,
    ], ['x-focus-nfe-token' => 'secret-focus-token-123'])->assertOk()->assertJson(['status' => 'ok']);

    Queue::assertPushed(ProcessFocusReceivedNfeJob::class, fn ($job) => $job->fiscalConfigId === $w['fiscalConfig']->id);

    // Config desabilitada → ignora sem enfileirar
    Queue::fake();
    $w['fiscalConfig']->update(['received_nfe_enabled' => false]);

    $this->postJson(route('webhook.fiscal.received'), [
        'cnpj_destinatario' => '11222333000181',
        'chave_nfe' => $key,
        'nfe_completa' => true,
    ], ['x-focus-nfe-token' => 'secret-focus-token-123'])->assertOk()->assertJson(['status' => 'ignored']);

    Queue::assertNothingPushed();
});

it('envia ciência quando a NF-e recebida ainda é resumo (nfe_completa = false)', function () {
    $w = e6World();
    $key = str_repeat('5', 44);

    Http::fake([
        "*/v2/nfes_recebidas/{$key}/manifesto" => Http::response(['status' => 'evento_registrado'], 200),
    ]);

    $entry = app(FocusReceivedNfeService::class)->processReceivedNote($w['fiscalConfig'], [
        'chave_nfe' => $key,
        'nfe_completa' => false,
        'manifestacao_destinatario' => null,
    ]);

    expect($entry)->toBeNull()
        ->and(StockEntry::withoutGlobalScopes()->count())->toBe(0);

    Http::assertSent(fn ($request) => str_contains($request->url(), "/v2/nfes_recebidas/{$key}/manifesto")
        && ($request->data()['tipo'] ?? null) === 'ciencia');
});

it('baixa XML completo da Focus NFe, cria rascunho source=focus com vínculo salvo e respeita idempotência', function () {
    $w = e6World();
    $key = str_repeat('6', 44);

    // Pré-cadastra vínculo do fornecedor para confirmar auto-preenchimento
    $supplier = Supplier::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'name' => 'Fornecedor Focus Ltda',
        'document' => '99888777000166',
    ]);
    StockItemSupplier::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id,
        'supplier_id' => $supplier->id,
        'supplier_code' => 'CARNE-01',
        'supplier_name' => 'Carne Bovina Moída',
        'stock_item_id' => $w['item']->id,
    ]);

    Http::fake([
        "*/v2/nfes_recebidas/{$key}.xml" => Http::response(e6SampleXml($key), 200, ['Content-Type' => 'application/xml']),
    ]);

    $service = app(FocusReceivedNfeService::class);
    $entry = $service->processReceivedNote($w['fiscalConfig'], [
        'chave_nfe' => $key,
        'nfe_completa' => true,
        'situacao' => 'autorizada',
    ]);

    expect($entry)->not->toBeNull()
        ->and($entry->status)->toBe('draft')
        ->and($entry->source)->toBe('focus')
        ->and($entry->access_key)->toBe($key)
        ->and($entry->reference_number)->toBe('7788')
        ->and($entry->supplier_id)->toBe($supplier->id);

    $line = $entry->lines()->first();
    // (300 - 10 + 15 + 5) / 10 = 31.00 por unidade de compra
    expect($line->stock_item_id)->toBe($w['item']->id)
        ->and((float) $line->unit_cost)->toBe(31.0)
        ->and((float) $line->purchase_unit_factor)->toBe(1000.0);

    // Segunda chamada com mesma chave: idempotente (não duplica)
    $duplicate = $service->processReceivedNote($w['fiscalConfig'], [
        'chave_nfe' => $key,
        'nfe_completa' => true,
        'situacao' => 'autorizada',
    ]);
    expect($duplicate)->toBeNull()
        ->and(StockEntry::withoutGlobalScopes()->count())->toBe(1);

    // Nota cancelada é ignorada
    $cancelledKey = str_repeat('7', 44);
    expect($service->processReceivedNote($w['fiscalConfig'], [
        'chave_nfe' => $cancelledKey,
        'nfe_completa' => true,
        'situacao' => 'cancelada',
    ]))->toBeNull();
});

it('sincroniza incrementalmente via versao/X-Max-Version e comando stock:sync-focus-nfes', function () {
    $w = e6World();
    $key = str_repeat('8', 44);

    Http::fake([
        '*/v2/nfes_recebidas?cnpj=11222333000181*' => Http::response([
            ['chave_nfe' => $key, 'nfe_completa' => true, 'situacao' => 'autorizada'],
        ], 200, ['X-Max-Version' => '42', 'X-Total-Count' => '1']),
        "*/v2/nfes_recebidas/{$key}.xml" => Http::response(e6SampleXml($key), 200),
    ]);

    $this->artisan('stock:sync-focus-nfes')
        ->assertSuccessful();

    $w['fiscalConfig']->refresh();
    expect($w['fiscalConfig']->received_nfe_last_version)->toBe(42)
        ->and($w['fiscalConfig']->received_nfe_synced_at)->not->toBeNull()
        ->and(StockEntry::withoutGlobalScopes()->where('access_key', $key)->where('source', 'focus')->exists())->toBeTrue();
});

it('ativa e desativa habilita_manifestacao na Focus NFe e protege tenant em Settings', function () {
    $w = e6World('a', '11222333000181');
    $other = e6World('b', '22333444000199');
    $w['fiscalConfig']->update(['received_nfe_enabled' => false]);

    $admin = User::factory()->create();
    $admin->companies()->attach($w['company'], ['role' => 'company_admin']);

    Http::fake([
        '*/v2/empresas/*' => Http::response(['id' => $w['fiscalConfig']->focus_nfe_company_id], 200),
    ]);

    app()->instance('current.company', $w['company']);
    $this->actingAs($admin);

    Livewire::test(Settings::class)
        ->call('toggleReceivedNfe', $w['fiscalConfig']->id);

    expect($w['fiscalConfig']->fresh()->received_nfe_enabled)->toBeTrue();

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), '/v2/empresas/'.$w['fiscalConfig']->focus_nfe_company_id)
        && ($request->data()['habilita_manifestacao_homologacao'] ?? null) === true);

    // Tentativa cross-tenant → 404
    Livewire::test(Settings::class)
        ->call('toggleReceivedNfe', $other['fiscalConfig']->id)
        ->assertNotFound();
});
