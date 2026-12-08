<?php

namespace App\Services\Kiosk;

use App\Models\Order;
use App\Models\Payment;

/**
 * Estado do pedido para a tela do totem (poll de 2 s). Nunca expõe dados pessoais nem ids de
 * gateway: só o que a tela precisa para decidir o próximo passo.
 */
class KioskOrderStatus
{
    public const PAID = 'paid';

    public const WAITING = 'waiting';

    public const DECLINED = 'declined';

    public const REVIEW = 'review';

    public const CANCELLED = 'cancelled';

    public const COUNTER = 'counter';

    /** @return array{state: string, message: ?string, pickup_code: ?string, cancelled?: bool, received?: bool} */
    public function for(Order $order): array
    {
        $base = ['message' => null, 'pickup_code' => $order->pickup_code ? PickupCodeGenerator::format((int) $order->pickup_code) : null];

        if (in_array($order->status, Order::CONFIRMED_STATUSES, true)) {
            return ['state' => self::PAID] + $base;
        }

        if (in_array($order->status, ['cancelled', 'refunded'], true)) {
            $refunded = $order->payments()->where('status', 'paid')->exists() || $order->status === 'refunded';

            return ['state' => self::CANCELLED, 'message' => $refunded
                ? 'Recebemos seu pagamento fora do prazo. O valor foi devolvido. Gere um novo QR.'
                : null] + $base;
        }

        if ($order->payment_on_delivery) {
            return ['state' => self::COUNTER] + $base;
        }

        /** @var Payment|null $payment */
        $payment = $order->payments()->reorder('id', 'desc')->first(); // a relação já vem ordenada: latest() devolveria a primeira

        if (! $payment) {
            return ['state' => self::WAITING] + $base;
        }

        if ($payment->payment_gateway === 'connecttef') {
            if ($payment->cancelledOnTerminal()) {
                return ['state' => self::DECLINED, 'message' => 'Escolha como quer pagar.', 'cancelled' => true] + $base;
            }

            if ($payment->terminalWasBusy()) {
                return ['state' => self::DECLINED, 'message' => 'A maquininha ainda está em outra operação. Aperte cancelar nela e tente de novo.'] + $base;
            }

            return match ($payment->terminal_status) {
                'needs_review', Payment::TERMINAL_AMOUNT_MISMATCH => ['state' => self::REVIEW] + $base,
                // Texto do terminal é para o operador (cita Configurações/ConnectTEF): ao cliente vai mensagem própria.
                'send_failed', Payment::TERMINAL_SEND_UNCONFIRMED => ['state' => self::DECLINED, 'message' => 'A maquininha está indisponível. Tente de novo ou pague no caixa.'] + $base,
                'declined', 'cancelled' => ['state' => self::DECLINED, 'message' => $this->friendlyDeclineMessage($payment->terminal_message)] + $base,
                default => $payment->status === 'failed'
                    ? ['state' => self::DECLINED, 'message' => 'Pagamento não aprovado.'] + $base
                    : ['state' => self::WAITING, 'received' => $payment->terminal_status === Payment::TERMINAL_RECEIVED] + $base,
            };
        }

        return ['state' => self::WAITING] + $base;
    }

    /**
     * Traduz códigos técnicos/CAIXA ALTA devolvidos pela credenciadora para linguagem clara ao cliente no totem,
     * preservando mensagens curtas já legíveis (ex.: "Saldo insuficiente").
     */
    private function friendlyDeclineMessage(?string $raw): string
    {
        $text = trim((string) $raw);

        if ($text === '') {
            return 'Pagamento não aprovado.';
        }

        $normalized = mb_strtoupper(\Illuminate\Support\Str::ascii($text));

        // Mensagens curtas já em linguagem amigável sem código numérico na frente seguem como vieram.
        $looksTechnical = preg_match('/^\d{2,}\s*[-:]/', $text) === 1
            || ($text === mb_strtoupper($text) && mb_strlen($text) >= 6);

        if (! $looksTechnical) {
            return $text;
        }

        return match (true) {
            str_contains($normalized, 'SALDO') || str_contains($normalized, 'INSUFICIENT') => 'Saldo insuficiente. Tente outro cartão ou forma de pagamento.',
            str_contains($normalized, 'SENHA') || str_contains($normalized, 'PIN') => 'Senha incorreta. Tente novamente.',
            str_contains($normalized, 'VENCID') || str_contains($normalized, 'EXPIRAD') => 'Cartão vencido. Tente outro cartão ou forma de pagamento.',
            str_contains($normalized, 'BLOQUEAD') || str_contains($normalized, 'RESTRIT') => 'Cartão bloqueado. Tente outro cartão ou forma de pagamento.',
            str_contains($normalized, 'COMUNICACAO') || str_contains($normalized, 'HOST') || str_contains($normalized, 'TIMEOUT') || str_contains($normalized, 'TEMPO ESGOTADO') => 'Sem comunicação com a operadora do cartão. Tente novamente.',
            str_contains($normalized, 'NEGAD') || str_contains($normalized, 'NAO AUTORIZAD') || str_contains($normalized, 'RECUSAD') => 'Pagamento não autorizado pelo banco. Tente outro cartão ou forma de pagamento.',
            default => 'Pagamento não aprovado. Tente novamente ou escolha outra forma.',
        };
    }
}
