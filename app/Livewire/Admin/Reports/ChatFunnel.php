<?php

namespace App\Livewire\Admin\Reports;

use App\Livewire\Concerns\ReadsUrlDates;
use App\Models\Branch;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;

class ChatFunnel extends Component
{
    use ReadsUrlDates;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $branch = '';

    public function mount(): void
    {
        abort_unless(app()->bound('current.company'), 403);
        $user = auth()->user();
        $company = app('current.company');
        abort_unless($user->isSuperAdmin() || $user->hasPermission('orders.report', $company), 403);

        $this->from = $this->urlDate($this->from, today()->startOfMonth());
        $this->to = $this->urlDate($this->to, today());
    }

    public function render()
    {
        $user = auth()->user();
        abort_unless(app()->bound('current.company'), 403);
        $company = app('current.company');
        abort_unless($user->isSuperAdmin() || $user->hasPermission('orders.report', $company), 403);
        $locked = $user->lockedBranchId($company);
        $this->from = $this->urlDate($this->from, today()->startOfMonth());
        $this->to = $this->urlDate($this->to, today());
        if ($this->to < $this->from) {
            $this->to = $this->from;
        }
        $branches = Branch::where('company_id', $company->id)->when($locked, fn ($q) => $q->whereKey($locked))->get();
        $id = $locked ?: (int) $this->branch;
        $cutoff = now()->subMinutes(30);
        $days = DB::table('chat_funnel_sessions')->where('company_id', $company->id)
            ->when($id, fn ($q) => $q->where('branch_id', $id))
            ->whereBetween('visited_at', [$this->from.' 00:00:00', $this->to.' 23:59:59'])
            ->selectRaw('date(visited_at) as day, count(*) as visits, count(cart_added_at) as carts,
                count(checkout_started_at) as checkouts, count(order_created_at) as orders_count, count(paid_at) as paid,
                sum(case when last_cart_at < ? and order_created_at is null then last_cart_total else 0 end) as abandoned,
                sum(case when last_cart_at < ? and order_created_at is null and last_cart_total > 0 then 1 else 0 end) as abandoned_count', [$cutoff, $cutoff])
            ->groupByRaw('date(visited_at)')->orderByDesc('day')->get();
        $steps = ['visits' => 'Visitas', 'carts' => 'Carrinho', 'checkouts' => 'Checkout', 'orders_count' => 'Pedidos', 'paid' => 'Pagos'];

        return view('livewire.admin.reports.chat-funnel', compact('branches', 'locked', 'days', 'steps'))
            ->layout('layouts.app', ['title' => 'Funil do chat']);
    }
}
