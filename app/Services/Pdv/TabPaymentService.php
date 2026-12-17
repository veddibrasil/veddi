<?php

namespace App\Services\Pdv;

use App\DTOs\CardPaymentDetails;
use App\Exceptions\PdvPaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Models\PdvAuditLog;
use App\Models\PdvCashSession;
use App\Models\User;
use App\Services\Payment\PaymentOrchestrator;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TabPaymentService
{
    private const MANUAL_METHODS = ['cash', 'pix_manual', 'card_machine'];

    /** Status em que a comanda aberta ainda recebe pagamento: o pendente e as etapas de produção. */
    public const RECEIVABLE_TAB_STATUSES = ['pending', 'preparing', 'ready', 'out_for_delivery', 'delivered'];

    public function enabledFor(Order $order): bool
    {
        if (! config('pdv.tab_payments.enabled', false)) {
            return false;
        }

        $companies = config('pdv.tab_payments.company_ids', []);

        return $companies === [] || in_array((int) $order->company_id, array_map('intval', $companies), true);
    }

    public function receiveManual(
        Order $order,
        string $method,
        float $amount,
        ?float $cashReceived,
        ?CardPaymentDetails $card,
        PdvCashSession $session,
        User $user,
        array $itemSelections = [],
        ?string $payerName = null,
        ?string $receiptToken = null,
    ): Payment {
        return DB::transaction(function () use ($order, $method, $amount, $cashReceived, $card, $session, $user, $itemSelections, $payerName, $receiptToken) {
            $locked = $this->lockAndValidate($order, $session, $user);
            $token = $receiptToken ? hash('sha256', 'tab-receipt'.$locked->id.$receiptToken) : null;
            if ($token && $existing = $locked->payments()->where('payment_token', $token)->first()) {
                return $existing;
            }
            $this->assertManualMethod($method, $card);
            $this->assertReceivable($locked, $amount);
            $receipt = $this->itemReceipt($locked, $amount, $itemSelections, $payerName);

            if ($method === 'cash' && $cashReceived !== null && $cashReceived + 0.009 < $amount) {
                throw new PdvPaymentException('Valor recebido em dinheiro é menor que o pagamento.');
            }

            return $locked->payments()->create([
                ...$receipt,
                'pdv_cash_session_id' => $session->id,
                'received_by' => $user->id,
                'payment_gateway' => $method,
                'amount' => round($amount, 2),
                'pix_fee' => 0,
                'status' => 'paid',
                'paid_at' => now(),
                'origin' => 'pdv_tab',
                'payment_token' => $token ?? hash('sha256', 'tab'.$locked->id.Str::uuid()),
                ...($card?->toPaymentAttributes() ?? []),
            ]);
        });
    }

    public function startTerminalCharge(
        Order $order,
        PaymentTerminal $terminal,
        CardPaymentDetails $details,
        float $amount,
        PdvCashSession $session,
        User $user,
        array $itemSelections = [],
        ?string $payerName = null,
        ?string $receiptToken = null,
    ): Payment {
        $terminalService = app(CardTerminalPaymentService::class);

        [$payment, $created] = DB::transaction(function () use ($terminalService, $order, $terminal, $details, $amount, $session, $user, $itemSelections, $payerName, $receiptToken) {
            $terminalService->lockTerminal($terminal->id);
            $locked = $this->lockAndValidate($order, $session, $user);
            $token = $receiptToken ? hash('sha256', 'tab-receipt'.$locked->id.$receiptToken) : null;
            if ($token && $existing = $locked->payments()->where('payment_token', $token)->first()) {
                return [$existing, false];
            }
            $this->assertReceivable($locked, $amount);
            $receipt = $this->itemReceipt($locked, $amount, $itemSelections, $payerName);

            $payment = $terminalService->open(
                $locked,
                $terminal,
                $details,
                $amount,
                'pdv_tab',
                $session->id,
                $user->id,
            );
            $payment->update([...$receipt, ...($token ? ['payment_token' => $token] : [])]);

            return [$payment, true];
        });

        return $created ? $terminalService->send($payment, $terminal, $details) : $payment;
    }

    private function itemReceipt(Order $order, float $amount, array $selections, ?string $payerName): array
    {
        if ($payerName !== null && mb_strlen($payerName) > 80) {
            throw new PdvPaymentException('O nome de quem paga deve ter até 80 caracteres.');
        }
        $allocations = $selections === [] ? null : app(TabItemPaymentService::class)->quote($order, $selections);
        if ($allocations !== null && array_sum(array_column($allocations, 'amount_cents')) !== (int) round($amount * 100)) {
            throw new PdvPaymentException('O saldo mudou. Confira os produtos e confirme novamente.');
        }

        return ['tab_item_allocations' => $allocations, 'tab_payer_name' => filled($payerName) ? trim($payerName) : null];
    }

    public function voidManual(Payment $payment, string $reason, User $user): Payment
    {
        return DB::transaction(function () use ($payment, $reason, $user) {
            $locked = Payment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $order = Order::withoutGlobalScopes()->whereKey($locked->order_id)->lockForUpdate()->firstOrFail();
            $session = PdvCashSession::withoutGlobalScopes()->whereKey($locked->pdv_cash_session_id)->lockForUpdate()->first();

            if (! $order->is_open_tab || $locked->origin !== 'pdv_tab' || $locked->status !== 'paid'
                || ! in_array($locked->payment_gateway, self::MANUAL_METHODS, true)) {
                throw new PdvPaymentException('Este pagamento não pode ser desfeito.');
            }
            if (! $session || ! $session->isOpen() || (int) $session->user_id !== (int) $user->id) {
                throw new PdvPaymentException('Somente o caixa que recebeu pode desfazer com a sessão aberta.');
            }
            if (trim($reason) === '') {
                throw new PdvPaymentException('Informe o motivo para desfazer o pagamento.');
            }

            $locked->update(['status' => 'cancelled']);
            PdvAuditLog::create([
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'pdv_cash_session_id' => $session->id,
                'order_id' => $order->id,
                'user_id' => $user->id,
                'action' => 'tab_payment_voided',
                'amount' => $locked->amount,
                'reason' => trim($reason),
                'metadata' => ['payment_id' => $locked->id],
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Grava o saldo manual restante e encerra a comanda. Cobranças integradas são iniciadas
     * separadamente e só chegam aqui depois de aprovadas.
     *
     * @param  array<int, array{method: string, amount: float, cash_received?: float, card?: array<string, mixed>|null}>  $finalParts
     */
    public function close(Order $order, array $finalParts, PdvCashSession $session, User $user): Order
    {
        return DB::transaction(function () use ($order, $finalParts, $session, $user) {
            $locked = $this->lockAndValidate($order, $session, $user, allowExisting: true);

            if ($locked->tabPendingAmount() > 0) {
                throw new PdvPaymentException('Aguarde a cobrança em andamento antes de fechar a comanda.');
            }

            if ($locked->payments()->where('origin', 'pdv_tab')->where('status', 'paid')
                ->whereIn('terminal_status', [Payment::TERMINAL_AMOUNT_MISMATCH, 'needs_review'])->exists()) {
                throw new PdvPaymentException('Há pagamento da maquininha aguardando conciliação. Resolva antes de fechar a comanda.');
            }

            $balance = $locked->tabBalance();
            $sum = round(array_sum(array_map(fn (array $part) => (float) ($part['amount'] ?? 0), $finalParts)), 2);
            if (abs($sum - $balance) > 0.01) {
                throw new PdvPaymentException('A soma dos pagamentos não bate com o saldo da comanda.');
            }

            if ($balance > 0) {
                $results = app(PaymentOrchestrator::class)->processSplit(
                    $locked,
                    $finalParts,
                    $balance,
                    $session->id,
                    $user->id,
                );
                Payment::whereIn('id', array_column($results, 'id'))->update(['origin' => 'pdv_tab']);
            }

            $paid = $locked->payments()->where('status', 'paid')->get(['payment_gateway', 'card_type']);
            $locked->update([
                'status' => 'paid',
                'is_open_tab' => false,
                'pdv_cash_session_id' => $session->id,
                'payment_method' => $paid->count() !== 1
                    ? 'split'
                    : $this->orderMethod($paid->first()),
            ]);

            return $locked->fresh();
        });
    }

    public function assertTotalCoversPaid(Order $order, float $newTotal): void
    {
        if (round($newTotal, 2) + 0.009 < $order->tabPaidAmount()) {
            throw new PdvPaymentException('O novo total não pode ficar abaixo do valor já pago. Estorne ou desfaça um pagamento primeiro.');
        }
        if ($order->tabPendingAmount() > 0) {
            throw new PdvPaymentException('Aguarde a cobrança em andamento antes de alterar a comanda.');
        }
    }

    private function lockAndValidate(Order $order, PdvCashSession $session, User $user, bool $allowExisting = false): Order
    {
        $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();

        if (! $this->enabledFor($locked) && ! ($allowExisting && $locked->hasTabPayments())) {
            throw new PdvPaymentException('Pagamento parcial de comanda não está habilitado para esta empresa.');
        }
        // Cozinha/bar avançam a comanda (preparando, pronto, entregue à mesa) sem fechá-la:
        // ela continua recebível até ser paga ou cancelada.
        if (! $locked->is_open_tab || ! in_array($locked->status, self::RECEIVABLE_TAB_STATUSES, true)) {
            throw new PdvPaymentException('A comanda precisa estar aberta.');
        }
        if (! $session->isOpen() || (int) $session->company_id !== (int) $locked->company_id
            || (int) $session->branch_id !== (int) $locked->branch_id
            || (int) $session->user_id !== (int) $user->id) {
            throw new PdvPaymentException('Abra o caixa desta filial para receber a comanda.');
        }

        return $locked;
    }

    private function assertReceivable(Order $order, float $amount): void
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new PdvPaymentException('Informe um valor maior que zero.');
        }
        if ($order->tabPendingAmount() > 0) {
            throw new PdvPaymentException('Já existe uma cobrança em andamento nesta comanda.');
        }
        if ($amount > $order->tabAvailableAmount() + 0.009) {
            throw new PdvPaymentException('O valor excede o saldo disponível da comanda.');
        }
    }

    private function assertManualMethod(string $method, ?CardPaymentDetails $card): void
    {
        if (! in_array($method, self::MANUAL_METHODS, true)) {
            throw new PdvPaymentException('Forma de pagamento manual inválida.');
        }
        if ($method === 'card_machine' && ! $card) {
            throw new PdvPaymentException('Informe os dados do cartão.');
        }
    }

    private function orderMethod(Payment $payment): string
    {
        return match ($payment->payment_gateway) {
            'cash' => 'cash',
            'pix_manual' => 'pix',
            'connecttef' => $payment->card_type === 'pix' ? 'pix' : 'credit_card',
            'card_machine' => 'credit_card',
            default => 'split',
        };
    }
}
