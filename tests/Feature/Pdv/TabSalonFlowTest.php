<?php

use App\Livewire\Admin\Pdv\TabTerminal;
use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Fluxo de salão do PDV de mesas: entrada direta na mesa, salto por número, quantidade e
// observação no lançamento, envio incremental à produção, pré-conta, transferir e unir comandas.
// Helpers pdvContext(), makeWaiter() e openTable() ficam em tests/Pest.php.

function salonKitchenPrinter($company, $branch): void
{
    BranchPrinter::create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'station' => 'cozinha',
        'ip_address' => '192.168.0.11', 'port' => 9100, 'paper_width' => 80, 'active' => true,
    ]);
}

/** Vias de impressão da comanda, em ordem de criação. */
function salonPrintJobs(Order $order): \Illuminate\Support\Collection
{
    return PrintJob::withoutGlobalScopes()->where('order_id', $order->id)->orderBy('id')->get();
}

function salonOpenTabOn($component, $table, $product): Order
{
    $component->set('selectedTableId', $table->id)
        ->call('addProduct', $product->id)
        ->assertHasNoErrors();

    return Order::withoutGlobalScopes()
        ->where('restaurant_table_id', $table->id)
        ->where('is_open_tab', true)
        ->latest('id')
        ->firstOrFail();
}

test('mesa com uma comanda entra direto nela; com duas abre a escolha; livre só seleciona a mesa', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $single = openTable($company, $branch, 1);
    $double = openTable($company, $branch, 2);
    $free = openTable($company, $branch, 3);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class);
    $singleTab = salonOpenTabOn($component, $single, $product);
    $component->call('deselectOpenTab');
    salonOpenTabOn($component, $double, $product);
    $component->call('deselectOpenTab');
    $component->set('selectedTableId', $double->id)->set('openingNewTabForTable', true)->call('addProduct', $product->id);
    $component->call('deselectOpenTab');

    $component->call('openTableCard', $single->id)
        ->assertSet('openTabOrderId', $singleTab->id)
        ->assertSet('selectedTableId', $single->id);

    $component->call('deselectOpenTab')
        ->call('openTableCard', $double->id)
        ->assertSet('openTabOrderId', null)
        ->assertSet('selectedTableId', $double->id);

    $component->call('deselectOpenTab')
        ->call('openTableCard', $free->id)
        ->assertSet('openTabOrderId', null)
        ->assertSet('selectedTableId', $free->id);
});

test('salto rápido abre a mesa pelo número (com zero à esquerda) e Shift+Enter do caixa vai direto ao fechamento', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch, 5);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class);
    $tab = salonOpenTabOn($component, $table, $product);
    $component->call('deselectOpenTab');

    $component->call('jumpToTable', '05')
        ->assertSet('openTabOrderId', $tab->id)
        ->assertSet('tableSearch', '');

    $component->call('deselectOpenTab')
        ->call('jumpToTable', '5', true)
        ->assertSet('step', 'payment')
        ->assertSet('closingTabOrderId', $tab->id);
});

test('salto rápido do garçom nunca abre o fechamento, só a mesa', function () {
    ['company' => $company, 'branch' => $branch, 'product' => $product] = pdvContext();
    $waiter = makeWaiter($company, $branch);
    $table = openTable($company, $branch, 9);

    $component = Livewire::actingAs($waiter)->test(TabTerminal::class);
    $tab = salonOpenTabOn($component, $table, $product);
    $component->call('deselectOpenTab');

    $component->call('jumpToTable', '9', true)
        ->assertSet('openTabOrderId', $tab->id)
        ->assertSet('closingTabOrderId', null);
});

test('salto rápido para mesa inexistente avisa e não muda a seleção', function () {
    ['admin' => $admin, 'branch' => $branch, 'company' => $company] = pdvContext();
    openTable($company, $branch, 5);

    $this->actingAs($admin);

    Livewire::test(TabTerminal::class)
        ->call('jumpToTable', '77')
        ->assertDispatched('pdv-toast')
        ->assertSet('selectedTableId', null)
        ->assertSet('openTabOrderId', null);
});

test('lançar com quantidade (3*produto) grava a quantidade, deduz o estoque e soma o total', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch);

    DB::table('branch_product')
        ->where('branch_id', $branch->id)
        ->where('product_id', $product->id)
        ->update(['track_stock' => true, 'quantity' => 10]);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class)
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $product->id, 3)
        ->assertHasNoErrors()
        ->assertDispatched('product-added-to-cart', name: 'Coxinha', quantity: 3, isTab: true);

    $order = Order::withoutGlobalScopes()->firstOrFail();
    expect($order->items()->sole()->quantity)->toBe(3);
    expect((float) $order->total)->toBe(24.0);
    expect((int) DB::table('branch_product')->where('product_id', $product->id)->value('quantity'))->toBe(7);

    // Mais do que o estoque restante é recusado inteiro, sem lançar parte.
    $component->call('addProduct', $product->id, 8)->assertHasErrors('stock');
    expect($order->items()->sole()->quantity)->toBe(3);
});

test('item com observação de preparo vira linha própria e a observação pode ser editada antes do envio', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class)
        ->set('selectedTableId', $table->id)
        ->call('addProduct', $product->id)
        ->call('addProduct', $product->id, 1, 'sem cebola')
        ->call('addProduct', $product->id, 1, 'sem cebola');

    $order = Order::withoutGlobalScopes()->firstOrFail();
    $items = $order->items()->orderBy('id')->get();

    expect($items)->toHaveCount(2);
    expect($items[0]->notes)->toBeNull();
    expect($items[1]->notes)->toBe('sem cebola');
    expect($items[1]->quantity)->toBe(2);

    $component->call('startEditItemNotes', $items[0]->id)
        ->set('editingItemNotesInput', '  bem passado ')
        ->call('saveItemNotes')
        ->assertSet('editingItemNotesId', null);

    expect($items[0]->fresh()->notes)->toBe('bem passado');

    $component->set('notes', 'Cliente alérgico a amendoim')->call('saveTabNotes');
    expect($order->fresh()->notes)->toBe('Cliente alérgico a amendoim');
});

test('envio à produção é incremental: 2º envio leva só o que entrou depois, 3º sem novidade não cria via', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch);
    salonKitchenPrinter($company, $branch);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class);
    $order = salonOpenTabOn($component, $table, $product);
    $component->call('addProduct', $product->id); // 2x na mesma linha
    $component->call('finalizeOrder');

    $item = $order->items()->sole();
    $jobs = salonPrintJobs($order);
    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->station)->toBe('cozinha')
        ->and($jobs[0]->reason)->toBe('tab')
        ->and($jobs[0]->items)->toBe([['item_id' => $item->id, 'qty' => 2]]);
    expect($item->kitchen_sent_quantity)->toBe(2);
    expect($order->fresh()->production_sent_at)->not->toBeNull();

    // Volta pra mesa, lança mais 1 e manda de novo: a via leva só a unidade nova.
    $component->call('openTableCard', $table->id)->call('addProduct', $product->id);
    $component->call('finalizeOrder');

    $jobs = salonPrintJobs($order);
    expect($jobs)->toHaveCount(2)
        ->and($jobs[1]->station)->toBe('cozinha')
        ->and($jobs[1]->reason)->toBe('tab_more')
        ->and($jobs[1]->items)->toBe([['item_id' => $item->id, 'qty' => 1]]);
    expect($item->fresh()->kitchen_sent_quantity)->toBe(3);

    // Nada novo: não cria via, só avisa.
    $component->call('openTableCard', $table->id);
    $component->call('finalizeOrder')->assertDispatched('pdv-toast');
    expect(salonPrintJobs($order))->toHaveCount(2);

    // Reimprimir tudo continua possível.
    $component->call('openTableCard', $table->id)->call('finalizeOrder', true);
    $jobs = salonPrintJobs($order);
    expect($jobs)->toHaveCount(3)->and($jobs[2]->items)->toBeNull()->and($jobs[2]->reason)->toBe('tab');
});

test('via da cozinha do envio incremental imprime só a quantidade nova do item', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch);
    salonKitchenPrinter($company, $branch);

    $bebidas = ProductCategory::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Bebidas', 'active' => true, 'station' => 'bar',
    ]);
    $suco = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'product_category_id' => $bebidas->id,
        'name' => 'Suco de Laranja', 'price' => 6.00, 'active' => true,
    ]);
    DB::table('branch_product')->insert(['branch_id' => $branch->id, 'product_id' => $suco->id, 'available' => 1]);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class);
    $order = salonOpenTabOn($component, $table, $product);
    $component->call('addProduct', $product->id, 4)->call('finalizeOrder');
    $component->call('openTableCard', $table->id)->call('addProduct', $product->id, 2)->call('addProduct', $suco->id);
    $component->call('finalizeOrder');

    $jobs = salonPrintJobs($order);
    expect($jobs)->toHaveCount(2); // sem impressora de bar, o suco não gera via

    $agent = 'tela-cozinha-01';
    $payload = base64_decode($this->postJson(route('admin.print-jobs.claim', $jobs[1]), ['agent' => $agent])
        ->assertOk()->json('payload'));

    expect($payload)->toContain('2x Coxinha')
        ->toContain('ITEM NOVO')
        ->not->toContain('7x Coxinha')
        ->not->toContain('Suco de Laranja');

    // A via do primeiro envio, impressa só agora (atrasada), leva o que foi enviado naquela
    // hora (5), não a comanda de agora (7): senão a cozinha faria 2 coxinhas a mais.
    $first = base64_decode($this->postJson(route('admin.print-jobs.claim', $jobs[0]), ['agent' => $agent])
        ->assertOk()->json('payload'));
    expect($first)->toContain('5x Coxinha')
        ->not->toContain('7x Coxinha')
        ->not->toContain('ITEM NOVO')
        ->not->toContain('Suco de Laranja');
});

test('diminuir item já enviado não deixa contador de envio acima da quantidade', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch);
    salonKitchenPrinter($company, $branch);

    $this->actingAs($admin);
    Event::fake([TabOrderSentToProduction::class]);

    $component = Livewire::test(TabTerminal::class);
    $order = salonOpenTabOn($component, $table, $product);
    $component->call('addProduct', $product->id, 2)->call('finalizeOrder');

    $item = $order->items()->sole();
    expect($item->kitchen_sent_quantity)->toBe(3);

    $component->call('openTableCard', $table->id)->call('adjustLastTabItem', -1);
    expect($item->fresh()->quantity)->toBe(2);
    expect($item->fresh()->kitchen_sent_quantity)->toBe(2);

    $component->call('adjustLastTabItem', 1);
    expect($item->fresh()->quantity)->toBe(3);
    expect($item->fresh()->pendingQuantityForStation('cozinha'))->toBe(1);
});

test('pré-conta marca conta pedida, manda imprimir a conferência e aparece no filtro do salão', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $asked = openTable($company, $branch, 1);
    $other = openTable($company, $branch, 2);
    openTable($company, $branch, 3);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class);
    $tab = salonOpenTabOn($component, $asked, $product);
    $component->call('requestBill')
        ->assertDispatched('tab-prebill-print', orderId: $tab->id,
            fallbackUrl: route('admin.orders.receipt', ['order' => $tab->id]));
    $component->call('deselectOpenTab');
    salonOpenTabOn($component, $other, $product);
    $component->call('deselectOpenTab');

    expect($tab->fresh()->bill_requested_at)->not->toBeNull();

    $component->set('tableStatusFilter', 'bill_requested');
    expect($component->get('filteredTables')->pluck('number')->all())->toBe([1]);

    $component->set('tableStatusFilter', 'free');
    expect($component->get('filteredTables')->pluck('number')->all())->toBe([3]);

    $component->set('tableStatusFilter', 'all')->set('tableSearch', '2');
    expect($component->get('filteredTables')->pluck('number')->all())->toBe([2]);

    $summary = $component->get('salonSummary');
    expect($summary['occupied_tables'])->toBe(2);
    expect($summary['bill_requested_tables'])->toBe(1);
    expect($summary)->not->toHaveKey('open_total');
    $component->call('deselectOpenTab')->assertDontSee('Em aberto:');

    $component->call('clearBillRequest', $tab->id);
    expect($tab->fresh()->bill_requested_at)->toBeNull();
});

test('pré-conta impressa sai como conferência, sem valor fiscal', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch);
    BranchPrinter::create([
        'company_id' => $company->id, 'branch_id' => $branch->id, 'station' => 'geral',
        'ip_address' => '192.168.0.10', 'port' => 9100, 'paper_width' => 80, 'active' => true,
    ]);

    $this->actingAs($admin);

    $order = salonOpenTabOn(Livewire::test(TabTerminal::class), $table, $product);
    config()->set('pdv.tab_payments.enabled', true);
    $session = \App\Models\PdvCashSession::withoutGlobalScopes()
        ->where('user_id', $admin->id)->whereNull('closed_at')->firstOrFail();
    app(\App\Services\Pdv\TabPaymentService::class)
        ->receiveManual($order, 'cash', 3, 3, null, $session, $admin);

    $payload = base64_decode($this->get(route('admin.pdv.print.receipt', [
        'order' => $order->id, 'station' => 'geral',
    ]))->assertOk()->json('payload'));

    expect($payload)->toContain('CONFERENCIA DE CONTA')
        ->toContain('Sem valor fiscal')
        ->toContain('Ja pago')
        ->toContain('SALDO');
});

test('transferir comanda muda a mesa e mantém o nome do cliente no rótulo', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $from = openTable($company, $branch, 4);
    $to = openTable($company, $branch, 8);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class)
        ->set('selectedTableId', $from->id)
        ->set('tabCustomerName', 'João');
    $component->call('addProduct', $product->id);
    $tab = Order::withoutGlobalScopes()->firstOrFail();
    expect($tab->table_label)->toBe('Mesa 4 · João');

    $component->call('openTransferMergeModal')
        ->set('transferTargetTableId', $from->id)
        ->call('transferActiveTab')
        ->assertHasErrors('transferTargetTableId');

    $component->set('transferTargetTableId', $to->id)
        ->call('transferActiveTab')
        ->assertHasNoErrors()
        ->assertSet('showTransferMergeModal', false)
        ->assertSet('selectedTableId', $to->id);

    $tab->refresh();
    expect($tab->restaurant_table_id)->toBe($to->id);
    expect($tab->table_label)->toBe('Mesa 8 · João');
});

test('unir comandas junta os itens na destino, encerra a origem e não mexe no estoque', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $a = openTable($company, $branch, 1);
    $b = openTable($company, $branch, 2);

    DB::table('branch_product')
        ->where('branch_id', $branch->id)
        ->where('product_id', $product->id)
        ->update(['track_stock' => true, 'quantity' => 20]);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class);
    $target = salonOpenTabOn($component, $a, $product);
    $component->call('deselectOpenTab');
    $source = salonOpenTabOn($component, $b, $product);
    $component->call('addProduct', $product->id, 2, 'sem sal');

    $stockBefore = (int) DB::table('branch_product')->where('product_id', $product->id)->value('quantity');
    expect($stockBefore)->toBe(16);

    $component->call('openTransferMergeModal')
        ->set('mergeTargetOrderId', $target->id)
        ->call('mergeActiveTabIntoTarget')
        ->assertHasNoErrors()
        ->assertSet('openTabOrderId', $target->id);

    $source->refresh();
    $target->refresh();

    expect($source->is_open_tab)->toBeFalse();
    expect($source->status)->toBe('cancelled');
    expect((float) $source->total)->toBe(0.0);
    expect(OrderItem::where('order_id', $source->id)->count())->toBe(0);

    $items = OrderItem::where('order_id', $target->id)->orderBy('id')->get();
    expect($items)->toHaveCount(2);
    expect($items->firstWhere('notes', null)->quantity)->toBe(2);
    expect($items->firstWhere('notes', 'sem sal')->quantity)->toBe(2);
    expect((float) $target->total)->toBe(32.0);

    expect((int) DB::table('branch_product')->where('product_id', $product->id)->value('quantity'))->toBe($stockBefore);
});

test('não une nem transfere para comanda ou mesa de outra filial', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch, 1);

    $otherBranch = Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Centro', 'address' => 'Rua B, 2', 'city' => 'SP', 'active' => true,
    ]);
    $otherTable = openTable($company, $otherBranch, 2);
    $foreignTab = Order::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'branch_id' => $otherBranch->id,
        'customer_id' => \App\Models\Customer::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'name' => 'Mesa', 'phone' => 'pdv-guest-x',
        ])->id,
        'subtotal' => 8, 'total' => 8, 'fee' => 0, 'net_value' => 8,
        'status' => 'pending', 'payment_method' => '', 'order_type' => 'pdv',
        'is_open_tab' => true, 'table_label' => 'Mesa 2', 'restaurant_table_id' => $otherTable->id,
    ]);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class);
    $tab = salonOpenTabOn($component, $table, $product);

    $component->call('openTransferMergeModal')
        ->set('mergeTargetOrderId', $foreignTab->id)
        ->call('mergeActiveTabIntoTarget')
        ->assertHasErrors('mergeTargetOrderId');

    $component->set('transferTargetTableId', $otherTable->id)
        ->call('transferActiveTab')
        ->assertHasErrors('transferTargetTableId');

    expect($tab->fresh()->is_open_tab)->toBeTrue();
    expect($tab->fresh()->restaurant_table_id)->toBe($table->id);
    expect($foreignTab->fresh()->items()->count())->toBe(0);
});

test('busca ignora o prefixo de quantidade e põe primeiro o nome que começa com o termo', function () {
    ['admin' => $admin, 'branch' => $branch, 'company' => $company, 'category' => $category] = pdvContext();

    foreach ([['Combo com Refrigerante', 0], ['Refrigerante lata', 5]] as [$name, $sort]) {
        $p = Product::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'product_category_id' => $category->id,
            'name' => $name, 'price' => 7, 'active' => true, 'sort_order' => $sort,
        ]);
        DB::table('branch_product')->insert(['branch_id' => $branch->id, 'product_id' => $p->id, 'available' => 1]);
    }

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class)->set('search', '3*refri');

    expect($component->get('products')->pluck('name')->all())->toBe(['Refrigerante lata', 'Combo com Refrigerante']);
});

test('card da mesa conta unidades, não linhas, e sair da mesa avisa a tela para fechar a comanda do celular', function () {
    ['admin' => $admin, 'product' => $product, 'branch' => $branch, 'company' => $company] = pdvContext();
    $table = openTable($company, $branch, 8);

    $this->actingAs($admin);

    $component = Livewire::test(TabTerminal::class);
    $tab = salonOpenTabOn($component, $table, $product);
    $component->call('addProduct', $product->id, 2);

    expect($tab->items()->count())->toBe(1);
    expect((int) $component->instance()->openTabs->firstWhere('id', $tab->id)->items_quantity)->toBe(3);

    $component->call('deselectOpenTab')
        ->assertDispatched('pdv-tab-deselected')
        ->assertSee('3 itens');
});
