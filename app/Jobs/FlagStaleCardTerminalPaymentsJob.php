<?php

namespace App\Jobs;

use App\Models\CompanyNotification;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Cobrança na maquininha sem retorno há tempo demais vira revisão (needs_review). Nunca cancela nem
 * recobra sozinho: o retorno pode ainda chegar pelo webhook, e o operador confere a máquina.
 */
class FlagStaleCardTerminalPaymentsJob implements ShouldQueue
{
    use Dispatchable, Queueable, SerializesModels;

    public function handle(): void
    {
        $cutoff = now()->subMinutes((int) config('connecttef.stale_after_minutes', 10));

        // "sending" é o intervalo entre gravar a cobrança e a máquina confirmar o recebimento: dura segundos
        // (10 s de timeout x 2 tentativas). Passou de alguns minutos, o processo morreu no meio e ninguém sabe se a máquina
        // recebeu: sem isso o totem ficaria sem cartão ("já existe cobrança aberta") e o pedido preso para sempre.
        $sendingCutoff = now()->subMinutes(max(1, (int) config('connecttef.stale_sending_minutes', 2)));

        Payment::query()
            ->withoutGlobalScopes()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->where(function ($query) use ($cutoff, $sendingCutoff) {
                $query->where(fn ($q) => $q->whereIn('terminal_status', ['sent', 'queued', Payment::TERMINAL_RECEIVED, 'cancel_requested'])->where('terminal_requested_at', '<', $cutoff))
                    ->orWhere(fn ($q) => $q->where('terminal_status', 'sending')->where('terminal_requested_at', '<', $sendingCutoff));
            })
            ->chunkById(100, function ($payments) {
                foreach ($payments as $payment) {
                    $unconfirmed = $payment->terminal_status === 'sending';

                    $payment->update(array_filter([
                        'terminal_status' => 'needs_review',
                        'terminal_message' => $unconfirmed ? 'Não foi possível confirmar o envio à maquininha. Confira na máquina antes de cobrar de novo.' : null,
                    ]));

                    $order = Order::withoutGlobalScopes()
                        ->select(['id', 'company_id', 'order_number'])
                        ->find($payment->order_id);

                    if ($order) {
                        CompanyNotification::create([
                            'company_id' => $order->company_id,
                            'type' => 'card_needs_review',
                            'is_admin_only' => true,
                            'title' => $unconfirmed ? 'Cobrança sem confirmação de envio' : 'Cobrança na maquininha sem retorno',
                            'subtitle' => "Pedido {$order->order_number} aguarda conferência em Conciliar maquininha.",
                            'link' => route('admin.pdv.card-reconcile'),
                        ]);
                    }

                    // Só ids: sem documento, referência nem valor no log.
                    Log::channel('payments')->critical($unconfirmed ? 'Cobrança presa no envio à maquininha: revisar' : 'Cobrança na maquininha sem retorno: revisar', [
                        'payment_id' => $payment->id,
                        'order_id' => $payment->order_id,
                    ]);
                }
            });
    }
}
