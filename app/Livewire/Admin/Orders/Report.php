<?php

namespace App\Livewire\Admin\Orders;

use App\Livewire\Concerns\ReadsUrlDates;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Scopes\CompanyScope;
use App\Support\Orders\OrderFulfillment;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Report extends Component
{
    use ReadsUrlDates;
    use WithPagination;

    #[Url]
    public string $dateStart = '';

    #[Url]
    public string $dateEnd = '';

    #[Url]
    public string $statusFilter = '';

    #[Url]
    public string $branchFilter = '';

    #[Url]
    public string $paymentMethod = '';

    #[Url]
    public string $orderType = '';

    // Travados: com isSuperAdmin=true o relatório listava pedidos de todas as empresas.
    #[Locked]
    public bool $isSuperAdmin = false;

    #[Locked]
    public bool $canView = false;

    /** Filial fixa de papéis presos a uma filial (gerente só vê a própria). */
    #[Locked]
    public ?int $lockedBranchId = null;

    public function mount(): void
    {
        $user = auth()->user();
        $this->isSuperAdmin = $user->isSuperAdmin();

        if ($this->isSuperAdmin) {
            $this->canView = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            $this->canView = $user->hasPermission('orders.report', $company);
            $this->lockedBranchId = $user->lockedBranchId($company);
        }

        abort_unless($this->canView, 403);

        $this->dateStart = $this->urlDate($this->dateStart, now()->startOfMonth());
        $this->dateEnd = $this->urlDate($this->dateEnd, now()->endOfMonth());
    }

    public function updatingDateStart(): void
    {
        $this->resetPage();
    }

    public function updatingDateEnd(): void
    {
        $this->resetPage();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatingPaymentMethod(): void
    {
        $this->resetPage();
    }

    public function updatingOrderType(): void
    {
        $this->resetPage();
    }

    private function buildQuery()
    {
        $query = $this->isSuperAdmin
            ? Order::withoutGlobalScope(CompanyScope::class)->with(['customer', 'branch'])
            : Order::with(['customer', 'branch']);

        return $query
            ->when($this->dateStart, fn ($q) => $q->whereDate('created_at', '>=', $this->dateStart))
            ->when($this->dateEnd, fn ($q) => $q->whereDate('created_at', '<=', $this->dateEnd))
            ->when($this->statusFilter, fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->lockedBranchId, fn ($q) => $q->where('branch_id', $this->lockedBranchId))
            ->when($this->branchFilter, fn ($q) => $q->where('branch_id', $this->branchFilter))
            ->when($this->paymentMethod, fn ($q) => $q->ofPaymentMethod($this->paymentMethod))
            ->when($this->orderType, fn ($q) => $q->ofFulfillment($this->orderType));
    }

    public function exportCsv()
    {
        abort_unless($this->canView, 403);

        $orders = $this->buildQuery()->latest()->get();
        $filename = 'relatorio-pedidos-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($orders) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

            fputcsv($handle, [
                'Número', 'Cliente', 'Filial', 'Data',
                'Forma Pagamento', 'Tipo', 'Status', 'Total (R$)',
            ], ';');

            foreach ($orders as $order) {
                fputcsv($handle, [
                    $order->order_number,
                    $order->customer->name ?? '—',
                    $order->branch->name ?? '—',
                    $order->created_at->format('d/m/Y H:i'),
                    OrderFulfillment::methodName($order->payment_method),
                    OrderFulfillment::for($order)->label(),
                    $order->status_label,
                    number_format($order->total, 2, ',', '.'),
                ], ';');
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function render()
    {
        $baseQuery = $this->buildQuery();

        $allOrders = (clone $baseQuery)->excludingStaffConsumption()->without(['customer', 'branch', 'company'])->get(['id', 'total', 'payment_method', 'status', 'created_at', 'chat_accepted_at', 'preparing_started_at', 'ready_at', 'dispatched_at', 'delivered_at']);

        // Faturamento e ticket médio só de pedidos confirmados: pendentes/aguardando pagamento
        // nunca foram pagos e cancelados não entram no divisor.
        $totalCount = $allOrders->count();
        $confirmed = $allOrders->whereIn('status', Order::CONFIRMED_STATUSES);
        $durations = [];
        foreach (['Aceite' => ['created_at', 'chat_accepted_at'], 'Preparo' => ['preparing_started_at', 'ready_at'], 'Entrega' => ['dispatched_at', 'delivered_at']] as $label => [$start,$end]) {
            $measured = $confirmed->filter(fn ($o) => $o->$start && $o->$end && $o->$end >= $o->$start);
            $durations[$label] = $measured->avg(fn ($o) => $o->$start->diffInMinutes($o->$end));
            if ($label === 'Preparo') {
                $times = [];
                $measured->load('items.product.category');
                foreach ($measured as $order) {
                    $minutes = $order->preparing_started_at->diffInMinutes($order->ready_at);
                    foreach ($order->items as $item) {
                        $station = $item->product?->category?->station ?: 'Geral';
                        $times['Estação · '.$station][$order->id] = $minutes;
                        $times['Produto · '.$item->product_name][$order->id] = $minutes;
                    }
                }
                foreach ($times as $key => $values) {
                    $durations[$key] = array_sum($values) / count($values);
                }
            }
        }
        $totalRevenue = $confirmed->sum('total');
        $averageTicket = $confirmed->count() > 0 ? $totalRevenue / $confirmed->count() : 0;
        // Agrupa pelo nome exibido: 'card' (chat) e 'credit_card' (PDV) são a mesma forma.
        $topPaymentLabel = $allOrders->countBy(fn (Order $order) => OrderFulfillment::methodName($order->payment_method))
            ->sortDesc()
            ->keys()
            ->first() ?? '—';

        // Consumo de funcionário: fora de receita e ticket médio, mostrado em card próprio.
        $staffOrders = (clone $baseQuery)->whereNotNull('staff_user_id')->whereNotIn('status', ['cancelled', 'refunded'])->get(['total']);
        $staffCount = $staffOrders->count();
        $staffTotal = round((float) $staffOrders->sum('total'), 2);

        $orders = (clone $baseQuery)->latest()->paginate(25);

        $branches = $this->isSuperAdmin
            ? Branch::withoutGlobalScope(CompanyScope::class)->orderBy('name')->get(['id', 'name'])
            : Branch::when($this->lockedBranchId, fn ($q) => $q->whereKey($this->lockedBranchId))->orderBy('name')->get(['id', 'name']);

        return view('livewire.admin.orders.report', compact(
            'durations', 'orders', 'branches',
            'totalCount', 'totalRevenue', 'averageTicket', 'topPaymentLabel', 'staffCount', 'staffTotal'
        ))->layout('layouts.app', ['title' => 'Relatório de pedidos']);
    }
}
