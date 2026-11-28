<?php

namespace App\Jobs;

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

        Payment::query()
            ->withoutGlobalScopes()
            ->where('payment_gateway', 'connecttef')
            ->where('status', 'pending')
            ->whereIn('terminal_status', ['sent', 'queued', 'cancel_requested'])
            ->where('terminal_requested_at', '<', $cutoff)
            ->chunkById(100, function ($payments) {
                foreach ($payments as $payment) {
                    $payment->update(['terminal_status' => 'needs_review']);

                    // Só ids: sem documento, referência nem valor no log.
                    Log::channel('payments')->critical('Cobrança na maquininha sem retorno: revisar', [
                        'payment_id' => $payment->id,
                        'order_id' => $payment->order_id,
                    ]);
                }
            });
    }
}
