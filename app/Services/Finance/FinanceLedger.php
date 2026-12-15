<?php

namespace App\Services\Finance;

use App\Exceptions\Finance\FinanceException;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\FinancePeriodClose;
use App\Models\FinanceSettlement;
use App\Models\FinanceTransfer;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Razão do financeiro do lojista (docs/plano-modulo-financeiro.md §4): título, baixa, estorno de
 * baixa, transferência e saldo. Tudo em centavos inteiros; o banco guarda decimal(15,2).
 *
 * Regras que este service garante:
 * - empresa sem o módulo contratado não grava nada;
 * - mês fechado não muda (competência do título, data da baixa e da transferência);
 * - baixa só insere; estorno é uma linha negativa ligada por reverses_id;
 * - título automático é idempotente por (company_id, source_type, source_key);
 * - consultas usam company_id explícito (rodam em job/listener, fora do tenant).
 */
class FinanceLedger
{
    /** Motivo do cancelamento automático de agregado sem pagamentos (resizeEntry reabre). */
    public const EMPTY_REASON = 'Sem pagamentos';

    /**
     * Cria um título. Com source_type + source_key já existente, devolve o que existe (não duplica).
     *
     * @param  array{direction:string, description:string, amount:int, competence_date:mixed, due_date?:mixed, branch_id?:?int, category_id?:?int, account_id?:?int, supplier_id?:?int, counterparty_name?:?string, document_number?:?string, notes?:?string, source_type?:string, source_id?:?int, source_key?:?string, recurrence_id?:?int, installment?:?int, installments_total?:?int, expected_fee?:int, expected_net?:?int, meta?:?array, created_by?:?int}  $data  `amount` em centavos
     */
    public function createEntry(Company $company, array $data): FinanceEntry
    {
        $this->assertEnabled($company);

        $direction = $data['direction'] ?? '';
        if (! in_array($direction, ['in', 'out'], true)) {
            throw new FinanceException('Direção do título inválida.');
        }

        $amount = (int) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            throw new FinanceException('O valor do título precisa ser maior que zero.');
        }

        $competence = Carbon::parse($data['competence_date'])->startOfDay();
        $due = isset($data['due_date']) ? Carbon::parse($data['due_date'])->startOfDay() : $competence->copy();

        $sourceType = $data['source_type'] ?? 'manual';
        $sourceKey = $data['source_key'] ?? null;

        // Título automático já criado é devolvido antes de olhar o mês: repetição de job depois do fechamento é inofensiva.
        if ($sourceKey !== null) {
            $existing = $this->findBySource($company->id, $sourceType, $sourceKey);
            if ($existing) {
                return $existing;
            }
        }

        $this->assertMonthOpen($company->id, $competence);

        $attributes = [
            'company_id' => $company->id,
            'branch_id' => $data['branch_id'] ?? null,
            'direction' => $direction,
            'category_id' => $data['category_id'] ?? null,
            'account_id' => $data['account_id'] ?? null,
            'supplier_id' => $data['supplier_id'] ?? null,
            'counterparty_name' => $data['counterparty_name'] ?? null,
            'description' => $data['description'],
            'document_number' => $data['document_number'] ?? null,
            'notes' => $data['notes'] ?? null,
            'amount' => Money::toDecimal($amount),
            'settled_amount' => '0.00',
            'competence_date' => $competence->toDateString(),
            'due_date' => $due->toDateString(),
            'status' => FinanceEntry::STATUS_OPEN,
            'source_type' => $sourceType,
            'source_id' => $data['source_id'] ?? null,
            'source_key' => $sourceKey,
            'recurrence_id' => $data['recurrence_id'] ?? null,
            'installment' => $data['installment'] ?? null,
            'installments_total' => $data['installments_total'] ?? null,
            'expected_fee' => Money::toDecimal((int) ($data['expected_fee'] ?? 0)),
            'expected_net' => isset($data['expected_net']) ? Money::toDecimal((int) $data['expected_net']) : null,
            'meta' => $data['meta'] ?? null,
            'created_by' => $data['created_by'] ?? null,
        ];

        try {
            return FinanceEntry::withoutGlobalScopes()->create($attributes);
        } catch (QueryException $e) {
            // Corrida entre dois processos com a mesma source_key: o outro ganhou, devolve o dele.
            if ($sourceKey !== null && ($existing = $this->findBySource($company->id, $sourceType, $sourceKey))) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * Baixa (total ou parcial) de um título numa conta.
     *
     * @param  array{fee?:int, interest?:int, fine?:int, discount?:int, tax_withheld?:int, bank_transaction_id?:?int, user_id?:?int, notes?:?string}  $options  valores em centavos
     */
    public function settle(FinanceEntry $entry, FinanceAccount $account, int $amount, mixed $settledAt, array $options = []): FinanceSettlement
    {
        $company = $this->companyOf($entry->company_id);
        $this->assertEnabled($company);
        $this->assertSameCompany($entry->company_id, $account->company_id);

        if ($amount <= 0) {
            throw new FinanceException('O valor da baixa precisa ser maior que zero.');
        }

        foreach (['fee', 'interest', 'fine', 'discount', 'tax_withheld'] as $key) {
            if (($options[$key] ?? 0) < 0) {
                throw new FinanceException("O campo {$key} da baixa não pode ser negativo.");
            }
        }

        $date = Carbon::parse($settledAt)->startOfDay();
        $this->assertMonthOpen($entry->company_id, $date);

        return DB::transaction(function () use ($entry, $account, $amount, $date, $options) {
            $locked = FinanceEntry::withoutGlobalScopes()->where('company_id', $entry->company_id)->lockForUpdate()->findOrFail($entry->id);

            if ($locked->status === FinanceEntry::STATUS_CANCELLED) {
                throw new FinanceException('Título cancelado não pode ser baixado.');
            }

            $open = $locked->openCents();
            if ($amount > $open) {
                throw new FinanceException('A baixa não pode passar do saldo em aberto do título ('.Money::format($open).').');
            }

            $settlement = FinanceSettlement::withoutGlobalScopes()->create([
                'company_id' => $locked->company_id,
                'entry_id' => $locked->id,
                'account_id' => $account->id,
                'settled_at' => $date->toDateString(),
                'amount' => Money::toDecimal($amount),
                'fee' => Money::toDecimal((int) ($options['fee'] ?? 0)),
                'interest' => Money::toDecimal((int) ($options['interest'] ?? 0)),
                'fine' => Money::toDecimal((int) ($options['fine'] ?? 0)),
                'discount' => Money::toDecimal((int) ($options['discount'] ?? 0)),
                'tax_withheld' => Money::toDecimal((int) ($options['tax_withheld'] ?? 0)),
                'bank_transaction_id' => $options['bank_transaction_id'] ?? null,
                'user_id' => $options['user_id'] ?? null,
                'notes' => $options['notes'] ?? null,
            ]);

            $this->refreshEntry($locked);
            $this->touchBalance($account);

            return $settlement;
        });
    }

    /**
     * Ajusta valor e taxa prevista de um título automático agregado (recebível diário). Nunca fica abaixo do
     * que já foi baixado. Valor zero cancela o título; valor novo num título cancelado por isso o reabre.
     */
    public function resizeEntry(FinanceEntry $entry, int $amount, int $fee = 0): FinanceEntry
    {
        $company = $this->companyOf($entry->company_id);
        $this->assertEnabled($company);

        if ($amount < 0 || $fee < 0 || $fee > $amount) {
            throw new FinanceException('Valor ou taxa do título inválidos.');
        }

        return DB::transaction(function () use ($entry, $amount, $fee) {
            $locked = FinanceEntry::withoutGlobalScopes()->where('company_id', $entry->company_id)->lockForUpdate()->findOrFail($entry->id);
            $this->assertMonthOpen($locked->company_id, $locked->competence_date);

            $reopen = $locked->status === FinanceEntry::STATUS_CANCELLED && $locked->cancel_reason === self::EMPTY_REASON;
            if ($locked->status === FinanceEntry::STATUS_CANCELLED && ! $reopen) {
                throw new FinanceException('Título cancelado não pode ser alterado.');
            }

            if ($amount < Money::toCents($locked->settled_amount)) {
                throw new FinanceException('O valor não pode ficar abaixo do que já foi baixado.');
            }

            $locked->update([
                'amount' => Money::toDecimal($amount),
                'expected_fee' => Money::toDecimal($fee),
                'expected_net' => Money::toDecimal($amount - $fee),
            ]);

            if ($amount === 0) {
                $locked->update(['status' => FinanceEntry::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancel_reason' => self::EMPTY_REASON]);

                return $locked;
            }

            if ($reopen) {
                $locked->update(['status' => FinanceEntry::STATUS_OPEN, 'cancelled_at' => null, 'cancel_reason' => null]);
            }

            $this->refreshEntry($locked);

            return $locked->fresh();
        });
    }

    /** Estorna uma baixa com uma linha negativa; a original fica. Reverter duas vezes é erro. */
    public function reverseSettlement(FinanceSettlement $settlement, ?int $userId = null, ?string $notes = null): FinanceSettlement
    {
        $company = $this->companyOf($settlement->company_id);
        $this->assertEnabled($company);

        if ($settlement->reverses_id !== null) {
            throw new FinanceException('Uma baixa estornada não pode ser estornada de novo.');
        }

        $today = Carbon::today();
        $this->assertMonthOpen($settlement->company_id, Carbon::parse($settlement->settled_at));
        $this->assertMonthOpen($settlement->company_id, $today);

        return DB::transaction(function () use ($settlement, $userId, $notes, $today) {
            $entry = FinanceEntry::withoutGlobalScopes()->where('company_id', $settlement->company_id)->lockForUpdate()->findOrFail($settlement->entry_id);

            $already = FinanceSettlement::withoutGlobalScopes()
                ->where('company_id', $settlement->company_id)
                ->where('reverses_id', $settlement->id)
                ->exists();
            if ($already) {
                throw new FinanceException('Esta baixa já foi estornada.');
            }

            $reversal = FinanceSettlement::withoutGlobalScopes()->create([
                'company_id' => $settlement->company_id,
                'entry_id' => $entry->id,
                'account_id' => $settlement->account_id,
                'settled_at' => $today->toDateString(),
                'amount' => Money::toDecimal(-Money::toCents($settlement->amount)),
                'fee' => Money::toDecimal(-Money::toCents($settlement->fee)),
                'interest' => Money::toDecimal(-Money::toCents($settlement->interest)),
                'fine' => Money::toDecimal(-Money::toCents($settlement->fine)),
                'discount' => Money::toDecimal(-Money::toCents($settlement->discount)),
                'tax_withheld' => Money::toDecimal(-Money::toCents($settlement->tax_withheld)),
                'reverses_id' => $settlement->id,
                'user_id' => $userId,
                'notes' => $notes ?? 'Estorno da baixa #'.$settlement->id,
            ]);

            $this->refreshEntry($entry);

            if ($account = FinanceAccount::withoutGlobalScopes()->find($settlement->account_id)) {
                $this->touchBalance($account);
            }

            return $reversal;
        });
    }

    /** Cancela título sem baixas efetivas (baixas estornadas não contam). */
    public function cancelEntry(FinanceEntry $entry, ?int $userId = null, ?string $reason = null): FinanceEntry
    {
        $this->assertEnabled($this->companyOf($entry->company_id));
        $this->assertMonthOpen($entry->company_id, Carbon::parse($entry->competence_date));

        return DB::transaction(function () use ($entry, $userId, $reason) {
            $locked = FinanceEntry::withoutGlobalScopes()->where('company_id', $entry->company_id)->lockForUpdate()->findOrFail($entry->id);

            if (Money::toCents($locked->settled_amount) !== 0) {
                throw new FinanceException('Estorne as baixas do título antes de cancelar.');
            }

            $locked->update([
                'status' => FinanceEntry::STATUS_CANCELLED,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ]);

            return $locked;
        });
    }

    /**
     * Transferência entre contas da mesma empresa. Não entra no DRE. A tarifa (opcional) vira uma
     * despesa "Tarifas bancárias" baixada na conta de origem. Idempotente por source_key.
     *
     * @param  array{fee?:int, description?:?string, source_type?:?string, source_id?:?int, source_key?:?string, user_id?:?int}  $options
     */
    public function transfer(Company $company, FinanceAccount $from, FinanceAccount $to, int $amount, mixed $date, array $options = []): FinanceTransfer
    {
        $this->assertEnabled($company);
        $this->assertSameCompany($company->id, $from->company_id);
        $this->assertSameCompany($company->id, $to->company_id);

        if ($from->id === $to->id) {
            throw new FinanceException('Origem e destino da transferência precisam ser contas diferentes.');
        }

        if ($amount <= 0) {
            throw new FinanceException('O valor da transferência precisa ser maior que zero.');
        }

        $fee = (int) ($options['fee'] ?? 0);
        if ($fee < 0) {
            throw new FinanceException('A tarifa da transferência não pode ser negativa.');
        }

        $day = Carbon::parse($date)->startOfDay();
        $this->assertMonthOpen($company->id, $day);

        $sourceType = $options['source_type'] ?? null;
        $sourceKey = $options['source_key'] ?? null;

        if ($sourceType !== null && $sourceKey !== null) {
            $existing = FinanceTransfer::withoutGlobalScopes()
                ->where('company_id', $company->id)->where('source_type', $sourceType)->where('source_key', $sourceKey)->first();
            if ($existing) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($company, $from, $to, $amount, $fee, $day, $options, $sourceType, $sourceKey) {
            $transfer = FinanceTransfer::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'from_account_id' => $from->id,
                'to_account_id' => $to->id,
                'amount' => Money::toDecimal($amount),
                'fee' => Money::toDecimal($fee),
                'transferred_at' => $day->toDateString(),
                'description' => $options['description'] ?? null,
                'source_type' => $sourceType,
                'source_id' => $options['source_id'] ?? null,
                'source_key' => $sourceKey,
                'user_id' => $options['user_id'] ?? null,
            ]);

            if ($fee > 0) {
                $entry = $this->createEntry($company, [
                    'direction' => 'out',
                    'description' => 'Tarifa de transferência: '.$from->name.' → '.$to->name,
                    'amount' => $fee,
                    'competence_date' => $day,
                    'due_date' => $day,
                    'branch_id' => $from->branch_id,
                    'category_id' => app(FinanceSetupService::class)->categoryId($company->id, 'admin.bank_fees'),
                    'account_id' => $from->id,
                    'source_type' => 'transfer_fee',
                    'source_id' => $transfer->id,
                    'source_key' => 'transfer:'.$transfer->id,
                    'created_by' => $options['user_id'] ?? null,
                ]);

                $this->settle($entry, $from, $fee, $day, ['user_id' => $options['user_id'] ?? null]);
                $transfer->update(['fee_entry_id' => $entry->id]);
            }

            $this->touchBalance($from);
            $this->touchBalance($to);

            return $transfer;
        });
    }

    /** Desfaz uma transferência com a transferência inversa (a tarifa, se houve, fica como despesa). */
    public function reverseTransfer(FinanceTransfer $transfer, ?int $userId = null): FinanceTransfer
    {
        $company = $this->companyOf($transfer->company_id);
        $this->assertEnabled($company);

        if ($transfer->reverses_id !== null) {
            throw new FinanceException('Uma transferência de estorno não pode ser estornada.');
        }

        $this->assertMonthOpen($transfer->company_id, Carbon::parse($transfer->transferred_at));

        return DB::transaction(function () use ($transfer, $userId) {
            $locked = FinanceTransfer::withoutGlobalScopes()->where('company_id', $transfer->company_id)->lockForUpdate()->findOrFail($transfer->id);

            if (FinanceTransfer::withoutGlobalScopes()->where('company_id', $locked->company_id)->where('reverses_id', $locked->id)->exists()) {
                throw new FinanceException('Esta transferência já foi estornada.');
            }

            $reversal = FinanceTransfer::withoutGlobalScopes()->create([
                'company_id' => $locked->company_id,
                'from_account_id' => $locked->to_account_id,
                'to_account_id' => $locked->from_account_id,
                'amount' => $locked->amount,
                'fee' => '0.00',
                'transferred_at' => Carbon::today()->toDateString(),
                'description' => 'Estorno da transferência #'.$locked->id,
                'reverses_id' => $locked->id,
                'user_id' => $userId,
            ]);

            foreach ([$locked->from_account_id, $locked->to_account_id] as $accountId) {
                if ($account = FinanceAccount::withoutGlobalScopes()->find($accountId)) {
                    $this->touchBalance($account);
                }
            }

            return $reversal;
        });
    }

    /**
     * Saldo da conta em centavos: saldo inicial + baixas (entrada soma, saída subtrai) ± transferências.
     * Com $upTo, só o que aconteceu até essa data (inclusive).
     */
    public function balance(FinanceAccount $account, mixed $upTo = null): int
    {
        $limit = $upTo ? Carbon::parse($upTo)->toDateString() : null;

        $settled = FinanceSettlement::withoutGlobalScopes()
            ->join('finance_entries', 'finance_entries.id', '=', 'finance_settlements.entry_id')
            ->where('finance_settlements.company_id', $account->company_id)
            ->where('finance_settlements.account_id', $account->id)
            ->when($limit, fn ($q) => $q->where('finance_settlements.settled_at', '<=', $limit))
            ->selectRaw('finance_entries.direction as direction, COALESCE(SUM(finance_settlements.amount + finance_settlements.interest + finance_settlements.fine - finance_settlements.discount - finance_settlements.fee - finance_settlements.tax_withheld), 0) as total')
            ->groupBy('finance_entries.direction')
            ->pluck('total', 'direction');

        $incoming = FinanceTransfer::withoutGlobalScopes()
            ->where('company_id', $account->company_id)->where('to_account_id', $account->id)
            ->when($limit, fn ($q) => $q->where('transferred_at', '<=', $limit))
            ->sum('amount');

        $outgoing = FinanceTransfer::withoutGlobalScopes()
            ->where('company_id', $account->company_id)->where('from_account_id', $account->id)
            ->when($limit, fn ($q) => $q->where('transferred_at', '<=', $limit))
            ->sum('amount');

        return Money::toCents($account->opening_balance)
            + Money::toCents($settled['in'] ?? 0)
            - Money::toCents($settled['out'] ?? 0)
            + Money::toCents($incoming)
            - Money::toCents($outgoing);
    }

    /** Recalcula e grava o cache de saldo (finance_accounts.cached_balance). */
    public function touchBalance(FinanceAccount $account): int
    {
        $cents = $this->balance($account);

        FinanceAccount::withoutGlobalScopes()->whereKey($account->id)->update([
            'cached_balance' => Money::toDecimal($cents),
            'balance_cached_at' => now(),
        ]);

        return $cents;
    }

    public function isMonthClosed(int $companyId, CarbonInterface $date): bool
    {
        $close = FinancePeriodClose::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereDate('month', $date->copy()->startOfMonth()->toDateString())
            ->first();

        return $close?->isClosed() ?? false;
    }

    /** Recalcula settled_amount e status do título a partir das baixas (fonte da verdade). */
    private function refreshEntry(FinanceEntry $entry): void
    {
        $settled = Money::toCents(
            FinanceSettlement::withoutGlobalScopes()->where('company_id', $entry->company_id)->where('entry_id', $entry->id)->sum('amount')
        );
        $total = Money::toCents($entry->amount);

        $status = match (true) {
            $settled <= 0 => FinanceEntry::STATUS_OPEN,
            $settled >= $total => FinanceEntry::STATUS_SETTLED,
            default => FinanceEntry::STATUS_PARTIAL,
        };

        $entry->update(['settled_amount' => Money::toDecimal(max(0, $settled)), 'status' => $status]);
    }

    private function findBySource(int $companyId, string $sourceType, string $sourceKey): ?FinanceEntry
    {
        return FinanceEntry::withoutGlobalScopes()
            ->where('company_id', $companyId)->where('source_type', $sourceType)->where('source_key', $sourceKey)->first();
    }

    private function companyOf(int $companyId): Company
    {
        return Company::withoutGlobalScopes()->findOrFail($companyId);
    }

    private function assertEnabled(Company $company): void
    {
        if (! $company->hasFinanceModule()) {
            throw new FinanceException('O módulo Financeiro não está ativo para esta empresa.');
        }
    }

    private function assertSameCompany(int $a, int $b): void
    {
        if ($a !== $b) {
            throw new FinanceException('Os registros pertencem a empresas diferentes.');
        }
    }

    private function assertMonthOpen(int $companyId, CarbonInterface $date): void
    {
        if ($this->isMonthClosed($companyId, $date)) {
            throw new FinanceException('O mês '.$date->format('m/Y').' está fechado. Reabra o mês para alterar.');
        }
    }
}
