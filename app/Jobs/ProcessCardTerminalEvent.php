<?php

namespace App\Jobs;

use App\Enums\OrderChannel;
use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Exceptions\CardTerminalEventRejected;
use App\Models\CardTerminalEvent;
use App\Services\Kiosk\KioskPaidHandler;
use App\Services\Payment\Terminal\CardTerminalLinkService;
use App\Services\Payment\Terminal\CardTerminalPaymentResolver;
use App\Services\Payment\Terminal\CardTerminalRefundResolver;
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

    public function handle(CardTerminalLinkService $links, CardTerminalPaymentResolver $payments, CardTerminalRefundResolver $refunds): void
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
                'estorno.aprovado' => $refunds->approved($dados),
                'estorno.falhou' => $refunds->failed($dados),
                // Impressão da senha do totem: só status da impressão, nunca efeito financeiro.
                'impressao.concluida' => $this->markTicket($dados, 'printed'),
                'impressao.falhou' => $this->markTicket($dados, 'failed'),
                default => Log::channel('payments')->info('Evento ConnectTEF sem tratamento', ['type' => $event->type]),
            };

            if ($paidOrder) {
                // Cozinha e status só depois da aprovação: mesmo se a tela do PDV já foi fechada.
                $this->afterCommit(fn () => OrderStatusUpdated::dispatch($paidOrder));
                // Pedido do totem vai à produção só pelo ponto único (idempotente, uma vez só).
                $this->afterCommit(fn () => $paidOrder->channel === OrderChannel::Totem->value
                    ? app(KioskPaidHandler::class)->handle($paidOrder)
                    : NewOrderPlaced::dispatch($paidOrder->load('customer')));
            }

            $event->update(['processed_at' => now(), 'error' => null]);
        } catch (CardTerminalEventRejected $e) {
            // Regra de negócio: não retenta, deixa o motivo registrado para análise.
            $event->update(['error' => Str::limit($e->getMessage(), 500)]);

            // Sem estorno ou cobrança correspondente ainda: fica sem processed_at para reprocessar depois.
            if (! in_array($event->type, ['estorno.aprovado', 'estorno.falhou'], true)) {
                $event->update(['processed_at' => now()]);
            }
        }
    }

    /** @param  array<string, mixed>  $dados */
    private function markTicket(array $dados, string $status): void
    {
        // Leitura defensiva: o payload de impressao.falhou não é documentado, só a referência importa.
        if (preg_match('/^kt-(\d+)-/', (string) ($dados['referencia'] ?? ''), $m)) {
            \App\Models\Order::withoutGlobalScopes()->whereKey((int) $m[1])
                ->where('channel', OrderChannel::Totem->value)
                ->update(['kiosk_ticket_status' => $status]);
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
