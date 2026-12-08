<?php

namespace App\Services\Kiosk;

use App\DTOs\CardPaymentDetails;
use App\Enums\OrderChannel;
use App\Exceptions\CouponException;
use App\Exceptions\KioskOrderException;
use App\Exceptions\PdvPaymentException;
use App\Helpers\Validation;
use App\Jobs\PrintKioskTicketJob;
use App\Models\Branch;
use App\Models\Coupon;
use App\Models\Kiosk;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Services\Order\OrderService;
use App\Services\Payment\PaymentOrchestrator;
use App\Services\Payment\Terminal\CardTerminalPaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cria e conduz o pedido do totem. O servidor decide filial, canal, maquininha e preço: o aparelho só
 * manda carrinho, forma de pagamento e dados opcionais. O pedido nasce awaiting_payment e só vai à
 * produção depois de pago (KioskPaidHandler).
 */
class KioskOrderService
{
    /** Estados de cobrança de cartão que ainda podem virar dinheiro: bloqueiam nova cobrança e o cancelamento. */
    public const OPEN_CHARGE_STATES = ['sending', 'sent', 'queued', Payment::TERMINAL_RECEIVED, 'cancel_requested', 'needs_review'];

    public function __construct(
        private readonly OrderService $orders,
        private readonly CardTerminalPaymentService $card,
        private readonly PaymentOrchestrator $payments,
        private readonly PickupCodeGenerator $pickup,
        private readonly KioskConfigPayload $config,
        private readonly KioskCoupon $coupons,
    ) {}

    /**
     * @param  array<int|string, array<string, mixed>>  $cart
     * @param  array{name?: ?string, cpf?: ?string, phone?: ?string}  $buyer
     * @param  array{code: int, date: string}|null  $reusePickup  Novo QR Pix: mantém a senha do pedido cancelado.
     * @return array{order: Order, payment: ?Payment, pix: ?array<string, mixed>, on_terminal: bool}
     *
     * @throws KioskOrderException
     * @throws CouponException
     */
    public function place(
        Kiosk $kiosk,
        array $cart,
        string $method,
        ?string $cardType = null,
        array $buyer = [],
        ?string $consumption = null,
        ?float $expectedTotal = null,
        ?array $reusePickup = null,
        ?int $couponId = null,
    ): array {
        $branch = $this->assertCanSell($kiosk, $method, $cart);
        $cpf = $this->normalizeCpf($buyer['cpf'] ?? null);

        if ($method === Kiosk::METHOD_CARD && ! in_array($cardType, [CardPaymentDetails::TYPE_CREDIT, CardPaymentDetails::TYPE_DEBIT], true)) {
            throw new KioskOrderException('Escolha crédito ou débito.');
        }

        $result = DB::transaction(function () use ($kiosk, $branch, $cart, $method, $cardType, $buyer, $cpf, $consumption, $expectedTotal, $reusePickup, $couponId) {
            // Uma venda por vez por totem: o lock serializa carrinho, senha e cobrança.
            $locked = Kiosk::withoutGlobalScopes()->whereKey($kiosk->id)->lockForUpdate()->firstOrFail();

            if ($method !== Kiosk::METHOD_COUNTER && $locked->payment_terminal_id) {
                $this->card->lockTerminal($locked->payment_terminal_id);
            }

            $pixOnTerminal = $method === Kiosk::METHOD_PIX && $this->pixOnTerminal($locked);
            $onTerminal = $method === Kiosk::METHOD_CARD || $pixOnTerminal;

            if ($onTerminal && $this->hasOpenCharge($locked)) {
                throw new KioskOrderException('Já existe uma cobrança aberta neste totem. Procure um atendente.');
            }

            if ($method === Kiosk::METHOD_PIX && ! $pixOnTerminal) {
                if (! $this->config->screenPixReady($branch)) {
                    throw new KioskOrderException('Pix indisponível no momento. Escolha outra forma de pagamento.');
                }

                // O chat exige CPF em todo pagamento online; o Pix na tela segue a mesma regra (na maquininha, não).
                if ($cpf === null) {
                    throw new KioskOrderException('Informe o CPF para pagar com Pix.');
                }
            }

            if ($method === Kiosk::METHOD_COUNTER && $this->counterLimitReached($locked)) {
                throw new KioskOrderException('Muitos pedidos aguardando pagamento no caixa. Faça o pagamento de um deles ou use outra forma.');
            }

            $pickup = $reusePickup ?? $this->pickup->next($branch->id);
            $code = PickupCodeGenerator::format($pickup['code']);

            // O cupom é revalidado e travado dentro do createOrder (forma de pagamento, limites e validade).
            $coupon = $couponId === null ? null : $this->coupons->forOrder($locked, $couponId);

            $order = $this->orders->createOrder(
                customerId: null,
                branchId: $branch->id,
                cart: $cart,
                notes: '',
                paymentMethod: match ($method) {
                    Kiosk::METHOD_CARD => 'CARD',
                    Kiosk::METHOD_PIX => 'PIX',
                    default => 'CASH',
                },
                orderType: 'pickup',
                status: 'awaiting_payment',
                channel: OrderChannel::Totem->value,
                buyerData: [
                    'name' => filled($buyer['name'] ?? null) ? mb_substr(trim((string) $buyer['name']), 0, 60) : 'Totem '.$code,
                    'phone' => $this->digits($buyer['phone'] ?? null),
                    'tax_id' => $cpf,
                ],
                fiscalRecipient: $cpf ? ['document' => $cpf] : null,
                paymentOnDelivery: $method === Kiosk::METHOD_COUNTER,
                expectedTotal: $expectedTotal,
                coupon: $coupon,
            );

            if ($coupon && (float) $order->total <= 0) {
                throw new CouponException(KioskCoupon::ZEROES_ORDER);
            }

            if ($locked->max_order_total !== null && (float) $order->total > (float) $locked->max_order_total) {
                throw new KioskOrderException('O valor do pedido passa do limite deste totem. Faça o pedido no caixa.');
            }

            $order->update([
                'kiosk_id' => $locked->id,
                'consumption' => in_array($consumption, ['here', 'to_go'], true) ? $consumption : null,
                'pickup_code' => $pickup['code'],
                'pickup_date' => $pickup['date'],
                // Nota fiscal desligada no totem: mesma marca do "desmarcar emitir" do PDV. A NFC-e automática não
                // emite e o pedido fica "sem nota" no Controle de notas, onde ainda pode ser emitido à mão.
                'fiscal_auto_skip' => $order->fiscal_auto_skip || ! $locked->issue_fiscal_note,
            ]);

            $payment = null;
            $charge = null;

            // A cobrança é só gravada aqui (pendente, em "sending"); a máquina só é acionada depois do commit.
            if ($onTerminal) {
                [$payment, $terminal, $details] = $this->openCardCharge($locked, $order, $pixOnTerminal ? CardPaymentDetails::TYPE_PIX : $cardType);
                $charge = [$terminal, $details];
            }

            return ['order' => $order->refresh(), 'payment' => $payment, 'charge' => $charge, 'on_terminal' => $onTerminal];
        });

        if ($result['charge'] !== null) {
            $result['payment'] = $this->sendCardCharge($result['payment'], ...$result['charge']);
        }

        $pix = null;

        if ($method === Kiosk::METHOD_PIX && ! $result['on_terminal']) {
            $pix = $this->startPix($result['order']);
        }

        if ($method === Kiosk::METHOD_COUNTER) {
            $this->printWaitingTicket($kiosk, $result['order']);
        }

        Log::channel('orders')->info('Totem: pedido criado', [
            'order_id' => $result['order']->id,
            'kiosk_id' => $kiosk->id,
            'method' => $method,
        ]);

        return ['order' => $result['order'], 'payment' => $result['payment'], 'pix' => $pix, 'on_terminal' => $result['on_terminal']];
    }

    /**
     * Nova cobrança na maquininha no mesmo pedido (recusa, falha de envio ou troca depois de cancelar), em crédito,
     * débito ou Pix. Ficar no mesmo pedido faz uma cobrança antiga ainda na tela da máquina pagar o próprio cliente.
     */
    public function retryCard(Order $order, string $cardType): Payment
    {
        $kiosk = $this->kioskOf($order);

        if (! in_array($cardType, [CardPaymentDetails::TYPE_CREDIT, CardPaymentDetails::TYPE_DEBIT, CardPaymentDetails::TYPE_PIX], true)) {
            throw new KioskOrderException('Escolha crédito, débito ou Pix.');
        }

        $method = $cardType === CardPaymentDetails::TYPE_PIX ? Kiosk::METHOD_PIX : Kiosk::METHOD_CARD;

        [$payment, $terminal, $details] = DB::transaction(function () use ($order, $kiosk, $cardType, $method) {
            $locked = Kiosk::withoutGlobalScopes()->whereKey($kiosk->id)->lockForUpdate()->firstOrFail();
            $fresh = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->payment_terminal_id) {
                $this->card->lockTerminal($locked->payment_terminal_id);
            }

            if ($fresh->status !== 'awaiting_payment' || $fresh->payment_on_delivery || $fresh->payments()->where('status', 'paid')->exists()) {
                throw new KioskOrderException('Este pedido não está aguardando pagamento.');
            }

            // Cancelamento feito pelo cliente e máquina ocupada não gastam o limite de recusas.
            $charges = Payment::where('order_id', $fresh->id)->where('payment_gateway', 'connecttef')->get();
            $refused = $charges->reject(fn (Payment $payment) => $payment->terminal_message === Payment::TERMINAL_REMOVAL_REQUESTED
                || $payment->cancelledOnTerminal() || $payment->terminalWasBusy())->count();

            if ($refused >= (int) config('kiosk.card.max_attempts', 3) || $charges->count() >= (int) config('kiosk.card.max_charges', 10)) {
                throw new KioskOrderException('Limite de tentativas na maquininha. Pague no caixa ou chame um atendente.');
            }

            $this->assertMethodAvailable($locked, $method);

            if ($method === Kiosk::METHOD_PIX && ! $this->pixOnTerminal($locked)) {
                throw new KioskOrderException('A maquininha deste totem não está disponível.');
            }

            if ($this->hasOpenCharge($locked)) {
                throw new KioskOrderException('Já existe uma cobrança aberta neste totem. Procure um atendente.');
            }

            // O pedido passa a ser da forma escolhida agora.
            if (strtolower((string) $fresh->payment_method) !== $method) {
                $coupon = $fresh->coupon_id ? Coupon::withoutGlobalScopes()->find($fresh->coupon_id) : null;

                if ($coupon && ! $coupon->allowsPaymentMethod(KioskCoupon::PAYMENT_CODES[$method])) {
                    throw new KioskOrderException('O cupom deste pedido vale só no '.$coupon->paymentMethodLabel().'.');
                }

                $fresh->update(['payment_method' => $method]);
            }

            return $this->openCardCharge($locked, $fresh, $cardType);
        });

        // Só depois do commit: a cobrança já está no banco quando a máquina for acionada.
        return $this->sendCardCharge($payment, $terminal, $details);
    }

    /**
     * Pede a remoção da fila das cobranças pendentes do pedido (cliente desistiu, ou o pedido já foi pago por outra).
     * Quem decide "não pagou" é a conciliação.
     *
     * @return bool false quando a remoção não foi aceita (a máquina segue com a cobrança na tela)
     */
    public function requestCardCancel(Order $order): bool
    {
        $this->kioskOf($order);

        return Payment::where('order_id', $order->id)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            // A que já teve a remoção aceita não é pedida de novo (a recusa dessa segunda vez travaria o totem).
            ->notRemovalRequested()
            ->get()
            ->map(fn (Payment $payment) => $this->card->requestCancel($payment))
            ->doesntContain(fn (Payment $payment) => $payment->terminal_message === Payment::TERMINAL_REMOVAL_FAILED);
    }

    /**
     * O atendente conferiu a maquininha: a cobrança sumiu e o cliente não pagou. Encerra a cobrança e cancela o
     * pedido (estoque, cupom e senha voltam).
     *
     * @return bool false quando a máquina já respondeu ou há pagamento aprovado: nada é desfeito
     */
    public function releaseUnpaidCharge(Order $order): bool
    {
        $kiosk = $this->kioskOf($order);

        $open = Payment::where('order_id', $order->id)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->get();

        try {
            $open->each(fn (Payment $payment) => $this->card->confirmNotPaid($payment, 'Cancelada no totem: o atendente conferiu que a maquininha não cobrou'));
        } catch (PdvPaymentException) {
            return false;
        }

        if (! $this->orders->cancelBySystem($order, 'Totem: atendente conferiu que a maquininha não cobrou', 'kiosk_attendant_release')) {
            return false;
        }

        Log::channel('payments')->warning('Totem: cobrança encerrada pelo atendente', [
            'order_id' => $order->id,
            'kiosk_id' => $kiosk->id,
        ]);

        return true;
    }

    /** Sem resposta da máquina no prazo da tela: vai direto para a conciliação do gerente. */
    public function markCardNoResponse(Order $order): void
    {
        $this->kioskOf($order);

        Payment::where('order_id', $order->id)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->get()
            ->each(fn (Payment $payment) => $this->card->markForReview($payment));
    }

    /** Cartão não deu: o mesmo pedido vira "pagar no caixa" (só se a forma estiver ativa e sem cobrança aberta). */
    public function switchToCounter(Order $order): Order
    {
        $kiosk = $this->kioskOf($order);

        $switched = DB::transaction(function () use ($order, $kiosk) {
            $locked = Kiosk::withoutGlobalScopes()->whereKey($kiosk->id)->lockForUpdate()->firstOrFail();
            $fresh = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $this->assertMethodAvailable($locked, Kiosk::METHOD_COUNTER);

            if ($fresh->status !== 'awaiting_payment' || $fresh->payments()->where('status', 'paid')->exists()) {
                throw new KioskOrderException('Este pedido não está aguardando pagamento.');
            }

            if ($this->hasOpenChargeFor($fresh)) {
                throw new KioskOrderException('Há uma cobrança em andamento na maquininha. Procure um atendente.');
            }

            if ($this->counterLimitReached($locked)) {
                throw new KioskOrderException('Muitos pedidos aguardando pagamento no caixa.');
            }

            $coupon = $fresh->coupon_id ? Coupon::withoutGlobalScopes()->find($fresh->coupon_id) : null;

            if ($coupon && ! $coupon->allowsPaymentMethod(KioskCoupon::PAYMENT_CODES[Kiosk::METHOD_COUNTER])) {
                throw new KioskOrderException('O cupom deste pedido vale só no '.$coupon->paymentMethodLabel().'.');
            }

            $fresh->update(['payment_on_delivery' => true, 'payment_method' => 'cash']);

            return $fresh->refresh();
        });

        $this->printWaitingTicket($kiosk, $switched);

        return $switched;
    }

    /**
     * Cupom "pague no caixa" com a senha, na hora em que o cliente escolhe pagar no balcão (a tela de
     * senha some sozinha em 20 s e o cupom é o que ele leva ao caixa). Só no modo smartpos; falha de
     * impressão nunca atrapalha o pedido (PrintKioskTicketJob só marca o status).
     */
    private function printWaitingTicket(Kiosk $kiosk, Order $order): void
    {
        if ($kiosk->printer_mode !== 'smartpos') {
            return;
        }

        try {
            PrintKioskTicketJob::enqueue($order->id);
        } catch (\Throwable $e) {
            Log::channel('orders')->warning('Totem: falha ao enfileirar o cupom do caixa', ['order_id' => $order->id, 'exception' => $e::class]);
        }
    }

    /** Limite opcional por totem; 0 = sem limite (o pedido não pago expira sozinho e devolve o estoque). */
    private function counterLimitReached(Kiosk $kiosk): bool
    {
        $limit = (int) $kiosk->max_open_counter_orders;

        return $limit > 0 && $this->openCounterOrders($kiosk) >= $limit;
    }

    /** Pedidos aguardando pagamento no caixa, com cobrança de cartão aberta ou não. */
    public function openCounterOrders(Kiosk $kiosk): int
    {
        return Order::withoutGlobalScopes()
            ->where('kiosk_id', $kiosk->id)
            ->where('status', 'awaiting_payment')
            ->where('payment_on_delivery', true)
            ->count();
    }

    /**
     * Com maquininha conectada o Pix é sempre cobrado nela, nunca na tela: com cobrança aberta ou envio recusado
     * o cliente escolhe outra saída. O QR na tela é só para o totem sem maquininha.
     */
    public function pixOnTerminal(Kiosk $kiosk): bool
    {
        return $this->config->cardReady($kiosk);
    }

    /**
     * Cobrança na maquininha (cartão ou Pix) aberta em qualquer pedido do totem. A que teve a
     * remoção aceita não bloqueia novas vendas: há maquininhas que nunca avisam o cancelamento. Ela segue pendente,
     * com o pedido, até a conciliação.
     */
    public function hasOpenCharge(Kiosk $kiosk): bool
    {
        return $this->openChargeOrderFor($kiosk) !== null;
    }

    /**
     * Pedido do totem que está segurando uma cobrança aberta na maquininha (sem corte de 30 min: o atendente com PIN
     * precisa conseguir destravar o aparelho mesmo que a cobrança tenha ficado parada por mais tempo).
     */
    public function openChargeOrderFor(Kiosk $kiosk): ?Order
    {
        $orderId = Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->whereIn('terminal_status', self::OPEN_CHARGE_STATES)
            ->notRemovalRequested()
            ->whereIn('order_id', Order::withoutGlobalScopes()
                ->where('company_id', $kiosk->company_id)
                ->where('kiosk_id', $kiosk->id)
                ->where('channel', OrderChannel::Totem->value)
                ->where('status', 'awaiting_payment')
                ->select('id'))
            ->latest('id')
            ->value('order_id');

        if (! $orderId) {
            return null;
        }

        return Order::withoutGlobalScopes()
            ->where('company_id', $kiosk->company_id)
            ->where('kiosk_id', $kiosk->id)
            ->where('channel', OrderChannel::Totem->value)
            ->find($orderId);
    }

    public function hasOpenChargeFor(Order $order): bool
    {
        return Payment::query()
            ->where('order_id', $order->id)
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->whereIn('terminal_status', self::OPEN_CHARGE_STATES)
            ->exists();
    }

    /**
     * Grava a cobrança de cartão do pedido (dentro da transação, com o totem travado). Não aciona a máquina.
     *
     * @return array{0: Payment, 1: PaymentTerminal, 2: CardPaymentDetails}
     */
    private function openCardCharge(Kiosk $kiosk, Order $order, ?string $cardType): array
    {
        $terminal = PaymentTerminal::withoutGlobalScopes()
            ->where('company_id', $kiosk->company_id)
            ->find($kiosk->payment_terminal_id);

        if (! $terminal) {
            throw new KioskOrderException('A maquininha deste totem não está disponível.');
        }

        // Forma fixa (nunca omitida); sem parcelamento, como no PDV.
        $details = $cardType === CardPaymentDetails::TYPE_PIX ? CardPaymentDetails::pix() : new CardPaymentDetails(type: (string) $cardType);

        try {
            return [$this->card->open($order, $terminal, $details, (float) $order->total, 'totem'), $terminal, $details];
        } catch (PdvPaymentException $e) {
            throw new KioskOrderException('A maquininha está indisponível. Tente de novo ou pague no caixa.', previous: $e);
        }
    }

    /**
     * Aciona a máquina com a cobrança já gravada e confirmada (fora de qualquer transação). Falha do ConnectTEF o
     * serviço trata sozinho. Qualquer outro erro inesperado deixa o Payment em "sending": a tela de espera cai na
     * conciliação e o job de cobrança parada o manda para revisão (nunca se cobra de novo no escuro).
     */
    private function sendCardCharge(Payment $payment, PaymentTerminal $terminal, CardPaymentDetails $details): Payment
    {
        try {
            return $this->card->send($payment, $terminal, $details);
        } catch (\Throwable $e) {
            Log::channel('payments')->error('Totem: falha inesperada ao enviar a cobrança à maquininha', [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'exception' => $e::class,
            ]);

            return $payment->refresh();
        }
    }

    /** @return array<string, mixed> */
    private function startPix(Order $order): array
    {
        try {
            $pix = $this->payments->processPix($order, $order->customer, $order->company);
        } catch (\Throwable $e) {
            // Sem QR não há venda: cancela o pedido para o estoque voltar e a senha não ficar presa.
            $this->orders->cancelBySystem($order, 'Totem: falha ao gerar o Pix', 'kiosk_pix_failed');

            Log::channel('orders')->warning('Totem: falha ao gerar Pix', ['order_id' => $order->id, 'exception' => $e::class]);

            throw new KioskOrderException('Pix indisponível no momento. Escolha outra forma de pagamento.', previous: $e);
        }

        return $pix;
    }

    /**
     * @param  array<int|string, mixed>  $cart
     *
     * @throws KioskOrderException
     */
    private function assertCanSell(Kiosk $kiosk, string $method, array $cart): Branch
    {
        if (! $kiosk->isActive()) {
            throw new KioskOrderException('Totem indisponível.');
        }

        if ($cart === []) {
            throw new KioskOrderException('Seu pedido está vazio.');
        }

        $branch = Branch::withoutGlobalScopes()->where('company_id', $kiosk->company_id)->find($kiosk->branch_id);

        if (! $branch || ! $branch->active || ! $branch->isOpen()) {
            throw new KioskOrderException('Estamos fechados no momento.');
        }

        $this->assertMethodAvailable($kiosk, $method, $branch);

        return $branch;
    }

    private function assertMethodAvailable(Kiosk $kiosk, string $method, ?Branch $branch = null): void
    {
        $branch ??= Branch::withoutGlobalScopes()->where('company_id', $kiosk->company_id)->find($kiosk->branch_id);

        if (! in_array($method, $this->config->availableMethods($kiosk, $branch), true)) {
            throw new KioskOrderException('Esta forma de pagamento está indisponível no momento.');
        }
    }

    private function kioskOf(Order $order): Kiosk
    {
        $kiosk = $order->kiosk_id ? Kiosk::withoutGlobalScopes()->find($order->kiosk_id) : null;

        if (! $kiosk || $order->channel !== OrderChannel::Totem->value) {
            throw new KioskOrderException('Pedido não encontrado.');
        }

        return $kiosk;
    }

    private function normalizeCpf(?string $cpf): ?string
    {
        $digits = $this->digits($cpf);

        if ($digits === null) {
            return null;
        }

        if (! Validation::isValidCpf($digits)) {
            throw new KioskOrderException('Confira o CPF: precisa ter 11 números.');
        }

        return $digits;
    }

    private function digits(?string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        return $digits === '' ? null : $digits;
    }
}
