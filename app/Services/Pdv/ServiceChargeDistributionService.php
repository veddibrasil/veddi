<?php

namespace App\Services\Pdv;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Order;
use App\Models\ServiceChargePayoutRule;
use App\Models\ServiceChargeSettlement;
use App\Models\ServiceChargeSettlementLine;
use App\Models\StaffShiftCheckin;
use App\Models\User;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Rateio de taxa de serviço / gorjeta por turno e pessoa (M-PDV-2, onda 4).
 * Todos os cálculos em centavos inteiros com distribuição determinística de resto.
 */
class ServiceChargeDistributionService
{
    public function ruleFor(Branch $branch): ServiceChargePayoutRule
    {
        return ServiceChargePayoutRule::withoutGlobalScopes()->firstOrCreate(
            [
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
            ],
            [
                'distribution_mode' => ServiceChargePayoutRule::MODE_BY_ATTENDANT,
                'role_weights' => ['garcom' => 70, 'cozinha' => 20, 'bar' => 10],
                'house_retention_pct' => 0,
            ]
        );
    }

    /**
     * Calcula a prévia de rateio em centavos exatos, sem gravar.
     *
     * @return array{
     *   total_collected_cents: int,
     *   house_retained_cents: int,
     *   distributed_cents: int,
     *   orders_count: int,
     *   lines: list<array{user_id: ?int, user_name: string, role: string, orders_count: int, weight: float, amount_cents: int}>
     * }
     */
    public function preview(
        Branch $branch,
        CarbonInterface $periodStart,
        CarbonInterface $periodEnd,
        ?int $cashSessionId = null,
        ?ServiceChargePayoutRule $rule = null,
    ): array {
        $rule ??= $this->ruleFor($branch);

        $orders = Order::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->whereNotIn('status', ['cancelled', 'refunded', 'pending', 'awaiting_payment'])
            ->where('service_fee', '>', 0)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->when($cashSessionId !== null, fn ($q) => $q->where('pdv_cash_session_id', $cashSessionId))
            ->get(['id', 'attendant_id', 'service_fee']);

        $totalCollectedCents = 0;
        foreach ($orders as $order) {
            $totalCollectedCents += Money::toCents($order->service_fee);
        }

        $retentionPct = max(0.0, min(100.0, (float) $rule->house_retention_pct));
        $houseRetainedCents = (int) round($totalCollectedCents * ($retentionPct / 100));
        $distributedCents = max(0, $totalCollectedCents - $houseRetainedCents);

        if ($distributedCents === 0) {
            return [
                'total_collected_cents' => $totalCollectedCents,
                'house_retained_cents' => $houseRetainedCents,
                'distributed_cents' => 0,
                'orders_count' => $orders->count(),
                'lines' => [],
            ];
        }

        $participants = $this->resolveParticipants($branch, $periodStart, $periodEnd, $orders, $rule);
        $allocated = $this->allocateByWeights($distributedCents, $participants);

        return [
            'total_collected_cents' => $totalCollectedCents,
            'house_retained_cents' => $houseRetainedCents,
            'distributed_cents' => $distributedCents,
            'orders_count' => $orders->count(),
            'lines' => $allocated,
        ];
    }

    public function createDraft(
        Branch $branch,
        CarbonInterface $periodStart,
        CarbonInterface $periodEnd,
        ?int $cashSessionId = null,
    ): ServiceChargeSettlement {
        $this->assertNoClosedOverlap($branch->company_id, $branch->id, $periodStart, $periodEnd);

        $preview = $this->preview($branch, $periodStart, $periodEnd, $cashSessionId);

        return DB::transaction(function () use ($branch, $periodStart, $periodEnd, $cashSessionId, $preview) {
            $settlement = ServiceChargeSettlement::create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'pdv_cash_session_id' => $cashSessionId,
                'total_collected_cents' => $preview['total_collected_cents'],
                'house_retained_cents' => $preview['house_retained_cents'],
                'distributed_cents' => $preview['distributed_cents'],
                'status' => 'draft',
            ]);

            foreach ($preview['lines'] as $line) {
                ServiceChargeSettlementLine::create([
                    'company_id' => $branch->company_id,
                    'settlement_id' => $settlement->id,
                    'user_id' => $line['user_id'],
                    'role' => $line['role'],
                    'orders_count' => $line['orders_count'],
                    'weight' => $line['weight'],
                    'amount_cents' => $line['amount_cents'],
                    'adjusted_cents' => 0,
                ]);
            }

            return $settlement->load('lines.user');
        });
    }

    /**
     * Ajuste manual (diferença em centavos, positiva ou negativa) sobre o valor calculado da linha.
     * Só em rascunho; o valor final nunca fica abaixo de zero e todo ajuste exige motivo.
     */
    public function adjustLine(ServiceChargeSettlementLine $line, int $deltaCents, string $reason): ServiceChargeSettlementLine
    {
        if ($line->settlement?->status !== 'draft') {
            throw new \DomainException('Somente acertos em rascunho podem ser ajustados.');
        }

        $reason = trim($reason);

        if ($deltaCents !== 0 && $reason === '') {
            throw ValidationException::withMessages(['adjustReason' => 'Informe o motivo do ajuste.']);
        }

        if ((int) $line->amount_cents + $deltaCents < 0) {
            throw ValidationException::withMessages([
                'adjustAmount' => 'O ajuste não pode deixar o valor da pessoa abaixo de zero.',
            ]);
        }

        $line->update([
            'adjusted_cents' => $deltaCents,
            'adjustment_reason' => $deltaCents === 0 ? null : mb_substr($reason, 0, 255),
        ]);

        return $line->refresh();
    }

    /** A mesma taxa de serviço não pode ser repartida duas vezes: períodos de acertos fechados não se sobrepõem. */
    private function assertNoClosedOverlap(int $companyId, int $branchId, CarbonInterface $start, CarbonInterface $end, ?int $ignoreId = null): void
    {
        $overlap = ServiceChargeSettlement::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->where('status', 'closed')
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where('period_start', '<=', $end)
            ->where('period_end', '>=', $start)
            ->first();

        if ($overlap) {
            throw ValidationException::withMessages([
                'periodStart' => 'Este período cruza com o acerto já fechado de '.$overlap->period_start->format('d/m H:i').' a '.$overlap->period_end->format('d/m H:i').'. Ajuste as datas para não repartir a mesma taxa duas vezes.',
            ]);
        }
    }

    public function closeSettlement(ServiceChargeSettlement $settlement, User $closer, bool $postToFinance = false): ServiceChargeSettlement
    {
        DB::transaction(function () use ($settlement, $closer) {
            $locked = ServiceChargeSettlement::withoutGlobalScopes()
                ->lockForUpdate()
                ->findOrFail($settlement->id);

            if ($locked->status === 'closed') {
                return;
            }

            $this->assertNoClosedOverlap($locked->company_id, $locked->branch_id, $locked->period_start, $locked->period_end, $locked->id);

            $locked->update([
                'status' => 'closed',
                'closed_by' => $closer->id,
                'closed_at' => now(),
            ]);
        });

        $settlement->refresh()->load('lines.user');

        if ($postToFinance) {
            $this->postLinesToFinanceSafely($settlement);
        }

        return $settlement->refresh()->load('lines.user');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Order>  $orders
     * @return list<array{user_id: ?int, user_name: string, role: string, orders_count: int, weight: float}>
     */
    private function resolveParticipants(
        Branch $branch,
        CarbonInterface $periodStart,
        CarbonInterface $periodEnd,
        $orders,
        ServiceChargePayoutRule $rule,
    ): array {
        $company = Company::withoutGlobalScopes()->find($branch->company_id);

        if ($rule->distribution_mode === ServiceChargePayoutRule::MODE_BY_ATTENDANT) {
            $byUser = [];
            foreach ($orders as $order) {
                $uid = $order->attendant_id ? (int) $order->attendant_id : 0;
                if (! isset($byUser[$uid])) {
                    $byUser[$uid] = ['user_id' => $uid ?: null, 'cents' => 0, 'orders_count' => 0];
                }
                $byUser[$uid]['cents'] += Money::toCents($order->service_fee);
                $byUser[$uid]['orders_count']++;
            }

            $users = User::whereIn('id', array_filter(array_keys($byUser)))->get()->keyBy('id');
            $list = [];
            foreach ($byUser as $uid => $row) {
                $user = $uid ? $users->get($uid) : null;
                $list[] = [
                    'user_id' => $row['user_id'],
                    'user_name' => $user?->name ?? 'Sem atendente identificado',
                    'role' => ($user && $company) ? ($user->roleForCompany($company) ?? 'garcom') : 'garcom',
                    'orders_count' => $row['orders_count'],
                    'weight' => (float) max(1, $row['cents']),
                ];
            }

            return $list;
        }

        // Check-ins operacionais (N7) no período têm prioridade para equal_shift / weighted_role.
        $checkins = StaffShiftCheckin::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('checked_in_at', '<=', $periodEnd)
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('checked_out_at')->orWhere('checked_out_at', '>=', $periodStart);
            })
            ->with('user')
            ->get()
            ->unique('user_id')
            ->values();

        $userIds = $checkins->pluck('user_id')->filter()->all();
        if ($userIds === []) {
            $userIds = $orders->pluck('attendant_id')->filter()->unique()->values()->all();
        }

        $users = User::whereIn('id', $userIds)->orderBy('id')->get();
        if ($users->isEmpty()) {
            return [[
                'user_id' => null,
                'user_name' => 'Equipe do turno',
                'role' => 'garcom',
                'orders_count' => $orders->count(),
                'weight' => 1.0,
            ]];
        }

        $roleWeights = is_array($rule->role_weights) && $rule->role_weights !== []
            ? $rule->role_weights
            : ['garcom' => 70, 'cozinha' => 20, 'bar' => 10];

        $ordersByUser = $orders->groupBy('attendant_id');

        if ($rule->distribution_mode === ServiceChargePayoutRule::MODE_EQUAL_SHIFT) {
            return $users->map(fn (User $u) => [
                'user_id' => $u->id,
                'user_name' => $u->name,
                'role' => $company ? ($u->roleForCompany($company) ?? 'garcom') : 'garcom',
                'orders_count' => $ordersByUser->get($u->id)?->count() ?? 0,
                'weight' => 1.0,
            ])->values()->all();
        }

        // weighted_role: soma o peso da função dividido pela quantidade de pessoas naquela função.
        $roleCounts = [];
        $userRoles = [];
        foreach ($users as $u) {
            $role = $company ? ($u->roleForCompany($company) ?? 'garcom') : 'garcom';
            $userRoles[$u->id] = $role;
            $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;
        }

        return $users->map(function (User $u) use ($userRoles, $roleCounts, $roleWeights, $ordersByUser) {
            $role = $userRoles[$u->id];
            $roleWeight = (float) ($roleWeights[$role] ?? 10);
            $weight = $roleWeight / max(1, $roleCounts[$role]);

            return [
                'user_id' => $u->id,
                'user_name' => $u->name,
                'role' => $role,
                'orders_count' => $ordersByUser->get($u->id)?->count() ?? 0,
                'weight' => round($weight, 4),
            ];
        })->values()->all();
    }

    /**
     * Distribuição em centavos exatos pelo método do maior resto (sem perder 1 centavo).
     *
     * @param  list<array{user_id: ?int, user_name: string, role: string, orders_count: int, weight: float}>  $participants
     * @return list<array{user_id: ?int, user_name: string, role: string, orders_count: int, weight: float, amount_cents: int}>
     */
    private function allocateByWeights(int $totalCents, array $participants): array
    {
        if ($participants === []) {
            return [];
        }

        $totalWeight = array_sum(array_column($participants, 'weight'));
        if ($totalWeight <= 0) {
            $totalWeight = count($participants);
            foreach ($participants as &$p) {
                $p['weight'] = 1.0;
            }
            unset($p);
        }

        $floors = [];
        $remainders = [];
        $allocatedSum = 0;

        foreach ($participants as $index => $p) {
            $exact = ($totalCents * $p['weight']) / $totalWeight;
            $floor = (int) floor($exact);
            $floors[$index] = $floor;
            $remainders[$index] = $exact - $floor;
            $allocatedSum += $floor;
        }

        $leftover = $totalCents - $allocatedSum;
        if ($leftover > 0) {
            $indices = array_keys($remainders);
            usort($indices, fn (int $a, int $b) => $remainders[$b] <=> $remainders[$a] ?: $a <=> $b);
            for ($i = 0; $i < $leftover; $i++) {
                $floors[$indices[$i % count($indices)]]++;
            }
        }

        $result = [];
        foreach ($participants as $index => $p) {
            $result[] = $p + ['amount_cents' => $floors[$index]];
        }

        return $result;
    }

    private function postLinesToFinanceSafely(ServiceChargeSettlement $settlement): void
    {
        try {
            $company = Company::withoutGlobalScopes()->find($settlement->company_id);
            if (! $company || ! $company->hasFinanceModule()) {
                return;
            }

            $setup = app(FinanceSetupService::class);
            $setup->ensure($company);
            $category = \App\Models\FinanceCategory::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereIn('system_key', ['personnel.tips', 'fees.service_passthrough'])
                ->orderByRaw("CASE WHEN system_key = 'personnel.tips' THEN 0 ELSE 1 END")
                ->first();

            $ledger = app(FinanceLedger::class);
            $dueDate = $settlement->closed_at?->toDateString() ?? now()->toDateString();

            foreach ($settlement->lines as $line) {
                $amountCents = $line->finalAmountCents();
                if ($amountCents <= 0 || $line->finance_entry_id !== null) {
                    continue;
                }

                $entry = $ledger->createEntry($company, [
                    'branch_id' => $settlement->branch_id,
                    'direction' => 'out',
                    'category_id' => $category?->id,
                    'description' => 'Rateio taxa de serviço — '.($line->user?->name ?? 'Equipe'),
                    'amount' => $amountCents,
                    'due_date' => $dueDate,
                    'competence_date' => $dueDate,
                    'source_type' => 'service_charge_payout',
                    'source_key' => "settlement:{$settlement->id}:line:{$line->id}",
                ]);

                $line->update(['finance_entry_id' => $entry->id]);
            }
        } catch (Throwable $e) {
            Log::warning('Rateio de gorjeta: falha ao lançar no Financeiro', [
                'settlement_id' => $settlement->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
