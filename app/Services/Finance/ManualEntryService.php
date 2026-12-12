<?php

namespace App\Services\Finance;

use App\Exceptions\Finance\FinanceException;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\FinanceRecurrence;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Lançamento manual de conta a pagar/receber: avulso, parcelado ou recorrente. */
class ManualEntryService
{
    public function __construct(private FinanceLedger $ledger, private RecurrenceService $recurrences) {}

    /**
     * Cria o(s) título(s). `amount` é o total em centavos; com `installments` > 1 divide em parcelas
     * mensais (sobra de centavos nas primeiras). Com `recurrence` (monthly|weekly|yearly) cria a
     * recorrência e os títulos até o horizonte; parcelar e repetir juntos não faz sentido.
     *
     * @param  array{direction:string, description:string, amount:int, due_date:mixed, competence_date?:mixed, branch_id?:?int, category_id?:?int, account_id?:?int, supplier_id?:?int, counterparty_name?:?string, document_number?:?string, notes?:?string, installments?:int, recurrence?:?string, ends_on?:mixed, created_by?:?int}  $data
     * @return list<FinanceEntry>
     */
    public function create(Company $company, array $data): array
    {
        $installments = max(1, (int) ($data['installments'] ?? 1));
        $recurrence = $data['recurrence'] ?? null;

        if ($installments > 1 && $recurrence) {
            throw new FinanceException('Escolha parcelar ou repetir, não os dois.');
        }

        if ($installments > 60) {
            throw new FinanceException('No máximo 60 parcelas.');
        }

        $due = Carbon::parse($data['due_date'])->startOfDay();
        $base = [
            'direction' => $data['direction'],
            'description' => $data['description'],
            'branch_id' => $data['branch_id'] ?? null,
            'category_id' => $data['category_id'] ?? null,
            'account_id' => $data['account_id'] ?? null,
            'supplier_id' => $data['supplier_id'] ?? null,
            'counterparty_name' => $data['counterparty_name'] ?? null,
            'document_number' => $data['document_number'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $data['created_by'] ?? null,
        ];

        if ($recurrence) {
            if (! isset(FinanceRecurrence::FREQUENCIES[$recurrence])) {
                throw new FinanceException('Frequência inválida.');
            }

            return DB::transaction(function () use ($company, $base, $data, $due, $recurrence) {
                if ((int) $data['amount'] <= 0) {
                    throw new FinanceException('O valor do título precisa ser maior que zero.');
                }

                $model = FinanceRecurrence::withoutGlobalScopes()->create($base + [
                    'company_id' => $company->id,
                    'amount' => Money::toDecimal((int) $data['amount']),
                    'frequency' => $recurrence,
                    'day' => $due->day,
                    'starts_on' => $due->toDateString(),
                    'ends_on' => ! empty($data['ends_on']) ? Carbon::parse($data['ends_on'])->toDateString() : null,
                    'active' => true,
                ]);

                $this->recurrences->generate($model);

                return FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('recurrence_id', $model->id)->orderBy('due_date')->get()->all();
            });
        }

        $parts = Money::split((int) $data['amount'], $installments);
        $competence = ! empty($data['competence_date']) ? Carbon::parse($data['competence_date']) : $due->copy();

        return DB::transaction(function () use ($company, $base, $parts, $due, $competence, $installments) {
            $entries = [];

            foreach ($parts as $index => $cents) {
                $entries[] = $this->ledger->createEntry($company, $base + [
                    'amount' => $cents,
                    'due_date' => $due->copy()->addMonthsNoOverflow($index),
                    'competence_date' => $competence->copy()->addMonthsNoOverflow($index),
                    'installment' => $installments > 1 ? $index + 1 : null,
                    'installments_total' => $installments > 1 ? $installments : null,
                ]);
            }

            return $entries;
        });
    }
}
