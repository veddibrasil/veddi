<?php

namespace App\Services\Order;

use App\Enums\OrderChannel;
use App\Enums\ProductPauseChannel;
use App\Exceptions\InsufficientStockException;
use App\Jobs\SetFood99ItemStatusJob;
use App\Jobs\SetKeetaItemStatusJob;
use App\Jobs\SyncIfoodCatalogJob;
use App\Jobs\SyncKeetaCatalogJob;
use App\Jobs\SyncOrderSuppliesJob;
use App\Models\Branch;
use App\Models\IfoodIntegration;
use App\Models\Order;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StockService
{
    /**
     * Deduz estoque ao criar pedido.
     * Deve ser chamado dentro de um DB::transaction existente.
     * Lança InsufficientStockException se não houver estoque.
     */
    public function deductForOrder(Order $order): void
    {
        $order->loadMissing('items.product');

        $this->deductForItems($order->items, $order);
    }

    /**
     * Deduz estoque só dos itens informados (ex: nova rodada de uma comanda aberta).
     * Deve ser chamado dentro de um DB::transaction existente.
     */
    public function deductForItems(Collection $items, Order $order): void
    {
        foreach ($items as $item) {
            // Item avulso do iFood (sem produto ligado no VEDDI): não há estoque pra baixar.
            if ($item->product_id === null) {
                continue;
            }

            $pivot = DB::table('branch_product')
                ->where('branch_id', $order->branch_id)
                ->where('product_id', $item->product_id)
                ->lockForUpdate()
                ->first();

            if (! $pivot || ! $pivot->track_stock) {
                continue;
            }

            $deducted = $item->quantity;

            if ($pivot->quantity < $item->quantity) {
                $marketplace = OrderChannel::tryFrom((string) $order->channel);
                if (! $marketplace?->isMarketplace()) {
                    throw new InsufficientStockException(
                        $item->product,
                        $pivot->quantity,
                        $item->quantity
                    );
                }

                // Pedido de marketplace já foi feito (e pago) lá: recusar aqui só perderia o pedido.
                // Baixa o que houver; o estoque fica zerado e o item sai de venda na plataforma.
                $deducted = max(0, $pivot->quantity);
                Log::channel($marketplace->logChannel())->warning($marketplace->label().': pedido com item acima do estoque da filial', [
                    'order_id' => $order->id,
                    'branch_id' => $order->branch_id,
                    'product_id' => $item->product_id,
                    'requested' => $item->quantity,
                    'in_stock' => $pivot->quantity,
                ]);

                if ($deducted === 0) {
                    continue;
                }
            }

            $newQty = $pivot->quantity - $deducted;

            DB::table('branch_product')
                ->where('branch_id', $order->branch_id)
                ->where('product_id', $item->product_id)
                ->update([
                    'quantity' => $newQty,
                    'available' => $available = $this->sellable($pivot, $newQty > 0),
                ]);
            $this->syncMarketplaceAvailability($order->branch_id, $item->product_id, (bool) $pivot->available, $available);

            StockMovement::withoutGlobalScopes()->create([
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'product_id' => $item->product_id,
                'order_id' => $order->id,
                'user_id' => null,
                'quantity' => -$deducted,
                'quantity_before' => $pivot->quantity,
                'quantity_after' => $newQty,
                'type' => StockMovement::TYPE_ORDER_DEDUCTION,
                'notes' => "Pedido {$order->order_number}",
            ]);
        }

        $this->forgetMenu($order->branch_id, $order->company_id);

        SyncOrderSuppliesJob::dispatch($order->id)->afterCommit();
    }

    /**
     * Restaura estoque ao cancelar pedido.
     *
     * Devolve só o saldo líquido por filial/produto: baixas do pedido (negativas) somadas às
     * devoluções já gravadas (positivas, ex.: item tirado ou quantidade reduzida na comanda).
     * Somar só as baixas devolvia em dobro o que já tinha voltado; com o saldo, chamar de novo
     * não devolve nada.
     */
    public function restoreForOrder(Order $order): void
    {
        SyncOrderSuppliesJob::dispatch($order->id)->afterCommit();

        $movements = StockMovement::withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->whereIn('type', [StockMovement::TYPE_ORDER_DEDUCTION, StockMovement::TYPE_ORDER_RESTORE])
            ->selectRaw('branch_id, product_id, SUM(quantity) as net_quantity')
            ->groupBy('branch_id', 'product_id')
            ->get()
            ->filter(fn (StockMovement $movement) => (int) $movement->net_quantity < 0);

        if ($movements->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($movements, $order) {
            foreach ($movements as $movement) {
                $pivot = DB::table('branch_product')
                    ->where('branch_id', $movement->branch_id)
                    ->where('product_id', $movement->product_id)
                    ->lockForUpdate()
                    ->first();

                if (! $pivot) {
                    continue;
                }

                $deducted = abs((int) $movement->net_quantity);
                $newQty = $pivot->quantity + $deducted;

                DB::table('branch_product')
                    ->where('branch_id', $movement->branch_id)
                    ->where('product_id', $movement->product_id)
                    ->update([
                        'quantity' => $newQty,
                        'available' => $available = $this->sellable($pivot, true),
                    ]);
                $this->syncMarketplaceAvailability($movement->branch_id, $movement->product_id, (bool) $pivot->available, $available);

                StockMovement::withoutGlobalScopes()->create([
                    'company_id' => $order->company_id,
                    'branch_id' => $movement->branch_id,
                    'product_id' => $movement->product_id,
                    'order_id' => $order->id,
                    'user_id' => null,
                    'quantity' => $deducted,
                    'quantity_before' => $pivot->quantity,
                    'quantity_after' => $newQty,
                    'type' => StockMovement::TYPE_ORDER_RESTORE,
                    'notes' => "Cancelamento do pedido {$order->order_number}",
                ]);

                $this->forgetMenu($movement->branch_id, $order->company_id);
            }
        });
    }

    /**
     * Deduz uma quantidade avulsa de um produto (ex: aumento de quantidade de um item já lançado
     * numa comanda aberta). Deve ser chamado dentro de um DB::transaction existente.
     */
    public function deductQuantity(Order $order, int $productId, int $quantity): void
    {
        if ($quantity <= 0) {
            SyncOrderSuppliesJob::dispatch($order->id)->afterCommit();

            return;
        }

        $pivot = DB::table('branch_product')
            ->where('branch_id', $order->branch_id)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->first();

        if (! $pivot || ! $pivot->track_stock) {
            SyncOrderSuppliesJob::dispatch($order->id)->afterCommit();

            return;
        }

        if ($pivot->quantity < $quantity) {
            throw new InsufficientStockException(
                Product::withoutGlobalScopes()->findOrFail($productId),
                $pivot->quantity,
                $quantity
            );
        }

        $newQty = $pivot->quantity - $quantity;

        DB::table('branch_product')
            ->where('branch_id', $order->branch_id)
            ->where('product_id', $productId)
            ->update([
                'quantity' => $newQty,
                'available' => $available = $this->sellable($pivot, $newQty > 0),
            ]);
        $this->syncMarketplaceAvailability($order->branch_id, $productId, (bool) $pivot->available, $available);

        StockMovement::withoutGlobalScopes()->create([
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'product_id' => $productId,
            'order_id' => $order->id,
            'user_id' => null,
            'quantity' => -$quantity,
            'quantity_before' => $pivot->quantity,
            'quantity_after' => $newQty,
            'type' => StockMovement::TYPE_ORDER_DEDUCTION,
            'notes' => "Pedido {$order->order_number}",
        ]);

        $this->forgetMenu($order->branch_id, $order->company_id);
        SyncOrderSuppliesJob::dispatch($order->id)->afterCommit();
    }

    /**
     * Restaura uma quantidade avulsa de um produto (ex: remoção de item ou redução de quantidade
     * de um item já lançado numa comanda aberta). Deve ser chamado dentro de um DB::transaction existente.
     */
    public function restoreQuantity(Order $order, int $productId, int $quantity): void
    {
        if ($quantity <= 0) {
            SyncOrderSuppliesJob::dispatch($order->id)->afterCommit();

            return;
        }

        $pivot = DB::table('branch_product')
            ->where('branch_id', $order->branch_id)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->first();

        if (! $pivot || ! $pivot->track_stock) {
            SyncOrderSuppliesJob::dispatch($order->id)->afterCommit();

            return;
        }

        $newQty = $pivot->quantity + $quantity;

        DB::table('branch_product')
            ->where('branch_id', $order->branch_id)
            ->where('product_id', $productId)
            ->update([
                'quantity' => $newQty,
                'available' => $available = $this->sellable($pivot, true),
            ]);
        $this->syncMarketplaceAvailability($order->branch_id, $productId, (bool) $pivot->available, $available);

        StockMovement::withoutGlobalScopes()->create([
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'product_id' => $productId,
            'order_id' => $order->id,
            'user_id' => null,
            'quantity' => $quantity,
            'quantity_before' => $pivot->quantity,
            'quantity_after' => $newQty,
            'type' => StockMovement::TYPE_ORDER_RESTORE,
            'notes' => "Ajuste de item na comanda {$order->order_number}",
        ]);

        $this->forgetMenu($order->branch_id, $order->company_id);
        SyncOrderSuppliesJob::dispatch($order->id)->afterCommit();
    }

    /**
     * Ajuste manual: delta positivo (entrada) ou negativo (saída).
     */
    public function adjust(
        Branch $branch,
        Product $product,
        int $quantity,
        string $notes = '',
        ?User $user = null
    ): StockMovement {
        return DB::transaction(function () use ($branch, $product, $quantity, $notes, $user) {
            $pivot = DB::table('branch_product')
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if (! $pivot) {
                throw new \DomainException("O produto '{$product->name}' não está vinculado à filial '{$branch->name}'.");
            }

            $currentQty = $pivot->quantity;
            $newQty = max(0, $currentQty + $quantity);
            $actualDelta = $newQty - $currentQty;

            DB::table('branch_product')
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->update([
                    'quantity' => $newQty,
                    'available' => $available = $this->sellable($pivot, $newQty > 0),
                ]);
            $this->syncMarketplaceAvailability($branch->id, $product->id, (bool) $pivot->available, $available);

            $type = $quantity >= 0 ? StockMovement::TYPE_MANUAL_ADD : StockMovement::TYPE_MANUAL_REMOVE;

            $movement = StockMovement::withoutGlobalScopes()->create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'order_id' => null,
                'user_id' => $user?->id,
                'quantity' => $actualDelta,
                'quantity_before' => $currentQty,
                'quantity_after' => $newQty,
                'type' => $type,
                'notes' => $notes,
            ]);

            Cache::forget("stock:low:branch:{$branch->id}");
            $this->forgetMenu($branch->id, $branch->company_id);

            Log::channel('audit')->info('Ajuste manual de estoque', [
                'user_id' => $user?->id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'delta' => $actualDelta,
                'before' => $currentQty,
                'after' => $newQty,
                'notes' => $notes,
            ]);

            return $movement;
        });
    }

    /**
     * Define quantidade absoluta.
     */
    public function setQuantity(
        Branch $branch,
        Product $product,
        int $newQuantity,
        string $notes = '',
        ?User $user = null
    ): StockMovement {
        return DB::transaction(function () use ($branch, $product, $newQuantity, $notes, $user) {
            $pivot = DB::table('branch_product')
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if (! $pivot) {
                throw new \DomainException("O produto '{$product->name}' não está vinculado à filial '{$branch->name}'.");
            }

            $currentQty = $pivot->quantity;
            $safeQty = max(0, $newQuantity);

            DB::table('branch_product')
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->update([
                    'quantity' => $safeQty,
                    'available' => $available = $this->sellable($pivot, $safeQty > 0),
                ]);
            $this->syncMarketplaceAvailability($branch->id, $product->id, (bool) $pivot->available, $available);

            $movement = StockMovement::withoutGlobalScopes()->create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'order_id' => null,
                'user_id' => $user?->id,
                'quantity' => $safeQty - $currentQty,
                'quantity_before' => $currentQty,
                'quantity_after' => $safeQty,
                'type' => StockMovement::TYPE_MANUAL_SET,
                'notes' => $notes,
            ]);

            Cache::forget("stock:low:branch:{$branch->id}");
            $this->forgetMenu($branch->id, $branch->company_id);

            Log::channel('audit')->info('Quantidade de estoque definida manualmente', [
                'user_id' => $user?->id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'before' => $currentQty,
                'after' => $safeQty,
                'notes' => $notes,
            ]);

            return $movement;
        });
    }

    /**
     * Habilita ou desabilita rastreamento de estoque para um produto em uma filial.
     */
    public function toggleTracking(Branch $branch, Product $product, bool $track): void
    {
        if ($track && RecipeLine::withoutGlobalScopes()->where('product_id', $product->id)->exists()) {
            throw new \RuntimeException('Este produto possui ficha técnica de insumos e não pode usar controle de estoque por unidade.');
        }

        DB::transaction(function () use ($branch, $product, $track) {
            $pivot = DB::table('branch_product')
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if (! $pivot) {
                return;
            }

            // Recalcula `available` levando em conta `paused_at` e `supply_blocked_at`.
            $hasStock = ! $track || (int) $pivot->quantity > 0;
            $available = $this->sellable($pivot, $hasStock);

            DB::table('branch_product')
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->update(['track_stock' => $track, 'available' => $available]);

            Cache::forget("stock:low:branch:{$branch->id}");
            $this->forgetMenu($branch->id, $branch->company_id);

            if ($available !== (bool) $pivot->available) {
                $this->syncMarketplaceAvailability($branch->id, $product->id, (bool) $pivot->available, $available);
            }
        });
    }

    /**
     * Pausa manual da filial (acabou o ingrediente, equipamento parado): tira o item de venda
     * no chat, no PDV e nos marketplaces, que leem `branch_product.available`. Caixa, cozinha e
     * bar pausam ao mesmo tempo sem se atropelar: a linha fica travada e repetir a pausa não
     * muda nada.
     *
     * @return bool false quando o produto não está nesta filial
     */
    public function pause(Branch $branch, Product $product, User $user): bool
    {
        return $this->setPaused($branch, $product, $user, true);
    }

    /** Devolve o item à venda; com estoque controlado e zerado ele segue indisponível. */
    public function resume(Branch $branch, Product $product, User $user): bool
    {
        return $this->setPaused($branch, $product, $user, false);
    }

    private function setPaused(Branch $branch, Product $product, User $user, bool $pause): bool
    {
        $changed = DB::transaction(function () use ($branch, $product, $user, $pause) {
            $pivot = DB::table('branch_product')
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if (! $pivot) {
                return null;
            }

            // Já está como pedido (outra pessoa pausou/retomou antes): não sobrescreve quem pausou.
            if ($pause === ($pivot->paused_at !== null)) {
                return false;
            }

            $available = $pause ? false : $this->sellable((object) [
                'paused_at' => null,
                'supply_blocked_at' => $pivot->supply_blocked_at ?? null,
            ], ! $pivot->track_stock || (int) $pivot->quantity > 0);

            DB::table('branch_product')
                ->where('branch_id', $branch->id)
                ->where('product_id', $product->id)
                ->update([
                    'paused_at' => $pause ? now() : null,
                    'paused_by' => $pause ? $user->id : null,
                    'available' => $available,
                ]);
            $this->syncMarketplaceAvailability($branch->id, $product->id, (bool) $pivot->available, $available);

            return true;
        });

        if ($changed === null) {
            return false;
        }

        if ($changed) {
            $this->forgetMenu($branch->id, $branch->company_id);

            Log::channel('audit')->info($pause ? 'Produto pausado na filial' : 'Produto retomado na filial', [
                'user_id' => $user->id,
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
            ]);
        }

        return true;
    }

    public function setChannelPaused(Branch $branch, Product $product, User $user, ProductPauseChannel $channel, bool $pause): bool
    {
        if ($channel === ProductPauseChannel::All) {
            return $this->setPaused($branch, $product, $user, $pause);
        }

        return DB::transaction(function () use ($branch, $product, $user, $channel, $pause) {
            $column = $channel->pauseColumn();
            $query = DB::table('branch_product')->where('branch_id', $branch->id)->where('product_id', $product->id);
            $pivot = (clone $query)->lockForUpdate()->first([$column]);
            if (! $pivot) {
                return false;
            }

            if ($pause === ($pivot->{$column} !== null)) {
                return true;
            }

            $query->update([$column => $pause ? now() : null]);

            if ($channel === ProductPauseChannel::System) {
                $this->forgetMenu($branch->id, $branch->company_id);
            } else {
                $this->dispatchMarketplaceAvailability($branch->id, $product->id, $channel);
            }

            Log::channel('audit')->info($pause ? 'Produto pausado no canal' : 'Produto retomado no canal', [
                'user_id' => $user->id,
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'product_id' => $product->id,
                'channel' => $channel->value,
            ]);

            return true;
        });
    }

    /**
     * Estoque devolve o item à venda apenas se não há pausa geral nem bloqueio por insumo.
     * `protected` para que PauseProductsBySupplyJob possa recalcular `available`.
     */
    protected function sellable(?object $pivot, bool $hasStock): bool
    {
        return $hasStock
            && ($pivot?->paused_at ?? null) === null
            && ($pivot?->supply_blocked_at ?? null) === null;
    }

    /**
     * Bloqueia um produto por falta de insumo (pausa automática, não manual).
     * Chama `syncMarketplaceAvailability` e invalida o menu.
     */
    public function blockBySupply(int $branchId, int $productId): void
    {
        DB::transaction(function () use ($branchId, $productId) {
            $pivot = DB::table('branch_product')
                ->where('branch_id', $branchId)
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->first();

            if (! $pivot || $pivot->supply_blocked_at !== null) {
                return; // já bloqueado ou não existe
            }

            $wasAvailable = (bool) $pivot->available;
            DB::table('branch_product')
                ->where('branch_id', $branchId)
                ->where('product_id', $productId)
                ->update(['supply_blocked_at' => now(), 'available' => false]);

            $companyId = DB::table('branches')->where('id', $branchId)->value('company_id');
            if ($wasAvailable) {
                $this->syncMarketplaceAvailability($branchId, $productId, true, false);
            }
            $this->forgetMenu($branchId, (int) $companyId);
        });
    }

    /**
     * Remove o bloqueio de insumo; devolve o item à venda se não há pausa manual e há estoque.
     */
    public function unblockBySupply(int $branchId, int $productId): void
    {
        DB::transaction(function () use ($branchId, $productId) {
            $pivot = DB::table('branch_product')
                ->where('branch_id', $branchId)
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->first();

            if (! $pivot || $pivot->supply_blocked_at === null) {
                return; // não estava bloqueado
            }

            $available = $this->sellable((object) [
                'paused_at' => $pivot->paused_at,
                'supply_blocked_at' => null, // será removido
            ], ! $pivot->track_stock || (int) $pivot->quantity > 0);

            DB::table('branch_product')
                ->where('branch_id', $branchId)
                ->where('product_id', $productId)
                ->update(['supply_blocked_at' => null, 'available' => $available]);

            $companyId = DB::table('branches')->where('id', $branchId)->value('company_id');
            if ($available !== (bool) $pivot->available) {
                $this->syncMarketplaceAvailability($branchId, $productId, (bool) $pivot->available, $available);
            }
            $this->forgetMenu($branchId, (int) $companyId);
        });
    }

    /**
     * Remove todos os bloqueios automáticos por insumo de uma empresa (ex.: ao desligar o módulo).
     */
    public function unblockAllBySupplyForCompany(int $companyId): void
    {
        $rows = DB::table('branch_product')
            ->join('branches', 'branches.id', '=', 'branch_product.branch_id')
            ->where('branches.company_id', $companyId)
            ->whereNotNull('branch_product.supply_blocked_at')
            ->get(['branch_product.branch_id', 'branch_product.product_id']);

        foreach ($rows as $row) {
            $this->unblockBySupply((int) $row->branch_id, (int) $row->product_id);
        }
    }

    /**
     * Remove todos os bloqueios automáticos por insumo de uma filial específica (ex.: ao desligar o módulo na filial).
     */
    public function unblockAllBySupplyForBranch(int $companyId, int $branchId): void
    {
        $rows = DB::table('branch_product')
            ->join('branches', 'branches.id', '=', 'branch_product.branch_id')
            ->where('branches.company_id', $companyId)
            ->where('branch_product.branch_id', $branchId)
            ->whereNotNull('branch_product.supply_blocked_at')
            ->get(['branch_product.branch_id', 'branch_product.product_id']);

        foreach ($rows as $row) {
            $this->unblockBySupply((int) $row->branch_id, (int) $row->product_id);
        }
    }

    /**
     * Estoque zerado (ou reposto) muda a disponibilidade do item na filial: avisa iFood e
     * 99Food, senão seguem vendendo sem estoque. Os jobs saem depois do commit e conferem
     * sozinhos se o item já foi publicado.
     */
    private function syncMarketplaceAvailability(int $branchId, int $productId, bool $wasAvailable, bool $isAvailable): void
    {
        if ($wasAvailable === $isAvailable) {
            return;
        }

        $this->dispatchMarketplaceAvailability($branchId, $productId, ProductPauseChannel::All);
    }

    private function dispatchMarketplaceAvailability(int $branchId, int $productId, ProductPauseChannel $channel): void
    {
        if (in_array($channel, [ProductPauseChannel::All, ProductPauseChannel::Ifood], true)
            && IfoodIntegration::withoutGlobalScopes()->where('branch_id', $branchId)->where('status', 'active')->exists()) {
            SyncIfoodCatalogJob::dispatch($branchId, $productId)->afterCommit();
        }

        if (in_array($channel, [ProductPauseChannel::All, ProductPauseChannel::Food99], true)
            && config('food99.enabled') && ($companyId = DB::table('branches')->where('id', $branchId)->value('company_id'))) {
            SetFood99ItemStatusJob::forProduct((int) $companyId, $productId, [$branchId]);
        }

        if (in_array($channel, [ProductPauseChannel::All, ProductPauseChannel::Keeta], true)
            && config('keeta.enabled') && ($companyId = DB::table('branches')->where('id', $branchId)->value('company_id'))) {
            SetKeetaItemStatusJob::forProduct((int) $companyId, $productId, [$branchId]);
            SyncKeetaCatalogJob::debounceForCompany((int) $companyId, [$branchId]);
        }
    }

    /**
     * O cardápio do chat carrega `available/quantity/track_stock` do pivot: toda escrita de
     * estoque invalida o cache da filial (após o commit, quando dentro de transação).
     */
    private function forgetMenu(int $branchId, ?int $companyId): void
    {
        app(MenuCache::class)->forgetBranch($branchId, $companyId);
    }

    /**
     * Retorna produtos com estoque abaixo do min_quantity para uma filial.
     */
    public function getLowStockProducts(Branch $branch): Collection
    {
        return Cache::remember("stock:low:branch:{$branch->id}", now()->addMinutes(15), function () use ($branch) {
            return DB::table('branch_product')
                ->join('products', 'products.id', '=', 'branch_product.product_id')
                ->where('branch_product.branch_id', $branch->id)
                ->where('branch_product.track_stock', true)
                ->whereColumn('branch_product.quantity', '<=', 'branch_product.min_quantity')
                ->select('products.id', 'products.name', 'branch_product.quantity', 'branch_product.min_quantity')
                ->get();
        });
    }
}
