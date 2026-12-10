<?php

namespace App\Services\Payment\Terminal;

use App\Exceptions\CardTerminalEventRejected;
use App\Models\CardTerminalCustomer;
use App\Models\CompanyNotification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTerminal;
use App\Services\Fiscal\FiscalRecipient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Aplica o resultado de uma cobrança na maquininha (pagamento.aprovado / pagamento.recusado) ao
 * Payment da referência. Idempotente: webhook repetido não altera nada. Devolve o pedido que acabou
 * de ficar pago, para o job disparar OrderStatusUpdated depois do commit.
 */
class CardTerminalPaymentResolver
{
    /**
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    public function approved(array $dados): ?Order
    {
        return DB::transaction(function () use ($dados) {
            $payment = $this->lockPayment($dados);
            $order = Order::withoutGlobalScopes()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();

            $this->assertDocument($payment, $order->company_id, $dados);

            if ($payment->origin === 'pdv_table') {
                $items = is_array($dados['pagamentos'] ?? null) ? array_values($dados['pagamentos']) : [];
                $data = $dados + (count($items) === 1 && is_array($items[0]) ? $items[0] : []);
                app(\App\Services\Pdv\TableTerminalChargeService::class)->approved($payment, $data);

                return null;
            }

            // Já aplicado: nada a fazer (webhook reenviado ou duplicado).
            if ($payment->status === 'paid') {
                return null;
            }

            // Com uma forma só em `pagamentos[]`, o item completa o que não veio no topo.
            $items = is_array($dados['pagamentos'] ?? null) ? array_values($dados['pagamentos']) : [];
            $data = $dados + (count($items) === 1 && is_array($items[0]) ? $items[0] : []);

            $expectedCents = (int) round(((float) $payment->amount) * 100);
            // Sem valor legível no evento, mantém o cobrado (nunca grava zero) e manda para revisão.
            $reportedCents = $this->reportedCents($data);
            $realCents = $reportedCents ?? $expectedCents;

            // Cobrança cancelada no PDV (ou pedido já cancelado, venda refeita com outra forma) e aprovada
            // depois: o dinheiro entrou. Aceita, mas exige revisão (estorno ou acerto com o cliente).
            $orderClosed = in_array($order->status, ['cancelled', 'refunded'], true);

            // Aprovação que chega depois de o envio ter sido dado como falho (send_failed) ou com o pedido já pago por
            // outra cobrança: o cliente pode ter pago duas vezes. Aceita (o dinheiro entrou) e exige revisão.
            // No pagamento dividido é normal já haver outra parte paga: só é suspeito quando a soma passa do total.
            $otherPaid = round((float) Payment::query()
                ->where('order_id', $order->id)
                ->where('id', '!=', $payment->id)
                ->where('status', 'paid')
                ->sum('amount'), 2);
            $paidElsewhere = $otherPaid > 0 && $otherPaid + $realCents / 100 > round((float) $order->total, 2) + 0.009;
            // Totem liberado após remoção aceita: a aprovação pode chegar com o cliente já longe (ou ser o próximo
            // cliente pagando a cobrança antiga), mesmo depois de o job ter trocado o estado para revisão.
            $releasedByTotem = $payment->origin === 'totem' && $payment->terminal_message === Payment::TERMINAL_REMOVAL_REQUESTED;

            $wasCancelledBefore = $orderClosed || in_array($payment->terminal_status, ['cancel_requested', 'cancelled', 'send_failed'], true);
            $needsReview = $wasCancelledBefore || $releasedByTotem || $paidElsewhere;

            if ($reportedCents === null) {
                $needsReview = true;
                Log::channel('payments')->critical('Aprovação na maquininha sem valor: conferir o valor cobrado', [
                    'company_id' => $order->company_id,
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                ]);
            }

            if ($paidElsewhere) {
                Log::channel('payments')->critical('Aprovação na maquininha com o pedido já pago por outra cobrança: possível cobrança em dobro', [
                    'company_id' => $order->company_id,
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                ]);
            }

            // Divergência: grava o valor real cobrado, alerta e segura o pedido ainda aberto (nada vai à produção
            // nem sai nota até o gerente decidir). Pedido já encerrado segue o aviso de revisão.
            $mismatch = $realCents !== $expectedCents;
            // No pagamento dividido não segura: o que faltar (ou sobrar) aparece no saldo que o caixa ainda recebe.
            $held = $mismatch && (
                $payment->origin === 'pdv_tab'
                || ($order->status === 'awaiting_payment' && $order->payment_method !== 'split')
            );

            if ($mismatch) {
                $needsReview = true;
                $order->forceFill(['fiscal_auto_skip' => true])->save();

                Log::channel('payments')->critical('Valor aprovado na maquininha diferente do cobrado', [
                    'company_id' => $order->company_id,
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                    'expected_cents' => $expectedCents,
                    'real_cents' => $realCents,
                ]);
            }

            if ($orderClosed || in_array($payment->terminal_status, ['cancel_requested', 'cancelled', 'send_failed'], true)) {
                Log::channel('payments')->critical('Pagamento aprovado depois de cancelamento na maquininha', [
                    'company_id' => $order->company_id,
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                    'order_cancelled' => $orderClosed,
                ]);
            }

            $authorization = $this->authorization($data);
            $parcelas = max(1, (int) ($data['parcelas'] ?? $payment->installments ?? 1));
            $forma = mb_strtolower(Str::ascii(trim((string) ($data['formaPagamento'] ?? $authorization['tipoPagamento'] ?? ''))));
            $type = $this->cardType($forma);

            // Pix só é esperado quando a cobrança pediu Pix (e vice-versa); voucher nunca é pedido. Trocar de forma
            // na máquina muda onde o dinheiro cai e o que vai na NFC-e, e parcelas > 1 no totem (sem parcelamento) é fora do combinado:
            // o dinheiro entrou, então aceita, mas vai para revisão e a nota automática do pedido é travada.
            $anomalousForm = $forma !== ''
                && ($type === null || ($type === 'pix') !== ($payment->card_type === 'pix'));
            $unexpectedInstallments = $payment->origin === 'totem' && $parcelas > 1;

            if ($anomalousForm || $unexpectedInstallments) {
                $needsReview = true;
                $order->forceFill(['fiscal_auto_skip' => true])->save();

                Log::channel('payments')->critical('Pagamento aprovado na maquininha fora do combinado', [
                    'company_id' => $order->company_id,
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                    'anomaly' => $anomalousForm ? 'forma_'.$forma : 'parcelas_'.$parcelas,
                ]);
            }

            $payment->fill([
                'amount' => $realCents / 100,
                'status' => 'paid',
                'paid_at' => now(),
                // Forma ausente no evento mantém o tipo pedido; voucher fica sem tipo e já vai para revisão.
                'card_type' => $forma === '' ? $payment->card_type : $type,
                'installments' => in_array($type, ['debit', 'pix'], true) ? 1 : $parcelas,
                'card_brand' => $this->brandCode($data['bandeiraCartao'] ?? null) ?? $payment->card_brand,
                // Cortados no tamanho da coluna; o valor integral fica em terminal_authorization (usado no estorno).
                'card_auth_code' => filled($authorization['codigo'] ?? null) ? mb_substr((string) $authorization['codigo'], 0, 64) : null,
                'acquirer_transaction_id' => filled($authorization['numeroTransacao'] ?? null) ? mb_substr((string) $authorization['numeroTransacao'], 0, 35) : null,
                'integration_type' => 'integrated',
                'terminal_status' => match (true) {
                    $held => Payment::TERMINAL_AMOUNT_MISMATCH,
                    $needsReview => 'needs_review',
                    default => 'approved',
                },
                'terminal_message' => $mismatch
                    ? 'Cobrado '.$this->money($expectedCents).', aprovado '.$this->money($realCents).' na maquininha.'
                    : $this->operatorMessage($dados),
                'terminal_authorization' => $authorization ?: null,
                'terminal_resolved_at' => now(),
                'webhook_payload' => $dados,
            ]);
            $payment->save();

            $this->touchTerminal($payment);

            if ($held) {
                $this->notifyHeld($order);

                return null;
            }

            // No totem, segundo pagamento do mesmo pedido também avisa, mesmo sem a cobrança ter sido cancelada.
            if (($releasedByTotem || ($payment->origin === 'totem' && $paidElsewhere)) && ! $orderClosed) {
                $this->notifyPaidAfterCancel($order, $paidElsewhere);
            } elseif ($wasCancelledBefore || $paidElsewhere) {
                $this->notifyPdvReviewNeeded($order, $paidElsewhere, $orderClosed);
            }

            // Só fecha o pedido quando nenhuma outra parte está pendente e os pagamentos cobrem o total.
            // O totem nunca divide pagamento: coberto o total, outra cobrança pendente (cancelada pelo cliente ou a nova)
            // não segura o pedido.
            $stillPending = $payment->origin !== 'totem' && Payment::query()
                ->where('order_id', $order->id)
                ->where('id', '!=', $payment->id)
                ->where('status', 'pending')
                ->exists();

            if ($order->status !== 'awaiting_payment' || $stillPending || ! $order->isCoveredByPayments()) {
                return null;
            }

            $order->update(['status' => 'paid']);

            return $order;
        });
    }

    /**
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    public function declined(array $dados): void
    {
        DB::transaction(function () use ($dados) {
            $payment = $this->lockPayment($dados);
            $order = Order::withoutGlobalScopes()->whereKey($payment->order_id)->firstOrFail();

            $this->assertDocument($payment, $order->company_id, $dados);

            // Recusa depois de aprovado (ou repetida) não desfaz nada.
            if ($payment->status !== 'pending') {
                return;
            }

            $payment->update([
                'status' => 'failed',
                'terminal_status' => 'declined',
                'terminal_message' => $this->operatorMessage($dados),
                'terminal_resolved_at' => now(),
                'webhook_payload' => $dados,
            ]);

            $this->touchTerminal($payment);
        });
    }

    /**
     * Aviso do terminal de que a cobrança chegou na tela da maquininha (RECEBIDA_POS). Só informa a UI
     * (PDV e Totem): nunca tem efeito financeiro. Referência desconhecida ou de outra empresa é ignorada.
     */
    public function received(string $reference, string $document): void
    {
        if ($reference === '') {
            return;
        }

        $payment = Payment::query()
            ->where('payment_gateway', 'connecttef')
            ->where('terminal_charge_id', $reference)
            ->where('status', 'pending')
            ->whereIn('terminal_status', ['sending', 'sent', 'queued'])
            ->first();

        if (! $payment) {
            return;
        }

        $companyId = Order::withoutGlobalScopes()->whereKey($payment->order_id)->value('company_id');

        if (! $companyId) {
            return;
        }

        try {
            $this->assertDocument($payment, (int) $companyId, ['documentoCliente' => $document]);
        } catch (CardTerminalEventRejected) {
            return;
        }

        Payment::query()
            ->whereKey($payment->id)
            ->where('status', 'pending')
            ->whereIn('terminal_status', ['sending', 'sent', 'queued'])
            ->update(['terminal_status' => Payment::TERMINAL_RECEIVED]);
    }

    /**
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    private function lockPayment(array $dados): Payment
    {
        $reference = (string) ($dados['referencia'] ?? '');

        $payment = $reference === ''
            ? null
            : Payment::query()->where('terminal_charge_id', $reference)->lockForUpdate()->first();

        if (! $payment) {
            throw new CardTerminalEventRejected('Cobrança da maquininha não encontrada para a referência.');
        }

        return $payment;
    }

    /**
     * O documento do evento precisa ser o do cliente ConnectTEF da maquininha que cobrou. A empresa pode ter
     * mais de um cliente cadastrado (troca de CPF/CNPJ), então "o primeiro da empresa" recusaria venda aprovada.
     *
     * @param  array<string, mixed>  $dados
     *
     * @throws CardTerminalEventRejected
     */
    private function assertDocument(Payment $payment, int $companyId, array $dados): void
    {
        $customerId = PaymentTerminal::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereKey($payment->payment_terminal_id)
            ->value('card_terminal_customer_id');

        $customer = $customerId ? CardTerminalCustomer::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('provider', 'connecttef')
            ->find($customerId) : null;

        $document = FiscalRecipient::normalizeDocument((string) ($dados['documentoCliente'] ?? ''));

        if (! $customer || $customer->document !== $document) {
            Log::channel('payments')->warning('Evento da maquininha com documento de outra empresa', [
                'company_id' => $companyId,
            ]);

            throw new CardTerminalEventRejected('Documento do evento não confere com a empresa da cobrança.');
        }
    }

    private function money(int $cents): string
    {
        return 'R$ '.number_format($cents / 100, 2, ',', '.');
    }

    private function notifyHeld(Order $order): void
    {
        CompanyNotification::create([
            'company_id' => $order->company_id,
            'type' => 'card_amount_mismatch',
            'is_admin_only' => true,
            'title' => 'Maquininha aprovou valor diferente',
            'subtitle' => "Pedido {$order->order_number} está segurado. Confira e libere ou cancele em Conciliar maquininha.",
            'link' => route('admin.pdv.card-reconcile'),
        ]);
    }

    private function notifyPaidAfterCancel(Order $order, bool $paidTwice): void
    {
        CompanyNotification::create([
            'company_id' => $order->company_id,
            'type' => 'card_paid_after_cancel',
            'is_admin_only' => true,
            'title' => $paidTwice ? 'Dois pagamentos no mesmo pedido do totem' : 'Pagamento aprovado depois de cancelar no totem',
            'subtitle' => $paidTwice
                ? "Pedido {$order->order_number} recebeu dois pagamentos. Confira e devolva um deles."
                : "Pedido {$order->order_number} foi para o preparo. Confira quem pagou: o cliente já pode ter saído.",
            'link' => route('admin.orders.show', $order->id),
        ]);
    }

    private function notifyPdvReviewNeeded(Order $order, bool $paidTwice, bool $orderClosed): void
    {
        CompanyNotification::create([
            'company_id' => $order->company_id,
            'type' => 'card_paid_after_cancel',
            'is_admin_only' => true,
            'title' => match (true) {
                $paidTwice => 'Possível cobrança em dobro na maquininha',
                $orderClosed => 'Maquininha aprovou pedido já cancelado',
                default => 'Maquininha aprovou cobrança cancelada',
            },
            'subtitle' => match (true) {
                $paidTwice => "Pedido {$order->order_number} recebeu mais de um pagamento. Confira e estorne o excedente.",
                $orderClosed => "Pedido {$order->order_number} foi aprovado na maquininha após cancelamento. Confira em Conciliar maquininha.",
                default => "Pedido {$order->order_number} foi aprovado após tentativa de cancelamento/falha de envio. Confira em Conciliar maquininha.",
            },
            'link' => route('admin.pdv.card-reconcile'),
        ]);
    }

    private function touchTerminal(Payment $payment): void
    {
        if ($payment->payment_terminal_id) {
            PaymentTerminal::withoutGlobalScopes()
                ->whereKey($payment->payment_terminal_id)
                ->update(['last_operation_at' => now()]);
        }
    }

    private function cardType(string $forma): ?string
    {
        return match (true) {
            str_starts_with($forma, 'credit') => 'credit',
            str_starts_with($forma, 'debit') => 'debit',
            str_starts_with($forma, 'pix') => 'pix',
            default => null,
        };
    }

    /** @param  array<string, mixed>  $data */
    private function reportedCents(array $data): ?int
    {
        if (is_numeric($data['valorCentavos'] ?? null) && (int) $data['valorCentavos'] > 0) {
            return (int) $data['valorCentavos'];
        }

        $formatted = (string) preg_replace('/[^\d.,]/', '', (string) ($data['valorFormatado'] ?? ''));

        if (str_contains($formatted, ',')) {
            $formatted = str_replace(['.', ','], ['', '.'], $formatted);
        }

        return is_numeric($formatted) && (float) $formatted > 0 ? (int) round(((float) $formatted) * 100) : null;
    }

    /**
     * A documentação do ConnectTEF mostra o código em `autorizacao.codigo` e, em outro exemplo, como
     * `codigoAutorizacao`. Só o nome da chave é unificado; os valores seguem como vieram.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function authorization(array $data): array
    {
        $authorization = is_array($data['autorizacao'] ?? null) ? $data['autorizacao'] : [];
        $code = $authorization['codigo'] ?? $authorization['codigoAutorizacao'] ?? $data['codigoAutorizacao'] ?? null;

        if (filled($code)) {
            $authorization['codigo'] = (string) $code;
        }

        return $authorization;
    }

    private function brandCode(mixed $raw): ?string
    {
        $raw = mb_strtoupper(trim((string) $raw));

        if ($raw === '') {
            return null;
        }

        // Débito costuma vir pelo nome do produto (Electron, Maestro). "ELO" só como início de palavra.
        $patterns = [
            '/VISA|ELECTRON/' => 'visa', '/MASTER|MAESTRO/' => 'mastercard', '/\bELO/' => 'elo', '/HIPER/' => 'hipercard',
            '/AMEX|AMERICAN/' => 'amex', '/DINERS/' => 'diners', '/CABAL/' => 'cabal', '/SOROCRED/' => 'sorocred',
        ];

        foreach ($patterns as $pattern => $code) {
            if (preg_match($pattern, $raw) === 1) {
                return $code;
            }
        }

        return 'outra';
    }

    /** @param  array<string, mixed>  $dados */
    private function operatorMessage(array $dados): ?string
    {
        $message = $dados['resultadoSmartPOS']['mensagemOperador'] ?? null;

        return filled($message) ? mb_substr((string) $message, 0, 500) : null;
    }
}
