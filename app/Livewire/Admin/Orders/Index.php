<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\OrderChannel;
use App\Events\OrderStatusUpdated;
use App\Exceptions\IfoodApiException;
use App\Livewire\Admin\Concerns\HasPrinterPanel;
use App\Livewire\Admin\Orders\Concerns\HandlesFood99Orders;
use App\Livewire\Admin\Orders\Concerns\HandlesKeetaOrders;
use App\Models\Company;
use App\Models\IfoodDispute;
use App\Models\IfoodIntegration;
use App\Models\IfoodOrderEvent;
use App\Models\Order;
use App\Models\Scopes\CompanyScope;
use App\Services\Ifood\IfoodOrderActionService;
use App\Services\Order\OrderAcceptance;
use App\Services\Order\OrderService;
use App\Services\Payment\PaymentOrchestrator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

class Index extends Component
{
    use HandlesFood99Orders, HandlesKeetaOrders, HasPrinterPanel, WithPagination;

    #[Url(as: 'status', except: '')]
    public string $statusFilter = '';

    #[Url(as: 'busca', except: '')]
    public string $search = '';

    #[Url(as: 'empresa', except: '')]
    public string $companyFilter = '';

    /**
     * Filtro de canal: '' (todos), 'chat' (só o chat do VEDDI, sem marketplace), 'pdv' (order_type pdv),
     * 'delivery' (todo pedido com entrega, de qualquer canal) ou o valor de um marketplace (iFood, 99Food, Keeta).
     */
    #[Url(as: 'canal', except: '')]
    public string $channelFilter = '';

    // Permissão e escopo calculados no mount: Locked, senão o navegador poderia mandar
    // isSuperAdmin=true (pedidos de todas as empresas) ou userBranchId=null (todas as filiais).
    #[Locked]
    public bool $isSuperAdmin = false;

    #[Locked]
    public bool $canView = false;

    #[Locked]
    public bool $canUpdate = false;

    #[Locked]
    public bool $canManageClosing = false;

    #[Locked]
    public int $companyId = 0;

    /** Estação do usuário logado ('cozinha'|'bar'|'entrega') quando o papel é restrito a uma estação, senão null. */
    #[Locked]
    public ?string $userStation = null;

    /** Filial do usuário logado quando o papel é restrito a uma (cozinha/bar/entrega/garçom/caixa), senão null. */
    #[Locked]
    public ?int $userBranchId = null;

    #[Url]
    public string $viewMode = 'list';

    /** Pedido com o modal "Confirmar pagamento" (recebido na entrega) aberto, ou null. */
    public ?int $confirmingPaymentOrderId = null;

    /** Pedido iFood com o modal de recusa/cancelamento aberto, ou null. */
    public ?int $ifoodCancelOrderId = null;

    public string $ifoodCancelReason = '';

    /** Pedido do modal já aceito: a ação vira solicitação de cancelamento (muda o texto do modal). */
    public bool $ifoodCancelAccepted = false;

    public bool $ifoodCancelAsksProduction = false;

    public bool $ifoodCancelProductionKept = true;

    public array $ifoodCancellationReasons = [];

    /** Pedido com o modal de cancelamento (motivo obrigatório) aberto, ou null. */
    public ?int $cancelOrderId = null;

    public string $cancelReason = '';

    #[Locked]
    public bool $cancelAsksProduction = false;

    public bool $cancelProductionKept = true;

    /** Modal de cancelamento aberto pelo "Recusar": muda o texto, a ação é a mesma. */
    public bool $rejectingOrder = false;

    const KANBAN_STATUSES = ['scheduled', 'pending', 'awaiting_payment', 'paid', 'preparing', 'ready', 'out_for_delivery', 'delivered', 'cancelled'];

    /** Coluna do kanban que junta os pedidos aguardando aceite de todo canal; não é um status. */
    const AWAITING_COLUMN = 'awaiting_acceptance';

    const KANBAN_PER_PAGE = 15;

    const URGENCY_WARNING_MINUTES = 10;

    const URGENCY_CRITICAL_MINUTES = 20;

    /** Abas da fila da cozinha/bar: '' (agora), entregas, balcão e mesas, agendados e prontos. */
    const STATION_TABS = ['', 'delivery', 'counter', 'scheduled', 'ready'];

    /** Pedido mais antigo que isso sai da fila da cozinha/bar (continua achável pela busca). */
    const STATION_LOOKBACK_HOURS = 12;

    /** Agendado entra na fila de "agora" este tanto antes do horário combinado. */
    const STATION_SCHEDULE_LEAD_MINUTES = 30;

    public array $kanbanPages = [
        'scheduled' => 1,
        'pending' => 1,
        'awaiting_payment' => 1,
        'paid' => 1,
        'preparing' => 1,
        'ready' => 1,
        'out_for_delivery' => 1,
        'delivered' => 1,
        'cancelled' => 1,
    ];

    #[Locked]
    public bool $kds = false;

    public function mount(?string $station = null): void
    {
        $user = auth()->user();
        $this->isSuperAdmin = $user->isSuperAdmin();

        if ($this->isSuperAdmin) {
            $this->canView = $this->canUpdate = true;
            $this->canManageClosing = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            $this->companyId = $company->id;
            $this->canView = $user->hasPermission('orders.view', $company);
            // Sem orders.view a tela some do menu; sem isto a lista ainda abria pela URL.
            abort_unless($this->canView, 403);
            $this->canUpdate = $user->hasPermission('orders.update', $company);
            $this->canManageClosing = $user->canManageClosing($company);

            $roleSlug = $user->roleForCompany($company);
            $this->userStation = in_array($roleSlug, ['cozinha', 'bar', 'entrega']) ? $roleSlug : null;

            if ($user->isBranchScoped($company)) {
                $this->userBranchId = $user->branchIdForCompany($company);
            }
        }

        if (request()->routeIs('admin.orders.kds')) {
            abort_unless(\App\Support\CompanyFeature::enabled('kds', $this->companyId), 403);
            $station ??= $this->userStation ?? 'cozinha';
            abort_unless($this->canUpdate && in_array($station, ['cozinha', 'bar'], true)
                && (! $this->userStation || $station === $this->userStation), 403);
            $this->kds = true;
            $this->userStation = $station;
        }

        if (! request()->has('viewMode')) {
            $this->viewMode = \Illuminate\Support\Facades\Cache::get('orders:view:'.$this->companyId.':'.$user->id, 'list');
        }

        // Cozinha, bar e entrega usam fila de cards mobile própria (sem kanban) — força a lista.
        if (in_array($this->userStation, ['cozinha', 'bar', 'entrega'])) {
            $this->viewMode = 'list';
        }
    }

    /** Escuta eventos de pedido da empresa (novo pedido/status alterado) pra manter a listagem/fila em tempo real. */
    public function getListeners(): array
    {
        if (! $this->companyId) {
            return [];
        }

        $listeners = [
            'order-accepted' => '$refresh',
            "echo-private:orders.{$this->companyId},NewOrderPlaced" => '$refresh',
            "echo-private:orders.{$this->companyId},OrderStatusUpdated" => '$refresh',
            "echo-private:orders.{$this->companyId},OrderItemsUpdated" => '$refresh',
            "echo-private:orders.{$this->companyId},IfoodOrderUpdated" => '$refresh',
            "echo-private:orders.{$this->companyId},IfoodOrderNotImported" => '$refresh',
            "echo-private:orders.{$this->companyId},Food99OrderUpdated" => '$refresh',
            "echo-private:orders.{$this->companyId},Food99OrderNotImported" => '$refresh',
            "echo-private:orders.{$this->companyId},KeetaOrderUpdated" => '$refresh',
            "echo-private:orders.{$this->companyId},KeetaOrderNotImported" => '$refresh',
        ];

        return $listeners;
    }

    /**
     * "Minha fila" da cozinha/bar é a tela que essas funções usam no dia a dia (sem PDV): ela
     * pega as vias da própria estação na fila de impressão da filial (print-agent.js). Uma via
     * sai uma vez só, mesmo com o PDV e a fila abertos ao mesmo tempo.
     *
     * @return array{company: int, branches: array<int, int>, stations: array<int, string>}|null
     */
    #[\Livewire\Attributes\Computed]
    public function printAgentConfig(): ?array
    {
        if (! $this->companyId || ! in_array($this->userStation, ['cozinha', 'bar'], true)) {
            return null;
        }

        $branches = $this->userBranchId !== null
            ? [$this->userBranchId]
            : \App\Models\Branch::withoutGlobalScopes()->where('company_id', $this->companyId)->where('active', true)->pluck('id')->all();

        return ['company' => (int) $this->companyId, 'branches' => array_map('intval', $branches), 'stations' => [$this->userStation]];
    }

    // O gestor pode configurar o computador sem tornar a lista geral de pedidos um agente.
    protected function printerPanelConfig(): ?array
    {
        if ($this->userStation || ! $this->companyId || ! app()->bound('current.company')) {
            return $this->printAgentConfig;
        }

        $company = app('current.company');
        $user = auth()->user();
        if (! $user->hasPermission('branches.update', $company)) {
            return null;
        }

        $branches = $company->branches()->where('active', true);
        if ($branchId = $user->lockedBranchId($company)) {
            $branches->whereKey($branchId);
        }

        return [
            'company' => (int) $this->companyId,
            'branches' => $branches->pluck('id')->all(),
            'stations' => \App\Models\BranchPrinter::STATIONS,
        ];
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
        $this->resetKanbanPages();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingCompanyFilter(): void
    {
        $this->resetPage();
        $this->resetKanbanPages();
    }

    public function updatingChannelFilter(): void
    {
        $this->resetPage();
        $this->resetKanbanPages();
    }

    private function applyChannelFilter(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        // Pedido de marketplace também é delivery/pickup: o chat do VEDDI exclui o canal deles.
        return $query
            ->when($this->channelFilter === 'pdv', fn ($q) => $q->where('order_type', 'pdv'))
            ->when($this->channelFilter === 'chat', fn ($q) => $q
                ->whereIn('order_type', ['delivery', 'pickup'])
                ->where(fn ($c) => $c->whereNull('channel')->orWhereNotIn('channel', OrderChannel::separateValues())))
            ->when($this->channelFilter === 'totem', fn ($q) => $q->where('channel', OrderChannel::Totem->value))
            ->when($this->channelFilter === 'whatsapp', fn ($q) => $q->where('channel', OrderChannel::WhatsApp->value))
            ->when($this->channelFilter === 'delivery', fn ($q) => $q->deliveryOnly())
            ->when(OrderChannel::isMarketplaceValue($this->channelFilter), fn ($q) => $q->where('channel', $this->channelFilter));
    }

    public function setViewMode(string $mode): void
    {
        if (! in_array($mode, ['list', 'kanban'])) {
            return;
        }

        \Illuminate\Support\Facades\Cache::forever('orders:view:'.$this->companyId.':'.auth()->id(), $mode);
        $this->viewMode = $mode;
        $this->resetPage();

        if ($mode === 'kanban') {
            $this->resetKanbanPages();
        }
    }

    public function loadMoreKanban(string $status): void
    {
        if (! array_key_exists($status, $this->kanbanPages)) {
            return;
        }

        $this->kanbanPages[$status]++;
    }

    /** Formata minutos decorridos pra exibição na fila de cozinha/bar (ex: "45 min", "1h20"). */
    public function formatElapsed(int $minutes): string
    {
        if ($minutes < 1) {
            return 'agora';
        }

        if ($minutes < 60) {
            return "{$minutes} min";
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest > 0 ? sprintf('%dh%02d', $hours, $rest) : "{$hours}h";
    }

    private function resetKanbanPages(): void
    {
        $this->kanbanPages = array_fill_keys(array_keys($this->kanbanPages), 1);
    }

    public function updateOrderStatus(int $orderId, string $newStatus): void
    {
        abort_unless($this->canUpdate, 403);

        if (! in_array($newStatus, self::KANBAN_STATUSES)) {
            return;
        }

        $allowedForStation = Order::stationStatuses($this->userStation);

        if ($allowedForStation !== null && ! in_array($newStatus, $allowedForStation)) {
            return;
        }

        $order = $this->findActionableOrder($orderId);

        // Pedido cancelado/estornado não volta para a fila arrastando o card.
        if ($order->isClosed()) {
            return;
        }

        // Estação só avança: "Preparando" num pedido entregue reabria a fila e avisava o cliente de novo.
        if ($this->userStation && $order->isStepBackTo($newStatus)) {
            return;
        }

        if ($newStatus === 'out_for_delivery' && ! $order->isDeliveryOrder()) {
            return;
        }

        $previousStatus = $order->status;

        // Pedido iFood: toda etapa passa pela API do iFood antes de mudar aqui.
        // Cancelamento exige motivo fechado (modal); conclusão é sempre do iFood.
        if ($order->channel === OrderChannel::Ifood->value) {
            $this->updateIfoodOrderStatus($order, $newStatus);

            return;
        }

        if ($order->channel === OrderChannel::Food99->value) {
            $this->updateFood99OrderStatus($order, $newStatus);

            return;
        }

        if ($order->channel === OrderChannel::Keeta->value) {
            $this->updateKeetaOrderStatus($order, $newStatus);

            return;
        }

        // Cancelamento exige motivo obrigatório — abre modal em vez de aplicar direto.
        if ($newStatus === 'cancelled') {
            if ($previousStatus !== 'cancelled') {
                $this->openCancelModal($order->id);
            }

            return;
        }

        if ($order->heldByTerminalAmount()) {
            $this->addError('orderAcceptance', 'Pedido segurado: a maquininha aprovou valor diferente. Resolva em Conciliar maquininha.');

            return;
        }

        if ($order->hasPartialSplitPayment()) {
            $this->addError('orderAcceptance', 'Venda dividida pela metade: conclua o recebimento no PDV ou em Conciliar maquininha.');

            return;
        }

        // Totem a receber no caixa: só o recebimento (PDV › Comandas ou página do pedido) libera cozinha e senha.
        if ($order->awaitingKioskCounterPayment()) {
            $this->addError('orderAcceptance', 'Pedido do totem é recebido no PDV (Comandas) ou na página do pedido, com a forma de pagamento e o caixa aberto.');

            return;
        }

        // Levar pra "preparando" é aceitar, como já é no iFood e na 99Food.
        if ($newStatus === 'preparing' && $order->awaitingChatAcceptance()) {
            $this->acceptOrder($order->id);

            return;
        }

        if ($order->requiresChatAcceptance()) {
            $this->addError('orderAcceptance', 'Aceite o pedido antes de alterar o status. Pedidos online precisam estar pagos.');

            return;
        }

        // "Pago" num pedido PDV ainda sem Payment (a receber) arrastado no kanban, sem passar
        // pelo modal "Confirmar pagamento", cai aqui — sem isso o pedido vira "paid" sem Payment,
        // e o fechamento de caixa conta a venda no TOTAL VENDAS mas não em nenhuma forma de
        // pagamento (ver CashClosingReportService). Não depende do status anterior: agendado
        // costuma passar por "Entregue"/"Preparando" antes de alguém marcar "Pago".
        $confirmsPayment = $newStatus === 'paid' && $order->needsPdvPaymentConfirmation();

        // Soltar o card na mesma coluna não é mudança: sem histórico repetido nem aviso ao cliente.
        if ($newStatus === $previousStatus && ! $confirmsPayment) {
            return;
        }

        if ($confirmsPayment) {
            app(PaymentOrchestrator::class)->confirmDeliveryPayment($order);
        }

        $order->update(['status' => $newStatus]);

        $order->refresh();

        OrderStatusUpdated::dispatch($order);

        app(OrderService::class)->recordStatusHistory($order, auth()->id(), $previousStatus, $newStatus);

        Log::channel('orders')->info('Status do pedido alterado pelo admin via kanban', [
            'order_id' => $order->id,
            'admin_id' => auth()->id(),
            'status_anterior' => $previousStatus,
            'status_novo' => $newStatus,
        ]);
    }

    public function acceptOrder(int $orderId): void
    {
        abort_unless($this->canUpdate && $this->userStation !== 'entrega', 403);
        app(OrderAcceptance::class)->accept($this->findActionableOrder($orderId), auth()->user());
        $this->resetErrorBag('orderAcceptance');
        $this->dispatch('order-accepted');
    }

    /** Recusar abre o modal do canal: cada um tem os próprios motivos e estorno. */
    public function rejectOrder(int $orderId): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $order = $this->findActionableOrder($orderId);

        match ($order->channel) {
            OrderChannel::Ifood->value => $this->openIfoodCancelModal($order->id),
            OrderChannel::Food99->value => $this->openFood99CancelModal($order->id),
            OrderChannel::Keeta->value => $this->openKeetaCancelModal($order->id),
            default => $this->openCancelModal($order->id),
        };

        $this->rejectingOrder = true;
    }

    public function openCancelModal(int $orderId): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $order = $this->findActionableOrder($orderId);
        $this->cancelOrderId = $orderId;
        $this->rejectingOrder = false;
        $this->cancelReason = '';
        $this->cancelAsksProduction = \App\Support\Stock\OrderSupplyCancelPolicy::requiresProductionPrompt($order);
        $this->cancelProductionKept = true;
        $this->resetErrorBag('cancelReason');
    }

    public function closeCancelModal(): void
    {
        $this->cancelOrderId = null;
        $this->cancelReason = '';
        $this->cancelAsksProduction = false;
        $this->cancelProductionKept = true;
    }

    /**
     * Confirma o cancelamento do pedido. O motivo é obrigatório e o usuário logado
     * fica registrado como operador do cancelamento — ver `OrderService::cancelOrderAsAdmin()`.
     */
    public function confirmCancel(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $this->validate([
            'cancelReason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        if (! $this->cancelOrderId) {
            return;
        }

        $order = $this->findActionableOrder($this->cancelOrderId);

        $reason = $this->cancelReason;
        $supplyDecision = $this->cancelAsksProduction ? $this->cancelProductionKept : null;
        $this->closeCancelModal();

        try {
            $cancelled = app(OrderService::class)->cancelOrderAsAdmin($order, auth()->id(), $reason, $supplyDecision);
        } catch (\RuntimeException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

        if (! $cancelled) {
            session()->flash('status', "Estorno de {$order->order_number} enviado à maquininha. O pedido só é cancelado quando ela confirmar.");

            return;
        }

        $order->refresh();

        OrderStatusUpdated::dispatch($order);

        Log::channel('orders')->info('Pedido cancelado pelo admin via kanban', [
            'order_id' => $order->id,
            'admin_id' => auth()->id(),
        ]);
    }

    /**
     * Confirma pagamento coletado na entrega (PDV "receber na entrega" ou chat "pagar na entrega").
     * Restrito a esses pedidos pra não abranger pedidos online aguardando webhook Vindi/Asaas (mesmo
     * status 'awaiting_payment' é usado nesse fluxo, mas ali quem confirma é o gateway, não o admin).
     */
    public function openConfirmPaymentModal(int $orderId): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $this->confirmingPaymentOrderId = $orderId;
    }

    public function closeConfirmPaymentModal(): void
    {
        $this->confirmingPaymentOrderId = null;
    }

    public function confirmPayment(int $orderId): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $this->confirmingPaymentOrderId = null;

        $order = $this->findActionableOrder($orderId);

        if (! $order->needsPdvPaymentConfirmation()) {
            return;
        }

        // Totem exige forma de recebimento, caixa aberto e liberação da cozinha: isso vive no PDV e em Orders\Show.
        if ($order->awaitingKioskCounterPayment()) {
            $this->addError('orderAcceptance', 'Pedido do totem é recebido no PDV (Comandas) ou na página do pedido, com a forma de pagamento e o caixa aberto.');

            return;
        }

        app(PaymentOrchestrator::class)->confirmDeliveryPayment($order);

        $order->refresh();

        OrderStatusUpdated::dispatch($order);

        Log::channel('orders')->info('Pagamento na entrega confirmado pelo admin via kanban', [
            'order_id' => $order->id,
            'admin_id' => auth()->id(),
        ]);
    }

    private function updateIfoodOrderStatus(Order $order, string $newStatus): void
    {
        if ($newStatus === 'cancelled') {
            $this->openIfoodCancelModal($order->id);

            return;
        }

        $service = app(IfoodOrderActionService::class);
        $action = match ($newStatus) {
            'preparing' => $order->ifoodDetails()->awaitingConfirmation()
                ? fn () => $service->accept($order, auth()->id())
                : fn () => $service->startPreparation($order, auth()->id()),
            'ready' => fn () => $service->markReady($order, auth()->id()),
            'out_for_delivery' => fn () => $service->dispatch($order, auth()->id()),
            default => null,
        };

        if ($action === null) {
            session()->flash('error', 'No iFood essa etapa não é feita pela loja: a conclusão e o pagamento são registrados pelo próprio iFood.');

            return;
        }

        try {
            $action();
        } catch (Throwable $e) {
            session()->flash('error', IfoodApiException::messageFor($e));
        }
    }

    public function openIfoodCancelModal(int $orderId): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $order = $this->findActionableOrder($orderId);
        try {
            $this->ifoodCancellationReasons = app(IfoodOrderActionService::class)->getCancellationReasons($order);
        } catch (Throwable $e) {
            session()->flash('error', IfoodApiException::messageFor($e));

            return;
        }
        $this->ifoodCancelOrderId = $orderId;
        $this->ifoodCancelAccepted = ! $order->ifoodDetails()?->awaitingConfirmation();
        $this->ifoodCancelAsksProduction = \App\Support\Stock\OrderSupplyCancelPolicy::requiresProductionPrompt($order);
        $this->ifoodCancelProductionKept = true;
        $this->ifoodCancelReason = '';
    }

    public function closeIfoodCancelModal(): void
    {
        $this->ifoodCancelOrderId = null;
        $this->ifoodCancelAccepted = false;
        $this->ifoodCancelAsksProduction = false;
        $this->ifoodCancelProductionKept = true;
        $this->ifoodCancelReason = '';
    }

    /**
     * Recusa (pedido ainda não aceito) ou solicita cancelamento (pedido já
     * aceito, aguarda confirmação assíncrona do iFood — status local não muda
     * aqui, ver IfoodOrderActionService::requestCancellation) do pedido iFood.
     */
    public function confirmIfoodCancel(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        if (! $this->ifoodCancelOrderId || $this->ifoodCancelReason === '') {
            return;
        }

        $order = $this->findActionableOrder($this->ifoodCancelOrderId);

        $orderId = $order->id;
        $reason = $this->ifoodCancelReason;
        $wasAccepted = ! $order->ifoodDetails()?->awaitingConfirmation();
        $asksProduction = $this->ifoodCancelAsksProduction;
        $productionKept = $this->ifoodCancelProductionKept;

        $this->closeIfoodCancelModal();

        try {
            $service = app(IfoodOrderActionService::class);

            if ($wasAccepted) {
                if ($asksProduction) {
                    $order->update(['supply_kept_on_cancel' => $productionKept]);
                }
                $service->requestCancellation($order, $reason, auth()->id());
                session()->flash('status', 'Cancelamento solicitado ao iFood — aguardando confirmação.');
            } else {
                $service->reject($order, $reason, auth()->id());
                session()->flash('status', 'Recusa enviada ao iFood — aguardando confirmação.');
            }
        } catch (Throwable $e) {
            session()->flash('error', IfoodApiException::messageFor($e));

            return;
        }

        Log::channel('ifood')->info('iFood: recusa/cancelamento acionado pelo admin via kanban', [
            'order_id' => $orderId,
            'admin_id' => auth()->id(),
            'reason' => $reason,
            'ja_aceito' => $wasAccepted,
        ]);
    }

    /** Fechamento do dia: contagem e faturamento (exclui cancelado/reembolsado) por canal — delivery, PDV e geral. */
    private function todayClosing(): array
    {
        $base = $this->isSuperAdmin
            ? Order::withoutGlobalScope(CompanyScope::class)
            : Order::query();

        $base = $base
            ->whereDate('created_at', today())
            ->when($this->userBranchId, fn ($q) => $q->where('branch_id', $this->userBranchId))
            ->when($this->isSuperAdmin && $this->companyFilter, fn ($q) => $q->where('company_id', $this->companyFilter));

        $summarize = function (\Illuminate\Database\Eloquent\Builder $query): array {
            // Só pedidos confirmados: pendente/aguardando pagamento nunca foi pago.
            $staff = (clone $query)->whereNotNull('staff_user_id')->whereIn('status', Order::CONFIRMED_STATUSES)->get(['total']);
            $orders = $query->excludingStaffConsumption()->whereIn('status', Order::CONFIRMED_STATUSES)->get(['total']);

            return [
                'count' => $orders->count(),
                'total' => $orders->sum('total'),
                'staff_count' => $staff->count(),
                'staff_total' => $staff->sum('total'),
            ];
        };

        return [
            'delivery' => $summarize((clone $base)->where('order_type', 'delivery')),
            'pdv' => $summarize((clone $base)->where('order_type', 'pdv')),
            'geral' => $summarize(clone $base),
        ];
    }

    public function render()
    {
        if ($this->kds) {
            $orders = $this->stationTodo(Order::query()->where('company_id', $this->companyId)
                ->with(['items.product.category', 'branch'])->forStation($this->userStation)
                ->when($this->userBranchId, fn ($q) => $q->where('branch_id', $this->userBranchId)))
                // Vendas de balcão do PDV já nascem pagas e não vão para a fila da TV.
                ->where(fn ($q) => $q
                    ->where('order_type', '!=', 'pdv')
                    ->orWhere('status', '!=', 'paid')
                    ->orWhereRaw('COALESCE(is_open_tab, 0) <> 0')
                    ->orWhereNotNull('delivery_address_id')
                    ->orWhereRaw("COALESCE(delivery_type, '') = 'retirar'")
                    ->orWhereRaw("COALESCE(table_label, '') <> ''"))
                ->orderByRaw('COALESCE(scheduled_at, created_at)')
                ->limit(40)
                ->get()
                ->sortBy(fn (Order $order) => $order->awaitingAcceptance() ? 0 : 1)
                ->values();

            return view('livewire.admin.orders.kds', compact('orders'))->layout('layouts.operations', ['title' => 'Produção']);
        }
        $closing = $this->canManageClosing ? $this->todayClosing() : [];

        $companies = $this->isSuperAdmin
            ? Cache::remember('companies:active', now()->addHours(24), fn () => Company::withoutGlobalScope(CompanyScope::class)
                ->where('active', true)
                ->orderBy('name')
                ->get()
            )
            : collect();

        // Cozinha, bar e entrega usam a fila de cards mobile (view "list"), nunca o kanban —
        // mesmo que viewMode tenha ficado com um valor antigo persistido na URL.
        if ($this->viewMode === 'kanban' && ! in_array($this->userStation, ['cozinha', 'bar', 'entrega'])) {
            $baseQuery = $this->isSuperAdmin
                ? Order::withoutGlobalScope(CompanyScope::class)->with(['customer', 'branch', 'company', 'deliveryAddressRecord'])
                : Order::with(['customer', 'branch', 'deliveryAddressRecord']);

            $baseQuery = $baseQuery
                ->when($this->userStation === 'entrega', fn ($q) => $q->deliveryOnly())
                ->when(in_array($this->userStation, ['cozinha', 'bar']), fn ($q) => $q->forStation($this->userStation))
                ->when($this->userBranchId, fn ($q) => $q->where('branch_id', $this->userBranchId))
                ->tap(fn ($q) => $this->applySearch($q))
                ->when($this->isSuperAdmin && $this->companyFilter, fn ($q) => $q->where('company_id', $this->companyFilter));

            $baseQuery = $this->applyChannelFilter($baseQuery);

            $baseQuery->with('items')->where(fn ($q) => $q->where('status', '!=', 'delivered')
                ->orWhere('delivered_at', '>=', now()->subHours(2))
                ->orWhere(fn ($q) => $q->whereNull('delivered_at')->where('updated_at', '>=', now()->subHours(2))));
            $perPage = self::KANBAN_PER_PAGE;

            // Pedidos aguardando aceite saem da coluna do status: no chat seriam "Pago", entre as vendas do PDV.
            $awaiting = (clone $baseQuery)->with('company')->withExists('payments')->whereAwaitingAcceptance()->oldest()->get();
            $baseQuery->whereKeyNot($awaiting->modelKeys());

            $totals = (clone $baseQuery)
                ->whereIn('status', self::KANBAN_STATUSES)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');

            $kanbanColumns = collect([self::AWAITING_COLUMN => ['orders' => $awaiting, 'hasMore' => false, 'total' => $awaiting->count()]])
                ->merge(collect($this->kanbanStatuses($totals))->mapWithKeys(function ($status) use ($baseQuery, $perPage, $totals) {
                    $limit = $this->kanbanPages[$status] * $perPage;
                    // payments_exists alimenta o botão "Confirmar pagamento" do card sem uma query por pedido.
                    $fetched = (clone $baseQuery)->withExists('payments')->where('status', $status)->latest()->limit($limit + 1)->get();
                    if (in_array($status, ['preparing', 'ready'], true)) {
                        $fetched->filter(fn (Order $order) => ! $order->estimated_ready_at)->loadMissing('items.product');
                    }
                    $hasMore = $fetched->count() > $limit;

                    return [
                        $status => [
                            'orders' => $fetched->take($limit),
                            'hasMore' => $hasMore,
                            'total' => $totals->get($status, 0),
                        ],
                    ];
                }));

            $ifoodNotImported = $this->ifoodNotImported();

            return view('livewire.admin.orders.index', compact('kanbanColumns', 'companies', 'closing', 'ifoodNotImported'))
                ->layout('layouts.app', ['title' => 'Pedidos']);
        }

        if (in_array($this->userStation, ['cozinha', 'bar'], true)) {
            return $this->renderStationQueue($companies, $closing);
        }

        $with = ['customer', 'branch', 'deliveryAddressRecord'];

        $query = $this->isSuperAdmin
            ? Order::withoutGlobalScope(CompanyScope::class)->with([...$with, 'company'])
            : Order::with($with);

        $orders = $query
            ->when($this->userStation === 'entrega', fn ($q) => $q->deliveryOnly())
            ->when($this->userBranchId, fn ($q) => $q->where('branch_id', $this->userBranchId))
            ->when($this->statusFilter === 'new', fn ($q) => $q->whereIn('status', ['pending', 'awaiting_payment', 'paid']))
            ->when($this->statusFilter === self::AWAITING_COLUMN, fn ($q) => $q->whereAwaitingAcceptance())
            ->when($this->statusFilter && ! in_array($this->statusFilter, ['new', self::AWAITING_COLUMN], true), fn ($q) => $q->where('status', $this->statusFilter))
            // Agrupado: o orWhereHas solto ignorava filial, estação, status e canal.
            ->tap(fn ($q) => $this->applySearch($q))
            ->when($this->isSuperAdmin && $this->companyFilter, fn ($q) => $q->where('company_id', $this->companyFilter));

        $orders = $this->applyChannelFilter($orders)
            ->latest()
            ->paginate(20);

        $ifoodNotImported = $this->ifoodNotImported();

        return view('livewire.admin.orders.index', compact('orders', 'companies', 'closing', 'ifoodNotImported'))
            ->layout('layouts.app', ['title' => 'Pedidos']);
    }

    /**
     * Fila da cozinha/bar. Entrega e retirada ficam numa lista própria, sempre no topo e na ordem
     * de chegada (ou do horário agendado); balcão e mesa vêm embaixo. Só entra o que está para
     * fazer nas últimas horas: venda de balcão do PDV nasce e morre "paga" e enterrava o delivery.
     * Com busca, procura em tudo da estação, sem aba nem janela.
     */
    private function renderStationQueue($companies, array $closing)
    {
        $base = fn () => Order::with(['customer', 'branch', 'deliveryAddressRecord', 'items.product.category'])
            ->withExists('payments')
            ->forStation($this->userStation)
            ->when($this->userBranchId, fn ($q) => $q->where('branch_id', $this->userBranchId));

        $tab = in_array($this->statusFilter, self::STATION_TABS, true) ? $this->statusFilter : '';
        $handoffOrders = collect();
        $emptyPage = new LengthAwarePaginator([], 0, 20);

        if (trim($this->search) !== '') {
            $orders = $this->applySearch($base())->latest()->paginate(20);
        } else {
            if (in_array($tab, ['', 'delivery'], true)) {
                // Aguardando aceite primeiro (é o mais novo, cairia no fim da ordem de chegada).
                $handoffOrders = $this->stationHandoff($base())
                    ->orderByRaw('COALESCE(scheduled_at, created_at)')
                    ->limit(100)
                    ->get()
                    ->sortBy(fn (Order $order) => $order->awaitingAcceptance() ? 0 : 1)
                    ->values();
            }

            $orders = match ($tab) {
                'delivery' => $emptyPage,
                'scheduled' => $this->stationScheduled($base())->orderBy('scheduled_at')->paginate(20),
                'ready' => $this->stationRecent($base())->where('status', 'ready')->latest('updated_at')->paginate(20),
                default => $this->stationTodo($base())->onPremises()->latest()->paginate(20),
            };
        }

        $stationCounts = [
            'delivery' => $this->stationHandoff($base())->count(),
            'counter' => $this->stationTodo($base())->onPremises()->count(),
            'scheduled' => $this->stationScheduled($base())->count(),
            'ready' => $this->stationRecent($base())->where('status', 'ready')->count(),
        ];
        $stationTab = $tab;
        $ifoodNotImported = collect();

        return view('livewire.admin.orders.index', compact('orders', 'handoffOrders', 'stationCounts', 'stationTab', 'companies', 'closing', 'ifoodNotImported'))
            ->layout('layouts.app', ['title' => 'Pedidos']);
    }

    /** Pedido criado (ou agendado) nas últimas horas da fila. */
    private function stationRecent(Builder $query): Builder
    {
        $since = now()->subHours(self::STATION_LOOKBACK_HOURS);

        return $query->where(fn ($q) => $q->where('created_at', '>=', $since)->orWhere('scheduled_at', '>=', $since));
    }

    /**
     * O que a estação tem para fazer agora: aceitar, começar ou terminar. Agendado só entra perto
     * da hora; pagamento online do chat ainda não confirmado fica de fora (não dá para preparar).
     */
    private function stationTodo(Builder $query): Builder
    {
        $soon = now()->addMinutes(self::STATION_SCHEDULE_LEAD_MINUTES);

        return $this->stationRecent($query)->where(fn ($q) => $q
            ->whereIn('status', ['paid', 'preparing'])
            ->orWhere(fn ($unpaid) => $unpaid->whereIn('status', ['pending', 'awaiting_payment'])
                ->where(fn ($collect) => $collect->where('order_type', 'pdv')
                    ->orWhere('payment_on_delivery', true)
                    ->orWhereIn('channel', OrderChannel::marketplaceValues())))
            ->orWhere(fn ($due) => $due->where('status', 'scheduled')->where('scheduled_at', '<=', $soon))
            ->orWhere(fn ($awaiting) => $awaiting->whereAwaitingAcceptance()));
    }

    /** Entrega e retirada para fazer; na cozinha, também a entrega pronta esperando sair. */
    private function stationHandoff(Builder $query): Builder
    {
        return $query->handoff()->where(fn ($q) => $q
            ->where(fn ($todo) => $this->stationTodo($todo))
            ->when($this->userStation === 'cozinha', fn ($q) => $q->orWhere(fn ($ready) => $this->stationRecent($ready)
                ->where('status', 'ready')
                ->deliveryOnly())));
    }

    /** Agendados que ainda não chegaram perto da hora. */
    private function stationScheduled(Builder $query): Builder
    {
        return $query->where('status', 'scheduled')
            ->where('scheduled_at', '>', now()->addMinutes(self::STATION_SCHEDULE_LEAD_MINUTES));
    }

    /**
     * Colunas de status do kanban, depois de "aguardando aceite". Com filtro de marketplace somem
     * as colunas que ele não usa quando estão vazias, pra não empurrar os pedidos pra fora da tela.
     *
     * @param  \Illuminate\Support\Collection<string, int>  $totals
     * @return array<int, string>
     */
    private function kanbanStatuses(\Illuminate\Support\Collection $totals): array
    {
        if (! OrderChannel::isMarketplaceValue($this->channelFilter)) {
            return self::KANBAN_STATUSES;
        }

        return array_values(array_filter(
            ['pending', 'paid', 'scheduled', 'preparing', 'ready', 'out_for_delivery', 'delivered', 'cancelled'],
            fn (string $status) => ! in_array($status, ['paid', 'scheduled'], true) || $totals->get($status, 0) > 0,
        ));
    }

    protected function food99ActionableOrder(int $orderId): Order
    {
        return $this->findActionableOrder($orderId);
    }

    protected function keetaActionableOrder(int $orderId): Order
    {
        return $this->findActionableOrder($orderId);
    }

    /** Recusar/cancelar na Keeta é do balcão; cozinha/bar/entrega só avançam a etapa. */
    protected function canOperateKeeta(): bool
    {
        return $this->canUpdate && ! $this->userStation;
    }

    /** Recusar/cancelar e confirmar dinheiro na 99 é do balcão; cozinha/bar/entrega só avançam a etapa. */
    protected function canOperateFood99(): bool
    {
        return $this->canUpdate && ! $this->userStation;
    }

    /**
     * Pedido em que o usuário pode agir: super admin vê todas as empresas; papel restrito a uma
     * filial só age nos pedidos dela (o id chega do navegador e pode ser de outra filial);
     * cozinha e bar, só nos pedidos com item da própria estação.
     */
    private function findActionableOrder(int $orderId): Order
    {
        return ($this->isSuperAdmin ? Order::withoutGlobalScope(CompanyScope::class) : Order::query())
            ->when($this->userBranchId, fn ($q) => $q->where('branch_id', $this->userBranchId))
            ->when(in_array($this->userStation, ['cozinha', 'bar'], true), fn ($q) => $q->forStation($this->userStation))
            ->when($this->userStation === 'entrega', fn ($q) => $q->deliveryOnly())
            ->findOrFail($orderId);
    }

    /**
     * Busca da tela: número do pedido, nome do cliente, telefone (4+ dígitos) e o número curto
     * que o iFood, a 99Food e a Keeta mostram para a loja.
     */
    private function applySearch(Builder $query): Builder
    {
        $search = trim($this->search);
        if ($search === '') {
            return $query;
        }

        $digits = preg_replace('/\D/', '', $search);

        return $query->where(fn ($s) => $s
            ->where('order_number', 'like', "%{$search}%")
            ->orWhere('buyer_data->name', 'like', "%{$search}%")
            ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%")
                ->when(strlen($digits) >= 4, fn ($cq) => $cq->orWhere('phone', 'like', "%{$digits}%")))
            ->when($digits !== '' && $digits === $search, fn ($s) => $s
                ->orWhere('external_metadata->display_id', 'like', $digits)
                ->orWhere('external_metadata->order_index', 'like', $digits)));
    }

    /** Some o aviso de um pedido do iFood que não entrou no painel (já resolvido no Gestor de Pedidos). */
    public function dismissIfoodNotImported(int $eventId): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && $this->companyId, 403);

        IfoodOrderEvent::whereKey($eventId)
            ->where('status', 'failed')
            ->whereIn('ifood_integration_id', IfoodIntegration::withoutGlobalScopes()->where('company_id', $this->companyId)
                ->when($this->userBranchId, fn ($q) => $q->where('branch_id', $this->userBranchId))->select('id'))
            ->update(['status' => 'dismissed']);
    }

    /**
     * Pedidos do iFood das últimas horas que não viraram pedido aqui (item sem vínculo, falha
     * repetida) e negociações de pedidos fora do painel ainda no prazo. Só existem no iFood:
     * o restaurante resolve pelo Gestor de Pedidos, por isso o aviso fica no topo.
     *
     * @return \Illuminate\Support\Collection<int, array{key: string, event_id: ?int, title: string, detail: string}>
     */
    private function ifoodNotImported(): \Illuminate\Support\Collection
    {
        if ($this->userStation || ! $this->canView || ! $this->companyId) {
            return collect();
        }

        $integrationIds = IfoodIntegration::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->when($this->userBranchId, fn ($q) => $q->where('branch_id', $this->userBranchId))
            ->pluck('id');

        if ($integrationIds->isEmpty()) {
            return collect();
        }

        $failed = IfoodOrderEvent::whereIn('ifood_integration_id', $integrationIds)
            ->whereIn('event_type', ['PLC', 'PLACED'])
            ->where('status', 'failed')
            ->where('created_at', '>=', now()->subHours(3))
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn (IfoodOrderEvent $event) => [
                'key' => 'event-'.$event->id,
                'event_id' => $event->id,
                'title' => 'Pedido do iFood às '.$event->created_at->timezone(config('app.timezone'))->format('H:i').' não entrou no painel',
                'detail' => $event->error ?: 'Aceite ou cancele pelo Gestor de Pedidos do iFood.',
            ]);

        $disputes = IfoodDispute::withoutGlobalScopes()
            ->whereIn('ifood_integration_id', $integrationIds)
            ->whereNull('order_id')
            ->where('status', IfoodDispute::STATUS_PENDING)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn (IfoodDispute $dispute) => [
                'key' => 'dispute-'.$dispute->id,
                'event_id' => null,
                'title' => 'Negociação iFood em pedido fora do painel',
                'detail' => $dispute->actionLabel().'. Responda pelo Gestor de Pedidos do iFood'
                    .($dispute->expires_at ? ' até '.$dispute->expires_at->timezone(config('app.timezone'))->format('H:i') : '').'.',
            ]);

        return $disputes->concat($failed)->values();
    }
}
