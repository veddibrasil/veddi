<?php

namespace App\Livewire\Admin\Products;

use App\Enums\ProductPauseChannel;
use App\Models\Branch;
use App\Models\Product;
use App\Services\Order\StockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Pausa de produto por filial no chat, no PDV e nos marketplaces. Administração e
 * equipes da operação usam a mesma lista, que se atualiza automaticamente.
 */
class Pauses extends Component
{
    use WithPagination;

    public ?int $branchId = null;

    #[Url(as: 'busca', except: '')]
    public string $search = '';

    /** all | paused */
    #[Url(as: 'filtro', except: 'all')]
    public string $filter = 'all';

    public string $channel = 'all';

    /** Resultado da última ação; não usa flash porque o wire:poll consumiria a mensagem. */
    public string $notice = '';

    public bool $noticeIsError = false;

    /** Papel preso a uma filial só pausa a própria (não confiar no branchId vindo do navegador). */
    #[Locked]
    public ?int $lockedBranchId = null;

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        abort_unless($company, 403);
        $this->authorizePause();

        $this->lockedBranchId = auth()->user()->lockedBranchId($company);
        $this->branchId = $this->lockedBranchId ?? $this->branches()->first()?->id;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilter(): void
    {
        $this->resetPage();
    }

    public function updatingBranchId(): void
    {
        $this->resetPage();
    }

    public function updatingChannel(): void
    {
        $this->notice = '';
        $this->resetPage();
    }

    public function pause(int $productId, StockService $stock): void
    {
        $this->toggle($productId, $stock, true);
    }

    public function resume(int $productId, StockService $stock): void
    {
        $this->toggle($productId, $stock, false);
    }

    private function toggle(int $productId, StockService $stock, bool $pause): void
    {
        $this->authorizePause();
        $branch = $this->selectedBranch();
        $channel = ProductPauseChannel::tryFrom($this->channel);
        abort_unless($channel, 422);
        // CompanyScope: produto de outra empresa não é encontrado.
        $product = Product::whereKey($productId)->firstOrFail();

        $done = $stock->setChannelPaused($branch, $product, auth()->user(), $channel, $pause);
        $scope = $channel === ProductPauseChannel::All ? '' : ' ('.$channel->label().')';

        $this->noticeIsError = ! $done;
        $this->notice = match (true) {
            ! $done => "{$product->name} não está no cardápio de {$branch->name}.",
            $pause => "{$product->name} pausado em {$branch->name}{$scope}.",
            default => "Pausa de {$product->name} encerrada em {$branch->name}{$scope}.",
        };
    }

    private function authorizePause(): void
    {
        $user = auth()->user();
        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless($company && $user?->canPauseProducts($company), 403);
    }

    /** @return Collection<int, Branch> */
    private function branches(): Collection
    {
        return Branch::where('active', true)
            ->when($this->lockedBranchId, fn ($q, $id) => $q->whereKey($id))
            ->orderBy('name')
            ->get();
    }

    private function selectedBranch(): Branch
    {
        $branch = $this->branches()->firstWhere('id', $this->branchId);
        abort_unless($branch, 403);

        return $branch;
    }

    public function render()
    {
        $this->authorizePause();

        $branches = $this->branches();
        $branch = $branches->firstWhere('id', $this->branchId);
        $channel = ProductPauseChannel::tryFrom($this->channel);
        abort_unless($channel, 422);
        $individualChannels = array_filter(ProductPauseChannel::cases(), fn ($option) => $option !== ProductPauseChannel::All);

        $paused = function ($query) use ($channel, $individualChannels) {
            $query->whereNotNull('branch_product.paused_at')->orWhereNotNull('branch_product.supply_blocked_at');

            foreach ($channel === ProductPauseChannel::All ? $individualChannels : [$channel] as $option) {
                $query->orWhereNotNull('branch_product.'.$option->pauseColumn());
            }

            if (in_array($channel, [ProductPauseChannel::All, ProductPauseChannel::Keeta], true)) {
                $query->orWhere(fn ($q) => $q->where('products.available_in_keeta', true)->where('products.keeta_paused', true));
            }
        };

        $products = DB::table('branch_product')
            ->join('products', 'products.id', '=', 'branch_product.product_id')
            ->where('branch_product.branch_id', $branch?->id ?? 0)
            ->where('products.company_id', app('current.company')->id)
            ->where('products.active', true)
            ->whereNull('products.deleted_at')
            ->when($channel->productChannelColumn(), fn ($q, $flag) => $q->where(fn ($w) => $w
                ->where('products.'.$flag, true)->orWhereNotNull('branch_product.'.$channel->pauseColumn())));

        $pausedCount = (clone $products)->where($paused)->count();

        $items = $products
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.product_category_id')
            ->leftJoin('users', 'users.id', '=', 'branch_product.paused_by')
            ->when($this->search !== '', fn ($q) => $q->where('products.name', 'like', '%'.$this->search.'%'))
            ->when($this->filter === 'paused', fn ($q) => $q->where($paused))
            ->orderByRaw('branch_product.'.$channel->pauseColumn().' is null and branch_product.paused_at is null and branch_product.supply_blocked_at is null')
            ->orderBy('product_categories.name')
            ->orderBy('products.name')
            ->select([
                'products.id as product_id',
                'products.name as product_name',
                'product_categories.name as category_name',
                'branch_product.available',
                'branch_product.track_stock',
                'branch_product.quantity',
                'branch_product.paused_at',
                'branch_product.system_paused_at',
                'branch_product.ifood_paused_at',
                'branch_product.food99_paused_at',
                'branch_product.keeta_paused_at',
                'branch_product.supply_blocked_at',
                'products.keeta_paused',
                'products.available_in_keeta',
                'users.name as paused_by_name',
            ])
            ->paginate(40);

        $supplyBlockedProductIds = $items->getCollection()
            ->filter(fn ($i) => $i->supply_blocked_at !== null)
            ->pluck('product_id')
            ->all();

        $depletedByProduct = [];
        if ($branch && $supplyBlockedProductIds !== []) {
            $depletedRows = DB::table('recipe_lines')
                ->join('stock_items', 'stock_items.id', '=', 'recipe_lines.stock_item_id')
                ->join('branch_stock_item', function ($j) use ($branch) {
                    $j->on('branch_stock_item.stock_item_id', '=', 'recipe_lines.stock_item_id')
                        ->where('branch_stock_item.branch_id', '=', $branch->id);
                })
                ->whereIn('recipe_lines.product_id', $supplyBlockedProductIds)
                ->whereNull('recipe_lines.product_option_id')
                ->where('branch_stock_item.pause_products_when_empty', true)
                ->where('branch_stock_item.quantity', '<=', 0)
                ->get(['recipe_lines.product_id', 'stock_items.name']);

            foreach ($depletedRows as $row) {
                $depletedByProduct[(int) $row->product_id][] = $row->name;
            }
        }

        $items->getCollection()->transform(function ($item) use ($depletedByProduct) {
            $item->paused_at = $item->paused_at ? Carbon::parse($item->paused_at) : null;
            $item->supply_blocked_at = $item->supply_blocked_at ? Carbon::parse($item->supply_blocked_at) : null;
            $item->depleted_supplies = array_values(array_unique($depletedByProduct[(int) $item->product_id] ?? []));

            return $item;
        });

        return view('livewire.admin.products.pauses', [...compact('branches', 'branch', 'items', 'pausedCount', 'individualChannels'), 'selectedChannel' => $channel])
            ->layout('layouts.app', ['title' => 'Pausar produtos']);
    }
}
