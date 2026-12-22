<?php

namespace App\Services\Supply;

use App\Jobs\PauseProductsBySupplyJob;
use App\Models\Branch;
use App\Models\BranchStockItem;
use App\Models\Company;
use App\Models\StockCount;
use App\Models\StockItem;
use App\Models\StockItemMovement;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Serviço de domínio para abertura e fechamento de contagens físicas de estoque (M2.3).
 */
class StockCountService
{
    public function __construct(private StockLotService $lotService) {}

    /**
     * Cria uma contagem física para a filial/escopo.
     * Retorna null se já existir uma contagem aberta equivalente (bloqueio contra corrida).
     *
     * @throws DomainException quando não há itens ativos elegíveis para o escopo
     */
    public function create(Company $company, Branch $branch, ?string $scope, bool $blind): ?StockCount
    {
        $scope = $scope !== null && trim($scope) !== '' ? trim($scope) : null;

        $pivots = BranchStockItem::withoutGlobalScopes()
            ->where('branch_id', $branch->id)
            ->when($scope !== null, fn ($q) => $q->where('location', $scope))
            ->with('stockItem')
            ->get()
            ->keyBy('stock_item_id');

        $rowsToCreate = [];
        if ($scope !== null) {
            foreach ($pivots as $pivot) {
                if (! $pivot->stockItem || ! $pivot->stockItem->active) {
                    continue;
                }
                $rowsToCreate[] = [
                    'stock_item_id' => $pivot->stock_item_id,
                    'expected' => $pivot->quantity,
                ];
            }
        } else {
            $activeItems = StockItem::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->where('active', true)
                ->orderBy('name')
                ->get(['id']);

            foreach ($activeItems as $item) {
                $pivot = $pivots->get($item->id);
                $rowsToCreate[] = [
                    'stock_item_id' => $item->id,
                    'expected' => $pivot ? $pivot->quantity : 0,
                ];
            }
        }

        if ($rowsToCreate === []) {
            throw new DomainException($scope !== null
                ? 'Nenhum insumo ativo encontrado neste local na filial selecionada.'
                : 'Cadastre ao menos um insumo antes de iniciar uma contagem.');
        }

        return DB::transaction(function () use ($company, $branch, $scope, $blind, $rowsToCreate) {
            $alreadyOpen = StockCount::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('status', 'open')
                ->where('blind', $blind)
                ->when($scope !== null, fn ($q) => $q->where('scope', $scope), fn ($q) => $q->whereNull('scope'))
                ->lockForUpdate()
                ->exists();

            if ($alreadyOpen) {
                return null;
            }

            $count = StockCount::create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'scope' => $scope,
                'blind' => $blind,
                'status' => 'open',
            ]);

            foreach ($rowsToCreate as $row) {
                $count->lines()->create([
                    'stock_item_id' => $row['stock_item_id'],
                    'expected' => $row['expected'],
                    'counted' => null,
                    'counted_at' => null,
                ]);
            }

            return $count;
        });
    }

    /**
     * Fecha uma contagem aberta, conciliando saldos, movimentos, lotes FEFO e pausas de produtos.
     * Retorna false se a contagem já estava fechada.
     */
    public function close(StockCount $count, ?int $userId = null): bool
    {
        $closed = DB::transaction(function () use ($count, $userId) {
            $locked = StockCount::withoutGlobalScopes()->lockForUpdate()->findOrFail($count->id);
            if ($locked->status !== 'open') {
                return false;
            }

            $lines = $locked->lines()->with('stockItem')->orderBy('stock_item_id')->get();

            foreach ($lines as $line) {
                if ($line->counted === null) {
                    continue;
                }

                $pivot = BranchStockItem::withoutGlobalScopes()
                    ->where('branch_id', $locked->branch_id)
                    ->where('stock_item_id', $line->stock_item_id)
                    ->lockForUpdate()
                    ->first();

                if (! $pivot) {
                    $pivot = BranchStockItem::withoutGlobalScopes()->create([
                        'company_id' => $locked->company_id,
                        'branch_id' => $locked->branch_id,
                        'stock_item_id' => $line->stock_item_id,
                        'quantity' => 0,
                        'avg_cost' => null,
                    ]);
                }

                $expected = (float) $line->expected;
                $counted = (float) $line->counted;
                $diff = round($counted - $expected, 3);

                $newQty = round((float) $pivot->quantity + $diff, 3);
                $pivot->update([
                    'quantity' => $newQty,
                    'last_counted_at' => $line->counted_at ?? now(),
                ]);

                StockItemMovement::create([
                    'company_id' => $locked->company_id,
                    'branch_id' => $locked->branch_id,
                    'stock_item_id' => $line->stock_item_id,
                    'type' => StockItemMovement::TYPE_COUNT,
                    'quantity' => $diff,
                    'quantity_after' => $newQty,
                    'unit_cost' => $pivot->avg_cost,
                    'stock_count_id' => $locked->id,
                    'user_id' => $userId,
                ]);

                $this->lotService->reconcileFefoForCount(
                    $locked->company_id,
                    $locked->branch_id,
                    $line->stock_item_id,
                    $diff,
                );
            }

            $locked->update([
                'status' => 'closed',
                'closed_at' => now(),
                'closed_by' => $userId,
            ]);

            return true;
        });

        if ($closed) {
            PauseProductsBySupplyJob::dispatch($count->branch_id, $count->company_id)->afterCommit();
        }

        return $closed;
    }
}
