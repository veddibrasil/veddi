<?php

namespace App\Services\Finance\Bank;

use App\Exceptions\Finance\FinanceException;
use App\Models\BankTransaction;
use App\Models\BankTransactionMatch;
use App\Models\Company;
use App\Models\FinanceAccount;
use App\Models\FinanceEntry;
use App\Models\FinanceSettlement;
use App\Models\FinanceTransfer;
use App\Models\ReconciliationRule;
use App\Services\Finance\FinanceLedger;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Conciliação do extrato com o razão (docs/plano-modulo-financeiro.md §8.3-8.5).
 *
 * Ordem: regras do lojista > 1:1 exato > lote do mesmo provedor (1:N, soma de subconjunto) > transferência
 * entre contas > o que sobra vai para "não identificados". Só regra e 1:1 exato aplicam sozinhos; o resto é sugestão.
 * Baixas criadas aqui nunca são apagadas: desconciliar estorna (linha negativa).
 */
class BankReconciliationService
{
    public const WINDOW_IN_DAYS = 3;

    public const WINDOW_OUT_DAYS = 4;

    public const WINDOW_TRANSFER_DAYS = 2;

    public const MAX_BATCH_ITEMS = 40;

    /** Quanto o depósito pode diferir da soma prevista para ainda virar sugestão (taxa/ajuste). */
    public const NEAR_TOLERANCE = 0.10;

    /** Limite de diferença aceita ao aplicar uma sugestão (proteção contra casamento absurdo). */
    public const APPLY_TOLERANCE = 0.20;

    private const SUBSET_STATE_CAP = 100000;

    public function __construct(private readonly FinanceLedger $ledger) {}

    // ---------------------------------------------------------------- sugestões

    /**
     * @return list<array{type:string, confidence:string, entry_ids:list<int>, diff:int, label:string, pair_id:?int, rule_id:?int, settlement_id?:int}>
     */
    public function suggestions(BankTransaction $tx): array
    {
        if ($tx->status !== 'unmatched') {
            return [];
        }

        $out = [];

        if ($rule = $this->matchRule($tx)) {
            $out[] = ['type' => 'rule', 'confidence' => 'rule', 'entry_ids' => [], 'diff' => 0, 'label' => 'Regra: '.$rule->match_text, 'pair_id' => null, 'rule_id' => $rule->id];
        }

        $amount = $tx->amountCents();
        $isIn = $amount > 0;
        $target = abs($amount);
        $days = $isIn ? self::WINDOW_IN_DAYS : self::WINDOW_OUT_DAYS;

        $candidates = $this->candidates($tx, $isIn ? 'in' : 'out', $days);

        // Baixa que o lojista já registrou à mão (sem vínculo com o extrato) casa antes do título em aberto:
        // sem isso, quem baixa e depois importa o OFX duplicaria a despesa ao "lançar" a linha.
        $settled = $this->settlementCandidates($tx, $isIn ? 'in' : 'out', $days, $target);
        $exact = $candidates->filter(fn (FinanceEntry $e) => $this->netOf($e) === $target)->values();
        $matches = $settled->count() + $exact->count();

        foreach ($settled as $settlement) {
            $out[] = [
                'type' => 'settlement', 'confidence' => $matches === 1 ? 'exact' : 'ambiguous', 'entry_ids' => [], 'settlement_id' => $settlement->id, 'diff' => 0,
                'label' => 'Já baixado: '.($settlement->entry?->description ?? 'título'), 'pair_id' => null, 'rule_id' => null,
            ];
        }
        foreach ($exact as $entry) {
            $out[] = [
                'type' => 'entries', 'confidence' => $matches === 1 ? 'exact' : 'ambiguous', 'entry_ids' => [$entry->id], 'diff' => 0,
                'label' => $entry->description, 'pair_id' => null, 'rule_id' => null,
            ];
        }

        if ($isIn && $exact->isEmpty()) {
            foreach ($this->batchSuggestions($candidates, $target) as $suggestion) {
                $out[] = $suggestion;
            }
        }

        if (! $isIn) {
            $exactIds = $exact->pluck('id')->all();
            foreach ($this->taxEntriesFor($tx)->reject(fn (FinanceEntry $e) => in_array($e->id, $exactIds, true)) as $entry) {
                $diff = $target - $entry->openCents();
                $out[] = [
                    'type' => 'tax', 'confidence' => 'near', 'entry_ids' => [$entry->id], 'diff' => $diff, 'pair_id' => null, 'rule_id' => null,
                    'label' => 'Imposto: '.$entry->description.' · estimado '.Money::format($entry->openCents()).($diff !== 0 ? ', pago '.Money::format($target) : ''),
                ];
            }
        }

        if ($pair = $this->transferPair($tx)) {
            $from = $amount < 0 ? $tx : $pair;
            $to = $amount < 0 ? $pair : $tx;
            $out[] = [
                'type' => 'transfer', 'confidence' => 'exact', 'entry_ids' => [], 'diff' => 0, 'pair_id' => $pair->id, 'rule_id' => null,
                'label' => 'Transferência '.($from->account?->name ?? '').' → '.($to->account?->name ?? ''),
            ];
        } elseif ($isIn && ($vindi = $this->vindiAccountFor($tx))) {
            $out[] = [
                'type' => 'vindi_transfer', 'confidence' => 'exact', 'entry_ids' => [], 'diff' => 0, 'pair_id' => null, 'rule_id' => null,
                'label' => 'Saque da Vindi: '.$vindi->name.' → '.($tx->account?->name ?? 'conta'),
            ];
        }

        return $out;
    }

    /** Casa vários recebíveis do mesmo provedor com um depósito (1:N). */
    private function batchSuggestions(Collection $candidates, int $target): array
    {
        $groups = $candidates
            ->filter(fn (FinanceEntry $e) => $e->source_type === 'daily_receivable' && $e->account_id)
            ->groupBy('account_id');

        $best = null;

        foreach ($groups as $entries) {
            if ($entries->count() < 2) {
                // Um só recebível com valor diferente também pode ser o depósito (taxa real ≠ prevista).
                $single = $entries->first();
                $diff = $target - $this->netOf($single);
                if ($this->withinTolerance($diff, $this->netOf($single))) {
                    $best = $this->closer($best, $this->batch([$single], $diff, 'near'));
                }

                continue;
            }

            $entries = $entries->take(self::MAX_BATCH_ITEMS)->values();
            $sum = $entries->sum(fn (FinanceEntry $e) => $this->netOf($e));

            if ($sum === $target) {
                return [$this->batch($entries->all(), 0, 'exact')];
            }

            if ($subset = $this->subset($entries->map(fn ($e) => $this->netOf($e))->all(), $target)) {
                return [$this->batch(array_map(fn ($i) => $entries[$i], $subset), 0, 'exact')];
            }

            if ($this->withinTolerance($target - $sum, $sum)) {
                $best = $this->closer($best, $this->batch($entries->all(), $target - $sum, 'near'));
            }
        }

        return $best ? [$best] : [];
    }

    /** @param  list<FinanceEntry>  $entries */
    private function batch(array $entries, int $diff, string $confidence): array
    {
        $first = $entries[0];

        return [
            'type' => 'entries', 'confidence' => $confidence, 'entry_ids' => array_map(fn ($e) => $e->id, $entries), 'diff' => $diff,
            'label' => count($entries).' recebíveis · '.($first->account?->name ?? 'conta').($diff !== 0 ? ' · diferença '.Money::format($diff) : ''),
            'pair_id' => null, 'rule_id' => null,
        ];
    }

    private function closer(?array $a, array $b): array
    {
        return $a === null || abs($b['diff']) < abs($a['diff']) ? $b : $a;
    }

    private function withinTolerance(int $diff, int $base): bool
    {
        return $base > 0 && abs($diff) <= (int) round($base * self::NEAR_TOLERANCE);
    }

    /**
     * Subconjunto cuja soma é exatamente $target (programação dinâmica esparsa, com teto de estados).
     *
     * @param  list<int>  $values
     * @return list<int>|null índices
     */
    private function subset(array $values, int $target): ?array
    {
        $order = array_keys($values);
        usort($order, fn ($a, $b) => $values[$b] <=> $values[$a]);

        $parent = [0 => null];
        foreach ($order as $i) {
            $v = $values[$i];
            if ($v <= 0 || $v > $target) {
                continue;
            }

            foreach (array_keys($parent) as $sum) {
                $next = $sum + $v;
                if ($next > $target || isset($parent[$next])) {
                    continue;
                }
                $parent[$next] = [$sum, $i];

                if ($next === $target) {
                    $picked = [];
                    for ($cur = $target; $cur !== 0; $cur = $parent[$cur][0]) {
                        $picked[] = $parent[$cur][1];
                    }

                    return array_reverse($picked);
                }
            }

            if (count($parent) > self::SUBSET_STATE_CAP) {
                return null;
            }
        }

        return null;
    }

    /** @return Collection<int, FinanceEntry> */
    private function candidates(BankTransaction $tx, string $direction, int $days): Collection
    {
        // Conta de uma filial só enxerga título dessa filial (gerente de filial concilia a própria).
        $branchId = FinanceAccount::withoutGlobalScopes()->whereKey($tx->account_id)->value('branch_id');

        return FinanceEntry::withoutGlobalScopes()
            ->with('account:id,name')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('company_id', $tx->company_id)->where('direction', $direction)
            ->whereIn('status', [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL])
            ->whereBetween('due_date', [$tx->posted_at->copy()->subDays($days)->toDateString(), $tx->posted_at->copy()->addDays($days)->toDateString()])
            ->orderBy('due_date')->orderBy('id')
            ->limit(500)
            ->get();
    }

    /**
     * Baixas manuais da mesma conta, ainda sem extrato, que movimentaram exatamente o valor da linha.
     *
     * @return Collection<int, FinanceSettlement>
     */
    private function settlementCandidates(BankTransaction $tx, string $direction, int $days, int $target): Collection
    {
        return FinanceSettlement::withoutGlobalScopes()
            ->with('entry:id,description,direction')
            ->where('company_id', $tx->company_id)->where('account_id', $tx->account_id)
            ->whereNull('bank_transaction_id')->whereNull('reverses_id')
            ->whereDoesntHave('reversal')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('bank_transaction_matches')->whereColumn('bank_transaction_matches.settlement_id', 'finance_settlements.id'))
            ->whereHas('entry', fn ($q) => $q->withoutGlobalScopes()->where('direction', $direction))
            ->whereBetween('settled_at', [$tx->posted_at->copy()->subDays($days)->toDateString(), $tx->posted_at->copy()->addDays($days)->toDateString()])
            ->orderBy('settled_at')->orderBy('id')
            ->limit(200)
            ->get()
            ->filter(fn (FinanceSettlement $s) => $s->cashCents() === $target)
            ->values();
    }

    /** Valor que o banco deve mostrar quando o título é baixado: líquido previsto se ainda sem baixa, senão o saldo em aberto. */
    private function netOf(FinanceEntry $entry): int
    {
        if ($entry->status === FinanceEntry::STATUS_OPEN && $entry->direction === 'in' && $entry->expected_net !== null) {
            return min(Money::toCents($entry->expected_net), $entry->openCents());
        }

        return $entry->openCents();
    }

    /**
     * R4 (§7.2): saque feito no portal da Vindi aparece no extrato como crédito "VINDI"/"YAPAY". A conta Vindi
     * não tem extrato próprio, então não há par: a sugestão cria a transferência Vindi → banco com o valor do crédito.
     */
    private function vindiAccountFor(BankTransaction $tx): ?FinanceAccount
    {
        $keywords = array_filter(array_map(fn ($k) => $this->normalize((string) $k), (array) config('finance.vindi_statement_keywords', [])));
        $haystack = $this->normalize(($tx->memo ?? '').' '.($tx->payee ?? ''));

        if ($keywords === [] || ! collect($keywords)->contains(fn ($k) => str_contains($haystack, $k))) {
            return null;
        }

        return FinanceAccount::withoutGlobalScopes()
            ->where('company_id', $tx->company_id)->where('type', 'vindi')->where('active', true)
            ->where('id', '!=', $tx->account_id)
            ->orderBy('id')->first();
    }

    /** Crédito de saque da Vindi no extrato: transferência da conta Vindi para a conta do extrato. */
    public function applyVindiTransfer(BankTransaction $tx, ?int $userId = null): FinanceTransfer
    {
        return DB::transaction(function () use ($tx, $userId) {
            $tx = $this->lockUnmatched($tx);

            if ($tx->amountCents() <= 0) {
                throw new FinanceException('Só crédito no extrato pode ser saque da Vindi.');
            }

            $from = $this->vindiAccountFor($tx);
            if (! $from) {
                throw new FinanceException('Conta Vindi não encontrada para esta empresa.');
            }

            $company = Company::withoutGlobalScopes()->findOrFail($tx->company_id);
            $to = FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($tx->account_id);

            $transfer = $this->ledger->transfer($company, $from, $to, $tx->amountCents(), $tx->posted_at, [
                'source_type' => 'bank_vindi', 'source_key' => (string) $tx->id, 'user_id' => $userId, 'description' => 'Saque da Vindi (conciliação bancária)',
            ]);
            $transfer->update(['to_bank_transaction_id' => $tx->id]);

            $this->link($tx, null, $transfer->id, $tx->amountCents());
            $this->markMatched($tx, $userId);

            return $transfer;
        });
    }

    private function transferPair(BankTransaction $tx): ?BankTransaction
    {
        $pairs = BankTransaction::withoutGlobalScopes()->with('account:id,name')
            ->where('company_id', $tx->company_id)->where('status', 'unmatched')
            ->where('account_id', '!=', $tx->account_id)
            ->where('amount', Money::toDecimal(-$tx->amountCents()))
            ->whereBetween('posted_at', [$tx->posted_at->copy()->subDays(self::WINDOW_TRANSFER_DAYS)->toDateString(), $tx->posted_at->copy()->addDays(self::WINDOW_TRANSFER_DAYS)->toDateString()])
            ->limit(2)->get();

        return $pairs->count() === 1 ? $pairs->first() : null;
    }

    // ---------------------------------------------------------------- imposto (F5)

    /** Janela do imposto: o DAS vence dia 20 e costuma ser pago do dia 1 em diante, às vezes com atraso. */
    public const TAX_WINDOW_BEFORE_DUE_DAYS = 25;

    public const TAX_WINDOW_AFTER_DUE_DAYS = 15;

    /**
     * Débito do extrato com cara de guia de imposto (DAS, DARF, Simples Nacional...) e o título provisionado pela
     * estimativa (source_type tax_estimate). O valor real quase nunca bate com o estimado, por isso a sugestão
     * ignora a tolerância de valor e nunca é aplicada sozinha.
     *
     * @return Collection<int, FinanceEntry>
     */
    private function taxEntriesFor(BankTransaction $tx): Collection
    {
        if ($tx->amountCents() >= 0 || ! $this->looksLikeTax($tx)) {
            return collect();
        }

        $branchId = FinanceAccount::withoutGlobalScopes()->whereKey($tx->account_id)->value('branch_id');

        return FinanceEntry::withoutGlobalScopes()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('company_id', $tx->company_id)->where('direction', 'out')->where('source_type', 'tax_estimate')
            ->whereIn('status', [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL])
            ->whereBetween('due_date', [
                $tx->posted_at->copy()->subDays(self::TAX_WINDOW_AFTER_DUE_DAYS)->toDateString(),
                $tx->posted_at->copy()->addDays(self::TAX_WINDOW_BEFORE_DUE_DAYS)->toDateString(),
            ])
            ->orderBy('due_date')->orderBy('id')
            ->limit(3)
            ->get();
    }

    private function looksLikeTax(BankTransaction $tx): bool
    {
        $haystack = ' '.preg_replace('/[^a-z0-9]+/', ' ', $this->normalize(($tx->memo ?? '').' '.($tx->payee ?? ''))).' ';

        foreach ((array) config('finance.tax_statement_keywords', []) as $keyword) {
            $needle = trim(preg_replace('/[^a-z0-9]+/', ' ', $this->normalize((string) $keyword)));
            if ($needle !== '' && str_contains($haystack, ' '.$needle.' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Guia paga casada com o imposto provisionado: o título passa a valer o que o banco mostrou (o estimado fica
     * guardado na estimativa, para o "estimado × pago"). Mês da competência fechado não deixa mudar o título:
     * aí a diferença entra como juros (pagou mais) ou desconto (pagou menos) na baixa.
     */
    public function applyTax(BankTransaction $tx, int $entryId, ?int $userId = null): FinanceSettlement
    {
        $settlement = DB::transaction(function () use ($tx, $entryId, $userId) {
            $tx = $this->lockUnmatched($tx);
            $target = abs($tx->amountCents());

            if ($tx->amountCents() >= 0) {
                throw new FinanceException('Só débito no extrato pode ser pagamento de imposto.');
            }

            $account = FinanceAccount::withoutGlobalScopes()->where('company_id', $tx->company_id)->findOrFail($tx->account_id);
            $entry = FinanceEntry::withoutGlobalScopes()->where('company_id', $tx->company_id)->lockForUpdate()->find($entryId);

            if (! $entry || $entry->source_type !== 'tax_estimate' || $entry->direction !== 'out'
                || ! in_array($entry->status, [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL], true)) {
                throw new FinanceException('Este imposto não está mais em aberto.');
            }

            if ($entry->openCents() !== $target) {
                try {
                    $entry = $this->ledger->resizeEntry($entry, Money::toCents($entry->settled_amount) + $target, Money::toCents($entry->expected_fee));
                } catch (FinanceException) {
                    // Competência fechada: o título fica com o estimado e a diferença vai na própria baixa.
                }
            }

            $entry = $entry->fresh();
            $open = $entry->openCents();
            $diff = $target - $open;

            $settlement = $this->ledger->settle($entry, $account, $open, $tx->posted_at, [
                'bank_transaction_id' => $tx->id, 'user_id' => $userId, 'notes' => 'Conciliação bancária (guia de imposto)',
                'interest' => max(0, $diff), 'discount' => max(0, -$diff),
            ]);

            $this->link($tx, $settlement->id, null, $this->effect($settlement));
            $this->markMatched($tx, $userId);

            return $settlement;
        });

        $this->refreshTaxPaid([$settlement->entry_id]);

        return $settlement;
    }

    /** "Pago" da estimativa de imposto acompanha as baixas do título (conciliação ou baixa à mão). */
    private function refreshTaxPaid(array $entryIds): void
    {
        $taxEntries = FinanceEntry::withoutGlobalScopes()->whereIn('id', $entryIds)->where('source_type', 'tax_estimate')->pluck('id')->all();

        if ($taxEntries !== []) {
            app(\App\Services\Finance\Tax\TaxEstimationService::class)->refreshPaid($taxEntries);
        }
    }

    // ---------------------------------------------------------------- regras

    public function matchRule(BankTransaction $tx): ?ReconciliationRule
    {
        $haystack = $this->normalize(($tx->memo ?? '').' '.($tx->payee ?? ''));
        $cents = $tx->amountCents();

        return ReconciliationRule::withoutGlobalScopes()
            ->where('company_id', $tx->company_id)->where('active', true)
            ->where(fn ($q) => $q->whereNull('account_id')->orWhere('account_id', $tx->account_id))
            ->orderBy('priority')->orderBy('id')
            ->get()
            ->first(function (ReconciliationRule $rule) use ($haystack, $cents) {
                if ($rule->direction && $rule->direction !== ($cents > 0 ? 'in' : 'out')) {
                    return false;
                }
                $abs = abs($cents);
                if ($rule->amount_min !== null && $abs < Money::toCents($rule->amount_min)) {
                    return false;
                }
                if ($rule->amount_max !== null && $abs > Money::toCents($rule->amount_max)) {
                    return false;
                }
                $needle = $this->normalize($rule->match_text);

                return $needle !== '' && str_contains($haystack, $needle);
            });
    }

    private function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', Str::lower(Str::ascii($text))));
    }

    // ---------------------------------------------------------------- aplicar

    /**
     * Casa o lançamento do extrato com um ou mais títulos em aberto, baixando-os na conta do extrato.
     * Diferença entre o depósito e a soma prevista vira taxa (a menos) ou juros (a mais) no maior título.
     *
     * @param  list<int>  $entryIds
     * @return list<FinanceSettlement>
     */
    public function applyEntries(BankTransaction $tx, array $entryIds, ?int $userId = null): array
    {
        if ($entryIds === []) {
            throw new FinanceException('Escolha ao menos um título.');
        }

        $result = DB::transaction(function () use ($tx, $entryIds, $userId) {
            $tx = $this->lockUnmatched($tx);
            $account = FinanceAccount::withoutGlobalScopes()->where('company_id', $tx->company_id)->findOrFail($tx->account_id);
            $isIn = $tx->amountCents() > 0;
            $target = abs($tx->amountCents());

            $entries = FinanceEntry::withoutGlobalScopes()
                ->where('company_id', $tx->company_id)->whereIn('id', $entryIds)->lockForUpdate()->get();

            if ($entries->count() !== count(array_unique($entryIds))) {
                throw new FinanceException('Algum título não foi encontrado.');
            }

            foreach ($entries as $entry) {
                if ($entry->direction !== ($isIn ? 'in' : 'out')) {
                    throw new FinanceException('A direção do título não bate com o lançamento do extrato.');
                }
                if (! in_array($entry->status, [FinanceEntry::STATUS_OPEN, FinanceEntry::STATUS_PARTIAL], true)) {
                    throw new FinanceException('Título já baixado ou cancelado.');
                }
            }

            $base = $entries->sum(fn (FinanceEntry $e) => $this->netOf($e));
            $residual = $target - $base;
            if ($base > 0 && abs($residual) > (int) round($base * self::APPLY_TOLERANCE)) {
                throw new FinanceException('O valor do extrato difere demais dos títulos escolhidos ('.Money::format($residual).').');
            }

            $largest = $entries->sortByDesc(fn (FinanceEntry $e) => $e->openCents())->first()->id;
            $settlements = [];

            foreach ($entries as $entry) {
                $open = $entry->openCents();
                $options = ['bank_transaction_id' => $tx->id, 'user_id' => $userId, 'notes' => 'Conciliação bancária'];
                $fee = $isIn ? $open - $this->netOf($entry) : 0;
                $interest = 0;
                $discount = 0;

                if ($entry->id === $largest) {
                    if ($residual < 0) {
                        $isIn ? $fee += -$residual : $discount += -$residual;
                    } else {
                        $interest += $residual;
                    }
                }

                $settlements[] = $this->ledger->settle($entry, $account, $open, $tx->posted_at, $options + ['fee' => $fee, 'interest' => $interest, 'discount' => $discount]);
            }

            foreach ($settlements as $settlement) {
                $this->link($tx, $settlement->id, null, $this->effect($settlement));
            }

            $this->markMatched($tx, $userId);

            return $settlements;
        });

        $this->refreshTaxPaid($entryIds);

        return $result;
    }

    /** Liga a linha do extrato a uma baixa que o lojista já tinha registrado; não cria nem altera baixa. */
    public function applySettlement(BankTransaction $tx, int $settlementId, ?int $userId = null): FinanceSettlement
    {
        return DB::transaction(function () use ($tx, $settlementId, $userId) {
            $tx = $this->lockUnmatched($tx);
            $isIn = $tx->amountCents() > 0;
            $target = abs($tx->amountCents());

            $settlement = FinanceSettlement::withoutGlobalScopes()->with('entry')
                ->where('company_id', $tx->company_id)->lockForUpdate()->find($settlementId);

            if (! $settlement || $settlement->account_id !== $tx->account_id || $settlement->reverses_id !== null || $settlement->bank_transaction_id !== null
                || $settlement->reversal()->withoutGlobalScopes()->exists()
                || BankTransactionMatch::withoutGlobalScopes()->where('settlement_id', $settlement->id)->exists()) {
                throw new FinanceException('Esta baixa não está mais disponível para conciliar.');
            }
            if ($settlement->entry?->direction !== ($isIn ? 'in' : 'out')) {
                throw new FinanceException('A direção do título não bate com o lançamento do extrato.');
            }
            if ($settlement->cashCents() !== $target) {
                throw new FinanceException('O valor da baixa difere do lançamento do extrato.');
            }

            $this->link($tx, $settlement->id, null, $target);
            $this->markMatched($tx, $userId);

            return $settlement;
        });
    }

    /** Transferência entre duas contas vista nos dois extratos (saída numa, entrada na outra). */
    public function applyTransfer(BankTransaction $tx, BankTransaction $pair, ?int $userId = null): FinanceTransfer
    {
        return DB::transaction(function () use ($tx, $pair, $userId) {
            $tx = $this->lockUnmatched($tx);
            $pair = $this->lockUnmatched($pair);

            if ($tx->company_id !== $pair->company_id || $tx->account_id === $pair->account_id || $tx->amountCents() !== -$pair->amountCents() || $tx->amountCents() === 0) {
                throw new FinanceException('Os dois lançamentos não formam uma transferência.');
            }

            [$out, $in] = $tx->amountCents() < 0 ? [$tx, $pair] : [$pair, $tx];
            $company = Company::withoutGlobalScopes()->findOrFail($tx->company_id);
            $from = FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($out->account_id);
            $to = FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($in->account_id);

            $transfer = $this->ledger->transfer($company, $from, $to, abs($tx->amountCents()), $out->posted_at, [
                'source_type' => 'bank_pair', 'source_key' => $out->id.':'.$in->id, 'user_id' => $userId, 'description' => 'Conciliação bancária',
            ]);
            $transfer->update(['from_bank_transaction_id' => $out->id, 'to_bank_transaction_id' => $in->id]);

            foreach ([$out, $in] as $row) {
                $this->link($row, null, $transfer->id, abs($row->amountCents()));
                $this->markMatched($row, $userId);
            }

            return $transfer;
        });
    }

    /**
     * Lançamento rápido do que sobrou: cria o título (já na data do extrato) e baixa na conta.
     *
     * @param  array{category_id?:?int, supplier_id?:?int, branch_id?:?int, description?:?string, source_type?:string}  $data
     */
    public function quickCreate(BankTransaction $tx, array $data, ?int $userId = null): FinanceEntry
    {
        return DB::transaction(function () use ($tx, $data, $userId) {
            $tx = $this->lockUnmatched($tx);
            $company = Company::withoutGlobalScopes()->findOrFail($tx->company_id);
            $account = FinanceAccount::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($tx->account_id);
            $amount = abs($tx->amountCents());

            // Desconciliar cancela o título; conciliar de novo cria outro (a chave muda a cada rodada).
            $round = FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_key', 'like', 'bank_tx:'.$tx->id.':%')->count() + 1;

            $entry = $this->ledger->createEntry($company, [
                'direction' => $tx->amountCents() > 0 ? 'in' : 'out',
                'description' => $data['description'] ?? ($tx->memo ?: $tx->payee ?: 'Lançamento do extrato'),
                'amount' => $amount,
                'competence_date' => $tx->posted_at,
                'due_date' => $tx->posted_at,
                'branch_id' => $account->branch_id ?? ($data['branch_id'] ?? null),
                'category_id' => $data['category_id'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'account_id' => $account->id,
                'counterparty_name' => $tx->payee,
                'source_type' => $data['source_type'] ?? 'bank_quick',
                'source_key' => 'bank_tx:'.$tx->id.':'.$round,
                'created_by' => $userId,
            ]);

            $settlement = $this->ledger->settle($entry, $account, $amount, $tx->posted_at, ['bank_transaction_id' => $tx->id, 'user_id' => $userId, 'notes' => 'Conciliação bancária']);
            $this->link($tx, $settlement->id, null, $amount);
            $this->markMatched($tx, $userId);

            return $entry->fresh();
        });
    }

    public function ignore(BankTransaction $tx, ?int $userId = null): void
    {
        DB::transaction(function () use ($tx, $userId) {
            $tx = $this->lockUnmatched($tx);
            $tx->update(['status' => 'ignored', 'matched_at' => now(), 'matched_by' => $userId]);
        });
    }

    /** Volta o lançamento para "não identificado": estorna as baixas/transferências que a conciliação criou. */
    public function unmatch(BankTransaction $tx, ?int $userId = null): void
    {
        $touched = [];

        DB::transaction(function () use ($tx, $userId, &$touched) {
            $tx = BankTransaction::withoutGlobalScopes()->where('company_id', $tx->company_id)->lockForUpdate()->findOrFail($tx->id);

            if ($tx->status === 'ignored') {
                $tx->update(['status' => 'unmatched', 'matched_at' => null, 'matched_by' => null]);

                return;
            }
            if ($tx->status !== 'matched') {
                return;
            }

            $matches = BankTransactionMatch::withoutGlobalScopes()->where('company_id', $tx->company_id)->where('bank_transaction_id', $tx->id)->get();

            foreach ($matches as $match) {
                if ($match->settlement_id) {
                    $settlement = FinanceSettlement::withoutGlobalScopes()->where('company_id', $tx->company_id)->find($match->settlement_id);
                    if ($settlement && $settlement->reverses_id === null && (int) $settlement->bank_transaction_id === $tx->id) {
                        // Baixa registrada pelo lojista e só ligada ao extrato (bank_transaction_id nulo) continua de pé.
                        $this->ledger->reverseSettlement($settlement, $userId, 'Conciliação desfeita');
                        $touched[] = $settlement->entry_id;

                        $entry = FinanceEntry::withoutGlobalScopes()->find($settlement->entry_id);
                        if ($entry && in_array($entry->source_type, ['bank_quick', 'bank_rule'], true)) {
                            $this->ledger->cancelEntry($entry->fresh(), $userId, 'Conciliação desfeita');
                        }
                    }
                }

                if ($match->transfer_id) {
                    $transfer = FinanceTransfer::withoutGlobalScopes()->where('company_id', $tx->company_id)->find($match->transfer_id);
                    if ($transfer && $transfer->reverses_id === null) {
                        $this->ledger->reverseTransfer($transfer, $userId);
                        BankTransaction::withoutGlobalScopes()->where('company_id', $tx->company_id)
                            ->whereIn('id', array_filter([$transfer->from_bank_transaction_id, $transfer->to_bank_transaction_id]))
                            ->update(['status' => 'unmatched', 'matched_at' => null, 'matched_by' => null]);
                        BankTransactionMatch::withoutGlobalScopes()->where('transfer_id', $transfer->id)->delete();
                    }
                }
            }

            BankTransactionMatch::withoutGlobalScopes()->where('company_id', $tx->company_id)->where('bank_transaction_id', $tx->id)->delete();
            $tx->update(['status' => 'unmatched', 'matched_at' => null, 'matched_by' => null]);
        });

        $this->refreshTaxPaid($touched);
    }

    // ---------------------------------------------------------------- automático

    /**
     * Aplica sozinho só o que é seguro: regra com "criar e baixar" e 1:1 exato sem ambiguidade.
     *
     * @return array{rule:int, entries:int, pending:int, errors:int}
     */
    public function autoMatch(FinanceAccount $account, ?int $userId = null): array
    {
        $result = ['rule' => 0, 'entries' => 0, 'pending' => 0, 'errors' => 0];

        BankTransaction::withoutGlobalScopes()
            ->where('company_id', $account->company_id)->where('account_id', $account->id)->where('status', 'unmatched')
            ->orderBy('posted_at')->orderBy('id')
            ->chunkById(200, function ($rows) use (&$result, $userId) {
                foreach ($rows as $tx) {
                    try {
                        $suggestions = $this->suggestions($tx);
                        $first = $suggestions[0] ?? null;

                        if ($first && $first['type'] === 'rule') {
                            $rule = ReconciliationRule::withoutGlobalScopes()->find($first['rule_id']);
                            if ($rule?->auto_create) {
                                $this->quickCreate($tx, ['category_id' => $rule->category_id, 'supplier_id' => $rule->supplier_id, 'source_type' => 'bank_rule'], $userId);
                                $rule->increment('hits');
                                $result['rule']++;

                                continue;
                            }
                        }

                        $direct = array_values(array_filter($suggestions, fn ($s) => in_array($s['type'], ['entries', 'settlement'], true)));
                        if (count($direct) === 1 && $direct[0]['confidence'] === 'exact') {
                            $direct[0]['type'] === 'settlement'
                                ? $this->applySettlement($tx, $direct[0]['settlement_id'], $userId)
                                : $this->applyEntries($tx, $direct[0]['entry_ids'], $userId);
                            $result['entries']++;

                            continue;
                        }

                        $result['pending']++;
                    } catch (FinanceException) {
                        // Mês fechado, título que mudou no meio: fica para a revisão manual.
                        $result['errors']++;
                    }
                }
            });

        return $result;
    }

    // ---------------------------------------------------------------- internos

    private function lockUnmatched(BankTransaction $tx): BankTransaction
    {
        $locked = BankTransaction::withoutGlobalScopes()->where('company_id', $tx->company_id)->lockForUpdate()->findOrFail($tx->id);
        if ($locked->status !== 'unmatched') {
            throw new FinanceException('Este lançamento do extrato já foi conciliado.');
        }

        return $locked;
    }

    private function link(BankTransaction $tx, ?int $settlementId, ?int $transferId, int $cents): void
    {
        BankTransactionMatch::withoutGlobalScopes()->create([
            'company_id' => $tx->company_id, 'bank_transaction_id' => $tx->id,
            'settlement_id' => $settlementId, 'transfer_id' => $transferId, 'amount' => Money::toDecimal($cents),
        ]);
    }

    private function markMatched(BankTransaction $tx, ?int $userId): void
    {
        $tx->update(['status' => 'matched', 'matched_at' => Carbon::now(), 'matched_by' => $userId]);
    }

    /** O que a baixa mexeu de verdade no banco (valor + juros + multa − desconto − taxa − retido). */
    private function effect(FinanceSettlement $s): int
    {
        return Money::toCents($s->amount) + Money::toCents($s->interest) + Money::toCents($s->fine)
            - Money::toCents($s->discount) - Money::toCents($s->fee) - Money::toCents($s->tax_withheld);
    }
}
