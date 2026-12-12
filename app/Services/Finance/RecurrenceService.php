<?php

namespace App\Services\Finance;

use App\Exceptions\Finance\FinanceException;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\FinanceRecurrence;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Recorrência (aluguel todo dia 5, salário, energia): gera títulos abertos até o horizonte
 * (config finance.recurrence_horizon_days). Idempotente: cada ocorrência tem source_key próprio,
 * então rodar o job duas vezes ou editar a recorrência não duplica título.
 */
class RecurrenceService
{
    public function __construct(private FinanceLedger $ledger) {}

    /** @return int quantos títulos novos foram criados */
    public function generate(FinanceRecurrence $recurrence, ?CarbonInterface $today = null): int
    {
        $company = Company::withoutGlobalScopes()->find($recurrence->company_id);

        if (! $company || ! $company->hasFinanceModule() || ! $recurrence->active) {
            return 0;
        }

        $today = ($today ? Carbon::instance($today) : Carbon::today())->startOfDay();
        $horizon = $today->copy()->addDays((int) config('finance.recurrence_horizon_days', 60));
        $created = 0;
        $last = null;

        foreach ($this->occurrences($recurrence, $horizon) as $date) {
            $key = "rec:{$recurrence->id}:{$date->toDateString()}";

            $exists = FinanceEntry::withoutGlobalScopes()
                ->where('company_id', $recurrence->company_id)
                ->where('source_type', 'recurrence')->where('source_key', $key)->exists();

            if (! $exists) {
                try {
                    $this->ledger->createEntry($company, [
                        'direction' => $recurrence->direction,
                        'description' => $recurrence->description,
                        'amount' => Money::toCents($recurrence->amount),
                        'competence_date' => $date,
                        'due_date' => $date,
                        'branch_id' => $recurrence->branch_id,
                        'category_id' => $recurrence->category_id,
                        'account_id' => $recurrence->account_id,
                        'supplier_id' => $recurrence->supplier_id,
                        'counterparty_name' => $recurrence->counterparty_name,
                        'source_type' => 'recurrence',
                        'source_id' => $recurrence->id,
                        'source_key' => $key,
                        'recurrence_id' => $recurrence->id,
                        'created_by' => $recurrence->created_by,
                    ]);
                    $created++;
                } catch (FinanceException $e) {
                    // Mês fechado: a ocorrência é pulada, as seguintes seguem.
                    Log::info('finance: ocorrência de recorrência ignorada', ['recurrence_id' => $recurrence->id, 'date' => $date->toDateString()]);
                }
            }

            $last = $date;
        }

        if ($last && (! $recurrence->last_generated_on || $last->gt($recurrence->last_generated_on))) {
            $recurrence->update(['last_generated_on' => $last->toDateString()]);
        }

        return $created;
    }

    /** Roda todas as recorrências ativas (ou de uma empresa). @return int títulos criados */
    public function generateAll(?int $companyId = null, ?CarbonInterface $today = null): int
    {
        $total = 0;

        FinanceRecurrence::withoutGlobalScopes()
            ->where('active', true)
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->orderBy('id')
            ->each(function (FinanceRecurrence $recurrence) use (&$total, $today) {
                $total += $this->generate($recurrence, $today);
            });

        return $total;
    }

    /**
     * Datas de vencimento de starts_on até o horizonte (ou ends_on).
     *
     * @return list<Carbon>
     */
    public function occurrences(FinanceRecurrence $recurrence, CarbonInterface $until): array
    {
        $start = Carbon::parse($recurrence->starts_on)->startOfDay();
        $end = $recurrence->ends_on ? Carbon::parse($recurrence->ends_on)->startOfDay() : null;
        $limit = $end && $end->lt($until) ? $end : Carbon::instance($until)->startOfDay();
        $dates = [];

        if ($recurrence->frequency === 'weekly') {
            for ($date = $start->copy(); $date->lte($limit); $date->addWeek()) {
                $dates[] = $date->copy();
            }

            return $dates;
        }

        $step = $recurrence->frequency === 'yearly' ? 12 : 1;
        $day = max(1, min(31, (int) $recurrence->day ?: $start->day));
        $month = $start->copy()->startOfMonth();

        for ($i = 0; $i < 600; $i++, $month->addMonthsNoOverflow($step)) {
            $date = $month->copy()->day(min($day, $month->daysInMonth));

            if ($date->gt($limit)) {
                break;
            }

            // Mês de início: só vale a partir de starts_on.
            if ($date->gte($start)) {
                $dates[] = $date;
            }
        }

        return $dates;
    }
}
