<?php

namespace App\Livewire\Admin\Pdv;

use App\Livewire\Concerns\ReadsUrlDates;
use App\Models\Branch;
use App\Models\Order;
use App\Models\PdvCashSession;
use App\Services\Pdv\CashClosingReportService;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Report extends Component
{
    use ReadsUrlDates;
    use WithPagination;

    private const SESSIONS_PAGE_NAME = 'sessionsPage';

    private const SESSIONS_PER_PAGE = 25;

    #[Url]
    public string $dateStart = '';

    #[Url]
    public string $dateEnd = '';

    #[Url]
    public string $branchFilter = '';

    /** Caixa só vê a própria filial e não vê os totais financeiros (PDV, dinheiro, PIX, cartão, descontos). */
    #[Locked]
    public bool $isCaixa = false;

    #[Locked]
    public ?int $ownBranchId = null;

    /** Caixa aberto cujo andamento o administrador está vendo (modal). Nunca para o caixa. */
    #[Locked]
    public ?int $liveSessionId = null;

    public bool $showLiveSession = false;

    public function mount(): void
    {
        $company = app()->bound('current.company') ? app('current.company') : null;
        $user = auth()->user();

        abort_unless($company, 403);
        abort_unless($company->pdv_module_enabled, 403, 'Módulo PDV não está habilitado para esta empresa.');
        abort_unless($user?->hasPermission('pdv.operate', $company), 403);

        $this->isCaixa = $user->roleForCompany($company) === 'caixa';
        $this->ownBranchId = $user->lockedBranchId($company);

        abort_if(
            $this->ownBranchId !== null && ! app(ModuleAccess::class)->has($this->ownBranchId, 'pdv'),
            403,
            'O módulo PDV não está ativo nesta filial.',
        );

        $this->dateStart = $this->urlDate($this->dateStart, now()->startOfMonth());
        $this->dateEnd = $this->urlDate($this->dateEnd, now()->endOfMonth());
        $this->branchFilter = $this->ownBranchId !== null ? (string) $this->ownBranchId : $this->branchFilter;
    }

    public function updatedBranchFilter(): void
    {
        if ($this->ownBranchId !== null) {
            $this->branchFilter = (string) $this->ownBranchId;
        }
    }

    public function viewLiveSession(int $sessionId): void
    {
        abort_if($this->isCaixa, 403);

        $session = PdvCashSession::query()
            ->whereNull('closed_at')
            ->when($this->ownBranchId !== null, fn ($q) => $q->where('branch_id', $this->ownBranchId))
            ->find($sessionId);

        abort_unless($session, 403);

        $this->liveSessionId = $session->id;
        $this->showLiveSession = true;
        unset($this->liveSessionReport);
    }

    public function closeLiveSession(): void
    {
        $this->showLiveSession = false;
        $this->liveSessionId = null;
    }

    /**
     * O que um caixa ainda aberto já gerou (mesmos números do relatório de fechamento, até
     * agora). Só para quem não é caixa: o fechamento do caixa é cego. A sessão passa pelo
     * escopo global da empresa (BelongsToCompany).
     */
    #[Computed]
    public function liveSessionReport(): ?array
    {
        if ($this->isCaixa || ! $this->liveSessionId) {
            return null;
        }

        $session = PdvCashSession::with(['branch', 'user'])
            ->whereNull('closed_at')
            ->when($this->ownBranchId !== null, fn ($q) => $q->where('branch_id', $this->ownBranchId))
            ->find($this->liveSessionId);

        return $session ? app(CashClosingReportService::class)->build($session) : null;
    }

    /**
     * Consumo de funcionário no período/filial filtrados: o que cada um deve (em aberto) e o que
     * já foi acertado. Fora de faturamento e caixa; cancelado/estornado não conta.
     *
     * @return \Illuminate\Support\Collection<int, array{user_id: int, name: string, orders: int, pending: float, settled: float}>
     */
    #[Computed]
    public function staffConsumption(): \Illuminate\Support\Collection
    {
        if ($this->isCaixa) {
            return collect();
        }

        return $this->staffConsumptionQuery()
            ->with('staffUser:id,name')
            ->get(['id', 'staff_user_id', 'total', 'staff_settled_at'])
            ->groupBy('staff_user_id')
            ->map(fn ($orders, $userId) => [
                'user_id' => (int) $userId,
                'name' => $orders->first()->staffUser?->name ?? 'Funcionário removido',
                'orders' => $orders->count(),
                'pending' => round((float) $orders->whereNull('staff_settled_at')->sum('total'), 2),
                'settled' => round((float) $orders->whereNotNull('staff_settled_at')->sum('total'), 2),
            ])
            ->sortByDesc('pending')
            ->values();
    }

    private function staffConsumptionQuery()
    {
        return Order::query()
            ->whereNotNull('staff_user_id')
            ->where('order_type', 'pdv')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->when($this->dateStart, fn ($q) => $q->whereDate('created_at', '>=', $this->dateStart))
            ->when($this->dateEnd, fn ($q) => $q->whereDate('created_at', '<=', $this->dateEnd))
            ->when($this->effectiveBranchFilter(), fn ($q) => $q->where('branch_id', $this->effectiveBranchFilter()));
    }

    /** Débito acertado (descontado em folha ou pago pelo funcionário): só quem fecha caixa/financeiro. */
    public function settleStaffConsumption(int $userId): void
    {
        $company = app('current.company');
        abort_unless(! $this->isCaixa && auth()->user()->canManageClosing($company), 403);

        $this->staffConsumptionQuery()
            ->where('staff_user_id', $userId)
            ->whereNull('staff_settled_at')
            ->update(['staff_settled_at' => now()]);

        unset($this->staffConsumption);
    }

    private function effectiveBranchFilter(): string
    {
        return $this->ownBranchId !== null ? (string) $this->ownBranchId : $this->branchFilter;
    }

    /**
     * Cada tabela tem a própria página: sessões de caixa usam SESSIONS_PAGE_NAME, pedidos usam o
     * padrão 'page'. Filtro novo volta as duas pra página 1.
     */
    public function updatingDateStart(): void
    {
        $this->resetPages();
    }

    public function updatingDateEnd(): void
    {
        $this->resetPages();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPages();
    }

    private function resetPages(): void
    {
        $this->resetPage();
        $this->resetPage(self::SESSIONS_PAGE_NAME);
    }

    private function buildOrderQuery()
    {
        return Order::with(['customer', 'branch', 'attendant', 'staffUser:id,name'])
            ->where('order_type', 'pdv')
            ->when($this->dateStart, fn ($q) => $q->whereDate('created_at', '>=', $this->dateStart))
            ->when($this->dateEnd, fn ($q) => $q->whereDate('created_at', '<=', $this->dateEnd))
            ->when($this->effectiveBranchFilter(), fn ($q) => $q->where('branch_id', $this->effectiveBranchFilter()))
            ->when($this->isCaixa, fn ($q) => $q->whereHas('pdvCashSession', fn ($sq) => $sq->where('user_id', auth()->id())));
    }

    public function render()
    {
        $allOrders = (clone $this->buildOrderQuery())->excludingStaffConsumption()->get(['total', 'payment_method', 'status', 'discount', 'manual_discount']);

        $activeOrders = $allOrders->whereNotIn('status', ['cancelled', 'refunded']);
        $totalRevenue = $activeOrders->sum('total');
        $cancelledCount = $allOrders->whereIn('status', ['cancelled', 'refunded'])->count();
        $totalDiscounts = $activeOrders->sum(fn ($o) => ($o->discount ?? 0) + ($o->manual_discount ?? 0));

        // Agrega por payments.payment_gateway (não orders.payment_method) — pedidos com pagamento
        // dividido (payment_method='split') têm cada parte contada no bucket certo.
        // Consulta via DB::table não passa pelo global scope de Order, então o filtro
        // de company_id precisa ser explícito aqui pra não vazar dados de outra empresa.
        $paymentRows = DB::table('orders')
            ->join('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.company_id', app('current.company')->id)
            ->where('orders.order_type', 'pdv')
            ->whereNotIn('orders.status', ['cancelled', 'refunded'])
            ->where('payments.status', 'paid')
            ->when($this->dateStart, fn ($q) => $q->whereDate('orders.created_at', '>=', $this->dateStart))
            ->when($this->dateEnd, fn ($q) => $q->whereDate('orders.created_at', '<=', $this->dateEnd))
            ->when($this->effectiveBranchFilter(), fn ($q) => $q->where('orders.branch_id', $this->effectiveBranchFilter()))
            ->when($this->isCaixa, fn ($q) => $q->join('pdv_cash_sessions', 'pdv_cash_sessions.id', '=', 'orders.pdv_cash_session_id')
                ->where('pdv_cash_sessions.user_id', auth()->id()))
            ->selectRaw('payments.payment_gateway, payments.card_type, COALESCE(SUM(payments.amount), 0) as total')
            ->groupBy('payments.payment_gateway', 'payments.card_type')
            ->get();

        $gatewayMap = ['cash' => 'cash', 'card_machine' => 'credit_card', 'connecttef' => 'credit_card', 'pix_manual' => 'pix'];
        $paymentTotals = ['cash' => 0.0, 'pix' => 0.0, 'credit_card' => 0.0];

        foreach ($paymentRows as $row) {
            // Pix feito na maquininha conta como Pix, não como cartão.
            $key = $row->card_type === 'pix' ? 'pix' : ($gatewayMap[$row->payment_gateway] ?? null);
            if ($key) {
                $paymentTotals[$key] += (float) $row->total;
            }
        }

        $cashTotal = $paymentTotals['cash'];
        $pixTotal = $paymentTotals['pix'];
        $cardTotal = $paymentTotals['credit_card'];

        $orders = (clone $this->buildOrderQuery())->latest()->paginate(25);

        $sessionsQuery = PdvCashSession::with(['branch', 'user'])
            ->when($this->effectiveBranchFilter(), fn ($q) => $q->where('branch_id', $this->effectiveBranchFilter()))
            ->when($this->isCaixa, fn ($q) => $q->where('user_id', auth()->id()))
            // Caixa aberto aparece sempre, qualquer que seja o período: o filtro é pela data de
            // abertura e um turno aberto há semanas sumia da tabela (era justamente o que o
            // administrador precisava ver). Abertos primeiro.
            ->when($this->dateStart || $this->dateEnd, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('closed_at')
                ->orWhere(fn ($period) => $period
                    ->when($this->dateStart, fn ($p) => $p->whereDate('created_at', '>=', $this->dateStart))
                    ->when($this->dateEnd, fn ($p) => $p->whereDate('created_at', '<=', $this->dateEnd)))))
            ->orderByRaw('CASE WHEN closed_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('created_at', 'desc')
            // Desempate por id: sem ele, sessões com o mesmo created_at vêm em ordem arbitrária
            // entre páginas (LIMIT/OFFSET) e algumas somem ou repetem.
            ->orderByDesc('id');

        $sessions = $sessionsQuery->paginate(self::SESSIONS_PER_PAGE, ['*'], self::SESSIONS_PAGE_NAME);

        // Esperado parcial dos caixas ainda abertos (só administrador; o caixa fecha às cegas).
        // Calculado só para a página exibida: cada caixa aberto gera consultas de breakdown.
        $liveExpected = $this->isCaixa
            ? collect()
            : $sessions->getCollection()
                ->filter(fn (PdvCashSession $session) => $session->isOpen())
                ->mapWithKeys(fn (PdvCashSession $session) => [
                    $session->id => app(CashClosingReportService::class)->breakdown($session)['expected'],
                ]);

        $company = app('current.company');
        $branches = Branch::where('company_id', $company->id)
            ->whereIn('id', app(ModuleAccess::class)->branchesWith($company, 'pdv')->pluck('id'))
            ->when($this->ownBranchId !== null, fn ($q) => $q->where('id', $this->ownBranchId))
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('livewire.admin.pdv.report', compact(
            'orders', 'branches', 'sessions', 'liveExpected',
            'totalRevenue', 'cashTotal', 'pixTotal', 'cardTotal',
            'cancelledCount', 'totalDiscounts',
        ))->layout('layouts.app', ['title' => 'Relatório PDV']);
    }
}
