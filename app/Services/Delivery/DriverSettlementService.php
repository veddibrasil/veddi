<?php

namespace App\Services\Delivery;

use App\Models\Branch;
use App\Models\DeliveryDriver;
use App\Models\DeliveryDriverSettlement;
use App\Models\DeliveryRun;
use App\Models\DeliveryRunStop;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acerto do entregador: soma as rotas concluídas ainda sem acerto (+ fixo do turno), desconta os
 * vales e, com o Financeiro na filial, vira conta a pagar idempotente (`driver_settlement`).
 */
class DriverSettlementService
{
    public function settle(DeliveryDriver $driver, int $advancesCents, ?int $userId = null): ?DeliveryDriverSettlement
    {
        $settlement = DB::transaction(function () use ($driver, $advancesCents) {
            $companyId = $driver->company_id;

            $runs = DeliveryRun::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('branch_id', $driver->branch_id)
                ->where('driver_id', $driver->id)
                ->where('status', 'completed')
                ->whereNull('settlement_id')
                ->lockForUpdate()
                ->get();

            if ($runs->isEmpty()) {
                return null;
            }

            $fixed = in_array($driver->payout_model, ['shift_fixed', 'hybrid'], true) ? $driver->payout_fixed_cents : 0;
            $gross = (int) $runs->sum('driver_fee_cents') + $fixed;

            if ($advancesCents < 0 || $advancesCents > $gross) {
                throw ValidationException::withMessages(['advances' => 'Os vales não podem passar do valor a pagar ('.number_format($gross / 100, 2, ',', '.').').']);
            }

            $settlement = DeliveryDriverSettlement::create([
                'company_id' => $companyId,
                'branch_id' => $driver->branch_id,
                'driver_id' => $driver->id,
                'period_start' => $runs->min('dispatched_at'),
                'period_end' => $runs->max('completed_at'),
                'runs_count' => $runs->count(),
                'deliveries_count' => DeliveryRunStop::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->whereIn('delivery_run_id', $runs->modelKeys())
                    ->where('status', 'delivered')
                    ->count(),
                'gross_cents' => $gross,
                'advances_cents' => $advancesCents,
                'net_cents' => $gross - $advancesCents,
                'status' => 'open',
            ]);

            DeliveryRun::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereKey($runs->modelKeys())
                ->update(['settlement_id' => $settlement->id]);

            return $settlement;
        });

        if ($settlement && $settlement->net_cents > 0) {
            // Falha no financeiro (mês fechado, módulo desligado) nunca desfaz o acerto.
            try {
                $this->postPayable($driver, $settlement, $userId);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('delivery.settlement_finance_failed', [
                    'company_id' => $driver->company_id,
                    'branch_id' => $driver->branch_id,
                    'settlement_id' => $settlement->id,
                    'error' => class_basename($e),
                ]);
            }
        }

        return $settlement?->fresh();
    }

    private function postPayable(DeliveryDriver $driver, DeliveryDriverSettlement $settlement, ?int $userId): void
    {
        $company = $driver->company;
        $branch = Branch::withoutGlobalScopes()->where('company_id', $company->id)->find($driver->branch_id);

        if (! $company->hasFinanceModule() || ! $branch?->hasModule('finance')) {
            return;
        }

        $financeSetup = app(FinanceSetupService::class);
        $financeSetup->ensure($company);

        $entry = app(FinanceLedger::class)->createEntry($company, [
            'direction' => 'out',
            'description' => 'Acerto de entregas #'.$settlement->id,
            'counterparty_name' => $driver->name,
            'branch_id' => $driver->branch_id,
            'category_id' => $financeSetup->categoryId($company->id, 'fees.delivery'),
            'amount' => $settlement->net_cents,
            'competence_date' => today(),
            'source_type' => 'driver_settlement',
            'source_key' => 'settlement:'.$settlement->id,
            'source_id' => $settlement->id,
            'created_by' => $userId,
        ]);

        $settlement->update(['finance_entry_id' => $entry->id]);
    }
}
