<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BranchPrinter;
use App\Models\PrintJob;
use App\Services\Printing\PrintQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Fila de impressão vista pelas telas da filial (resources/js/admin/print-agent.js):
 * listar vias, pegar uma, confirmar ou devolver. Mesmo acesso da impressão do PDV
 * (orders.view ou pdv.operate) e da filial do usuário. O id da aba (agent) é aleatório,
 * só amarra a confirmação a quem pegou a via.
 */
class PrintJobController extends Controller
{
    public function __construct(private readonly PrintQueue $queue) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $data = $request->validate([
            'branch' => ['required', 'integer'],
            'stations' => ['nullable', 'array'],
            'stations.*' => ['string', 'in:'.implode(',', BranchPrinter::STATIONS)],
        ]);

        $company = app('current.company');
        $branchId = (int) $data['branch'];

        abort_unless($company->branches()->whereKey($branchId)->exists(), 404);
        $this->authorizeBranch($branchId);

        $jobs = $this->queue->pendingFor($company->id, $branchId, array_values($data['stations'] ?? BranchPrinter::STATIONS));

        $printers = BranchPrinter::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('branch_id', $branchId)
            ->where('active', true)
            ->get()
            ->keyBy('station');

        return response()->json([
            'poll_seconds' => (int) config('printing.queue.poll_seconds', 15),
            'jobs' => $jobs
                ->filter(fn (PrintJob $job) => $printers->has($job->station))
                ->map(fn (PrintJob $job) => [
                    'id' => $job->id,
                    'station' => $job->station,
                    'order_id' => $job->order_id,
                    'printer' => PrintQueue::printerTarget($printers[$job->station]),
                ])
                ->values(),
        ]);
    }

    public function claim(Request $request, PrintJob $printJob): JsonResponse
    {
        $this->authorizeJob($printJob);
        $agent = $this->agent($request);

        if (! $this->queue->claim($printJob, $agent)) {
            return response()->json(['message' => 'Via já pega por outra tela ou fora da fila.'], 409);
        }

        $payload = $this->queue->payload($printJob->refresh());

        if ($payload === null) {
            $this->queue->fail($printJob, $agent, 'Pedido ou impressora não encontrados.');

            return response()->json(['message' => 'Via sem pedido ou impressora.'], 410);
        }

        Log::channel('orders')->info('[print-queue] via pega por uma tela', [
            'print_job_id' => $printJob->id,
            'order_id' => $printJob->order_id,
            'station' => $printJob->station,
            'user_id' => auth()->id(),
        ]);

        return response()->json($payload);
    }

    public function complete(Request $request, PrintJob $printJob): JsonResponse
    {
        $this->authorizeJob($printJob);

        $done = $this->queue->complete($printJob, $this->agent($request));

        return response()->json(['ok' => $done], $done ? 200 : 409);
    }

    public function fail(Request $request, PrintJob $printJob): JsonResponse
    {
        $this->authorizeJob($printJob);

        $data = $request->validate([
            'error' => ['nullable', 'string', 'max:1000'],
            'count_attempt' => ['nullable', 'boolean'],
        ]);

        $failed = $this->queue->fail(
            $printJob,
            $this->agent($request),
            $data['error'] ?? 'Falha ao imprimir.',
            $data['count_attempt'] ?? true,
        );

        Log::channel('orders')->warning('[print-queue] tela devolveu a via', [
            'print_job_id' => $printJob->id,
            'order_id' => $printJob->order_id,
            'station' => $printJob->station,
            'counted' => $data['count_attempt'] ?? true,
        ]);

        return response()->json(['ok' => $failed], $failed ? 200 : 409);
    }

    private function agent(Request $request): string
    {
        return $request->validate([
            'agent' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ])['agent'];
    }

    private function authorizeJob(PrintJob $printJob): void
    {
        $this->authorizeAccess();
        $this->authorizeBranch($printJob->branch_id);
    }

    private function authorizeBranch(int $branchId): void
    {
        $user = auth()->user();

        if (! $user->isSuperAdmin()) {
            abort_unless($user->canAccessBranch(app('current.company'), $branchId), 403);
        }
    }

    private function authorizeAccess(): void
    {
        $user = auth()->user();

        abort_unless(app()->bound('current.company'), 403);

        if ($user->isSuperAdmin()) {
            return;
        }

        $company = app('current.company');

        abort_unless($user->hasPermission('orders.view', $company) || $user->hasPermission('pdv.operate', $company), 403);
    }
}
