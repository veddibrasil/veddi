<?php

use App\Contracts\FiscalNoteProviderInterface;
use App\DTOs\FiscalNoteDTO;
use App\DTOs\FiscalNoteResult;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\Customer;
use App\Models\FinanceEntry;
use App\Models\FiscalNote;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RecipeLine;
use App\Models\StockItem;
use App\Services\Order\OrderService;
use App\Services\Refund\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/** Provider fiscal falso: autoriza e cancela; guarda o que foi emitido. */
function ifsFakeProvider(): object
{
    $fake = new class implements FiscalNoteProviderInterface
    {
        public array $issued = [];

        public int $cancelled = 0;

        public function issue(FiscalNoteDTO $dto): FiscalNoteResult
        {
            $this->issued[] = $dto;

            return new FiscalNoteResult(status: 'authorized', providerReference: $dto->reference, accessKey: str_repeat('4', 44));
        }

        public function cancel(string $providerReference, string $justification): FiscalNoteResult
        {
            $this->cancelled++;

            return new FiscalNoteResult(status: 'cancelled', providerReference: $providerReference);
        }

        public function query(string $providerReference): FiscalNoteResult
        {
            return new FiscalNoteResult(status: 'authorized', providerReference: $providerReference);
        }

        public function createCompany(array $payload): array
        {
            return [];
        }

        public function updateCompany(string $focusCompanyId, array $payload): array
        {
            return [];
        }

        public function listWebhooks(): array
        {
            return [];
        }

        public function createWebhook(array $payload): array
        {
            return [];
        }

        public function deleteWebhook(string $webhookId): void {}
    };
    app()->instance(FiscalNoteProviderInterface::class, $fake);

    return $fake;
}

/** Empresa com estoque geral, financeiro e NFC-e automática, produto com receita (100 g de carne + 1 pão). */
function ifsWorld(): array
{
    config([
        'stock.enabled' => true, 'stock.company_ids' => [],
        'finance.enabled' => true, 'finance.company_ids' => [],
        'fiscal.focus_nfe.token' => 'token_test',
        'plans.essencial.fee_percentage' => 0.01,
    ]);
    Cache::flush();

    $company = Company::create([
        'name' => 'Integra', 'slug' => 'integra-'.uniqid(), 'order_prefix' => 'INT', 'email' => 'int@teste.com',
        'plan' => 'essencial', 'active' => true, 'status' => 'ACTIVE', 'owner_cpf_cnpj' => '12345678000195',
        'fiscal_notes_enabled' => true, 'finance_module_enabled' => true,
        'stock_module_enabled' => true, 'stock_module_enabled_at' => now()->subDay(),
    ]);
    app()->instance('current.company', $company);

    $branch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Matriz', 'address' => 'Rua A', 'number' => '1', 'neighborhood' => 'Centro',
        'city' => 'São Paulo', 'state' => 'SP', 'cep' => '01310000', 'cnpj' => '11222333000181', 'active' => true,
        'opens_at' => '00:00:00', 'closes_at' => '23:59:59',
    ]);

    CompanyFiscalConfig::create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'is_default' => true, 'enabled' => true,
        'auto_issue_enabled' => true, 'auto_issue_enabled_at' => now()->subHour(),
    ]);

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Cliente', 'phone' => '11999990001']);
    $category = ProductCategory::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Lanches']);
    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'product_category_id' => $category->id, 'name' => 'Burger', 'price' => 30.00, 'active' => true,
    ]);
    DB::table('branch_product')->insert([
        'branch_id' => $branch->id, 'product_id' => $product->id, 'available' => true, 'track_stock' => false, 'quantity' => 0, 'min_quantity' => 0,
    ]);

    $meat = StockItem::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Carne', 'kind' => 'ingredient', 'unit' => 'g', 'active' => true]);
    $bun = StockItem::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Pão', 'kind' => 'ingredient', 'unit' => 'un', 'active' => true]);
    foreach ([[$meat, 100, 0.04], [$bun, 1, 1.50]] as [$item, $qty, $cost]) {
        RecipeLine::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_id' => $product->id, 'stock_item_id' => $item->id, 'quantity' => $qty, 'context' => 'always']);
        BranchStockItem::withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'stock_item_id' => $item->id, 'quantity' => 1000, 'avg_cost' => $cost]);
    }

    return compact('company', 'branch', 'customer', 'product', 'meat', 'bun');
}

/** Pedido do chat (2 burgers = R$ 60), já aceito. Sem pagamento ainda. */
function ifsOrder(array $w, array $attributes = []): Order
{
    $order = Order::withoutGlobalScopes()->create(array_merge([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'customer_id' => $w['customer']->id,
        'subtotal' => 60.00, 'delivery_fee' => 0, 'total' => 60.00, 'fee' => 0, 'net_value' => 60.00,
        'status' => 'pending', 'payment_method' => 'PIX', 'order_type' => 'pickup', 'channel' => 'chat',
        'order_number' => 'INT-'.random_int(100000, 999999),
    ], $attributes));

    OrderItem::create([
        'order_id' => $order->id, 'product_id' => $w['product']->id, 'product_name' => 'Burger',
        'unit_price' => 30.00, 'quantity' => 2, 'subtotal' => 60.00,
    ]);

    // Como OrderService::createOrder: baixa do estoque na criação (dispara a sincronização dos insumos).
    DB::transaction(fn () => app(\App\Services\Order\StockService::class)->deductForOrder($order->load('items')));

    return $order;
}

function ifsPay(Order $order, array $attributes = []): Payment
{
    return Payment::create(array_merge([
        'order_id' => $order->id, 'payment_gateway' => 'vindi', 'vindi_transaction_token' => 'tok'.uniqid(),
        'amount' => (float) $order->total, 'platform_fee' => 0.6, 'company_net_amount' => 59.4,
        'status' => 'pending', 'payment_token' => hash('sha256', uniqid()),
    ], $attributes));
}

function ifsStock(array $w, StockItem $item): float
{
    return (float) BranchStockItem::withoutGlobalScopes()->where('branch_id', $w['branch']->id)->where('stock_item_id', $item->id)->value('quantity');
}

function ifsNote(Order $order): ?FiscalNote
{
    return FiscalNote::withoutGlobalScopes()->where('order_id', $order->id)->latest('id')->first();
}

function ifsReceivable(array $w)
{
    return FinanceEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('source_type', 'daily_receivable')->get();
}

it('pedido pago: baixa insumos, emite NFC-e e lança o recebível no financeiro', function () {
    $provider = ifsFakeProvider();
    $w = ifsWorld();
    $order = ifsOrder($w);
    $payment = ifsPay($order);

    $order->update(['status' => 'paid']);
    $payment->update(['status' => 'paid', 'paid_at' => now()]);
    expect(ifsNote($order))->toBeNull(); // chat pago espera o aceite da loja
    $order->update(['status' => 'preparing']); // "Preparando" é o aceite do chat

    // estoque geral: 2 burgers = 200 g de carne e 2 pães
    expect(ifsStock($w, $w['meat']))->toBe(800.0)
        ->and(ifsStock($w, $w['bun']))->toBe(998.0);

    // fiscal: uma NFC-e autorizada, valor do pedido
    $note = ifsNote($order);
    expect($note)->not->toBeNull()
        ->and($note->status)->toBe('authorized')
        ->and($note->model)->toBe('65')
        ->and($provider->issued)->toHaveCount(1);

    // financeiro: receita do chat pelo valor bruto, na conta Vindi
    $entry = ifsReceivable($w)->sole();
    expect($entry->amountCents())->toBe(6000)
        ->and($entry->account->system_key)->toBe('vindi')
        ->and($entry->category->system_key)->toBe('sales.chat');
});

it('cancelamento antes do aceite: devolve insumos, sem nota, e estorna o recebível', function () {
    $provider = ifsFakeProvider();
    $w = ifsWorld();
    $order = ifsOrder($w);
    $payment = ifsPay($order);
    $order->update(['status' => 'paid']);
    $payment->update(['status' => 'paid', 'paid_at' => now()]);
    expect(ifsStock($w, $w['meat']))->toBe(800.0)
        ->and(ifsReceivable($w)->sole()->amountCents())->toBe(6000);

    app(OrderService::class)->cancelOrderAsAdmin($order->fresh(), null, 'Cliente desistiu');
    app(RefundService::class)->markSucceeded($payment->refunds()->sole(), ['external_status' => 'OK']);

    expect($order->fresh()->status)->toBe('refunded')
        ->and(ifsStock($w, $w['meat']))->toBe(1000.0)
        ->and(ifsStock($w, $w['bun']))->toBe(1000.0)
        ->and(ifsNote($order))->toBeNull()
        ->and($provider->issued)->toHaveCount(0)
        ->and(ifsReceivable($w)->sole()->amountCents())->toBe(0);
});

it('cancelamento com pedido em preparo: insumos ficam consumidos (produzido), nota cancela e financeiro estorna', function () {
    $provider = ifsFakeProvider();
    $w = ifsWorld();
    $order = ifsOrder($w);
    $payment = ifsPay($order);
    $order->update(['status' => 'paid']);
    $payment->update(['status' => 'paid', 'paid_at' => now()]);
    $order->update(['status' => 'preparing']);
    expect(ifsNote($order)->status)->toBe('authorized');

    app(OrderService::class)->cancelOrderAsAdmin($order->fresh(), null, 'Erro de cozinha');
    app(RefundService::class)->markSucceeded($payment->refunds()->sole(), ['external_status' => 'OK']);

    expect($order->fresh()->status)->toBe('refunded')
        ->and(ifsStock($w, $w['meat']))->toBe(800.0)
        ->and(ifsNote($order)->status)->toBe('cancelled')
        ->and($provider->cancelled)->toBe(1)
        ->and(ifsReceivable($w)->sole()->amountCents())->toBe(0);
});

it('estorno de venda cujo mês já foi fechado não perde o estorno: vira saída no mês corrente', function () {
    ifsFakeProvider();
    $w = ifsWorld();
    $order = ifsOrder($w);
    $payment = ifsPay($order);
    $order->update(['status' => 'paid']);
    $payment->update(['status' => 'paid', 'paid_at' => now()]);
    $daily = ifsReceivable($w)->sole();

    // o mês da venda fecha (contador) e o estorno chega depois
    \App\Models\FinancePeriodClose::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'month' => $daily->competence_date->copy()->startOfMonth()->toDateString(), 'closed_at' => now(),
    ]);
    \Illuminate\Support\Carbon::setTestNow(now()->addMonth()->startOfMonth()->addDay());

    $payment->refresh()->update(['status' => 'refunded']);

    expect($daily->fresh()->amountCents())->toBe(6000) // mês fechado não muda
        ->and(FinanceEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('source_type', 'payment_refund')->sole()->amountCents())->toBe(6000);

    \Illuminate\Support\Carbon::setTestNow();
});

it('compra lançada com data de mês já fechado ainda vira conta a pagar (competência no mês corrente)', function () {
    ifsFakeProvider();
    $w = ifsWorld();
    \App\Models\FinancePeriodClose::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'month' => '2026-11-01', 'closed_at' => now()]);

    $entry = \App\Models\StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'reference_number' => '777',
        'entry_date' => '2026-11-20', 'total' => '120.00', 'status' => 'draft', 'source' => 'manual',
    ]);
    $entry->lines()->create([
        'company_id' => $w['company']->id, 'stock_item_id' => $w['meat']->id, 'quantity' => 3000, 'unit_cost' => 0.04, 'total_cost' => 120.00,
    ]);
    app(\App\Services\Supply\StockEntryService::class)->post($entry);

    $title = FinanceEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('source_type', 'stock_entry')->first();
    expect($title)->not->toBeNull()
        ->and($title->amountCents())->toBe(12000)
        ->and($title->competence_date->format('Y-m'))->toBe(now()->format('Y-m'));
});

it('DRE: receita do pedido pago, CMV do consumo de insumos e venda estornada some dos dois', function () {
    ifsFakeProvider();
    $w = ifsWorld();
    $report = fn () => app(\App\Services\Finance\FinanceReportService::class)->dre($w['company']->fresh(), \Illuminate\Support\Carbon::now()->startOfMonth(), \Illuminate\Support\Carbon::now()->endOfMonth());

    $order = ifsOrder($w);
    $payment = ifsPay($order);
    $order->update(['status' => 'paid']);
    $payment->update(['status' => 'paid', 'paid_at' => now()]);
    $order->update(['status' => 'preparing']);

    $dre = $report();
    // 2 burgers: 200 g x R$ 0,04 + 2 pães x R$ 1,50 = R$ 11,00 de CMV; receita bruta R$ 60,00
    expect($dre['sections'][0]['total'])->toBe(6000)
        ->and(collect($dre['sections'])->firstWhere('key', 'cogs')['total'])->toBe(1100);
});

it('NF-e com frete: salvar o rascunho para vincular o item mantém o total da nota e as 3 duplicatas viram contas a pagar', function () {
    ifsFakeProvider();
    $w = ifsWorld();
    $admin = \App\Models\User::factory()->create();
    $admin->companies()->attach($w['company'], ['role' => 'company_admin']);
    test()->seed(\Database\Seeders\PermissionSeeder::class);
    test()->actingAs($admin);

    $entry = \App\Models\StockEntry::withoutGlobalScopes()->create([
        'company_id' => $w['company']->id, 'branch_id' => $w['branch']->id, 'reference_number' => '555',
        'entry_date' => now()->toDateString(), 'total' => '330.00', 'status' => 'draft', 'source' => 'xml',
        'payment_installments' => [
            ['number' => '001', 'due_date' => now()->addDays(10)->toDateString(), 'amount' => 110.0],
            ['number' => '002', 'due_date' => now()->addDays(40)->toDateString(), 'amount' => 110.0],
            ['number' => '003', 'due_date' => now()->addDays(70)->toDateString(), 'amount' => 110.0],
        ],
    ]);
    // mercadoria R$ 300,00; os R$ 30,00 restantes são frete/IPI da nota
    $entry->lines()->create([
        'company_id' => $w['company']->id, 'supplier_code' => 'C1', 'supplier_name' => 'Carne',
        'purchase_unit_name' => 'kg', 'purchase_unit_factor' => 1000, 'quantity' => 10, 'unit_cost' => 30,
    ]);

    \Livewire\Livewire::test(\App\Livewire\Admin\Stock\Entries::class)
        ->call('openEdit', $entry->id)
        ->set('lines.0.stock_item_id', $w['meat']->id)
        ->call('saveDraft');

    expect((float) $entry->fresh()->total)->toBe(330.0);

    app(\App\Services\Supply\StockEntryService::class)->post($entry->fresh());

    $titles = FinanceEntry::withoutGlobalScopes()->where('company_id', $w['company']->id)->where('source_type', 'stock_entry')->orderBy('due_date')->get();
    expect($titles)->toHaveCount(3)->and($titles->sum(fn ($t) => $t->amountCents()))->toBe(33000);
});

it('repetir a criação de um título automático depois do fechamento do mês devolve o existente, sem erro', function () {
    ifsFakeProvider();
    $w = ifsWorld();
    $ledger = app(\App\Services\Finance\FinanceLedger::class);
    app(\App\Services\Finance\FinanceSetupService::class)->ensure($w['company']);
    $data = ['direction' => 'out', 'description' => 'Compra', 'amount' => 5000, 'competence_date' => '2026-11-10', 'source_type' => 'stock_entry', 'source_key' => '9:1'];

    $first = $ledger->createEntry($w['company'], $data);
    \App\Models\FinancePeriodClose::withoutGlobalScopes()->create(['company_id' => $w['company']->id, 'month' => '2026-11-01', 'closed_at' => now()]);

    expect($ledger->createEntry($w['company'], $data)->id)->toBe($first->id);
    expect(fn () => $ledger->createEntry($w['company'], ['source_key' => '9:2'] + $data))->toThrow(\App\Exceptions\Finance\FinanceException::class);
});
