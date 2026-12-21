<?php

namespace App\Services\Printing;

use App\Contracts\PrinterServiceInterface;
use App\Events\PrintJobQueued;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Order;
use App\Models\PrintJob;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fila de impressão automática por filial.
 *
 * Antes, toda tela aberta da filial (PDV, fila da cozinha) imprimia sozinha o mesmo pedido:
 * duas telas = duas vias, e o QZ Tray de um computador sem a impressora USB da estação
 * escolhia outra "parecida". Agora cada via é uma linha em print_jobs; as telas disputam a
 * linha com um UPDATE condicional ({@see claim()}) e só uma imprime. A tela só tenta pegar a
 * via quando tem a impressora da estação no próprio computador (conferido no navegador).
 *
 * Criar via nunca derruba venda, aceite ou comanda: erro aqui só vai pro log.
 * Consultas usam withoutGlobalScopes() com company_id/branch_id explícitos porque a via nasce
 * também fora de request (job do iFood, webhook da maquininha).
 */
class PrintQueue
{
    public function __construct(private readonly PrinterServiceInterface $printer) {}

    /**
     * Venda paga no PDV: uma via por impressora ativa com cupom automático e com "vendas
     * diretas do PDV" ligado (a cozinha de quem vende pronto no balcão desliga: Maringá saía
     * caixa + cozinha até pra água). Cozinha e bar só quando o pedido tem item da estação
     * (antes saía um papel "nenhum item desta estação"). Comanda não passa por aqui.
     *
     * @return Collection<int, PrintJob>
     */
    public function queuePaidOrder(Order $order): Collection
    {
        return $this->autoPrinters($order)
            ->filter(fn (BranchPrinter $printer) => $printer->print_direct_sales
                && $this->hasItemsFor($order, $printer->station))
            ->map(fn (BranchPrinter $printer) => $this->queue($order, $printer->station, 'paid', null, "paid:{$order->id}:{$printer->station}"))
            ->filter()
            ->values();
    }

    /**
     * Pedido de fora do PDV (chat, marketplace, totem, API) pronto pra produção: via da
     * cozinha/bar com cupom automático. A chave é a mesma na chegada e no aceite, então o
     * pedido nunca sai duas vezes por esse caminho.
     *
     * @return Collection<int, PrintJob>
     */
    public function queueProduction(Order $order): Collection
    {
        if ($order->order_type === 'pdv') {
            return collect();
        }

        return $this->autoPrinters($order)
            ->filter(fn (BranchPrinter $printer) => in_array($printer->station, ['cozinha', 'bar'], true)
                && $this->hasItemsFor($order, $printer->station))
            ->map(fn (BranchPrinter $printer) => $this->queue($order, $printer->station, 'production', null, "production:{$order->id}:{$printer->station}"))
            ->filter()
            ->values();
    }

    /**
     * Comanda enviada à produção. $itemsByStation: estação => [{item_id, qty}] dos itens deste
     * envio, ou null pra via com todos os itens da estação ("reimprimir tudo"). Guardar os itens
     * evita que uma via impressa atrasada repita o que entrou depois. $incremental: a comanda já
     * tinha ido pra produção, o papel sai como "ITEM NOVO". Vale toda impressora ativa da
     * estação, com ou sem cupom automático (o botão é o pedido de impressão).
     *
     * @param  array<string, array<int, array{item_id: int, qty: int}>|null>  $itemsByStation
     * @return Collection<int, PrintJob>
     */
    public function queueTab(Order $order, array $itemsByStation, bool $incremental = false): Collection
    {
        $sendId = (string) Str::uuid();
        $reason = $incremental ? PrintJob::REASON_TAB_MORE : PrintJob::REASON_TAB;

        return collect($itemsByStation)
            ->map(fn (?array $items, string $station) => $this->queue($order, $station, $reason, $items, "tab:{$order->id}:{$station}:{$sendId}"))
            ->filter()
            ->values();
    }

    /** "Imprimir de novo" na tela de impressoras: via nova, sem chave (o operador pediu). */
    public function queueReprint(PrintJob $original): ?PrintJob
    {
        $order = Order::withoutGlobalScopes()->find($original->order_id);

        return $order ? $this->queue($order, $original->station, 'reprint', $original->items, null) : null;
    }

    /**
     * Vias que esta tela pode tentar pegar agora. Antes de listar, arruma a fila da filial:
     * via velha vira "não impressa" e via pega sem confirmação volta (ou falha).
     *
     * @param  array<int, string>  $stations
     * @return Collection<int, PrintJob>
     */
    public function pendingFor(int $companyId, int $branchId, array $stations): Collection
    {
        $this->housekeep($companyId, $branchId);

        if ($stations === []) {
            return collect();
        }

        return PrintJob::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->where('status', PrintJob::STATUS_PENDING)
            ->whereIn('station', $stations)
            ->where('created_at', '>=', $this->cutoff())
            ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->orderBy('id')
            ->limit(20)
            ->get();
    }

    /** Pega a via pra esta aba. Só uma consegue: UPDATE condicional no status. */
    public function claim(PrintJob $job, string $agentId): bool
    {
        $printer = $this->printerFor($job);

        if (! $printer) {
            $this->markFailed($job, 'Impressora da estação removida ou inativa.');

            return false;
        }

        return PrintJob::withoutGlobalScopes()
            ->whereKey($job->id)
            ->where('status', PrintJob::STATUS_PENDING)
            ->where('created_at', '>=', $this->cutoff())
            ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->update([
                'status' => PrintJob::STATUS_PRINTING,
                'claimed_by' => $agentId,
                'claimed_at' => now(),
                'printer_label' => $this->printerLabel($printer),
                'updated_at' => now(),
            ]) === 1;
    }

    public function complete(PrintJob $job, string $agentId): bool
    {
        return PrintJob::withoutGlobalScopes()
            ->whereKey($job->id)
            ->where('status', PrintJob::STATUS_PRINTING)
            ->where('claimed_by', $agentId)
            ->update([
                'status' => PrintJob::STATUS_PRINTED,
                'printed_at' => now(),
                'last_error' => null,
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * A impressão falhou nesta aba. $countAttempt=false: a aba desistiu antes de tentar (QZ
     * caiu entre a consulta e a impressão), a via volta pra fila sem gastar tentativa.
     */
    public function fail(PrintJob $job, string $agentId, string $error, bool $countAttempt = true): bool
    {
        $attempts = $job->attempts + ($countAttempt ? 1 : 0);
        $gaveUp = $attempts >= $this->maxAttempts();

        return PrintJob::withoutGlobalScopes()
            ->whereKey($job->id)
            ->where('status', PrintJob::STATUS_PRINTING)
            ->where('claimed_by', $agentId)
            ->update([
                'status' => $gaveUp ? PrintJob::STATUS_FAILED : PrintJob::STATUS_PENDING,
                'attempts' => $attempts,
                'available_at' => $gaveUp || ! $countAttempt ? null : now()->addSeconds((int) config('printing.queue.retry_delay_seconds', 10)),
                'claimed_by' => null,
                'claimed_at' => null,
                'last_error' => mb_substr($error, 0, 300),
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * Impressora e bytes ESC/POS da via, montados na hora (pedido com os dados atuais).
     *
     * @return array{printer: array{connection_type: string, ip: ?string, port: ?int, name: ?string}, payload: string}|null
     */
    public function payload(PrintJob $job): ?array
    {
        $printer = $this->printerFor($job);
        $order = Order::withoutGlobalScopes()
            ->with(['items.product.category', 'customer', 'branch.printers', 'payment', 'coupon', 'attendant', 'activeFiscalNote'])
            ->find($job->order_id);

        if (! $printer || ! $order) {
            return null;
        }

        $company = Company::withoutGlobalScopes()->find($job->company_id);
        $bytes = $this->printer->buildOrderReceipt($order, $job->station, $company, $this->itemsOverride($order, $job), $job->reason === PrintJob::REASON_TAB_MORE);

        return [
            'printer' => self::printerTarget($printer),
            'payload' => base64_encode($bytes),
        ];
    }

    /** @return array{connection_type: string, ip: ?string, port: ?int, name: ?string} */
    public static function printerTarget(BranchPrinter $printer): array
    {
        return [
            'connection_type' => $printer->connection_type,
            'ip' => $printer->ip_address,
            'port' => $printer->port,
            'name' => $printer->printer_name,
        ];
    }

    public function printerFor(PrintJob $job): ?BranchPrinter
    {
        return BranchPrinter::withoutGlobalScopes()
            ->where('company_id', $job->company_id)
            ->where('branch_id', $job->branch_id)
            ->where('station', $job->station)
            ->where('active', true)
            ->first();
    }

    private function queue(Order $order, string $station, string $reason, ?array $items, ?string $dedupeKey): ?PrintJob
    {
        try {
            $hasPrinter = BranchPrinter::withoutGlobalScopes()
                ->where('company_id', $order->company_id)
                ->where('branch_id', $order->branch_id)
                ->where('station', $station)
                ->where('active', true)
                ->exists();

            if (! $hasPrinter) {
                return null;
            }

            $attributes = [
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'order_id' => $order->id,
                'station' => $station,
                'reason' => $reason,
                'items' => $items,
                'dedupe_key' => $dedupeKey,
                'status' => PrintJob::STATUS_PENDING,
                'created_by' => auth()->id(),
            ];

            $job = $dedupeKey === null
                ? PrintJob::withoutGlobalScopes()->create($attributes)
                : $this->createOnce($dedupeKey, $attributes);

            if ($job === null) {
                return null;
            }

            Log::channel('orders')->info('[print-queue] via na fila', [
                'print_job_id' => $job->id,
                'order_id' => $order->id,
                'branch_id' => $order->branch_id,
                'station' => $station,
                'reason' => $reason,
            ]);

            $this->announce($job);

            return $job;
        } catch (Throwable $e) {
            Log::channel('orders')->error('[print-queue] falha ao criar via de impressão', [
                'order_id' => $order->id,
                'station' => $station,
                'reason' => $reason,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** Cria a via só se a chave ainda não existe; repetição do mesmo evento devolve null. */
    private function createOnce(string $dedupeKey, array $attributes): ?PrintJob
    {
        if (PrintJob::withoutGlobalScopes()->where('dedupe_key', $dedupeKey)->exists()) {
            return null;
        }

        try {
            // Savepoint: dentro da transação da venda, a violação de unique (corrida com outro
            // processo) não pode abortar a transação inteira no banco.
            return DB::transaction(fn () => PrintJob::withoutGlobalScopes()->create($attributes));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /** Avisa as telas da filial (tempo real). Sem Reverb, a consulta periódica pega a via do mesmo jeito. */
    private function announce(PrintJob $job): void
    {
        DB::afterCommit(function () use ($job) {
            try {
                PrintJobQueued::dispatch($job->company_id, $job->branch_id, $job->station, $job->id);
            } catch (Throwable $e) {
                Log::channel('orders')->warning('[print-queue] aviso em tempo real falhou; as telas pegam a via na próxima consulta', [
                    'print_job_id' => $job->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    private function housekeep(int $companyId, int $branchId): void
    {
        $base = fn () => PrintJob::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId);

        $base()->whereIn('status', [PrintJob::STATUS_PENDING, PrintJob::STATUS_PRINTING])
            ->where('created_at', '<', $this->cutoff())
            ->update(['status' => PrintJob::STATUS_EXPIRED, 'claimed_by' => null, 'updated_at' => now()]);

        // Aba pegou a via e sumiu (fechou, caiu a rede) sem dizer se imprimiu.
        $stale = now()->subSeconds((int) config('printing.queue.claim_timeout_seconds', 120));

        $base()->where('status', PrintJob::STATUS_PRINTING)
            ->where('claimed_at', '<', $stale)
            ->get()
            ->each(function (PrintJob $job) {
                $attempts = $job->attempts + 1;

                PrintJob::withoutGlobalScopes()
                    ->whereKey($job->id)
                    ->where('status', PrintJob::STATUS_PRINTING)
                    ->where('claimed_at', $job->claimed_at)
                    ->update([
                        'status' => $attempts >= $this->maxAttempts() ? PrintJob::STATUS_FAILED : PrintJob::STATUS_PENDING,
                        'attempts' => $attempts,
                        'claimed_by' => null,
                        'claimed_at' => null,
                        'last_error' => 'A tela que pegou a via não confirmou a impressão.',
                        'updated_at' => now(),
                    ]);
            });
    }

    private function markFailed(PrintJob $job, string $error): void
    {
        PrintJob::withoutGlobalScopes()
            ->whereKey($job->id)
            ->whereIn('status', [PrintJob::STATUS_PENDING, PrintJob::STATUS_PRINTING])
            ->update(['status' => PrintJob::STATUS_FAILED, 'last_error' => $error, 'claimed_by' => null, 'updated_at' => now()]);
    }

    /** @return Collection<int, BranchPrinter> */
    private function autoPrinters(Order $order): Collection
    {
        return BranchPrinter::withoutGlobalScopes()
            ->where('company_id', $order->company_id)
            ->where('branch_id', $order->branch_id)
            ->where('active', true)
            ->where('auto_print', true)
            ->get();
    }

    private function hasItemsFor(Order $order, string $station): bool
    {
        return ! in_array($station, ['cozinha', 'bar'], true) || $order->hasItemsForStation($station);
    }

    /** Comanda incremental: clona os itens com a quantidade nova daquela estação. */
    private function itemsOverride(Order $order, PrintJob $job): ?Collection
    {
        if (! is_array($job->items) || $job->items === [] || ! in_array($job->station, ['cozinha', 'bar'], true)) {
            return null;
        }

        $itemsById = $order->items->keyBy('id');
        $override = collect();

        foreach ($job->items as $entry) {
            $item = $itemsById->get((int) ($entry['item_id'] ?? 0));
            $qty = (int) ($entry['qty'] ?? 0);

            if (! $item || $qty <= 0) {
                continue;
            }

            $clone = clone $item;
            $clone->quantity = $qty;
            $clone->subtotal = (float) $item->unit_price * $qty;
            $override->push($clone);
        }

        return $override->isNotEmpty() ? $override : null;
    }

    private function printerLabel(BranchPrinter $printer): string
    {
        return mb_substr($printer->connection_type === 'usb'
            ? 'USB · '.$printer->printer_name
            : $printer->ip_address.':'.$printer->port, 0, 160);
    }

    private function cutoff(): \Carbon\CarbonInterface
    {
        return now()->subMinutes((int) config('printing.queue.max_age_minutes', 30));
    }

    private function maxAttempts(): int
    {
        return max(1, (int) config('printing.queue.max_attempts', 3));
    }
}
