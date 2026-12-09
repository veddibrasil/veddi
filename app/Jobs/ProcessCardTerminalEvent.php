<?php

namespace App\Jobs;

use App\Enums\OrderChannel;
use App\Events\NewOrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Exceptions\CardTerminalEventRejected;
use App\Models\CardTerminalCustomer;
use App\Models\CardTerminalEvent;
use App\Models\Order;
use App\Services\Fiscal\FiscalRecipient;
use App\Services\Kiosk\KioskOrderService;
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
                'impressao.falhou' => $this->markTicket($dados, $this->printedAnyway($dados) ? 'printed' : 'failed'),
                default => Log::channel('payments')->info('Evento ConnectTEF sem tratamento', ['type' => $event->type]),
            };

            if ($paidOrder) {
                // Cozinha e status só depois da aprovação: mesmo se a tela do PDV já foi fechada.
                $this->afterCommit(fn () => OrderStatusUpdated::dispatch($paidOrder));
                // Pedido do totem vai à produção só pelo ponto único (idempotente, uma vez só).
                $this->afterCommit(fn () => $paidOrder->channel === OrderChannel::Totem->value
                    ? app(KioskPaidHandler::class)->handle($paidOrder)
                    : NewOrderPlaced::dispatch($paidOrder->load('customer')));

                // Pedido do totem já pago: as outras cobranças dele não podem ficar esperando alguém pagar.
                if ($paidOrder->channel === OrderChannel::Totem->value) {
                    $this->afterCommit(fn () => app(KioskOrderService::class)->requestCardCancel($paidOrder));
                }
            }

            $event->update(['processed_at' => now(), 'error' => null]);
        } catch (CardTerminalEventRejected $e) {
            // Regra de negócio: não retenta, deixa o motivo registrado para análise.
            $event->update(['error' => Str::limit($e->getMessage(), 500)]);

            // Estorno sem correspondente pode ter chegado antes de a referência ser gravada: fica sem processed_at
            // e volta para a fila (a reentrega do ConnectTEF seria descartada como duplicada).
            if (! in_array($event->type, ['estorno.aprovado', 'estorno.falhou'], true)) {
                $event->update(['processed_at' => now()]);
            } elseif ($this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 1800);
            }
        }
    }

    /**
     * Visto em produção (03/12, Smart POS Mercado Pago): impressão que saiu no papel chega como impressao.falhou,
     * sem código e com "Impressão realizada com sucesso". Sem isto a tela dizia ao cliente que não imprimiu.
     *
     * @param  array<string, mixed>  $dados
     */
    private function printedAnyway(array $dados): bool
    {
        $result = $dados['resultadoSmartPOS'] ?? [];

        return ($result['executado'] ?? false) === true
            && blank($result['codigoStatus'] ?? null)
            && str_contains(Str::lower(Str::ascii((string) ($result['mensagemOperador'] ?? ''))), 'impressao realizada com sucesso');
    }

    /**
     * Retorno da impressão da senha do totem. O pedido é achado pela referência exata que o sistema gerou e guardou
     * (`orders.kiosk_ticket_ref`, com UUID: não dá para adivinhar nem forjar com o id de outro pedido). Se o evento trouxer
     * o documento do cliente ConnectTEF, ele precisa ser o da empresa do pedido, como nos eventos de pagamento e
     * estorno. O payload de impressao.falhou não é documentado, então a falta do documento não impede a atualização.
     *
     * @param  array<string, mixed>  $dados
     */
    private function markTicket(array $dados, string $status): void
    {
        $reference = (string) ($dados['referencia'] ?? '');

        if (! str_starts_with($reference, 'kt-')) {
            return;
        }

        $order = Order::withoutGlobalScopes()
            ->where('kiosk_ticket_ref', $reference)
            ->where('channel', OrderChannel::Totem->value)
            ->first();

        if (! $order) {
            Log::channel('payments')->info('Evento de impressão sem pedido correspondente');

            return;
        }

        if (filled($dados['documentoCliente'] ?? null)) {
            $known = CardTerminalCustomer::withoutGlobalScopes()
                ->where('company_id', $order->company_id)
                ->where('provider', 'connecttef')
                ->where('document', FiscalRecipient::normalizeDocument((string) $dados['documentoCliente']))
                ->exists();

            if (! $known) {
                Log::channel('payments')->warning('Evento de impressão com documento de outra empresa', ['company_id' => $order->company_id]);

                return;
            }
        }

        Order::withoutGlobalScopes()
            ->whereKey($order->id)
            ->where('company_id', $order->company_id)
            ->update(['kiosk_ticket_status' => $status]);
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
