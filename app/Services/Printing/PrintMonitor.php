<?php

namespace App\Services\Printing;

use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\Company;
use App\Models\Order;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\PrintLog;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registro de impressão e controle das filas por filial.
 *
 * - heartbeat: cada consulta da fila (print-agent.js) diz quem é o computador, o que ele
 *   atende, quais impressoras tem e se o QZ Tray responde (print_agents);
 * - record: todo envio ao QZ Tray, de qualquer origem, vira uma linha em print_logs. Um
 *   papel a mais sempre tem uma linha, com o computador e o usuário que mandaram;
 * - stations / logs: a tela de impressoras mostra, por estação, quem está imprimindo e o
 *   que está parado, e marca envio repetido do mesmo pedido.
 *
 * Só ids, nomes de impressora e estação: nada de dado de cliente.
 */
class PrintMonitor
{
    /** Envio do mesmo pedido/estação dentro deste intervalo conta como repetido. */
    public const REPEAT_WINDOW_SECONDS = 1800;

    /**
     * @param  array<int, string>  $stations
     * @param  array<int, string>|null  $printers  null = QZ não respondeu (não apaga a lista anterior)
     */
    public function heartbeat(Company $company, int $branchId, string $agentId, ?User $user, ?string $page, array $stations, ?array $printers, ?bool $qzConnected, ?string $userAgent): void
    {
        try {
            $agent = PrintAgent::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $branchId)
                ->where('agent_id', $agentId)
                ->first();

            $stations = array_values(array_unique($stations));
            $printers = $printers === null ? null : array_slice(array_values(array_unique(array_map(
                fn ($name) => mb_substr(trim((string) $name), 0, 120),
                $printers,
            ))), 0, 40);

            $attributes = [
                'user_id' => $user?->id,
                'page' => $page ? mb_substr($page, 0, 30) : null,
                'stations' => $stations,
                'qz_connected' => $qzConnected,
                'user_agent' => $userAgent ? mb_substr($userAgent, 0, 160) : null,
                'last_seen_at' => now(),
            ];

            if ($printers !== null) {
                $attributes['printers'] = $printers;
            }

            if (! $agent) {
                PrintAgent::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'branch_id' => $branchId,
                    'agent_id' => $agentId,
                    ...$attributes,
                ]);

                return;
            }

            $agent->fill($attributes);

            // Mesma aba consultando de novo sem mudança: atualiza o "visto agora" só de vez em quando.
            if (! $agent->isDirty(['user_id', 'page', 'stations', 'qz_connected', 'printers'])
                && $agent->getOriginal('last_seen_at') !== null
                && now()->diffInSeconds($agent->getOriginal('last_seen_at'), true) < 20) {
                return;
            }

            $agent->save();
        } catch (Throwable $e) {
            // Monitor nunca derruba a fila de impressão.
            Log::channel('orders')->warning('[print-monitor] falha ao registrar computador', [
                'branch_id' => $branchId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array{source: string, outcome: string, print_job_id?: ?int, order_id?: ?int, printer_id?: ?int, branch_id?: ?int, station?: ?string, printer?: ?string, error?: ?string}  $data
     */
    public function record(Company $company, User $user, string $agentId, array $data): ?PrintLog
    {
        $branchId = null;
        $orderId = null;
        $jobId = null;
        $station = $data['station'] ?? null;

        if (! empty($data['print_job_id'])) {
            $job = PrintJob::withoutGlobalScopes()->where('company_id', $company->id)->find($data['print_job_id']);
            if ($job) {
                $jobId = $job->id;
                $branchId = $job->branch_id;
                $orderId = $job->order_id;
                $station = $job->station;
            }
        }

        if ($branchId === null && ! empty($data['order_id'])) {
            $order = Order::withoutGlobalScopes()->where('company_id', $company->id)->select(['id', 'branch_id'])->find($data['order_id']);
            if ($order) {
                $orderId = $order->id;
                $branchId = $order->branch_id;
            }
        }

        if ($branchId === null && ! empty($data['printer_id'])) {
            $branchId = BranchPrinter::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($data['printer_id'])->value('branch_id');
        }

        if ($branchId === null && ! empty($data['branch_id']) && $company->branches()->whereKey($data['branch_id'])->exists()) {
            $branchId = (int) $data['branch_id'];
        }

        if ($branchId !== null && ! $user->isSuperAdmin() && ! $user->canAccessBranch($company, $branchId)) {
            return null;
        }

        return PrintLog::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'print_job_id' => $jobId,
            'order_id' => $orderId,
            'source' => $data['source'],
            'station' => $station,
            'printer' => isset($data['printer']) ? mb_substr((string) $data['printer'], 0, 160) : null,
            'outcome' => $data['outcome'],
            'error' => isset($data['error']) ? mb_substr((string) $data['error'], 0, 300) : null,
            'agent_id' => $agentId,
            'user_id' => $user->id,
        ]);
    }

    /**
     * Situação de cada estação ativa da filial: impressora, vias paradas e computadores que
     * conseguem imprimir nela agora.
     *
     * @return Collection<int, array{printer: BranchPrinter, pending: int, oldest_pending: ?\Carbon\CarbonInterface, agents: Collection<int, PrintAgent>, online: Collection<int, PrintAgent>, problem: ?string}>
     */
    public function stations(Branch $branch): Collection
    {
        $agents = $this->agents($branch);

        $pending = PrintJob::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', [PrintJob::STATUS_PENDING, PrintJob::STATUS_PRINTING])
            ->where('created_at', '>=', now()->subMinutes((int) config('printing.queue.max_age_minutes', 30)))
            ->selectRaw('station, count(*) as total, min(created_at) as oldest')
            ->groupBy('station')
            ->get()
            ->keyBy('station');

        return BranchPrinter::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('active', true)
            ->get()
            ->sortBy(fn (BranchPrinter $printer) => array_search($printer->station, BranchPrinter::STATIONS, true))
            ->values()
            ->map(function (BranchPrinter $printer) use ($agents, $pending) {
                $able = $agents->filter(fn (PrintAgent $agent) => $this->agentServes($agent, $printer))->values();
                $online = $able->filter(fn (PrintAgent $agent) => $agent->isOnline())->values();
                $row = $pending->get($printer->station);
                $count = (int) ($row->total ?? 0);
                $oldest = $row?->oldest ? \Illuminate\Support\Carbon::parse($row->oldest) : null;

                return [
                    'printer' => $printer,
                    'pending' => $count,
                    'oldest_pending' => $oldest,
                    'agents' => $able,
                    'online' => $online,
                    'problem' => $this->problem($printer, $online, $count, $oldest),
                ];
            });
    }

    /** @return Collection<int, PrintAgent> computadores vistos nas últimas 24 h, mais recentes primeiro */
    public function agents(Branch $branch): Collection
    {
        return PrintAgent::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('last_seen_at', '>=', now()->subDay())
            ->with('user:id,name')
            ->orderByDesc('last_seen_at')
            ->get();
    }

    /**
     * Últimos envios ao QZ Tray na filial. repeated = o mesmo pedido já tinha saído na mesma
     * estação (ou impressora) pouco antes: é o papel a mais que a loja reclama.
     *
     * @return Collection<int, PrintLog>
     */
    public function logs(Branch $branch, int $limit = 60): Collection
    {
        $logs = PrintLog::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->with(['order:id,order_number', 'user:id,name'])
            ->latest('id')
            ->limit($limit)
            ->get();

        $seen = [];

        foreach ($logs->sortBy('id') as $log) {
            $log->setAttribute('repeated', false);

            if ($log->outcome !== 'sent' || ! $log->order_id) {
                continue;
            }

            foreach (array_filter([$log->station ? "s:{$log->station}" : null, $log->printer ? 'p:'.mb_strtolower(trim($log->printer)) : null]) as $target) {
                $key = $log->order_id.'|'.$target;

                if (isset($seen[$key]) && $log->created_at->diffInSeconds($seen[$key], true) <= self::REPEAT_WINDOW_SECONDS) {
                    $log->setAttribute('repeated', true);
                }

                $seen[$key] = $log->created_at;
            }
        }

        return $logs;
    }

    /** Vias paradas da estação viram "não impressa": a loja não quer o atraso saindo depois. */
    public function discardPending(Branch $branch, string $station): int
    {
        return PrintJob::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('station', $station)
            ->where('status', PrintJob::STATUS_PENDING)
            ->update([
                'status' => PrintJob::STATUS_EXPIRED,
                'last_error' => 'Descartada na tela de impressoras.',
                'updated_at' => now(),
            ]);
    }

    /** O computador atende a estação e consegue imprimir nela (mesma regra do print-agent.js). */
    public function agentServes(PrintAgent $agent, BranchPrinter $printer): bool
    {
        if (! in_array($printer->station, $agent->stations ?? [], true)) {
            return false;
        }

        if ($printer->connection_type === 'usb') {
            $wanted = mb_strtolower(trim((string) $printer->printer_name));

            return $wanted !== '' && collect($agent->printers ?? [])
                ->contains(fn ($name) => mb_strtolower(trim((string) $name)) === $wanted);
        }

        return (bool) $agent->qz_connected && filled($printer->ip_address);
    }

    private function problem(BranchPrinter $printer, Collection $online, int $pending, ?\Carbon\CarbonInterface $oldest): ?string
    {
        if ($online->isEmpty()) {
            $where = $printer->connection_type === 'usb'
                ? "com a impressora \"{$printer->printer_name}\" instalada"
                : 'com o QZ Tray ligado';

            return $printer->auto_print || $pending > 0
                ? "Nenhum computador {$where} está com o PDV ou a fila aberta: as vias desta estação não saem."
                : null;
        }

        if ($pending > 0 && $oldest && $oldest->lt(now()->subMinute())) {
            return "{$pending} via(s) parada(s) há mais de 1 minuto. Confira o QZ Tray e o papel no computador da estação.";
        }

        if ($printer->connection_type === 'usb' && $online->count() > 1) {
            return "\"{$printer->printer_name}\" aparece em {$online->count()} computadores. Cada via sai uma vez, mas confira se são impressoras diferentes.";
        }

        return null;
    }
}
