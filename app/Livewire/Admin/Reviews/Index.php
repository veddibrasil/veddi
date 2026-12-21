<?php

namespace App\Livewire\Admin\Reviews;

use App\Models\Branch;
use App\Models\DeliveryDriver;
use App\Models\OrderReview;
use App\Models\OrderReviewItem;
use App\Models\Product;
use App\Support\CompanyFeature;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Avaliações dos clientes (N5): notas, NPS estimado, rankings e tratativa interna. */
class Index extends Component
{
    use WithPagination;

    public const PERIODS = [7 => '7 dias', 30 => '30 dias', 90 => '90 dias'];

    #[Url]
    public bool $pending = false;

    #[Url(as: 'nota')]
    public string $ratingFilter = '';

    #[Url(as: 'filial')]
    public int $branchFilter = 0;

    #[Url]
    public int $days = 30;

    public array $reply = [];

    public function mount(): void
    {
        $this->reviews();
        $this->days = array_key_exists($this->days, self::PERIODS) ? $this->days : 30;
        if (! in_array($this->ratingFilter, ['', 'low', 'high'], true)) {
            $this->ratingFilter = '';
        }
    }

    public function updatedPending(): void
    {
        $this->resetPage();
    }

    public function updatedRatingFilter(): void
    {
        if (! in_array($this->ratingFilter, ['', 'low', 'high'], true)) {
            $this->ratingFilter = '';
        }
        $this->resetPage();
    }

    public function updatedBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatedDays(): void
    {
        $this->days = array_key_exists($this->days, self::PERIODS) ? $this->days : 30;
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->days = 30;
        $this->pending = false;
        $this->ratingFilter = '';
        $this->branchFilter = 0;
        $this->resetPage();
    }

    public function respond(int $id): void
    {
        abort_unless(app()->bound('current.company') && auth()->user()->hasPermission('orders.update', app('current.company')), 403);

        $this->validate(
            ["reply.$id" => 'required|string|max:1500'],
            ["reply.$id.required" => 'Escreva a tratativa antes de registrar.'],
        );

        $updated = $this->reviews()
            ->whereKey($id)
            ->whereNull('replied_at')
            ->update([
                'manager_reply' => trim($this->reply[$id]),
                'replied_by' => auth()->id(),
                'replied_at' => now(),
            ]);

        if ($updated) {
            session()->flash('status', 'Tratativa registrada.');
        } else {
            session()->flash('error', 'Esta avaliação já recebeu tratativa.');
        }

        unset($this->reply[$id]);
    }

    public function render()
    {
        $company = app('current.company');
        $user = auth()->user();
        $lockedBranchId = $user->lockedBranchId($company);
        $branches = $lockedBranchId
            ? collect()
            : Branch::where('company_id', $company->id)->where('active', true)->orderBy('name')->get(['id', 'name']);

        $validBranchFilter = (! $lockedBranchId && $this->branchFilter > 0 && $branches->contains('id', $this->branchFilter))
            ? $this->branchFilter
            : 0;

        $period = $this->reviews()
            ->when($validBranchFilter, fn ($q) => $q->where('branch_id', $validBranchFilter))
            ->where('created_at', '>=', now()->subDays($this->days)->startOfDay());

        $counts = (clone $period)->groupBy('rating')->selectRaw('rating, count(*) as n')->pluck('n', 'rating');
        $total = (int) $counts->sum();
        $avg = $total ? (clone $period)->avg('rating') : null;
        // NPS estimado na escala de 5 estrelas: 5 promove, 1 a 3 detrai.
        $nps = $total ? (int) round(100 * (($counts[5] ?? 0) - $counts->only([1, 2, 3])->sum()) / $total) : null;

        $rankings = [
            'Produtos' => $this->ranking(OrderReviewItem::whereIn('order_review_id', (clone $period)->select('id')), 'product_id', Product::class),
            'Filiais' => $this->ranking(clone $period, 'branch_id', Branch::class),
            'Entregadores' => $this->ranking((clone $period)->whereNotNull('delivery_rating'), 'driver_id', DeliveryDriver::class, 'delivery_rating'),
        ];

        $reviews = (clone $period)
            ->when($this->pending, fn ($q) => $q->whereNull('replied_at'))
            ->when($this->ratingFilter === 'low', fn ($q) => $q->where('rating', '<=', 2))
            ->when($this->ratingFilter === 'high', fn ($q) => $q->where('rating', '>=', 4))
            ->with(['order', 'branch:id,name', 'repliedBy:id,name'])
            ->latest()
            ->paginate(15);

        return view('livewire.admin.reviews.index', [
            'counts' => $counts,
            'total' => $total,
            'avg' => $avg,
            'nps' => $nps,
            'rankings' => $rankings,
            'reviews' => $reviews,
            'branches' => $branches,
            'hasActiveFilters' => $this->pending || $this->days !== 30 || $this->ratingFilter !== '' || $validBranchFilter > 0,
            'canReply' => $user->hasPermission('orders.update', $company),
        ])->layout('layouts.app', ['title' => 'Avaliações']);
    }

    private function reviews(): Builder
    {
        abort_unless(app()->bound('current.company'), 403);

        $company = app('current.company');
        $user = auth()->user();

        abort_unless(CompanyFeature::enabled('reviews', $company->id) && $user->hasPermission('orders.view', $company), 403);

        return OrderReview::where('company_id', $company->id)
            ->when($user->lockedBranchId($company), fn ($q, $id) => $q->where('branch_id', $id));
    }

    /** @return Collection<int|string, string> top 10 por média, "Nome · 4,5" */
    private function ranking(Builder $query, string $column, string $model, string $rating = 'rating'): Collection
    {
        $scores = $query->whereNotNull($column)
            ->groupBy($column)
            ->selectRaw("$column, avg($rating) as score, count(*) as n")
            ->orderByDesc('score')
            ->limit(10)
            ->get()
            ->keyBy($column);

        $nameQuery = method_exists($model, 'withTrashed') ? $model::withTrashed() : $model::query();
        $names = $nameQuery->where('company_id', app('current.company')->id)->whereKey($scores->keys())->pluck('name', 'id');

        return $scores->map(fn ($row, $id) => ($names[$id] ?? 'Indisponível').' · '.number_format((float) $row->score, 1, ',', '.').' ('.$row->n.')');
    }
}
