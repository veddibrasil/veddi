<?php

namespace App\Services\Finance\Marketplace;

use App\Enums\OrderChannel;
use App\Exceptions\Finance\FinanceException;
use App\Models\Company;
use App\Models\FinanceEntry;
use App\Models\FinanceMarketplaceSettlement;
use App\Models\FinancePaymentPosting;
use App\Models\Order;
use App\Services\Finance\FinanceLedger;
use App\Services\Finance\FinanceSetupService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Repasse real de marketplace por pedido contra a taxa prevista do recebível (docs/plano-modulo-financeiro.md F7).
 *
 * Cada linha traz a comissão que o marketplace cobrou de fato. Se difere do previsto:
 *  - recebível ainda sem baixa e mês aberto: a taxa prevista do agregado é corrigida (o DRE já usa a nova);
 *  - já baixado ou mês fechado: lança um ajuste (saída se cobrou a mais, entrada se cobrou a menos) com o motivo.
 * Idempotente por `(empresa, canal, ref)`: reenviar o mesmo relatório não duplica nada.
 */
class MarketplaceSettlementService
{
    public function __construct(private readonly FinanceLedger $ledger, private readonly FinanceSetupService $setup) {}

    /**
     * @param  list<array{csv_row_hash?:?string, ref:string, order_ref:string, gross:int, commission:int, net:int}>  $rows  valores em centavos
     * @return array{matched:int, adjusted:int, unmatched:int, skipped:int, difference:int}
     */
    public function reconcile(Company $company, OrderChannel $channel, array $rows, string $source = 'csv', ?int $userId = null): array
    {
        if (! $channel->isMarketplace()) {
            throw new FinanceException('Canal inválido para conciliação de repasse.');
        }
        if (! $company->hasFinanceModule()) {
            throw new FinanceException('Módulo financeiro não contratado.');
        }

        $summary = ['matched' => 0, 'adjusted' => 0, 'unmatched' => 0, 'skipped' => 0, 'difference' => 0];

        foreach ($rows as $row) {
            $result = $this->one($company, $channel, $row, $source, $userId);
            $summary[$result['outcome']]++;
            $summary['difference'] += $result['difference'];
        }

        return $summary;
    }

    /** @return array{outcome:string, difference:int} */
    private function one(Company $company, OrderChannel $channel, array $row, string $source, ?int $userId): array
    {
        return DB::transaction(function () use ($company, $channel, $row, $source, $userId) {
            $exists = FinanceMarketplaceSettlement::withoutGlobalScopes()
                ->where('company_id', $company->id)->where('channel', $channel->value)
                ->where(function ($query) use ($row) {
                    $query->where('ref', $row['ref']);
                    if (isset($row['csv_row_hash'])) {
                        $query->orWhere('csv_row_hash', $row['csv_row_hash']);
                    }
                })->lockForUpdate()->exists();
            if ($exists) {
                return ['outcome' => 'skipped', 'difference' => 0];
            }

            $base = [
                'csv_row_hash' => $row['csv_row_hash'] ?? null,
                'company_id' => $company->id, 'channel' => $channel->value, 'ref' => $row['ref'], 'order_ref' => $row['order_ref'],
                'source' => $source, 'gross' => Money::toDecimal($row['gross']), 'commission' => Money::toDecimal($row['commission']),
                'net' => Money::toDecimal($row['net']), 'user_id' => $userId,
            ];

            $order = Order::withoutGlobalScopes()->where('company_id', $company->id)->where('channel', $channel->value)
                ->where('external_order_id', $row['order_ref'])->first();
            $posting = $order
                ? FinancePaymentPosting::withoutGlobalScopes()->where('company_id', $company->id)->where('ref', "order:{$order->id}:mkt")->whereNull('reversed_at')->lockForUpdate()->first()
                : null;

            if (! $order || ! $posting) {
                FinanceMarketplaceSettlement::withoutGlobalScopes()->create($base + [
                    'order_id' => $order?->id, 'status' => FinanceMarketplaceSettlement::STATUS_UNMATCHED,
                    'reason' => ! $order ? 'Pedido não encontrado no Veddi.' : 'Pedido sem recebível do marketplace (não foi pago online ou não foi aceito).',
                ]);

                return ['outcome' => 'unmatched', 'difference' => 0];
            }

            $expected = Money::toCents($posting->fee);
            $diff = $row['commission'] - $expected;
            $record = $base + ['order_id' => $order->id, 'entry_id' => $posting->entry_id, 'expected_fee' => Money::toDecimal($expected), 'difference' => Money::toDecimal($diff)];

            if ($diff === 0) {
                FinanceMarketplaceSettlement::withoutGlobalScopes()->create($record + ['status' => FinanceMarketplaceSettlement::STATUS_MATCHED]);

                return ['outcome' => 'matched', 'difference' => 0];
            }

            $adjustmentId = null;
            $reason = null;
            $entry = FinanceEntry::withoutGlobalScopes()->where('company_id', $company->id)->lockForUpdate()->find($posting->entry_id);

            if ($entry && $entry->status === FinanceEntry::STATUS_OPEN && Money::toCents($entry->settled_amount) === 0) {
                try {
                    $this->ledger->resizeEntry($entry, Money::toCents($entry->amount), max(0, Money::toCents($entry->expected_fee) + $diff));
                    $posting->update(['fee' => Money::toDecimal($row['commission'])]);
                    $reason = 'Taxa prevista corrigida no recebível ('.$this->label($diff).').';
                } catch (FinanceException) {
                    $reason = null; // mês fechado ou título travado: cai no ajuste abaixo
                }
            }

            if ($reason === null) {
                $adjustment = $this->adjustment($company, $channel, $entry, $order, $row, $diff);
                $adjustmentId = $adjustment->id;
                $posting->update(['fee' => Money::toDecimal($row['commission'])]);
                $reason = 'Recebível já baixado ou mês fechado: ajuste lançado ('.$this->label($diff).').';
            }

            FinanceMarketplaceSettlement::withoutGlobalScopes()->create($record + [
                'status' => FinanceMarketplaceSettlement::STATUS_ADJUSTED, 'reason' => $reason, 'adjustment_entry_id' => $adjustmentId,
            ]);

            return ['outcome' => 'adjusted', 'difference' => $diff];
        });
    }

    private function adjustment(Company $company, OrderChannel $channel, ?FinanceEntry $entry, Order $order, array $row, int $diff): FinanceEntry
    {
        return $this->ledger->createEntry($company, [
            'direction' => $diff > 0 ? 'out' : 'in',
            'description' => 'Ajuste de comissão '.$channel->label().' · pedido '.$order->order_number,
            'amount' => abs($diff),
            'competence_date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
            'branch_id' => $order->branch_id,
            'category_id' => $this->setup->categoryId($company->id, 'fees.marketplace'),
            'account_id' => $entry?->account_id,
            'source_type' => 'marketplace_adjustment',
            'source_key' => "{$channel->value}:{$row['ref']}",
            'meta' => ['order_id' => $order->id, 'order_ref' => $row['order_ref'], 'commission_real' => $row['commission']],
        ]);
    }

    private function label(int $diff): string
    {
        return 'cobrou '.Money::format(abs($diff)).($diff > 0 ? ' a mais' : ' a menos');
    }
}
