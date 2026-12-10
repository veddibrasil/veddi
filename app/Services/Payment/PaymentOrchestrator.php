<?php

namespace App\Services\Payment;

use App\Contracts\TransactionServiceInterface;
use App\Contracts\WalletServiceInterface;
use App\DTOs\CardPaymentDetails;
use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Enums\CardBrand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PdvCashSession;
use App\Services\Order\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentOrchestrator
{
    public function __construct(
        private readonly VindiService $vindi,
        private readonly PaymentSplitCalculator $splits = new PaymentSplitCalculator,
    ) {}

    /**
     * Vindi's order_number is unique per token_account, não por banco. Ambientes
     * distintos (staging A, staging B) compartilhando as mesmas credenciais Vindi
     * reusam o mesmo autoincrement de order.id, colidindo remotamente. Prefixamos
     * com um hash curto do nome do banco pra namespacear por ambiente.
     */
    private function reserveAttempt(Order $order, array $attributes, ?string $attempt = null): Payment
    {
        return DB::transaction(function () use ($order, $attributes, $attempt) {
            $locked = Order::withoutGlobalScopes()->where('company_id', $order->company_id)->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($attempt !== null) {
                $database = (string) config('database.connections.'.config('database.default').'.database');
                $reference = substr(md5($database), 0, 6)."-{$attempt}-{$order->id}";
                $existing = $locked->payments()->where('vindi_order_number', $reference)->first();
            } else {
                $existing = $locked->payments()->where('payment_gateway', 'vindi')->whereIn('status', ['pending', 'paid'])->reorder('id', 'desc')->first();
                $database = (string) config('database.connections.'.config('database.default').'.database');
                $reference = substr(md5($database), 0, 6).'-'.Str::random(16)."-{$order->id}";
            }
            if ($existing) {
                return $existing;
            }
            if ($locked->payment_on_delivery || ! in_array($locked->status, ['pending', 'awaiting_payment'], true)
                || $locked->payments()->where('status', 'paid')->exists()) {
                throw new \RuntimeException('Este pedido não está mais aguardando pagamento.');
            }

            return $locked->payments()->create([
                ...$attributes,
                'vindi_order_number' => $reference,
                'payment_gateway' => 'vindi',
                'status' => 'pending',
                'payment_token' => hash('sha256', Str::random(64)),
            ]);
        });
    }

    // ─────────────────────────────────────────────────────────────
    // Roteamento principal
    // ─────────────────────────────────────────────────────────────

    /**
     * Decide qual gateway usar com base no método e cria a cobrança.
     *
     * Retorna resposta padronizada:
     * {
     *   "id":         "...",
     *   "status":     "pending",
     *   "method":     "pix" | "credit_card" | "cash",
     *   "gateway":    "vindi" | "cash" | "card_machine",
     *   "qr_code":    "...",   // só PIX
     *   "copy_paste": "...",   // só PIX
     * }
     */
    public function process(
        Order $order,
        Customer $customer,
        Company $company,
        string $method,
        array $cardData = [],
        int $installments = 1,
        ?string $attempt = null,
    ): array {
        return match (strtoupper($method)) {
            'CREDIT_CARD' => $this->processCreditCard($order, $customer, $company, $cardData, $installments),
            'CASH' => $this->processCash($order),
            'CARD_MACHINE' => $this->processCardMachine($order),
            default => $this->processPix($order, $customer, $company, $attempt),
        };
    }

    /**
     * Processa PIX via Vindi Intermediador e persiste o Payment.
     */
    public function processPix(
        Order $order,
        Customer $customer,
        Company $company,
        ?string $attempt = null,
    ): array {
        $customer = $order->buyer_data !== null ? $order->customer : $customer;
        $chargeAmount = (float) $order->total;
        $affiliateEmail = $company->email;

        if (! $affiliateEmail && config('app.env') === 'production') {
            Log::channel('discord')->critical('Empresa sem email em produção — pagamento PIX sem split de afiliado', [
                'type' => 'payments',
                'company_id' => $company->id,
                'order_id' => $order->id,
                'amount' => $chargeAmount,
            ]);
        }

        Log::channel('discord_pix')->info('PIX: iniciando geração de cobrança', [
            'order_id' => $order->id,
            'company_id' => $company->id,
            'amount' => $chargeAmount,
            'has_affiliate' => (bool) $affiliateEmail,
        ]);

        // Same rule as card: platform commission (1%/3%) applies to the actual
        // net received after gateway fees — not the inflated charge — with
        // delivery fee carved out first. Ver PaymentSplitCalculator.
        $split = $this->splits->pix($order, $company, $chargeAmount);
        $affiliatePercentual = $split->affiliatePercentual;

        Log::channel('payments')->info('Orchestrator: criando cobrança PIX via Vindi', [
            'order_id' => $order->id,
            'subtotal' => $order->subtotal,
            'delivery_fee' => $order->delivery_fee,
            'charge_amount' => $chargeAmount,
            'platform_fee' => $split->platformFee,
            'company_net' => $split->companyNet,
            'affiliate_percentual' => $affiliatePercentual,
            'has_affiliate' => (bool) $affiliateEmail,
        ]);

        $tokenAccount = config('payments.vindi_token_account');

        if (! $tokenAccount && config('app.env') === 'production') {
            Log::channel('discord')->critical('Produção sem credenciais Vindi configuradas — PIX caindo em modo simulação', [
                'type' => 'payments',
                'order_id' => $order->id,
                'company_id' => $company->id,
            ]);
        }

        $payment = $this->reserveAttempt($order, [
            'amount' => $chargeAmount, 'pix_fee' => 0.0,
            'platform_fee' => $split->platformFee, 'company_net_amount' => $split->companyNet,
            'expires_at' => now()->addMinutes(30),
        ], $attempt);
        if ($payment->vindi_transaction_token || $payment->status === 'paid') {
            return ['id' => $payment->vindi_transaction_token, 'status' => $payment->status, 'method' => 'pix', 'gateway' => 'vindi', 'qr_code' => $payment->pix_qr_code, 'copy_paste' => $payment->pix_copy_paste];
        }

        if ($tokenAccount) {
            try {
                $result = $this->vindi->createPixCharge(
                    amount: $chargeAmount,
                    externalRef: $payment->vindi_order_number,
                    customer: $customer,
                    affiliateEmail: $affiliateEmail,
                    affiliatePercentual: $affiliatePercentual,
                    address: $this->vindiAddressFromOrder($order, $customer),
                    deliveryFee: (float) ($order->delivery_fee ?? 0),
                    fallbackPhone: $order->branch?->phone,
                );
            } catch (\Throwable $e) {
                Log::channel('discord_pix')->error('PIX: falha ao criar cobrança via Vindi', [
                    'order_id' => $order->id,
                    'company_id' => $company->id,
                    'amount' => $chargeAmount,
                    'exception_type' => $e::class,
                ]);

                throw $e;
            }

            $payment->update([
                'order_id' => $order->id,
                'vindi_transaction_token' => $result['transaction_token'],
                'vindi_transaction_id' => $result['transaction_id'] ?? null,
                'payment_gateway' => 'vindi',
                'pix_qr_code' => $result['pix_qr_code'],
                'pix_copy_paste' => $result['pix_copy_paste'],
                'amount' => $chargeAmount,
                'pix_fee' => 0.0,
                'platform_fee' => $split->platformFee,
                'company_net_amount' => $split->companyNet,
                'expires_at' => now()->addMinutes(30),
                'payment_token' => hash('sha256', $order->id.$customer->id.Str::random(32)),
            ]);

            Log::channel('payments')->info('PIX Vindi criado', [
                'order_id' => $order->id,
                'charge_amount' => $chargeAmount,
            ]);

            Log::channel('discord_pix')->info('PIX: cobrança criada com sucesso', [
                'order_id' => $order->id,
                'amount' => $chargeAmount,
                'has_qr_code' => ! empty($result['pix_qr_code']),
            ]);
        } else {
            // Modo simulação (sem credenciais Vindi configuradas)
            $companyName = $company->name ?? config('app.name');
            $payment->update([
                'order_id' => $order->id,
                'vindi_transaction_token' => 'sim_vindi_'.uniqid(),
                'payment_gateway' => 'vindi',
                'pix_qr_code' => null,
                'pix_copy_paste' => '00020126580014br.gov.bcb.pix0136SIMULACAO-VINDI52040000530398654'
                    .number_format($chargeAmount, 2, '', '')
                    .'5802BR5924'
                    .mb_substr(preg_replace('/[^A-Z0-9 ]/', '', strtoupper($companyName)), 0, 25)
                    .'6009SAO PAULO62070503***6304ABCD',
                'amount' => $chargeAmount,
                'pix_fee' => 0.0,
                'platform_fee' => $split->platformFee,
                'company_net_amount' => $split->companyNet,
                'expires_at' => now()->addMinutes(30),
                'payment_token' => hash('sha256', $order->id.$customer->id.Str::random(32)),
            ]);

            Log::channel('payments')->info('PIX Vindi simulado (sem credenciais)', [
                'order_id' => $order->id,
            ]);

            Log::channel('discord_pix')->info('PIX: cobrança simulada (sem credenciais Vindi)', [
                'order_id' => $order->id,
                'amount' => $chargeAmount,
            ]);
        }

        return [
            'id' => $payment->vindi_transaction_token,
            'status' => 'pending',
            'method' => 'pix',
            'gateway' => 'vindi',
            'qr_code' => $payment->pix_qr_code,
            'copy_paste' => $payment->pix_copy_paste,
        ];
    }

    /**
     * Processa cartão de crédito via Vindi Intermediador, persiste Payment e, se aprovado,
     * credita carteira e registra transação.
     *
     * @return array{id: string|null, approved: bool, status: string, method: string, gateway: string}
     */
    public function processCreditCard(
        Order $order,
        Customer $customer,
        Company $company,
        array $cardData,
        int $installments = 1,
    ): array {
        // Nunca cobra pedido que já saiu do fluxo de pagamento (admin cancelou enquanto o cliente
        // preenchia o cartão, PIX trocado, já pago): status relido do banco, não do model em memória.
        $currentStatus = Order::withoutGlobalScopes()->whereKey($order->id)->value('status');

        if (! in_array($currentStatus, ['pending', 'awaiting_payment'], true)) {
            Log::channel('payments')->warning('Cartão: cobrança recusada, pedido fora do fluxo de pagamento', [
                'order_id' => $order->id,
                'status' => $currentStatus,
            ]);

            return [
                'id' => null,
                'approved' => false,
                'status' => 'refused',
                'method' => 'credit_card',
                'gateway' => 'vindi',
                'declined' => true,
                'decline_reason' => 'Este pedido não está mais aguardando pagamento.',
            ];
        }

        $affiliateEmail = $company->email;

        if (! $affiliateEmail && config('app.env') === 'production') {
            Log::channel('discord')->critical('Empresa sem email em produção — pagamento cartão sem split de afiliado', [
                'type' => 'payments',
                'company_id' => $company->id,
                'order_id' => $order->id,
                'amount' => (float) $order->total,
            ]);
        }

        $savedCard = null;
        if (! empty($cardData['saved_card_id'])) {
            if (! $customer->exists || ($order->buyer_data !== null && ($order->customer_id !== $customer->id || app(\App\Services\Chat\ChatAccess::class)->customer($order->company_id, true)?->id !== $customer->id))) {
                throw new \RuntimeException('Cartão salvo exige identidade verificada.');
            }
            $savedCard = $customer->cards()->find($cardData['saved_card_id']);

            if (! $savedCard) {
                throw new \RuntimeException('Cartão salvo não encontrado.');
            }
        }

        $brand = $savedCard ? CardBrand::from($savedCard->brand) : CardBrand::fromNumber($cardData['number'] ?? '');
        $cardRate = $brand->rate();
        $cardFeeAbsorbed = (bool) ($company->card_fee_absorbed_by_company ?? false);

        // Fee not absorbed: inflate charge so customer pays the card fee
        // Fee absorbed: company takes the hit from their net
        $chargeAmount = (! $cardFeeAbsorbed && $cardRate < 1.0)
            ? round((float) $order->total / (1.0 - $cardRate), 2)
            : (float) $order->total;

        $cardFee = round($chargeAmount * $cardRate, 3);

        // Platform commission (1%/3%) is applied straight to the actual amount received
        // after the card fee — not inflated by it — with delivery fee carved out first.
        // Ver PaymentSplitCalculator.
        $split = $this->splits->card($order, $company, $chargeAmount, $cardRate);
        $affiliatePercentual = $split->affiliatePercentual;

        Log::channel('payments')->info('Orchestrator: criando cobrança cartão via Vindi', [
            'order_id' => $order->id,
            'original_amount' => $order->total,
            'charge_amount' => $chargeAmount,
            'installments' => $installments,
            'card_brand' => $brand->value,
            'card_rate_pct' => round($cardRate * 100, 3).'%',
            'card_fee_absorbed' => $cardFeeAbsorbed,
            'platform_fee' => $split->platformFee,
            'company_net' => $split->companyNet,
            'affiliate_percentual' => $affiliatePercentual,
            'has_affiliate' => (bool) $affiliateEmail,
        ]);

        $payment = $this->reserveAttempt($order, [
            'amount' => $chargeAmount, 'original_amount' => (float) $order->total,
            'card_fee' => $cardFee, 'card_fee_rate' => $cardRate,
            'platform_fee' => $split->platformFee, 'company_net_amount' => $split->companyNet,
            'installments' => $installments,
        ]);
        if ($payment->vindi_transaction_token || $payment->status === 'paid') {
            return ['id' => $payment->vindi_transaction_token, 'approved' => $payment->status === 'paid', 'status' => $payment->status, 'method' => 'credit_card', 'gateway' => 'vindi'];
        }

        $tokenAccount = config('payments.vindi_token_account');

        if (! $tokenAccount && config('app.env') === 'production') {
            Log::channel('discord')->critical('Produção sem credenciais Vindi configuradas — cartão caindo em modo simulação', [
                'type' => 'payments',
                'order_id' => $order->id,
                'company_id' => $company->id,
            ]);
        }

        if ($tokenAccount) {
            // O cadastro verificado autoriza o cartão salvo; os dados da cobrança
            // vêm do contato confirmado neste pedido, inclusive nome e e-mail.
            $billingCustomer = $order->buyer_data !== null ? $order->customer : $customer;
            $vindiAddress = $this->vindiAddressFromOrder($order, $billingCustomer);

            try {
                $result = $this->vindi->createCreditCardCharge(
                    amount: $chargeAmount,
                    externalRef: $payment->vindi_order_number,
                    card: new CreditCardDTO(
                        holderName: $savedCard ? ($customer->name ?? '') : $cardData['holderName'],
                        number: $savedCard ? '' : $cardData['number'],
                        expiryMonth: $savedCard ? '' : $cardData['expiryMonth'],
                        expiryYear: $savedCard ? '' : $cardData['expiryYear'],
                        ccv: $cardData['ccv'],
                        token: $savedCard?->vindi_card_token,
                    ),
                    holder: new CreditCardHolderDTO(
                        name: $billingCustomer->name,
                        email: $billingCustomer->email ?? '',
                        cpfCnpj: $cardData['cpfCnpj'] ?? $billingCustomer->tax_id ?? '',
                        // O chat manda '' quando o visitante não tem CEP: cai para o endereço do pedido/filial.
                        postalCode: $this->firstFilled($cardData['postalCode'] ?? null, $vindiAddress['postal_code']) ?? '',
                        addressNumber: $this->firstFilled($cardData['addressNumber'] ?? null, $vindiAddress['number']),
                        phone: $billingCustomer->phone ?? null,
                        street: $vindiAddress['street'],
                        complement: $vindiAddress['complement'],
                        neighborhood: $vindiAddress['neighborhood'],
                        city: $vindiAddress['city'],
                        state: $vindiAddress['state'],
                    ),
                    brand: $brand,
                    installments: $installments,
                    affiliateEmail: $affiliateEmail,
                    affiliatePercentual: $affiliatePercentual,
                    company: $company,
                    deliveryFee: (float) ($order->delivery_fee ?? 0),
                );
            } catch (\Throwable $e) {
                Log::channel('discord')->error('Cartão: falha ao criar cobrança via Vindi', [
                    'type' => 'payments',
                    'order_id' => $order->id,
                    'company_id' => $company->id,
                    'amount' => $chargeAmount,
                    'exception_type' => $e::class,
                ]);

                throw $e;
            }

            $transactionToken = $result['transaction_token'];
            $transactionId = $result['transaction_id'] ?? null;
            $approved = ($result['status_name'] ?? '') === 'Aprovada';
            $cardToken = $result['card_token'] ?? null;

            // Mesmo conjunto de status finais de falha usado pelo webhook
            // (ProcessVindiWebhook::handlePaymentFailed) — distingue recusa
            // definitiva de status intermediário (ex: análise antifraude
            // assíncrona), que ainda aguarda confirmação por webhook.
            $declined = in_array($result['status_name'] ?? '', ['Cancelada', 'Não Aprovada', 'Reprovada'], true);
            $declineReason = $result['payment_response'] ?? null;

            Log::channel('payments')->info('Cartão Vindi criado', [
                'order_id' => $order->id,
                'charge_amount' => $chargeAmount,
                'installments' => $installments,
                'approved' => $approved,
                'declined' => $declined,
                'status_name' => $result['status_name'] ?? null,
            ]);
        } else {
            // Modo simulação (sem credenciais Vindi configuradas): aprova
            // direto, igual à maquininha/dinheiro no PDV, pra não travar o
            // fluxo de dev esperando um webhook que nunca vai chegar.
            $transactionToken = 'sim_vindi_'.uniqid();
            $transactionId = null;
            $approved = true;
            $cardToken = null;
            $declined = false;
            $declineReason = null;

            Log::channel('payments')->info('Cartão Vindi simulado (sem credenciais)', [
                'order_id' => $order->id,
                'charge_amount' => $chargeAmount,
            ]);
        }

        $paymentToken = hash('sha256', $order->id.$customer->id.Str::random(32));
        $closedDuringCharge = false;

        try {
            DB::transaction(function () use ($order, $customer, $cardData, $savedCard, $brand, $cardToken, $transactionToken, $transactionId, $chargeAmount, $cardFee, $cardRate, $split, $installments, $paymentToken, $approved, $declined, $payment, &$closedDuringCharge) {
                $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
                if ($payment->status === 'paid') {
                    return;
                }
                $payment->update([
                    'order_id' => $order->id,
                    'vindi_transaction_token' => $transactionToken,
                    'vindi_transaction_id' => $transactionId,
                    'payment_gateway' => 'vindi',
                    'amount' => $chargeAmount,
                    'original_amount' => (float) $order->total,
                    'card_fee' => $cardFee,
                    'card_fee_rate' => $cardRate,
                    'platform_fee' => $split->platformFee,
                    'company_net_amount' => $split->companyNet,
                    'installments' => $installments,
                    'status' => $approved ? 'paid' : ($declined ? 'failed' : 'pending'),
                    'paid_at' => $approved ? now() : null,
                    'payment_token' => $paymentToken,
                ]);

                if ($approved) {
                    // Relido com lock: o pedido pode ter sido cancelado enquanto a Vindi respondia.
                    $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->first() ?? $order;
                    $closed = in_array($locked->status, ['cancelled', 'refunded'], true);

                    // Mesma regra dos webhooks Vindi/Asaas: pedido agendado para o futuro fica
                    // 'scheduled' (sem preparo/nota fiscal/aviso de "pago" antes da hora).
                    if (in_array($locked->status, ['pending', 'awaiting_payment'], true)) {
                        $locked->update(['status' => ($locked->scheduled_at && $locked->scheduled_at->isFuture()) ? 'scheduled' : 'paid']);
                    }

                    $fresh = $locked->fresh();
                    app(WalletServiceInterface::class)->creditForOrder($fresh, $payment);
                    app(TransactionServiceInterface::class)->createForPayment($fresh, $payment);

                    // Cancelado durante a cobrança: não reabre, estorna (ver OrderService).
                    if ($closed) {
                        $closedDuringCharge = true;
                        app(OrderService::class)->refundPaymentForClosedOrder($fresh, $payment, 'card_charge');
                    }
                }

                // Vindi retorna um card_token novo a cada cobrança aprovada (mesmo
                // reusando um salvo) — atualiza sempre, senão o token salvo expira.
                if ($approved && $cardToken) {
                    if ($savedCard) {
                        $savedCard->update(['vindi_card_token' => $cardToken]);
                    } else {
                        $customer->saveVindiCardToken($cardToken, $cardData['number'] ?? '', $brand->value);
                    }
                }
            });
        } catch (\Throwable $e) {
            // Vindi já pode ter aprovado a cobrança (ver log "Cartão Vindi criado" acima)
            // mas o commit local falhou e a transação foi revertida — cliente cobrado,
            // pedido não marcado como pago. Precisa de reconciliação manual.
            Log::channel('discord')->critical('Cartão: transação local falhou após resposta da Vindi — possível cobrança sem pedido pago', [
                'type' => 'payments',
                'order_id' => $order->id,
                'gateway_approved' => $approved,
                'exception_type' => $e::class,
            ]);

            throw $e;
        }

        Log::channel('payments')->info('Cartão: pagamento local persistido', [
            'order_id' => $order->id,
            'approved' => $approved,
        ]);

        if ($closedDuringCharge) {
            return [
                'id' => $transactionToken,
                'approved' => false,
                'status' => 'refused',
                'method' => 'credit_card',
                'gateway' => 'vindi',
                'declined' => true,
                'decline_reason' => 'Este pedido foi cancelado. O valor cobrado será estornado.',
            ];
        }

        return [
            'id' => $transactionToken,
            'approved' => $approved,
            'status' => $approved ? 'paid' : ($declined ? 'failed' : 'pending'),
            'method' => 'credit_card',
            'gateway' => 'vindi',
            'declined' => $declined,
            'decline_reason' => $declineReason,
        ];
    }

    /**
     * Pagamento em dinheiro (PDV). Cria Payment marcado como pago imediatamente.
     * Troco calculado com base em cash_received salvo no pedido.
     */
    public function processCash(Order $order, ?float $amount = null, ?float $cashReceived = null, ?int $cashSessionId = null, ?int $receivedBy = null): array
    {
        $chargeAmount = $amount ?? (float) $order->total;
        $received = $cashReceived ?? (float) ($order->cash_received ?? $chargeAmount);
        $change = max(0.0, round($received - $chargeAmount, 2));

        $payment = Payment::create([
            'order_id' => $order->id,
            'pdv_cash_session_id' => $cashSessionId,
            'received_by' => $receivedBy,
            'payment_gateway' => 'cash',
            'amount' => $chargeAmount,
            'pix_fee' => 0.0,
            'status' => 'paid',
            'paid_at' => now(),
            'payment_token' => hash('sha256', 'cash'.$order->id.now()->timestamp.Str::random(8)),
        ]);

        Log::channel('payments')->info('Pagamento em dinheiro registrado (PDV)', [
            'order_id' => $order->id,
            'amount' => $chargeAmount,
            'cash_received' => $received,
            'change' => $change,
        ]);

        return [
            'id' => $payment->id,
            'status' => 'paid',
            'method' => 'cash',
            'gateway' => 'cash',
            'change' => $change,
        ];
    }

    /**
     * Confirma pagamento coletado no ato da entrega (PDV "receber na entrega").
     * O pedido nasceu 'awaiting_payment' sem Payment; aqui cria o Payment e marca 'paid'
     * (ou mantém o status, se o pedido já avançou no preparo antes do pagamento).
     */
    public function confirmDeliveryPayment(Order $order, ?string $receivedAs = null): array
    {
        // Pedido do totem no caixa: quem recebe escolhe a forma real (dinheiro, cartão do PDV ou Pix manual).
        if ($receivedAs !== null && in_array($receivedAs, ['cash', 'credit_card', 'pix'], true)) {
            $order->update(['payment_method' => $receivedAs]);
        }

        $gateway = match ($order->payment_method) {
            'cash' => 'cash',
            // 'card': cliente do chat que escolheu pagar na maquininha.
            'credit_card', 'card' => 'card_machine',
            'pix' => 'pix_manual',
            default => $order->payment_method,
        };

        $payment = Payment::create([
            'order_id' => $order->id,
            'payment_gateway' => $gateway,
            'amount' => (float) $order->total,
            'pix_fee' => 0.0,
            'status' => 'paid',
            'paid_at' => now(),
            'payment_token' => hash('sha256', 'delivery'.$order->id.now()->timestamp),
        ]);

        // Reatribui pro caixa de quem está confirmando/recebendo agora — o pedido pode
        // ter nascido num caixa que já fechou; o dinheiro entra na conferência de quem
        // realmente o recebeu (mesmo critério usado no fechamento de comandas, ver
        // HasOpenTabs::closeTab).
        $currentSessionId = auth()->id()
            ? PdvCashSession::withoutGlobalScopes()
                ->where('company_id', $order->company_id)
                ->where('branch_id', $order->branch_id)
                ->where('user_id', auth()->id())
                ->whereNull('closed_at')
                ->latest()
                ->value('id')
            : null;

        // Pedido que já avançou no preparo (preparando, pronto, entregue...) sem ter o pagamento
        // registrado mantém a etapa atual — só quem ainda está aguardando pagamento vira 'paid'.
        $order->update([
            'status' => in_array($order->status, ['pending', 'awaiting_payment'], true) ? 'paid' : $order->status,
            'pdv_cash_session_id' => $currentSessionId ?? $order->pdv_cash_session_id,
        ]);

        Log::channel('payments')->info('Pagamento na entrega confirmado (PDV)', [
            'order_id' => $order->id,
            'amount' => $order->total,
            'gateway' => $gateway,
        ]);

        return [
            'id' => $payment->id,
            'status' => 'paid',
            'gateway' => $gateway,
        ];
    }

    /** @return array<int, array{id: int, status: string, gateway: string, amount: float}> */
    public function processIfoodPayments(Order $order, float $prepaidAmount, float $pendingAmount): array
    {
        return $this->processMarketplacePayments($order, 'ifood', $prepaidAmount, $pendingAmount);
    }

    /**
     * Pedido de marketplace (iFood, 99Food): quem cobra o cliente é a plataforma, aqui só fica
     * o registro. A parte paga online entra como paga; a parte a cobrar na entrega (dinheiro ou
     * maquininha) fica pendente e é dada como recebida quando a plataforma conclui o pedido
     * (IfoodOrderStatusSync, Food99OrderStatusSync). Nunca chama gateway de cobrança.
     *
     * @return array<int, array{id: int, status: string, gateway: string, amount: float}>
     */
    public function processMarketplacePayments(Order $order, string $gateway, float $prepaidAmount, float $pendingAmount): array
    {
        $total = (float) $order->total;
        $pending = min($total, max(0.0, round($pendingAmount, 2)));
        $parts = array_filter([
            'paid' => round($total - $pending, 2),
            'pending' => $pending,
        ], fn (float $amount) => $amount > 0);

        if ($parts === []) {
            $parts = ['paid' => $total];
        }

        $created = [];
        foreach ($parts as $status => $amount) {
            $payment = Payment::create([
                'order_id' => $order->id,
                'payment_gateway' => $gateway,
                'amount' => $amount,
                'pix_fee' => 0.0,
                'status' => $status,
                'paid_at' => $status === 'paid' ? now() : null,
                'payment_token' => hash('sha256', $gateway.$order->id.$status.now()->timestamp.Str::random(8)),
            ]);

            $created[] = ['id' => $payment->id, 'status' => $status, 'gateway' => $gateway, 'amount' => $amount];
        }

        Log::channel('payments')->info('Pagamento de marketplace registrado', [
            'order_id' => $order->id,
            'gateway' => $gateway,
            'amount' => $total,
            'prepaid_reported' => $prepaidAmount,
            'pending' => $pending,
        ]);

        return $created;
    }

    private function vindiAddressFromOrder(Order $order, Customer $customer): array
    {
        $branch = $order->branch;

        // Visitante na retirada grava '' no endereço do checkout: '' também cai para a filial,
        // senão a Vindi recusa a cobrança (422: CEP, cidade, UF e número em branco).
        return [
            'street' => $this->firstFilled($order->delivery_address, $customer->address, $branch?->address),
            'number' => $this->firstFilled($order->delivery_number, $customer->number, $branch?->number) ?? 'S/N',
            'complement' => $this->firstFilled($order->delivery_complement, $customer->complement, $branch?->complement),
            'neighborhood' => $this->firstFilled($order->delivery_neighborhood, $customer->neighborhood, $branch?->neighborhood),
            'city' => $this->firstFilled($order->delivery_city, $customer->city, $branch?->city),
            'state' => $this->firstFilled($customer->state, $branch?->state),
            'postal_code' => $this->firstFilled($order->delivery_cep, $customer->cep, $branch?->cep),
        ];
    }

    /** Primeiro valor preenchido: '' e espaços contam como ausentes, ao contrário de ??. */
    private function firstFilled(mixed ...$values): mixed
    {
        return collect($values)->first(fn ($value) => trim((string) $value) !== '');
    }

    /**
     * Maquininha física no PDV — operador cobrou no terminal externo, só registra.
     */
    public function processCardMachine(Order $order, ?float $amount = null, ?CardPaymentDetails $details = null, ?int $cashSessionId = null, ?int $receivedBy = null): array
    {
        $chargeAmount = $amount ?? (float) $order->total;

        $payment = Payment::create([
            'order_id' => $order->id,
            'pdv_cash_session_id' => $cashSessionId,
            'received_by' => $receivedBy,
            'payment_gateway' => 'card_machine',
            'amount' => $chargeAmount,
            'pix_fee' => 0.0,
            'status' => 'paid',
            'paid_at' => now(),
            'payment_token' => hash('sha256', 'card'.$order->id.now()->timestamp.Str::random(8)),
            // Dados de conciliação (NSU, bandeira...) ficam só no banco: o log leva apenas o tipo.
            ...($details?->toPaymentAttributes() ?? ['integration_type' => 'manual']),
        ]);

        Log::channel('payments')->info('Pagamento em cartão (maquininha PDV) registrado', [
            'order_id' => $order->id,
            'amount' => $chargeAmount,
            'card_type' => $details?->type,
        ]);

        return [
            'id' => $payment->id,
            'status' => 'paid',
            'method' => 'credit_card',
            'gateway' => 'card_machine',
        ];
    }

    /**
     * Pix manual no PDV — operador confirmou o recebimento (ex: pix na maquininha
     * ou QR estático da empresa), só registra. Sem geração de cobrança no gateway.
     */
    /**
     * Consumo de funcionário (PDV): fecha o pedido como pago sem entrada de dinheiro. É um débito do
     * funcionário: não passa por caixa, carteira, taxa da plataforma nem nota fiscal.
     */
    public function processStaffAccount(Order $order): array
    {
        $payment = Payment::create([
            'order_id' => $order->id,
            'payment_gateway' => 'staff_account',
            'amount' => (float) $order->total,
            'pix_fee' => 0.0,
            'platform_fee' => 0.0,
            'company_net_amount' => (float) $order->total,
            'status' => 'paid',
            'paid_at' => now(),
            'payment_token' => hash('sha256', 'staff'.$order->id.now()->timestamp.Str::random(8)),
        ]);

        Log::channel('payments')->info('Consumo de funcionário registrado (PDV)', [
            'order_id' => $order->id,
            'staff_user_id' => $order->staff_user_id,
            'amount' => (float) $order->total,
        ]);

        return ['id' => $payment->id, 'status' => 'paid', 'method' => 'staff', 'gateway' => 'staff_account'];
    }

    public function processPixManual(Order $order, ?float $amount = null, ?int $cashSessionId = null, ?int $receivedBy = null): array
    {
        $chargeAmount = $amount ?? (float) $order->total;

        $payment = Payment::create([
            'order_id' => $order->id,
            'pdv_cash_session_id' => $cashSessionId,
            'received_by' => $receivedBy,
            'payment_gateway' => 'pix_manual',
            'amount' => $chargeAmount,
            'pix_fee' => 0.0,
            'status' => 'paid',
            'paid_at' => now(),
            'payment_token' => hash('sha256', 'pix'.$order->id.now()->timestamp.Str::random(8)),
        ]);

        Log::channel('payments')->info('Pagamento Pix manual (PDV) registrado', [
            'order_id' => $order->id,
            'amount' => $chargeAmount,
        ]);

        return [
            'id' => $payment->id,
            'status' => 'paid',
            'method' => 'pix',
            'gateway' => 'pix_manual',
        ];
    }

    /**
     * Processa múltiplas partes de pagamento pro mesmo pedido (split no PDV). Cada
     * parte vira um Payment próprio via processCash/processCardMachine/processPixManual.
     * A soma já foi validada na camada Livewire antes de abrir a transação — aqui é
     * defesa em profundidade, não a validação principal.
     *
     * @param  array<int, array{method: string, amount: float, cash_received?: float, card?: array<string, mixed>|null}>  $parts
     * @param  float|null  $expected  saldo a registrar quando parte do pedido já foi paga (maquininha); null = total
     * @return array<int, array>
     */
    public function processSplit(Order $order, array $parts, ?float $expected = null, ?int $cashSessionId = null, ?int $receivedBy = null): array
    {
        $sum = round(array_sum(array_column($parts, 'amount')), 2);

        if (abs($sum - ($expected ?? (float) $order->total)) > 0.01) {
            throw new \RuntimeException('Soma das partes do pagamento não bate com o total do pedido.');
        }

        $results = [];
        foreach ($parts as $part) {
            $results[] = match ($part['method']) {
                'cash' => $this->processCash($order, (float) $part['amount'], $part['cash_received'] ?? null, $cashSessionId, $receivedBy),
                'credit_card' => $this->processCardMachine($order, (float) $part['amount'], CardPaymentDetails::fromArray($part['card'] ?? null), $cashSessionId, $receivedBy),
                'pix' => $this->processPixManual($order, (float) $part['amount'], $cashSessionId, $receivedBy),
                default => throw new \RuntimeException("Método inválido no split: {$part['method']}"),
            };
        }

        return $results;
    }
}
