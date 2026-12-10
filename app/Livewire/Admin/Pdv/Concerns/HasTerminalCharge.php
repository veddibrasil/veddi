<?php

namespace App\Livewire\Admin\Pdv\Concerns;

use App\DTOs\CardPaymentDetails;
use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Exceptions\CardTerminalBusyException;
use App\Exceptions\PdvPaymentException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Fiscal\FiscalConfigResolver;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Payment\PaymentOrchestrator;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use App\Support\MoneyInput;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Venda no cartão ou no Pix cobrada pela maquininha integrada (camada 2). Fase A: o pedido nasce aguardando e a
 * maquininha é acionada. Fase B: o webhook aprova (ProcessCardTerminalEvent marca o pedido pago) e a
 * tela, que faz polling, fecha a venda: nota, impressão e carrinho limpo. Recusa ou falha de envio
 * voltam ao checkout com a mensagem; o operador tenta de novo, troca a forma de pagamento (o pedido
 * aguardando é cancelado e a venda refeita) ou registra manualmente.
 *
 * No pagamento dividido cada parte em cartão é uma cobrança, uma por vez e em sequência; as partes manuais
 * (dinheiro, PIX, cartão fora da integração) só são gravadas no fecho, quando as da máquina já foram
 * aprovadas. Aprovado o último cartão a venda fecha sozinha.
 * Com alguma parte aprovada a venda não pode mais ser descartada nem mudar de total, e sobrevive a um
 * recarregamento da tela.
 *
 * Na tela de espera o operador pode cancelar a cobrança (na própria máquina, que avisa pelo webhook; a
 * remoção da fila só vai quando alcança a máquina ou quando ela não responde) e, sem retorno há alguns minutos, deixar a cobrança para a
 * conciliação do gerente e seguir vendendo.
 */
trait HasTerminalCharge
{
    /** Depois disso sem retorno, a tela avisa para conferir a maquininha (não cancela nada sozinha). */
    private const NO_RESPONSE_HINT_MINUTES = 3;

    private const PARTIAL_SPLIT_MESSAGE = 'Já há parte aprovada na maquininha. Receba o restante para concluir a venda. Para desistir, estorne a parte aprovada em Pedidos.';

    /** Estado da tela guardado para retomar uma venda dividida depois de recarregar o PDV. */
    private const SPLIT_SNAPSHOT = [
        'cart', 'deliveryType', 'deliveryPaymentStatus', 'pickupPaymentStatus', 'customerId', 'customerName',
        'customerQuery', 'customerFound', 'manualDiscountAmount', 'manualDiscountInput', 'manualDiscountType',
        'serviceFeeWaived', 'couvertFeeWaived', 'deliveryFeeAmount', 'deliveryAddress', 'deliveryNumber',
        'deliveryComplement', 'deliveryNeighborhood', 'deliveryCity', 'deliveryState', 'deliveryCep', 'notes',
        'issueFiscalNote', 'cardTerminalId', 'isSplitPayment', 'splitPayments', 'splitCharged', 'terminalCartSignature', 'confirmEachSplitCharge',
    ];

    /** Aguarda o caixa escolher a próxima forma antes de enviar outra cobrança. */
    public bool $confirmEachSplitCharge = true;

    /** O operador pediu o cancelamento: a tela pede a conferência na máquina antes de dar por cancelada. */
    public bool $terminalCancelRequested = false;

    /** Carrinho e totais de quando o pedido foi aberto na maquininha; mudou, a venda é refeita. */
    #[Locked]
    public ?string $terminalCartSignature = null;

    /** Fase A: registra a cobrança na maquininha e mostra a tela de espera. */
    private function beginIntegratedCharge(Order $order): void
    {
        $this->terminalOrderId = $order->id;
        $this->terminalCartSignature = $this->currentCartSignature();
        // A tela pode ser fechada ou recarregada depois de uma falha: a sessão lembra o pedido.
        session()->put($this->terminalOrderSessionKey(), $order->id);

        $this->isSplitPayment ? $this->continueSplitSale($order) : $this->sendIntegratedCharge($order);
    }

    /** @param  array<string, mixed>  $card */
    private function terminalDetails(string $method, array $card): CardPaymentDetails
    {
        return $method === 'pix' ? CardPaymentDetails::pix() : CardPaymentDetails::fromInput($card);
    }

    /** Split: cobra a próxima parte da maquininha ou, com todas aprovadas, grava o restante e fecha. */
    private function continueSplitSale(Order $order): void
    {
        $this->step = 'payment';
        unset($this->splitCharges);

        if ($this->hasApprovedSplitParts()) {
            $this->isSplitPayment = true;
        }

        if ($this->terminalCartSignature !== $this->currentCartSignature()) {
            $this->addError('order', 'O carrinho ou o total mudou depois de uma parte aprovada. Desfaça a mudança para concluir a venda.');

            return;
        }

        $this->syncApprovedSplitParts();

        if ($error = $this->paymentAvailabilityError() ?? $this->cardPaymentsError() ?? $this->validateSplitPayments()) {
            $this->addError('order', $error);

            return;
        }

        $next = collect($this->splitPayments)->first(
            fn (array $part) => $this->splitPartIsIntegrated($part) && ! $this->splitPartIsApproved($part)
        );

        $next ? $this->chargeSplitPart($order, $next) : $this->finalizeSplitSale($order);
    }

    /** @param  array<string, mixed>  $part */
    private function chargeSplitPart(Order $order, array $part): void
    {
        $terminal = $this->selectedIntegratedTerminal();

        if (! $terminal) {
            $this->addError('order', 'Nenhuma maquininha integrada ativa. Registre o pagamento manualmente.');

            return;
        }

        $service = app(CardTerminalPaymentService::class);
        $details = $this->terminalDetails($part['method'], $part['card'] ?? []);
        $amount = round(MoneyInput::toFloat($part['amount']), 2);

        try {
            // Trava o pedido: outra aba não abre uma segunda cobrança nem passa do saldo.
            $payment = DB::transaction(function () use ($order, $terminal, $details, $amount, $service) {
                $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $service->lockTerminal($terminal->id);

                if ($locked->status !== 'awaiting_payment' || $this->hasOpenTerminalCharge($locked)
                    || $amount > round((float) $locked->total - $locked->paidAmount(), 2) + 0.009) {
                    throw new PdvPaymentException('Este pedido já tem cobrança em andamento ou o valor passa do saldo. Atualize a tela.');
                }

                return $service->open($locked, $terminal, $details, $amount);
            });

            $payment = $service->send($payment, $terminal, $details);
        } catch (CardTerminalBusyException $e) {
            $this->releaseOrderForBusyTerminal($order, $e);

            return;
        } catch (PdvPaymentException $e) {
            $this->addError('order', $e->getMessage());

            return;
        }

        $this->splitCharged[$part['key']] = $payment->id;
        $this->terminalCancelRequested = false;
        unset($this->terminalCharge, $this->splitCharges, $this->failedTerminalCharge);
        $this->saveSplitSnapshot();

        // Falha de envio fica escrita na própria parte; o caixa tenta de novo ou muda a parte para manual.
        if ($payment->terminal_status === 'send_failed') {
            $this->terminalPaymentId = null;

            return;
        }

        $this->terminalPaymentId = $payment->id;
        $this->step = 'awaiting_terminal';
    }

    /** Parte aprovada é o que o banco diz: método, valor e tipo não aceitam edição da tela. */
    private function syncApprovedSplitParts(): void
    {
        $this->adoptUntrackedApprovals();

        foreach ($this->splitPayments as $index => $part) {
            $charge = $this->splitPartCharge($part);

            if ($charge?->status !== 'paid') {
                continue;
            }

            $this->splitPayments[$index]['auto'] = false;
            $this->splitPayments[$index]['amount'] = number_format((float) $charge->amount, 2, '.', '');

            if ($charge->card_type === CardPaymentDetails::TYPE_PIX) {
                $this->splitPayments[$index]['method'] = 'pix';
                $this->splitPayments[$index]['pix_channel'] = 'integrated';

                continue;
            }

            $this->splitPayments[$index]['method'] = 'credit_card';
            $this->splitPayments[$index]['channel'] = 'integrated';
            $this->splitPayments[$index]['card']['type'] = $charge->card_type ?? CardPaymentDetails::TYPE_CREDIT;
        }

        $this->forgetSplitTotals();
    }

    /**
     * Aprovação do pedido que a tela não acompanha (chegou depois de "cliente não pagou" e de nova tentativa, ou
     * foi cobrada em outra aba): o dinheiro entrou, então ocupa uma parte para não ser cobrado outra vez.
     */
    private function adoptUntrackedApprovals(): void
    {
        if (! $this->terminalOrderId) {
            return;
        }

        $untracked = Payment::query()
            ->where('order_id', $this->terminalOrderId)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'paid')
            ->whereNotIn('id', array_values($this->splitCharged) ?: [0])
            ->get();

        foreach ($untracked as $payment) {
            unset($this->splitCharges);
            $method = $payment->card_type === CardPaymentDetails::TYPE_PIX ? 'pix' : 'credit_card';

            $index = collect($this->splitPayments)->search(fn (array $part) => $part['method'] === $method
                && ! $this->splitPartIsApproved($part)
                && abs(MoneyInput::toFloat($part['amount']) - (float) $payment->amount) < 0.01);

            if ($index === false) {
                $this->splitPayments[] = $this->newSplitPart($method, number_format((float) $payment->amount, 2, '.', ''));
                $index = array_key_last($this->splitPayments);
            }

            $this->splitCharged[$this->splitPayments[$index]['key']] = $payment->id;
        }

        unset($this->splitCharges);
    }

    /** Todas as partes da máquina aprovadas: grava as manuais pelo saldo e fecha o pedido. */
    private function finalizeSplitSale(Order $order): void
    {
        $manual = array_filter($this->splitPayments, fn (array $part) => ! $this->splitPartIsIntegrated($part));

        try {
            DB::transaction(function () use ($order, $manual) {
                $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== 'awaiting_payment' || $this->hasOpenTerminalCharge($locked)) {
                    throw new PdvPaymentException('Este pedido não está mais aguardando o restante do pagamento.');
                }

                $parts = $this->buildSplitPartsForOrchestrator($manual);

                $this->fillSplitCash($locked, $parts);

                $balance = round((float) $locked->total - $locked->paidAmount(), 2);
                $results = app(PaymentOrchestrator::class)->processSplit($locked, $parts, max(0.0, $balance));
                $this->changeAmount = collect($results)->sum('change');

                // O que se recebe agora entra no caixa de quem está concluindo.
                $locked->pdv_cash_session_id = $this->cashSessionId ?? $locked->pdv_cash_session_id;
                $locked->status = 'paid';
                $locked->save();

                $this->audit('order_paid_terminal_split', [
                    'order_id' => $locked->id,
                    'amount' => (float) $locked->total,
                    'metadata' => ['parts' => count($this->splitPayments)],
                ]);
            });
        } catch (\Throwable $e) {
            $this->reportPaymentFailure($e);

            return;
        }

        $order->refresh();
        $this->clearTerminalCharge();
        $this->afterCommit('order_status_updated', $order, fn () => OrderStatusUpdated::dispatch($order));
        $this->afterCommit('new_order_broadcast', $order, fn () => NewOrderPlaced::dispatch($order->load('customer')));
        $this->finishSaleUi($order);
    }

    private function hasPartialPayment(Order $order): bool
    {
        return $order->payments()->where('status', 'paid')->exists();
    }

    /** Venda dividida com dinheiro já recebido na máquina: a tela não pode ser descartada. */
    private function blockedByPartialSplit(): bool
    {
        if (! $this->terminalOrderId || $this->splitCharged === []) {
            return false;
        }

        $order = Order::query()->find($this->terminalOrderId);

        if ($order?->status !== 'awaiting_payment' || ! $this->hasPartialPayment($order)) {
            return false;
        }

        $this->addError('order', self::PARTIAL_SPLIT_MESSAGE);

        return true;
    }

    private function saveSplitSnapshot(): void
    {
        $state = ['branch' => $this->selectedBranchId];

        foreach (self::SPLIT_SNAPSHOT as $property) {
            $state[$property] = $this->{$property};
        }

        session()->put($this->splitSnapshotSessionKey(), $state);
    }

    private function restoreSplitSale(Order $order): bool
    {
        $state = session()->get($this->splitSnapshotSessionKey());

        if (! is_array($state) || ($state['branch'] ?? null) !== $this->selectedBranchId || $this->step === 'open_cash') {
            return false;
        }

        foreach (self::SPLIT_SNAPSHOT as $property) {
            if (array_key_exists($property, $state)) {
                $this->{$property} = $state[$property];
            }
        }

        $this->terminalOrderId = $order->id;
        $this->paymentMethod = 'cash';

        $pending = $order->payments()->where('payment_gateway', 'connecttef')->where('status', 'pending')->reorder('id', 'desc')->first();
        $this->terminalPaymentId = $pending?->id;
        $this->step = $pending ? 'awaiting_terminal' : 'payment';
        $this->syncApprovedSplitParts();

        return true;
    }

    private function sendIntegratedCharge(Order $order): void
    {
        $terminal = $this->selectedIntegratedTerminal();

        if (! $terminal) {
            $this->addError('order', 'Nenhuma maquininha integrada ativa. Registre o pagamento manualmente.');

            return;
        }

        try {
            $payment = app(CardTerminalPaymentService::class)->start(
                $order,
                $terminal,
                $this->terminalDetails($this->paymentMethod, $this->cardDetails),
                (float) $order->total,
            );
        } catch (CardTerminalBusyException $e) {
            $this->releaseOrderForBusyTerminal($order, $e);

            return;
        } catch (PdvPaymentException $e) {
            $this->addError('order', $e->getMessage());

            return;
        }

        $this->terminalPaymentId = $payment->id;
        $this->terminalCancelRequested = false;
        unset($this->terminalCharge);

        if ($payment->terminal_status === 'send_failed') {
            $this->addError('order', $payment->terminal_message ?? 'Não foi possível enviar para a maquininha.');
            $this->step = 'payment';

            return;
        }

        $this->step = 'awaiting_terminal';
    }

    /** A venda não pode começar: a máquina está com a cobrança de outra venda (PDV ou totem). */
    private function blockedByBusyTerminal(): bool
    {
        $terminal = $this->selectedIntegratedTerminal();

        if (! $terminal || ! app(CardTerminalPaymentService::class)->isBusy($terminal->id)) {
            return false;
        }

        $this->addError('order', (new CardTerminalBusyException)->getMessage());

        return true;
    }

    /**
     * A máquina ocupou entre a conferência e a cobrança. Pedido que nunca foi à máquina é cancelado (devolve o
     * estoque); com cobrança anterior ele fica, para tentar de novo no mesmo pedido.
     */
    private function releaseOrderForBusyTerminal(Order $order, CardTerminalBusyException $e): void
    {
        if (! $order->payments()->exists()) {
            $this->abandonTerminalOrder($order, 'Maquininha ocupada com outra cobrança; venda não enviada');
        }

        $this->step = 'payment';
        $this->addError('order', $e->getMessage());
    }

    /**
     * Confirmar com um pedido ainda aguardando a maquininha (recusa, falha de envio ou cobrança
     * cancelada). Mesma forma e mesmo carrinho: nova cobrança no mesmo pedido. Outra forma ou
     * carrinho mudado: cancela o pedido aguardando e deixa a venda seguir como nova.
     *
     * @return bool true quando a venda deve seguir pelo fluxo normal (pedido novo)
     */
    private function resumeOrAbandonTerminalOrder(): bool
    {
        $order = Order::query()->find($this->terminalOrderId);

        // Aprovado com valor diferente enquanto a tela estava no checkout: nunca recobrar nem cancelar.
        if ($order?->heldByTerminalAmount()) {
            $this->leaveHeldTerminalSale($order);

            return false;
        }

        // Pago enquanto a tela estava no checkout (conciliação do gerente ou aprovação atrasada).
        if ($order?->status === 'paid') {
            $this->finishTerminalSale($order);

            return false;
        }

        // Venda dividida cancelada ou estornada em outra tela: não refaz sozinha, senão cobraria o cartão de novo.
        if ($order && in_array($order->status, ['cancelled', 'refunded'], true) && $this->splitCharged !== []) {
            $this->clearTerminalCharge();
            $this->step = 'payment';
            $this->addError('order', "O pedido {$order->order_number} foi cancelado ou estornado. Confira com o cliente antes de cobrar de novo.");

            return false;
        }

        if (! $order || $order->status !== 'awaiting_payment') {
            $this->clearTerminalCharge();

            return true;
        }

        if ($this->hasOpenTerminalCharge($order)) {
            $this->addError('order', 'A maquininha ainda não respondeu a cobrança deste pedido. Aguarde o retorno ou cancele a cobrança.');
            $this->step = 'awaiting_terminal';

            return false;
        }

        $this->syncTerminalOrderDetails($order);

        // Dinheiro já entrou na máquina: a venda só segue neste pedido, nunca é cancelada e refeita.
        if ($this->hasPartialPayment($order)) {
            $this->continueSplitSale($order);

            return false;
        }

        if ($this->terminalCartSignature === $this->currentCartSignature()) {
            if ($this->isIntegratedSingleCharge()) {
                // Trocou cartão por Pix (ou o contrário) depois de uma recusa: o pedido acompanha.
                $order->update(['payment_method' => $this->paymentMethod]);
                $this->sendIntegratedCharge($order);

                return false;
            }

            if ($this->isIntegratedSplit()) {
                $this->continueSplitSale($order);

                return false;
            }
        }

        try {
            $this->abandonTerminalOrder($order);
        } catch (PdvPaymentException $e) {
            $this->addError('order', $e->getMessage());

            return false;
        }

        return true;
    }

    /** Observação e endereço corrigidos depois de uma recusa valem no mesmo pedido. */
    private function syncTerminalOrderDetails(Order $order): void
    {
        $order->notes = $this->notes !== '' ? $this->notes : null;

        if ($this->deliveryType === 'entrega') {
            $order->delivery_address = $this->deliveryAddress;
            $order->delivery_number = $this->deliveryNumber;
            $order->delivery_complement = $this->deliveryComplement;
            $order->delivery_neighborhood = $this->deliveryNeighborhood;
            $order->delivery_city = $this->deliveryCity;
            $order->delivery_cep = $this->deliveryCep;
        }

        $order->save();
    }

    /**
     * Carrinho descartado (limpar, trocar de filial): o pedido que aguardava a maquininha não pode
     * ficar sem dono segurando estoque.
     *
     * @return bool false quando o carrinho não deve ser descartado (cobrança aberta ou já paga)
     */
    private function discardTerminalOrder(): bool
    {
        if (! $this->terminalOrderId) {
            return true;
        }

        $order = Order::query()->find($this->terminalOrderId);

        if ($order?->status === 'paid') {
            $this->finishTerminalSale($order);

            return false;
        }

        if ($order?->heldByTerminalAmount()) {
            $this->leaveHeldTerminalSale($order);

            return false;
        }

        if ($order?->status === 'awaiting_payment' && $this->hasPartialPayment($order)) {
            $this->addError('order', self::PARTIAL_SPLIT_MESSAGE);
            $this->step = 'payment';

            return false;
        }

        if ($order?->status === 'awaiting_payment') {
            try {
                $this->abandonTerminalOrder($order, 'Cobrança na maquininha não concluída; venda descartada no PDV');
            } catch (PdvPaymentException $e) {
                $this->addError('order', $e->getMessage());
                $this->step = 'awaiting_terminal';

                return false;
            }
        }

        $this->clearTerminalCharge();

        return true;
    }

    /**
     * PDV reaberto depois de uma falha de cobrança: o carrinho se perdeu, então o pedido que ficou
     * aguardando é cancelado. Com cobrança ainda aberta na máquina ele fica para a conciliação.
     */
    private function discardOrphanTerminalOrder(): void
    {
        $orderId = session()->get($this->terminalOrderSessionKey());
        $order = $orderId ? Order::query()->find($orderId) : null;
        $awaiting = $order?->status === 'awaiting_payment';

        // Venda dividida em andamento volta como estava; sem como voltar, fica para a conciliação.
        if ($awaiting && $order->payment_method === 'split' && ($this->hasPartialPayment($order) || $this->hasOpenTerminalCharge($order)) && $this->restoreSplitSale($order)) {
            return;
        }

        session()->forget([$this->terminalOrderSessionKey(), $this->splitSnapshotSessionKey()]);

        if (! $awaiting || $this->hasOpenTerminalCharge($order) || $order->heldByTerminalAmount() || $this->hasPartialPayment($order)) {
            return;
        }

        try {
            $this->abandonTerminalOrder($order, 'Cobrança na maquininha não concluída; PDV reaberto sem o carrinho');
        } catch (PdvPaymentException) {
            // Uma cobrança abriu nesse meio tempo: o pedido segue para a conciliação.
        }
    }

    private function terminalOrderSessionKey(): string
    {
        return 'pdv.terminal_order.'.app('current.company')->id;
    }

    /** Chave própria: com ponto a sessão aninharia o estado dentro do id do pedido. */
    private function splitSnapshotSessionKey(): string
    {
        return 'pdv.terminal_split.'.app('current.company')->id;
    }

    /**
     * Cancela o pedido que aguardava a maquininha (nenhuma cobrança aberta) e devolve o estoque.
     *
     * @throws PdvPaymentException
     */
    private function abandonTerminalOrder(Order $order, string $reason = 'Cobrança na maquininha não concluída; venda refeita no PDV'): void
    {
        DB::transaction(function () use ($order, $reason) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'awaiting_payment') {
                return;
            }

            if ($this->hasOpenTerminalCharge($locked)) {
                throw new PdvPaymentException('A maquininha ainda não respondeu a cobrança deste pedido. Aguarde o retorno ou cancele a cobrança.');
            }

            // Já há dinheiro neste pedido (aprovação segurada ou tardia): quem decide é o gerente.
            if ($locked->payments()->where('status', 'paid')->exists()) {
                throw new PdvPaymentException('Este pedido já tem pagamento aprovado. Confira em Conciliar maquininha.');
            }

            $locked->update([
                'status' => 'cancelled',
                'cancellation_reason' => $reason,
                'cancelled_by' => auth()->id(),
                'cancelled_at' => now(),
            ]);
            app(StockService::class)->restoreForOrder($locked);
            app(OrderService::class)->recordStatusHistory($locked, auth()->id(), 'awaiting_payment', 'cancelled', $reason, [
                'source' => 'pdv_terminal_abandon',
            ]);

            $this->audit('order_cancelled', [
                'order_id' => $locked->id,
                'amount' => (float) $locked->total,
                'reason' => $reason,
                'metadata' => ['order_number' => $locked->order_number],
            ]);
        });

        $this->clearTerminalCharge();
    }

    /** Polling da tela de espera: fecha a venda quando aprovada, volta ao checkout quando recusada. */
    public function checkTerminalPayment(): void
    {
        $payment = $this->terminalCharge;

        if (! $payment) {
            return;
        }

        if ($payment->status === 'paid') {
            $askedToCancel = $this->terminalCancelRequested;

            if ($payment->order->heldByTerminalAmount()) {
                $this->leaveHeldTerminalSale($payment->order);
            } elseif ($payment->order->payment_method === 'split' && $payment->order->status === 'awaiting_payment') {
                $this->continueSplitAfterApproval($payment, $askedToCancel);
            } else {
                $this->finishTerminalSale($payment->order);

                if ($askedToCancel) {
                    $this->dispatch('pdv-toast', message: 'A maquininha aprovou antes do cancelamento: a venda foi concluída. Para desfazer, cancele o pedido.', duration: 10000);
                }
            }

            return;
        }

        if ($payment->status === 'failed') {
            // No split o motivo aparece na própria parte.
            if ($payment->order->payment_method !== 'split') {
                $this->addError('order', $payment->terminal_message ?? 'Pagamento não aprovado na maquininha.');
            }
            $this->step = 'payment';
            $this->terminalPaymentId = null;
            $this->terminalCancelRequested = false;
        }
    }

    /**
     * Uma parte aprovada: segue sozinha para o próximo cartão ou, sem mais cobranças, grava o restante e fecha
     * (o operador já confirmou todas as partes ao tocar em cobrar). Qualquer impedimento volta ao checkout.
     */
    private function continueSplitAfterApproval(Payment $payment, bool $askedToCancel = false): void
    {
        $this->terminalPaymentId = null;
        $this->terminalCancelRequested = false;
        unset($this->terminalCharge, $this->splitCharges);
        $this->syncApprovedSplitParts();
        $this->saveSplitSnapshot();

        // Aprovação fora do normal (o caixa tinha pedido cancelamento, ficou em revisão): não cobra nem fecha sozinha.
        if ($askedToCancel || $payment->terminal_status !== 'approved') {
            $this->step = 'payment';
            $this->addError('order', 'A maquininha aprovou esta cobrança fora do esperado. Confira com o cliente antes de continuar.');

            return;
        }

        if ($this->confirmEachSplitCharge && collect($this->splitPayments)->contains(
            fn (array $part) => MoneyInput::toFloat($part['amount'] ?? 0) > 0 && ! $this->splitPartIsApproved($part)
        )) {
            $this->step = 'payment';
            $this->dispatch('pdv-toast', message: 'Pagamento aprovado. Escolha a forma da próxima pessoa e confirme para receber.');

            return;
        }

        $this->continueSplitSale($payment->order);
    }

    /**
     * Primeiro passo do cancelamento. Onde a remoção da fila alcança a máquina, ela vai na hora; nas demais a
     * tela só pede para cancelar na própria máquina e o webhook encerra a cobrança.
     */
    public function cancelTerminalCharge(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $payment = $this->terminalCharge;

        if (! $payment || $payment->status !== 'pending') {
            $this->checkTerminalPayment();

            return;
        }

        $service = app(CardTerminalPaymentService::class);

        if ($service->removalReachesTerminal($payment)) {
            $service->requestCancel($payment);
            unset($this->terminalCharge);
        }

        $this->terminalCancelRequested = true;

        $this->audit('terminal_charge_cancel_requested', [
            'order_id' => $payment->order_id,
            'amount' => (float) $payment->amount,
            'metadata' => ['payment_id' => $payment->id],
        ]);
    }

    /** A máquina não avisou o cancelamento: pede a remoção da fila e leva à conferência manual. */
    public function forceTerminalCancel(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $payment = $this->terminalCharge;

        if (! $payment || $payment->status !== 'pending') {
            $this->checkTerminalPayment();

            return;
        }

        if (! $this->terminalCancelRequested) {
            return;
        }

        app(CardTerminalPaymentService::class)->requestCancel($payment);
        unset($this->terminalCharge);
    }

    public function keepWaitingTerminal(): void
    {
        $this->terminalCancelRequested = false;
    }

    /**
     * O operador conferiu a máquina: a cobrança sumiu e o cliente não pagou. Volta ao checkout com o
     * carrinho intacto; se a aprovação chegar depois, o pedido fica pago e marcado para revisão.
     */
    public function confirmTerminalChargeNotPaid(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $payment = $this->terminalCharge;

        if (! $payment) {
            return;
        }

        try {
            app(CardTerminalPaymentService::class)->confirmNotPaid($payment);
        } catch (PdvPaymentException $e) {
            $this->terminalCancelRequested = false;
            unset($this->terminalCharge);
            $this->checkTerminalPayment();
            $this->addError('order', $e->getMessage());

            return;
        }

        $this->audit('terminal_charge_cancelled', [
            'order_id' => $payment->order_id,
            'amount' => (float) $payment->amount,
            'metadata' => ['payment_id' => $payment->id],
        ]);

        $this->terminalCancelRequested = false;
        $this->terminalPaymentId = null;
        unset($this->terminalCharge);
        $this->step = 'payment';
        $this->dispatch('pdv-toast', message: 'Cobrança cancelada. Tente a maquininha de novo ou escolha outra forma de pagamento.');
    }

    /**
     * Sem retorno há alguns minutos: a cobrança segue aberta, vai para Conciliar maquininha (o gerente
     * confere o comprovante) e o caixa libera a tela para a próxima venda. Nada é recobrado.
     */
    public function leaveTerminalChargeForReview(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $payment = $this->terminalCharge;

        if (! $payment || $payment->status !== 'pending' || ! $this->terminalWaitedLongEnough()) {
            return;
        }

        app(CardTerminalPaymentService::class)->markForReview($payment);

        $this->audit('terminal_charge_left_for_review', [
            'order_id' => $payment->order_id,
            'amount' => (float) $payment->amount,
            'metadata' => ['payment_id' => $payment->id],
        ]);

        $this->dispatch('pdv-toast',
            message: "Pedido {$payment->order->order_number} ficou em Conciliar maquininha para o gerente conferir.",
            duration: 6000,
        );

        $this->clearTerminalCharge();
        $this->resetCartForNextOrder();
    }

    /**
     * Registra manualmente o pedido cuja maquininha não recebeu a cobrança (envio falhou). Só vale
     * quando nenhuma cobrança ficou em aberto na máquina, senão duas vendas poderiam ser pagas.
     */
    public function registerTerminalChargeManually(): void
    {
        abort_unless(! $this->isWaiter, 403);

        $order = $this->terminalOrderId ? Order::query()->find($this->terminalOrderId) : null;
        $payment = $this->terminalCharge;

        if (! $order || $order->status !== 'awaiting_payment' || $order->payment_method === 'split') {
            $this->addError('order', 'Pedido não está mais aguardando pagamento.');

            return;
        }

        if (($payment && $payment->terminal_status !== 'send_failed') || $this->hasOpenTerminalCharge($order)) {
            $this->addError('order', 'Aguarde o retorno da maquininha antes de registrar manualmente.');

            return;
        }

        $method = $this->paymentMethod === 'pix' ? 'pix' : 'credit_card';

        DB::transaction(function () use ($order, $method) {
            $order->update(['status' => 'paid', 'payment_method' => $method]);

            $method === 'pix'
                ? app(PaymentOrchestrator::class)->processPixManual($order)
                : app(PaymentOrchestrator::class)->processCardMachine($order, null, CardPaymentDetails::fromInput($this->cardDetails));

            $this->audit('order_paid_manual_fallback', [
                'order_id' => $order->id,
                'amount' => (float) $order->total,
                'metadata' => ['reason' => 'integração indisponível', 'terminal_payment_id' => $this->terminalPaymentId],
            ]);
        });

        $this->clearTerminalCharge();
        $this->afterCommit('order_status_updated', $order, fn () => OrderStatusUpdated::dispatch($order));
        $this->afterCommit('new_order_broadcast', $order, fn () => NewOrderPlaced::dispatch($order->load('customer')));
        $this->finishSaleUi($order);
    }

    /** Valor aprovado diferente do cobrado: a venda não fecha, o caixa é liberado e o gerente resolve. */
    private function leaveHeldTerminalSale(Order $order): void
    {
        $this->audit('terminal_charge_amount_mismatch', [
            'order_id' => $order->id,
            'amount' => (float) $order->total,
        ]);

        $this->dispatch('pdv-toast',
            message: "A maquininha aprovou um valor diferente. Não entregue o pedido {$order->order_number}: chame o gerente (Conciliar maquininha).",
            duration: 15000,
        );

        $this->clearTerminalCharge();
        $this->resetCartForNextOrder();
    }

    /** Fase B: aprovada pela maquininha. A tela só cuida do que é dela (nota pedida, impressão e carrinho). */
    private function finishTerminalSale(Order $order): void
    {
        $this->clearTerminalCharge();

        $this->audit('order_paid_terminal', [
            'order_id' => $order->id,
            'amount' => (float) $order->total,
        ]);

        $this->finishSaleUi($order);
    }

    private function finishSaleUi(Order $order): void
    {
        $order->refresh();
        $printFiscalNote = $this->terminalSaleFiscalNote($order);

        $this->lastOrderTotal = (float) $order->total;
        $this->lastOrderNumber = $order->order_number;
        $this->lastOrderId = $order->id;

        $this->afterCommit('auto_print', $order, fn () => $this->dispatchAutoPrintPayload($order, printFiscalNote: $printFiscalNote));

        $this->resetCartForNextOrder();
    }

    /**
     * Nota da venda integrada, pela escolha do caixa no checkout. Com a NFC-e automática da filial, a
     * nota sai pelo observer quando o pedido fica pago (inclusive com a tela fechada); sem ela, o PDV
     * emite aqui, como na venda paga na hora.
     */
    private function terminalSaleFiscalNote(Order $order): bool
    {
        if (! $this->issueFiscalNote || ! $this->canUseFiscalNotes || $order->status !== 'paid') {
            return false;
        }

        return $this->branchFiscalAutoIssueOn($order->branch_id) || $this->issueFiscalNoteIfRequested($order);
    }

    /**
     * Atributos fiscais do pedido que nasce aguardando a maquininha: com a automática ligada e a nota
     * desmarcada pelo caixa, a automática não emite quando a máquina aprovar.
     *
     * @return array<string, mixed>
     */
    private function integratedChargeFiscalAttributes(): array
    {
        if (! $this->canUseFiscalNotes || $this->issueFiscalNote) {
            return [];
        }

        return $this->branchFiscalAutoIssueOn($this->selectedBranchId) ? ['fiscal_auto_skip' => true] : [];
    }

    private function branchFiscalAutoIssueOn(?int $branchId): bool
    {
        return (bool) app(FiscalConfigResolver::class)->forBranch(app('current.company'), $branchId)?->autoIssueActive();
    }

    private function hasOpenTerminalCharge(Order $order): bool
    {
        return Payment::query()
            ->where('order_id', $order->id)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->exists();
    }

    /** O que define o pedido gravado: mudou depois da fase A, a cobrança antiga não vale mais. */
    private function currentCartSignature(): string
    {
        return hash('sha256', json_encode([
            $this->cart,
            $this->isSplitPayment,
            $this->deliveryType,
            $this->customerId,
            round((float) $this->cartTotalAfterDiscount(), 2),
        ]));
    }

    private function clearTerminalCharge(): void
    {
        session()->forget([$this->terminalOrderSessionKey(), $this->splitSnapshotSessionKey()]);
        $this->splitCharged = [];
        unset($this->splitCharges, $this->failedTerminalCharge);
        $this->terminalOrderId = null;
        $this->terminalPaymentId = null;
        $this->terminalCartSignature = null;
        $this->terminalCancelRequested = false;
        unset($this->terminalCharge);
    }

    /** Cobrança da fase A (na tela de espera e no checkout após falha). */
    #[Computed]
    public function terminalCharge(): ?Payment
    {
        if (! $this->terminalPaymentId) {
            return null;
        }

        $company = app()->bound('current.company') ? app('current.company') : null;

        return $company
            ? Payment::query()
                ->whereKey($this->terminalPaymentId)
                ->whereHas('order', fn ($order) => $order->withoutGlobalScopes()->where('company_id', $company->id))
                ->with(['order', 'terminal'])
                ->first()
            : null;
    }

    /** Minutos desde o pedido à maquininha; a tela usa para mostrar o aviso de sem retorno. */
    public function terminalWaitedLongEnough(): bool
    {
        $requestedAt = $this->terminalCharge?->terminal_requested_at;

        return $requestedAt !== null && $requestedAt->lte(now()->subMinutes(self::NO_RESPONSE_HINT_MINUTES));
    }
}
