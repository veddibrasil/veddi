<?php

namespace App\Services\Finance;

use App\Exceptions\Finance\FinanceException;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\StockEntry;
use App\Support\Modules\ModuleAccess;
use App\Support\Money;
use Illuminate\Support\Facades\Log;

/**
 * Compra do estoque vira conta(s) a pagar (docs/plano-modulo-financeiro.md §14): uma por duplicata
 * da NF-e ou, sem duplicata, um título com vencimento na data da entrada. Idempotente por
 * (stock_entry, parcela). Falha aqui nunca derruba o lançamento da entrada: quem chama usa safely().
 */
class StockEntryFinanceService
{
    public function __construct(private FinanceLedger $ledger, private FinanceSetupService $setup) {}

    /** Gera os títulos de uma entrada lançada. Devolve os títulos (vazio se o módulo está off ou já gerou). */
    public function generate(StockEntry $entry): array
    {
        $entry = StockEntry::withoutGlobalScopes()->find($entry->id);
        $company = $entry ? Company::withoutGlobalScopes()->find($entry->company_id) : null;

        if (! $entry || ! $company || ! $company->hasFinanceModule() || $entry->status !== 'posted') {
            return [];
        }

        if ($entry->finance_entry_generated_at !== null) {
            return [];
        }

        $total = Money::toCents($entry->total);
        if ($total <= 0) {
            return [];
        }

        $this->setup->ensure($company);

        $installments = $this->installments($entry, $total);
        $count = count($installments);
        $categoryId = $this->categoryId($company, $entry);
        $created = [];

        // Nota de mês já fechado (importada depois do fechamento): a compra existe e precisa ser paga, então a
        // competência vai para hoje em vez de o título nunca nascer (assertMonthOpen recusaria e o safely engoliria).
        $shifted = $this->ledger->isMonthClosed($company->id, $entry->entry_date);
        $competence = $shifted ? now()->toDateString() : $entry->entry_date;

        foreach ($installments as $index => $installment) {
            $created[] = $this->ledger->createEntry($company, [
                'direction' => 'out',
                'description' => 'Compra'.($entry->reference_number ? " NF {$entry->reference_number}" : " #{$entry->id}").($count > 1 ? ' ('.($index + 1)."/{$count})" : ''),
                'amount' => $installment['amount'],
                'competence_date' => $competence,
                'due_date' => $installment['due_date'],
                'branch_id' => $entry->branch_id,
                'category_id' => $categoryId,
                'supplier_id' => $entry->supplier_id,
                'document_number' => $installment['number'] ?: $entry->reference_number,
                'source_type' => 'stock_entry',
                'source_id' => $entry->id,
                'source_key' => "{$entry->id}:".($index + 1),
                'installment' => $count > 1 ? $index + 1 : null,
                'installments_total' => $count > 1 ? $count : null,
                'meta' => $shifted ? ['original_entry_date' => $entry->entry_date->toDateString(), 'competence_shifted' => true] : null,
            ]);
        }

        StockEntry::withoutGlobalScopes()->whereKey($entry->id)->update(['finance_entry_generated_at' => now()]);

        return $created;
    }

    /**
     * Entrada estornada: cancela os títulos ainda sem baixa. Título já pago fica (o lojista decide).
     * Devolve quantos títulos pagos ficaram.
     */
    public function cancelForReversedEntry(StockEntry $entry): int
    {
        $company = Company::withoutGlobalScopes()->find($entry->company_id);
        if (! $company || ! $company->hasFinanceModule()) {
            return 0;
        }

        $kept = 0;

        FinanceEntry::withoutGlobalScopes()
            ->where('company_id', $entry->company_id)
            ->where('source_type', 'stock_entry')
            ->where('source_id', $entry->id)
            ->where('status', '!=', FinanceEntry::STATUS_CANCELLED)
            ->get()
            ->each(function (FinanceEntry $title) use (&$kept) {
                if (Money::toCents($title->settled_amount) > 0) {
                    $kept++;

                    return;
                }

                try {
                    $this->ledger->cancelEntry($title, null, 'Entrada de estoque estornada');
                } catch (FinanceException) {
                    $kept++;
                }
            });

        StockEntry::withoutGlobalScopes()->whereKey($entry->id)->update(['finance_entry_generated_at' => null]);

        return $kept;
    }

    /** Roda o gancho sem nunca propagar erro (regra de ouro: financeiro não derruba o estoque). */
    public function safely(callable $callback): void
    {
        try {
            $callback($this);
        } catch (\Throwable $e) {
            Log::warning('finance: falha ao integrar entrada de estoque', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Parcelas da nota. Usa as duplicatas só se somarem o total da nota (±R$ 0,01); senão
     * um título único, para o contas a pagar nunca divergir do que a nota diz dever.
     *
     * @return list<array{number: ?string, due_date: string, amount: int}>
     */
    private function installments(StockEntry $entry, int $total): array
    {
        $dups = collect($entry->payment_installments ?? [])
            ->map(fn (array $d) => ['number' => $d['number'] ?? null, 'due_date' => $d['due_date'], 'amount' => Money::toCents($d['amount'])])
            ->filter(fn (array $d) => $d['amount'] > 0 && ! empty($d['due_date']))
            ->sortBy('due_date')
            ->values();

        if ($dups->isNotEmpty() && abs($dups->sum('amount') - $total) <= 1) {
            $list = $dups->all();
            // Diferença de 1 centavo vai para a última parcela, para fechar com o total da nota.
            $list[count($list) - 1]['amount'] += $total - $dups->sum('amount');

            return $list;
        }

        return [['number' => null, 'due_date' => $entry->entry_date->toDateString(), 'amount' => $total]];
    }

    /** Categoria do fornecedor; senão Compras para estoque (com Estoque Geral, fora do DRE) ou CMV. */
    private function categoryId(Company $company, StockEntry $entry): ?int
    {
        $supplierCategory = $entry->supplier_id
            ? \App\Models\Supplier::withoutGlobalScopes()->where('company_id', $company->id)->whereKey($entry->supplier_id)->value('default_category_id')
            : null;

        if ($supplierCategory) {
            return (int) $supplierCategory;
        }

        $hasBranchStock = $company->canUseSupplyStock()
            && $company->stock_module_enabled
            && ($entry->branch_id === null || app(ModuleAccess::class)->has((int) $entry->branch_id, 'stock'));

        $key = $hasBranchStock ? 'off.stock_purchases' : 'cogs.purchases';

        return $this->setup->categoryId($company->id, $key);
    }
}
