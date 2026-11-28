<?php

namespace App\Jobs;

use App\Events\OrderStatusUpdated;
use App\Exceptions\CardTerminalEventRejected;
use App\Models\CardTerminalEvent;
use App\Services\Payment\Terminal\CardTerminalLinkService;
use App\Services\Payment\Terminal\CardTerminalPaymentResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Processa um evento do ConnectTEF já persistido pelo ConnectTefWebhookController. Só id no
 * payload da fila; a lógica fica nos services, que são idempotentes.
 */
class ProcessCardTerminalEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public readonly int $eventId) {}

    public function handle(CardTerminalLinkService $links, CardTerminalPaymentResolver $payments): void
    {
        $event = CardTerminalEvent::query()->find($this->eventId);

        if (! $event || $event->processed_at) {
            return;
        }

        $dados = is_array($event->payload['dados'] ?? null) ? $event->payload['dados'] : [];

        try {
            $paidOrder = null;

            match ($event->type) {
                'smartpos.identificado' => $links->completeIdentification($dados),
                'pagamento.aprovado' => $paidOrder = $payments->approved($dados),
                'pagamento.recusado' => $payments->declined($dados),
                // Estorno pela maquininha entra na fase 7 do plano: fica pendente, sem marcar processado.
                'estorno.aprovado', 'estorno.falhou' => throw new CardTerminalEventRejected('Estorno pela maquininha ainda não é tratado.'),
                default => Log::channel('payments')->info('Evento ConnectTEF sem tratamento', ['type' => $event->type]),
            };

            if ($paidOrder) {
                $this->afterCommit(fn () => OrderStatusUpdated::dispatch($paidOrder));
            }

            $event->update(['processed_at' => now(), 'error' => null]);
        } catch (CardTerminalEventRejected $e) {
            // Regra de negócio: não retenta, deixa o motivo registrado para análise.
            $event->update(['error' => Str::limit($e->getMessage(), 500)]);

            if (! in_array($event->type, ['estorno.aprovado', 'estorno.falhou'], true)) {
                $event->update(['processed_at' => now()]);
            }
        }
    }

    public function failed(Throwable $e): void
    {
        CardTerminalEvent::query()->whereKey($this->eventId)->update([
            'error' => Str::limit('Falha ao processar: '.$e::class, 500),
        ]);

        Log::channel('payments')->critical('Falha ao processar evento da maquininha', [
            'event_id' => $this->eventId,
            'exception' => $e::class,
        ]);
    }

    private function afterCommit(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            // O pedido já está pago; falha de broadcast/fila não pode reverter nada.
            Log::channel('payments')->error('Falha em efeito pós-pagamento da maquininha', ['exception' => $e::class]);
        }
    }
}
