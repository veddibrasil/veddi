<?php

use App\DTOs\CardPaymentDetails;
use App\Exceptions\CardTerminalBusyException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\PdvPaymentException;
use App\Models\Company;
use App\Models\Order;
use App\Models\PaymentTerminal;
use App\Models\PdvCashSession;
use App\Models\User;
use App\Services\Order\StockService;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use App\Services\Pdv\TabPaymentService;
use Illuminate\Support\Facades\DB;

$app = require __DIR__.'/../../Support/isolated-console.php';
$fixture = json_decode(file_get_contents(getenv('SC').'/fixtures.json'), true, flags: JSON_THROW_ON_ERROR);
app()->instance('current.company', Company::findOrFail($fixture['company']));
$scenario = $argv[1];
$actor = (int) $argv[2];
$orderIndex = match ($scenario) {
    'stock' => $actor,
    'terminal' => 2 + $actor,
    'balance' => 4,
};
$order = Order::withoutGlobalScopes()->findOrFail($fixture['orders'][$orderIndex]);
$terminal = PaymentTerminal::withoutGlobalScopes()->findOrFail($fixture['terminal']);
$session = PdvCashSession::withoutGlobalScopes()->findOrFail($fixture['sessions'][$actor]);
$user = User::findOrFail($fixture['users'][$actor]);
$barrier = getenv('SC').'/'.$scenario;
file_put_contents($barrier.'.ready-'.$actor, 'ready');
$deadline = microtime(true) + 20;
while (! is_file($barrier.'.go')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Concurrency barrier timed out.');
    }
    usleep(10000);
}
try {
    DB::transaction(function () use ($scenario, $order, $terminal, $session, $user) {
        // No database reads before the first lock: preserve the production transaction boundaries.
        if ($scenario === 'stock') {
            app(StockService::class)->deductForOrder($order);
        } elseif ($scenario === 'terminal') {
            app(CardTerminalPaymentService::class)->open(
                $order, $terminal,
                new CardPaymentDetails('credit'), 8,
            );
        } elseif ($scenario === 'balance') {
            app(TabPaymentService::class)->receiveManual(
                $order, 'cash', 8, 8, null, $session, $user,
            );
        } else {
            throw new RuntimeException('Unknown race scenario.');
        }
        // Keep the successful transaction open so the competing process waits on its row lock.
        usleep(300000);
    });
    echo json_encode(['result' => 'accepted']);
} catch (CardTerminalBusyException|InsufficientStockException|PdvPaymentException $exception) {
    echo json_encode(['result' => 'rejected', 'exception' => $exception::class, 'message' => $exception->getMessage()]);
}
