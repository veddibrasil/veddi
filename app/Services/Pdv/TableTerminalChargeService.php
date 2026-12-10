<?php

namespace App\Services\Pdv;

use App\DTOs\CardPaymentDetails;
use App\Events\OrderStatusUpdated;
use App\Exceptions\PdvPaymentException;
use App\Jobs\IssueFiscalNote;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Models\PdvCashSession;
use App\Models\User;
use App\Services\Fiscal\FiscalConfigResolver;
use App\Services\Fiscal\FiscalEmissionPolicy;
use App\Services\Order\OrderService;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Uma operação física no terminal, com parcelas contábeis por comanda. */
class TableTerminalChargeService
{
    /** Preview uses the same one-time table fees as collection, preserving each tab's discount. */
    public function itemBalances(\Illuminate\Support\Collection $orders, float $serviceFee, float $couvertFee): array
    {
        $first = $orders->first();
        if (! $first) {
            return [];
        }
        $settlementId = $orders->first(fn (Order $order) => $order->pdv_table_settlement_id)?->pdv_table_settlement_id;
        $applied = $orders->contains(fn (Order $order) => $order->hasTabPayments())
            || $this->settlementHasPaidPayment($settlementId, $first->company_id, $first->branch_id);

        return $orders->values()->mapWithKeys(fn (Order $order, int $index) => [
            $order->id => $applied ? (int) round($order->tabAvailableAmount() * 100)
                : max(0, (int) round((max(0, (float) $order->subtotal - (float) $order->manual_discount
                    + ($index === 0 ? $serviceFee + $couvertFee : 0)) - $order->tabPaidAmount() - $order->tabPendingAmount()) * 100)),
        ])->all();
    }

    private function settlementHasPaidPayment(?string $settlementId, int $companyId, int $branchId): bool
    {
        return $settlementId !== null && Order::withoutGlobalScopes()
            ->where('company_id', $companyId)->where('branch_id', $branchId)
            ->where('pdv_table_settlement_id', $settlementId)
            ->whereHas('payments', fn ($query) => $query->where('origin', 'pdv_tab')->where('status', 'paid'))
            ->exists();
    }

    /** Recebe apenas a pessoa atual; o restante continua aberto para outra forma de pagamento. */
    public function receiveCash(
        int $tableId,
        int $companyId,
        int $branchId,
        float $amount,
        PdvCashSession $session,
        User $user,
        float $serviceFee,
        float $couvertFee,
    ): void {
        $this->receiveManual($tableId, $companyId, $branchId, $amount, $session, $user, $serviceFee, $couvertFee, 'cash');
    }

    public function receiveManual(
        int $tableId,
        int $companyId,
        int $branchId,
        float $amount,
        PdvCashSession $session,
        User $user,
        float $serviceFee,
        float $couvertFee,
        string $method,
        ?CardPaymentDetails $card = null,
        array $itemSelections = [],
        ?string $payerName = null,
        ?string $receiptToken = null,
    ): void {
        DB::transaction(function () use ($tableId, $companyId, $branchId, $amount, $session, $user, $serviceFee, $couvertFee, $method, $card, $itemSelections, $payerName, $receiptToken) {
            $session = PdvCashSession::withoutGlobalScopes()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $token = $this->receiptToken($tableId, $companyId, $branchId, $receiptToken);
            if ((int) $session->company_id !== $companyId || (int) $session->branch_id !== $branchId
                || (int) $session->user_id !== (int) $user->id || ! $session->isOpen()) {
                throw new PdvPaymentException('Abra o caixa desta filial antes de receber a mesa.');
            }
            if ($token && $existing = $this->existingReceipt($token, $companyId, $branchId, $tableId)) {
                if ($existing->origin !== 'pdv_tab') {
                    throw new PdvPaymentException('Esta tentativa já possui uma cobrança na maquininha. Confira o resultado antes de receber novamente.');
                }

                return;
            }

            $orders = Order::withoutGlobalScopes()->where('company_id', $companyId)
                ->where('branch_id', $branchId)->where('restaurant_table_id', $tableId)
                ->where('is_open_tab', true)->orderBy('id')->lockForUpdate()->get();
            if ($orders->isEmpty() || $orders->contains(fn (Order $order) => ! app(TabPaymentService::class)->enabledFor($order))) {
                throw new PdvPaymentException('Comandas da mesa não disponíveis para pagamento parcial.');
            }
            $existingSettlementId = $orders->first(fn (Order $order) => $order->pdv_table_settlement_id)?->pdv_table_settlement_id;
            $settlementId = $existingSettlementId ?? (string) Str::uuid();
            $feesAlreadyApplied = $orders->contains(fn (Order $order) => $order->hasTabPayments())
                || $this->settlementHasPaidPayment($existingSettlementId, $companyId, $branchId);
            foreach ($orders as $index => $order) {
                if ($order->tabPendingAmount() > 0) {
                    throw new PdvPaymentException('Resolva as cobranças pendentes antes de receber a mesa.');
                }
                if (! $feesAlreadyApplied) {
                    app(OrderService::class)->applyGroupFeesToOrder($order, $index === 0 ? $serviceFee : 0, $index === 0 ? $couvertFee : 0, $itemSelections !== []);
                }
                $order->update(['pdv_table_settlement_id' => $settlementId]);
            }

            $quotes = $itemSelections === [] ? [] : app(TabItemPaymentService::class)->quoteTable($orders, $itemSelections);
            $this->assertItemAmount($quotes, $amount, $payerName);
            $remaining = (int) round($amount * 100);
            $balance = $orders->sum(fn (Order $order) => (int) round($order->fresh()->tabBalance() * 100));
            if ($remaining <= 0 || $remaining > $balance) {
                throw new PdvPaymentException('Informe um valor maior que zero e até o saldo da mesa.');
            }

            $firstReceipt = true;
            foreach ($orders as $order) {
                $part = $quotes !== [] ? array_sum(array_column($quotes[$order->id] ?? [], 'amount_cents'))
                    : min($remaining, (int) round($order->fresh()->tabBalance() * 100));
                if ($part > 0) {
                    $payment = app(TabPaymentService::class)->receiveManual(
                        $order, $method, $part / 100, $part / 100, $card, $session, $user,
                        $itemSelections[$order->id] ?? [], $payerName,
                    );
                    if ($token) {
                        $payment->update(['payment_token' => $firstReceipt ? $token : hash('sha256', $token.'-'.$order->id)]);
                    }
                    $firstReceipt = false;
                    $remaining -= $part;
                }
                if ($order->fresh()->tabBalance() <= 0) {
                    app(TabPaymentService::class)->close($order, [], $session, $user);
                }
            }
        });
    }

    public function start(
        int $tableId,
        int $companyId,
        int $branchId,
        PaymentTerminal $terminal,
        CardPaymentDetails $details,
        PdvCashSession $session,
        User $user,
        float $serviceFee,
        float $couvertFee,
        ?int $customerId = null,
        ?array $fiscalRecipient = null,
        ?string $fiscalPreference = null,
        bool $issueFiscalNote = false,
        ?string $fiscalModel = null,
        ?float $requestedAmount = null,
        array $itemSelections = [],
        ?string $payerName = null,
        ?string $receiptToken = null,
    ): Payment {
        $terminalService = app(CardTerminalPaymentService::class);

        [$charge, $created] = DB::transaction(function () use ($tableId, $companyId, $branchId, $terminal, $details, $session, $user, $serviceFee, $couvertFee, $customerId, $fiscalRecipient, $fiscalPreference, $issueFiscalNote, $fiscalModel, $requestedAmount, $terminalService, $itemSelections, $payerName, $receiptToken) {
            // A máquina é travada antes de ler pedidos, como nas cobranças individuais.
            $terminalService->lockTerminal($terminal->id);
            $session = PdvCashSession::withoutGlobalScopes()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $token = $this->receiptToken($tableId, $companyId, $branchId, $receiptToken);
            $terminal = PaymentTerminal::withoutGlobalScopes()->whereKey($terminal->id)->firstOrFail();
            if ((int) $terminal->company_id !== $companyId
                || ($terminal->branch_id !== null && (int) $terminal->branch_id !== $branchId)) {
                throw new PdvPaymentException('A maquininha não pertence a esta filial.');
            }
            if ((int) $session->company_id !== $companyId || (int) $session->branch_id !== $branchId
                || (int) $session->user_id !== (int) $user->id || ! $session->isOpen()) {
                throw new PdvPaymentException('Abra o caixa desta filial antes de cobrar a mesa.');
            }
            if ($token && $existing = $this->existingReceipt($token, $companyId, $branchId, $tableId)) {
                if ($existing->origin !== 'pdv_table') {
                    throw new PdvPaymentException('Esta tentativa já foi recebida manualmente. Atualize o saldo antes de cobrar novamente.');
                }

                return [$existing, false];
            }

            $orders = Order::withoutGlobalScopes()
                ->where('company_id', $companyId)->where('branch_id', $branchId)
                ->where('restaurant_table_id', $tableId)->where('is_open_tab', true)
                ->orderBy('id')->lockForUpdate()->get();
            if ($orders->isEmpty() || $orders->contains(fn (Order $order) => ! app(TabPaymentService::class)->enabledFor($order))) {
                throw new PdvPaymentException('Comandas da mesa não disponíveis para cobrança integrada.');
            }

            $existingSettlementId = $orders->first(fn (Order $order) => $order->pdv_table_settlement_id)?->pdv_table_settlement_id;
            $settlementId = $existingSettlementId ?? (string) Str::uuid();
            $feesAlreadyApplied = $orders->contains(fn (Order $order) => $order->hasTabPayments())
                || $this->settlementHasPaidPayment($existingSettlementId, $companyId, $branchId);
            foreach ($orders as $index => $order) {
                if ($order->tabPendingAmount() > 0 || $order->payments()->where('origin', 'pdv_tab')->where('status', 'paid')
                    ->whereIn('terminal_status', [Payment::TERMINAL_AMOUNT_MISMATCH, 'needs_review'])->exists()) {
                    throw new PdvPaymentException('Resolva as cobranças pendentes antes de cobrar a mesa.');
                }
                if (! $feesAlreadyApplied) {
                    app(OrderService::class)->applyGroupFeesToOrder($order, $index === 0 ? $serviceFee : 0, $index === 0 ? $couvertFee : 0, $itemSelections !== []);
                }
                $order->update(['pdv_table_settlement_id' => $settlementId]);
                if ($customerId || $fiscalRecipient !== null) {
                    $order->update([
                        ...($customerId ? ['customer_id' => $customerId] : []),
                        ...($fiscalRecipient !== null ? ['fiscal_recipient' => $fiscalRecipient, 'fiscal_document_preference' => $fiscalPreference] : []),
                    ]);
                }
            }

            $amounts = $orders->mapWithKeys(fn (Order $order) => [$order->id => (int) round($order->fresh()->tabBalance() * 100)]);
            if ($amounts->sum() <= 0) {
                throw new PdvPaymentException('A mesa já está paga. Feche as comandas sem nova cobrança.');
            }

            $requestedCents = $requestedAmount === null ? $amounts->sum() : (int) round($requestedAmount * 100);
            if ($requestedCents <= 0 || $requestedCents > $amounts->sum()) {
                throw new PdvPaymentException('Informe um valor maior que zero e até o saldo da mesa.');
            }

            $quotes = $itemSelections === [] ? [] : app(TabItemPaymentService::class)->quoteTable($orders, $itemSelections);
            $this->assertItemAmount($quotes, $requestedCents / 100, $payerName);
            $remaining = $requestedCents;
            $allocations = $amounts->map(function (int $balance) use (&$remaining) {
                $allocated = min($balance, $remaining);
                $remaining -= $allocated;

                return $allocated;
            })->filter(fn (int $amount) => $amount > 0);

            if ($quotes !== []) {
                $allocations = collect($quotes)->map(fn ($items) => array_sum(array_column($items, 'amount_cents')));
            }
            $chargeOrder = $orders->firstWhere('id', $allocations->keys()->first());
            $charge = $terminalService->open($chargeOrder, $terminal, $details, $requestedCents / 100, 'pdv_table', $session->id, $user->id);
            $charge->update([
                'tab_payer_name' => filled($payerName) ? trim($payerName) : null,
                ...($token ? ['payment_token' => $token] : []),
            ]);
            foreach ($allocations as $orderId => $cents) {
                DB::table('pdv_table_charge_allocations')->insert([
                    'charge_payment_id' => $charge->id,
                    'order_id' => $orderId,
                    'amount_cents' => $cents,
                    'tab_item_allocations' => isset($quotes[$orderId]) ? json_encode($quotes[$orderId], JSON_THROW_ON_ERROR) : null,
                    'issue_fiscal_note' => $issueFiscalNote,
                    'fiscal_model' => $fiscalModel,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return [$charge, true];
        });

        return $created ? $terminalService->send($charge, $terminal, $details) : $charge;
    }

    private function receiptToken(int $tableId, int $companyId, int $branchId, ?string $token): ?string
    {
        return $token ? hash('sha256', 'table-receipt-'.$companyId.'-'.$branchId.'-'.$tableId.'-'.$token) : null;
    }

    private function existingReceipt(string $token, int $companyId, int $branchId, int $tableId): ?Payment
    {
        return Payment::query()->where('payment_token', $token)
            ->whereHas('order', fn ($query) => $query->withoutGlobalScopes()->where('company_id', $companyId)
                ->where('branch_id', $branchId)->where('restaurant_table_id', $tableId))->first();
    }

    private function assertItemAmount(array $quotes, float $amount, ?string $payerName): void
    {
        if ($payerName !== null && mb_strlen($payerName) > 80) {
            throw new PdvPaymentException('O nome de quem paga deve ter até 80 caracteres.');
        }
        if ($quotes !== [] && collect($quotes)->sum(fn ($items) => array_sum(array_column($items, 'amount_cents'))) !== (int) round($amount * 100)) {
            throw new PdvPaymentException('O saldo mudou. Confira os produtos e confirme novamente.');
        }
    }

    /** Chamado com a cobrança já travada pelo resolver. */
    public function approved(Payment $charge, array $data): void
    {
        if ($charge->status === 'failed') {
            $charge->update([
                'status' => 'review',
                'terminal_status' => 'needs_review',
                'terminal_message' => 'A maquininha aprovou depois de a cobrança ser descartada ou recusada. Confira e devolva o valor antes de liberar a mesa.',
                'webhook_payload' => $data,
                'paid_at' => now(),
                'terminal_resolved_at' => now(),
            ]);

            return;
        }
        if ($charge->status !== 'pending') {
            return;
        }

        $allocations = DB::table('pdv_table_charge_allocations')->where('charge_payment_id', $charge->id)
            ->orderBy('order_id')->lockForUpdate()->get();
        $owner = Order::withoutGlobalScopes()->whereKey($charge->order_id)->firstOrFail();
        $orders = Order::withoutGlobalScopes()->where('company_id', $owner->company_id)
            ->where('branch_id', $owner->branch_id)
            ->where('restaurant_table_id', $owner->restaurant_table_id)
            ->where('is_open_tab', true)->orderBy('id')->lockForUpdate()->get();
        $actualCents = isset($data['valorCentavos']) && is_numeric($data['valorCentavos']) ? (int) $data['valorCentavos'] : null;
        if ($actualCents === null) {
            $formatted = (string) preg_replace('/[^\d.,]/', '', (string) ($data['valorFormatado'] ?? ''));
            if (str_contains($formatted, ',')) {
                $formatted = str_replace(['.', ','], ['', '.'], $formatted);
            }
            $actualCents = is_numeric($formatted) && (float) $formatted > 0
                ? (int) round((float) $formatted * 100) : null;
        }
        $expectedCents = (int) round((float) $charge->amount * 100);
        $reportedMethod = mb_strtolower((string) ($data['formaPagamento'] ?? ''));
        $methodMatches = $reportedMethod === '' || match ($charge->card_type) {
            CardPaymentDetails::TYPE_CREDIT => in_array($reportedMethod, ['credito', 'crédito'], true),
            CardPaymentDetails::TYPE_DEBIT => in_array($reportedMethod, ['debito', 'débito'], true),
            CardPaymentDetails::TYPE_PIX => $reportedMethod === 'pix',
            default => false,
        };
        $valid = $actualCents === $expectedCents
            && $methodMatches
            && $allocations->isNotEmpty()
            && $allocations->sum('amount_cents') === $expectedCents
            && $allocations->every(fn ($allocation) => $orders->contains('id', $allocation->order_id)
                && (int) round($orders->firstWhere('id', $allocation->order_id)->tabBalance() * 100) >= (int) $allocation->amount_cents)
            && ! in_array($charge->terminal_status, ['cancel_requested', 'cancelled', 'send_failed'], true);

        if (! $valid) {
            $charge->update([
                'status' => 'review',
                'terminal_status' => Payment::TERMINAL_AMOUNT_MISMATCH,
                'terminal_message' => 'Cobrança da mesa aprovada com valor ou saldo divergente. Confira o comprovante e estorne o valor antes de liberar a mesa.',
                'webhook_payload' => $data,
                'paid_at' => now(),
                'terminal_resolved_at' => now(),
            ]);

            return;
        }

        $authorization = is_array($data['autorizacao'] ?? null) ? $data['autorizacao'] : [];
        $charge->update([
            'status' => 'allocated',
            'paid_at' => now(),
            'terminal_status' => 'approved',
            'terminal_resolved_at' => now(),
            'webhook_payload' => $data,
            'acquirer_transaction_id' => filled($authorization['numeroTransacao'] ?? null) ? mb_substr((string) $authorization['numeroTransacao'], 0, 35) : null,
            'card_auth_code' => filled($authorization['codigo'] ?? null) ? mb_substr((string) $authorization['codigo'], 0, 64) : null,
            'terminal_authorization' => $authorization ?: null,
        ]);

        foreach ($allocations as $allocation) {
            if ($allocation->amount_cents === 0) {
                continue;
            }
            $order = $orders->firstWhere('id', $allocation->order_id);
            $payment = $order->payments()->create([
                'pdv_cash_session_id' => $charge->pdv_cash_session_id,
                'received_by' => $charge->received_by,
                'payment_gateway' => 'connecttef',
                'amount' => $allocation->amount_cents / 100,
                'pix_fee' => 0,
                'status' => 'paid',
                'paid_at' => now(),
                'origin' => 'pdv_tab',
                'tab_item_allocations' => $allocation->tab_item_allocations ? json_decode($allocation->tab_item_allocations, true, 512, JSON_THROW_ON_ERROR) : null,
                'tab_payer_name' => $charge->tab_payer_name,
                'payment_token' => hash('sha256', 'table-allocation-'.$charge->id.'-'.$order->id),
                'integration_type' => 'integrated',
                'payment_terminal_id' => $charge->payment_terminal_id,
                'terminal_status' => 'approved',
                'card_type' => $charge->card_type,
                'installments' => $charge->installments,
                'card_brand' => $charge->card_brand,
                'card_auth_code' => $charge->card_auth_code,
                'acquirer_transaction_id' => $charge->acquirer_transaction_id,
            ]);
            DB::table('pdv_table_charge_allocations')->where('id', $allocation->id)->update(['allocated_payment_id' => $payment->id, 'updated_at' => now()]);
        }

        foreach ($orders as $order) {
            if ($order->tabBalance() > 0) {
                continue;
            }
            $order->update([
                'status' => 'paid',
                'is_open_tab' => false,
                'pdv_cash_session_id' => $charge->pdv_cash_session_id,
                'payment_method' => $order->payments()->where('status', 'paid')->count() > 1 ? 'split' : ($charge->card_type === 'pix' ? 'pix' : 'credit_card'),
            ]);
            DB::afterCommit(fn () => OrderStatusUpdated::dispatch($order->fresh()));
            $allocation = $allocations->firstWhere('order_id', $order->id);
            if ($allocation?->issue_fiscal_note) {
                DB::afterCommit(function () use ($order, $charge, $allocation) {
                    try {
                        $fresh = $order->fresh();
                        $company = \App\Models\Company::withoutGlobalScopes()->find($fresh->company_id);
                        $config = $company ? app(FiscalConfigResolver::class)->forBranch($company, $fresh->branch_id) : null;
                        $decision = app(FiscalEmissionPolicy::class)->forOrder($fresh);
                        if ($config?->enabled && ! $decision->blocked()
                            && ($allocation->fiscal_model === null || $allocation->fiscal_model === $decision->model)) {
                            IssueFiscalNote::dispatch($fresh->id, null, $charge->received_by, $decision->model);
                        }
                    } catch (\Throwable $exception) {
                        \Illuminate\Support\Facades\Log::channel('fiscal')->error('Falha ao solicitar nota da cobrança conjunta', [
                            'order_id' => $order->id,
                            'payment_id' => $charge->id,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                });
            }
        }
    }
}
