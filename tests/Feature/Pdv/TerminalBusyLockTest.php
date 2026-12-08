<?php

use App\Contracts\CardTerminalGatewayInterface;
use App\Exceptions\KioskOrderException;
use App\Livewire\Admin\Pdv\Terminal;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PdvCashSession;
use App\Models\User;
use App\Services\Kiosk\KioskOrderService;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Fakes\FakeCardTerminalGateway;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Kiosk/helpers.php';

/** Mesma maquininha atendendo o totem e o PDV da filial. */
beforeEach(function () {
    $this->gateway = new FakeCardTerminalGateway;
    app()->instance(CardTerminalGatewayInterface::class, $this->gateway);
    kioskPlainPrint();

    $this->ctx = kioskWithCard();
    $admin = User::factory()->create(['is_super_admin' => true]);
    PdvCashSession::withoutGlobalScopes()->create([
        'company_id' => $this->ctx['company']->id,
        'branch_id' => $this->ctx['branch']->id,
        'user_id' => $admin->id,
        'opening_amount' => 0,
    ]);
    $this->actingAs($admin);
});

function busyPdvSale(): \Livewire\Features\SupportTesting\Testable
{
    return Livewire::test(Terminal::class)
        ->call('addProduct', test()->ctx['product']->id)
        ->call('proceedToPayment')
        ->set('paymentMethod', 'credit_card')
        ->call('processOrder');
}

function busyKioskSale(): array
{
    return app(KioskOrderService::class)->place(test()->ctx['kiosk'], kioskCart(test()->ctx), 'card', 'credit');
}

test('PDV não envia cobrança enquanto a maquininha está com a do totem, nem deixa pedido para trás', function () {
    busyKioskSale();

    busyPdvSale()
        ->assertHasErrors(['order'])
        ->assertSee('outra cobrança em andamento')
        ->assertSet('step', 'payment');

    expect(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1)
        ->and($this->gateway->payments)->toHaveCount(1);
});

test('totem não envia cobrança enquanto a maquininha está com a do PDV, nem deixa pedido para trás', function () {
    busyPdvSale()->assertSet('step', 'awaiting_terminal');

    expect(fn () => busyKioskSale())->toThrow(KioskOrderException::class, 'A maquininha está indisponível');

    expect(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1)
        ->and($this->gateway->payments)->toHaveCount(1);
});

test('máquina ocupada entre a conferência e a cobrança cancela o pedido recém-criado', function () {
    $service = Mockery::mock(CardTerminalPaymentService::class, [$this->gateway])->makePartial();
    // A conferência antes do pedido passa; a de dentro da trava já encontra a cobrança do outro canal.
    $service->shouldReceive('isBusy')->andReturn(false, true);
    app()->instance(CardTerminalPaymentService::class, $service);

    busyPdvSale()->assertHasErrors(['order'])->assertSet('step', 'payment')->assertSet('terminalOrderId', null);

    expect(Order::withoutGlobalScopes()->sole()->status)->toBe('cancelled')
        ->and(Payment::query()->count())->toBe(0)
        ->and($this->gateway->payments)->toBeEmpty();
});

test('maquininha volta a aceitar cobrança quando a anterior não está mais na tela dela', function (array $state) {
    busyKioskSale();
    Payment::query()->sole()->update($state);

    busyPdvSale()->assertHasNoErrors()->assertSet('step', 'awaiting_terminal');

    expect($this->gateway->payments)->toHaveCount(2);
})->with([
    'aprovada' => [['status' => 'paid', 'terminal_status' => 'approved']],
    'recusada' => [['status' => 'failed', 'terminal_status' => 'declined']],
    'remoção pedida' => [['terminal_status' => 'cancel_requested', 'terminal_message' => Payment::TERMINAL_REMOVAL_REQUESTED]],
    'em revisão' => [['terminal_status' => 'needs_review']],
]);

test('cobrança ainda na máquina segura o outro canal em qualquer etapa', function (string $state) {
    busyKioskSale();
    Payment::query()->sole()->update(['terminal_status' => $state]);

    busyPdvSale()->assertHasErrors(['order']);

    expect($this->gateway->payments)->toHaveCount(1);
})->with(['sending', 'sent', 'queued', Payment::TERMINAL_RECEIVED, 'cancel_requested']);
