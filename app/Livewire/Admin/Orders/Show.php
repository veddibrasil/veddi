<?php

namespace App\Livewire\Admin\Orders;

use App\Contracts\RefundServiceInterface;
use App\DTOs\FiscalEmissionDecision;
use App\Enums\OrderChannel;
use App\Events\OrderItemsUpdated;
use App\Events\OrderStatusUpdated;
use App\Exceptions\IfoodApiException;
use App\Exceptions\InsufficientStockException;
use App\Jobs\IssueFiscalNote;
use App\Livewire\Admin\Orders\Concerns\HandlesFood99Orders;
use App\Livewire\Admin\Orders\Concerns\HandlesFood99Requests;
use App\Livewire\Admin\Orders\Concerns\HandlesKeetaOrders;
use App\Livewire\Admin\Orders\Concerns\HandlesKeetaRequests;
use App\Models\IfoodDispute;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\Fiscal\FiscalEmissionPolicy;
use App\Services\Fiscal\FiscalNoteService;
use App\Services\Fiscal\FiscalRecipient;
use App\Services\Ifood\IfoodOrderActionService;
use App\Services\Order\OrderAcceptance;
use App\Services\Order\OrderService;
use App\Services\Order\StockService;
use App\Services\Payment\PaymentOrchestrator;
use App\Services\Payment\Terminal\CardTerminalRefundResolver;
use App\Services\Supply\SupplyStockService;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

class Show extends Component
{
    use \App\Livewire\Concerns\HasFiscalRecipient;
    use HandlesFood99Orders;
    use HandlesFood99Requests;
    use HandlesKeetaOrders;
    use HandlesKeetaRequests;

    public Order $order;

    // Flags calculadas no mount: travadas para o navegador não se promover (ex.: cozinha cancelando pedido pago).
    #[Locked]
    public bool $canUpdate = false;

    /** Só admin da empresa (ou super admin) vê o histórico de auditoria do pedido. */
    #[Locked]
    public bool $canViewHistory = false;

    // ── Confirmar pagamento na entrega ──────────────────────────────────────

    public bool $showConfirmPaymentModal = false;

    /** Pedido do totem pago no caixa: como o operador recebeu (cash | credit_card | pix). */
    public string $receivedAs = 'cash';

    // ── Cancelar pedido (motivo obrigatório, registra o operador) ───────────

    public bool $showCancelModal = false;

    /** Modal de cancelamento aberto pelo "Recusar": muda o texto, a ação é a mesma. */
    public bool $rejectingOrder = false;

    public string $cancelReason = '';

    /** Pergunta "Já foi produzido?" antes de cancelar pedido pago com produção enviada. */
    public bool $showProductionKeptModal = false;

    // ── Recusar/cancelar pedido iFood (motivo fechado) ──────────────────────

    public bool $showIfoodCancelModal = false;

    public string $ifoodCancelReason = '';

    public bool $ifoodCancelAsksProduction = false;

    public bool $ifoodCancelProductionKept = true;

    public array $ifoodCancellationReasons = [];

    // ── Plataforma de Negociação iFood ──────────────────────────────────────

    /** Disputa com o formulário de resposta aberto, ou null. */
    public ?int $disputeId = null;

    /** 'accept' | 'reject' | 'alternative' */
    public string $disputeMode = '';

    public string $disputeReason = '';

    public string $disputeAlternativeId = '';

    public string $disputeAmount = '';

    public string $disputeMinutes = '';

    public string $disputeTimeReason = '';

    // ── Manual refund ────────────────────────────────────────────────────────

    public bool $showManualRefundModal = false;

    #[Locked]
    public bool $manualRefundAsksProduction = false;

    public bool $manualRefundProductionKept = true;

    public string $manualRefundType = 'gateway'; // 'gateway' | 'offline'

    public string $manualRefundJustification = '';

    // ── Address editing ──────────────────────────────────────────────────────

    public bool $editingAddress = false;

    public string $editDeliveryAddress = '';

    public string $editDeliveryNumber = '';

    public string $editDeliveryNeighborhood = '';

    public string $editDeliveryCity = '';

    public string $editDeliveryCep = '';

    public string $editDeliveryComplement = '';

    // ── Items editing ────────────────────────────────────────────────────────

    public bool $editingItems = false;

    /**
     * Locked: só é mutado por métodos do componente (addProductToEdit, applySwapItem,
     * updateItemQuantity, etc), nunca por wire:model. Sem lock, o client poderia injetar
     * product_id/unit_price arbitrários direto no payload de update do Livewire.
     *
     * @var array<int, array{id: int|null, product_id?: int, product_name: string, unit_price: float, quantity: int, subtotal: float, options?: array|null}>
     */
    #[Locked]
    public array $editableItems = [];

    public string $productSearch = '';

    /** @var array<int, array{id: int, name: string, price: float}> */
    #[Locked]
    public array $productResults = [];

    // ── Item swapping (same price) ──────────────────────────────────────────

    public bool $swappingItem = false;

    public ?int $swapItemIndex = null;

    public string $swapProductSearch = '';

    /** @var array<int, array{id: int, name: string, base_price: float}> */
    #[Locked]
    public array $swapProductResults = [];

    #[Locked]
    public ?int $swapProductId = null;

    /** @var array<int, array{id: int, name: string, total_qty: int, fixed: bool, options: array<int, array{id: int, name: string, additional_price: float, paused: bool}>}> */
    #[Locked]
    public array $swapGroups = [];

    /** @var array<int, array<int, int>> selections[groupId][optionId] = qty */
    #[Locked]
    public array $swapSelections = [];

    #[Locked]
    public float $swapCalculatedUnitPrice = 0.0;

    public ?string $swapError = null;

    public int $swapQuantity = 1;

    // ── Fiscal note ──────────────────────────────────────────────────────────

    public bool $showFiscalModal = false;

    public string $fiscalCustomerDocument = '';

    /** '' = automático pela política; 'nfce' | 'nfe' = escolha explícita do operador. */
    public string $fiscalDocumentChoice = '';

    #[Locked]
    public ?int $fiscalPendingAfterNoteId = null;

    #[Locked]
    public ?int $fiscalEmissionQueuedAt = null;

    #[Locked]
    public bool $canIssueFiscal = false;

    /** Link "Corrigir dados" das pendências de produto (products.update + papel do cardápio). */
    #[Locked]
    public bool $canFixFiscalProducts = false;

    /** Estação do usuário logado ('cozinha'|'bar'|'entrega') quando o papel é restrito a uma estação, senão null. */
    #[Locked]
    public ?string $userStation = null;

    /** Escuta eventos do próprio pedido (status/itens) pra manter a tela em tempo real. */
    public function getListeners(): array
    {
        return [
            'order-accepted' => '$refresh',
            "echo-private:order.{$this->order->id},OrderStatusUpdated" => '$refresh',
            "echo-private:order.{$this->order->id},OrderItemsUpdated" => '$refresh',
            "echo-private:order.{$this->order->id},IfoodOrderUpdated" => '$refresh',
            "echo-private:order.{$this->order->id},Food99OrderUpdated" => '$refresh',
            "echo-private:order.{$this->order->id},KeetaOrderUpdated" => '$refresh',
            "echo-private:order.{$this->order->id},.FiscalNoteAuthorized" => 'refreshFiscalStatus',
            "echo-private:order.{$this->order->id},.FiscalNoteFailed" => 'refreshFiscalStatus',
        ];
    }

    public function hydrate(): void
    {
        $this->resolveOrderCompany();
    }

    private function resolveOrderCompany(): void
    {
        if (auth()->user()?->isSuperAdmin()) {
            app()->instance('current.company', $this->order->company);
        }
    }

    public function mount(): void
    {
        $this->resolveOrderCompany();
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            $this->canUpdate = true;
            $this->canViewHistory = true;
        } elseif (app()->bound('current.company')) {
            $company = app('current.company');
            // A lista já esconde pedidos de outras filiais; aqui fecha o acesso direto pela URL.
            abort_unless($user->canAccessBranch($company, $this->order->branch_id), 404);
            abort_unless($user->hasPermission('orders.view', $company), 403);
            $this->canUpdate = $user->hasPermission('orders.update', $company);
            // fiscal.issue é concedida por papel (company_admin ganha por padrão), mas
            // isso não significa que a empresa contratou o módulo fiscal em Faturamento —
            // sem essa segunda checagem o botão aparecia e a emissão só falhava depois,
            // dentro do job (RuntimeException não tratada em IssueFiscalNote::handle()).
            $this->canIssueFiscal = $user->hasPermission('fiscal.issue', $company) && $company->canUseFiscalNotes()
                && app(ModuleAccess::class)->has((int) $this->order->branch_id, 'fiscal');
            $this->canFixFiscalProducts = $this->canIssueFiscal && \App\Support\Fiscal\FiscalCorrectionLinks::canEditProducts($user, $company);
            $this->canViewHistory = $user->isCompanyAdmin($company);

            $roleSlug = $user->roleForCompany($company);
            $this->userStation = in_array($roleSlug, ['cozinha', 'bar', 'entrega']) ? $roleSlug : null;
        }

        $this->order->loadMissing('items.product.category', 'payments');
        if ($this->order->activeFiscalNote?->status === 'pending') {
            $this->fiscalPendingAfterNoteId = $this->order->activeFiscalNote->id - 1;
            $this->fiscalEmissionQueuedAt = now()->timestamp;
        }

        if ($this->canViewHistory) {
            $this->order->loadMissing(['statusHistories' => fn ($q) => $q->latest()->with('user')]);
        }

        // "Recusar" do alarme: o modal de cada canal vive nesta tela.
        if (request()->boolean('recusar') && $this->canUpdate && ! $this->userStation && $this->order->awaitingAcceptance()) {
            $this->rejectOrder($this->order->id);
        }
    }

    /**
     * Notificações de WhatsApp deste pedido (uma linha por evento). Não é propriedade pública nem
     * carrega o telefone do cliente: a tela só precisa de evento, status, horário e motivo da falha.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Models\WhatsAppMessage>
     */
    #[Computed]
    public function whatsappMessages(): \Illuminate\Database\Eloquent\Collection
    {
        if ($this->userStation) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return $this->order->whatsappMessages()->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * Itens visíveis pro papel logado. Cozinha só vê itens de categoria 'cozinha', bar só 'bar'.
     * Itens sem categoria ou de categoria sem estação definida ('ambos') aparecem pros dois.
     * Entrega vê todos os itens (precisa conferir o pedido inteiro pra entregar).
     */
    #[Computed]
    public function visibleItems(): \Illuminate\Support\Collection
    {
        if (! $this->userStation || $this->userStation === 'entrega') {
            return $this->order->items;
        }

        return $this->order->items->filter(fn (OrderItem $item) => $item->matchesStation($this->userStation))->values();
    }

    // ── Status ───────────────────────────────────────────────────────────────

    public function updateStatus(string $status): void
    {
        abort_unless($this->canUpdate, 403);

        $allowed = Order::stationStatuses($this->userStation)
            ?? ['pending', 'awaiting_payment', 'paid', 'preparing', 'ready', 'out_for_delivery', 'delivered', 'cancelled'];

        if (! in_array($status, $allowed)) {
            $this->addError('status', 'Status inválido.');

            return;
        }

        // Pedido cancelado/estornado já teve estoque devolvido e estorno disparado: não reabre.
        if ($this->order->isClosed()) {
            $this->addError('status', 'Pedido cancelado não pode mudar de status.');

            return;
        }

        // Estação só avança: voltar um entregue para "Preparando" reabria a fila e avisava o cliente de novo.
        if ($this->userStation && $this->order->isStepBackTo($status)) {
            $this->addError('status', 'Este pedido já passou dessa etapa.');

            return;
        }

        if ($status === 'out_for_delivery' && ! $this->order->isDeliveryOrder()) {
            $this->addError('status', 'Este pedido não é de entrega.');

            return;
        }

        $previousStatus = $this->order->status;

        // Pedido iFood: toda etapa passa pela API do iFood antes de mudar aqui (senão o
        // pedido expira ou fica parado do lado deles). Cancelamento exige motivo fechado
        // e passa pelo modal; conclusão é sempre do iFood.
        if ($this->order->channel === OrderChannel::Ifood->value) {
            $this->updateIfoodStatus($status);

            return;
        }

        if ($this->order->channel === OrderChannel::Food99->value) {
            if ($this->updateFood99OrderStatus($this->order, $status)) {
                $this->order->refresh();
            }

            return;
        }

        if ($this->order->channel === OrderChannel::Keeta->value) {
            if ($this->updateKeetaOrderStatus($this->order, $status)) {
                $this->order->refresh();
            }

            return;
        }

        // Cancelamento exige motivo obrigatório — abre modal em vez de aplicar direto.
        if ($status === 'cancelled') {
            if ($previousStatus !== 'cancelled') {
                $this->openCancelModal();
            }

            return;
        }

        if ($this->order->heldByTerminalAmount()) {
            $this->addError('status', 'Pedido segurado: a maquininha aprovou valor diferente. Resolva em Conciliar maquininha.');

            return;
        }

        if ($this->order->hasPartialSplitPayment()) {
            $this->addError('orderAcceptance', 'Venda dividida pela metade: conclua o recebimento no PDV ou em Conciliar maquininha.');

            return;
        }

        if ($this->order->awaitingKioskCounterPayment()) {
            $this->addError('orderAcceptance', 'Pedido do totem só avança depois de recebido: use Confirmar pagamento (forma de recebimento e caixa aberto).');

            return;
        }

        // Levar pra "preparando" é aceitar, como já é no iFood e na 99Food.
        if ($status === 'preparing' && $this->order->awaitingChatAcceptance()) {
            $this->acceptOrder($this->order->id);

            return;
        }

        if ($this->order->requiresChatAcceptance() && $status !== $previousStatus) {
            $this->addError('orderAcceptance', 'Aceite o pedido antes de alterar o status. Pedidos online precisam estar pagos.');

            return;
        }

        // "Pago" num pedido PDV ainda sem Payment (a receber) sem confirmar via modal dedicado
        // cai aqui — sem isso o pedido vira "paid" sem Payment (detalhe mostra "Pago", cupom
        // sai "NAO PAGO") e o fechamento de caixa conta a venda no TOTAL VENDAS mas não em
        // nenhuma forma de pagamento. Não depende do status anterior: agendado costuma passar
        // por "Entregue"/"Preparando" antes de alguém marcar "Pago".
        $confirmsPayment = $status === 'paid' && $this->order->needsPdvPaymentConfirmation();

        // Clicar na etapa atual não é mudança: sem histórico repetido nem aviso ao cliente.
        if ($status === $previousStatus && ! $confirmsPayment) {
            return;
        }

        if ($confirmsPayment) {
            app(PaymentOrchestrator::class)->confirmDeliveryPayment($this->order);
        }

        $this->order->update(['status' => $status]);

        $this->order->refresh();

        OrderStatusUpdated::dispatch($this->order);

        app(OrderService::class)->recordStatusHistory($this->order, auth()->id(), $previousStatus, $status);

        Log::channel('orders')->info('Status do pedido alterado pelo admin', [
            'order_id' => $this->order->id,
            'admin_id' => auth()->id(),
            'status_anterior' => $previousStatus,
            'status_novo' => $status,
        ]);

        session()->flash('status', 'Status atualizado.');
    }

    public function acceptOrder(int $orderId): void
    {
        abort_unless($orderId === $this->order->id && $this->canUpdate && $this->userStation !== 'entrega', 403);
        app(OrderAcceptance::class)->accept($this->order, auth()->user());
        $this->order->refresh();
        $this->resetErrorBag('orderAcceptance');
        $this->dispatch('order-accepted');
    }

    /** Recusar abre o modal do canal: cada um tem os próprios motivos e estorno. */
    public function rejectOrder(int $orderId): void
    {
        abort_unless($orderId === $this->order->id && $this->canUpdate && ! $this->userStation, 403);

        match ($this->order->channel) {
            OrderChannel::Ifood->value => $this->openIfoodCancelModal(),
            OrderChannel::Food99->value => $this->openFood99CancelModal($this->order->id),
            OrderChannel::Keeta->value => $this->openKeetaCancelModal($this->order->id),
            default => $this->openCancelModal(),
        };

        $this->rejectingOrder = true;
    }

    private function updateIfoodStatus(string $status): void
    {
        if ($status === 'cancelled') {
            $this->openIfoodCancelModal();

            return;
        }

        $awaitingConfirmation = $this->order->ifoodDetails()->awaitingConfirmation();
        $service = app(IfoodOrderActionService::class);

        $action = match ($status) {
            'preparing' => $awaitingConfirmation
                ? fn () => $service->accept($this->order, auth()->id())
                : fn () => $service->startPreparation($this->order, auth()->id()),
            'ready' => fn () => $service->markReady($this->order, auth()->id()),
            'out_for_delivery' => fn () => $service->dispatch($this->order, auth()->id()),
            default => null,
        };

        if ($action === null) {
            $this->addError('status', 'No iFood essa etapa não é feita pela loja: a conclusão e o pagamento são registrados pelo próprio iFood.');

            return;
        }

        try {
            $action();
        } catch (Throwable $e) {
            session()->flash('error', IfoodApiException::messageFor($e));

            return;
        }

        $this->order->refresh();
        session()->flash('status', match ($status) {
            'preparing' => $awaitingConfirmation ? 'Pedido aceito no iFood.' : 'Preparo iniciado no iFood.',
            'ready' => 'iFood avisado: pedido pronto.',
            default => 'Pedido despachado no iFood.',
        });
    }

    /** A tela só opera o próprio pedido (o id vem do navegador nas ações do trait 99Food). */
    protected function food99ActionableOrder(int $orderId): Order
    {
        abort_unless($orderId === $this->order->id, 404);

        return $this->order;
    }

    protected function canOperateFood99(): bool
    {
        return $this->canUpdate && ! $this->userStation;
    }

    /** A tela só opera o próprio pedido (o id vem do navegador nas ações do trait Keeta). */
    protected function keetaActionableOrder(int $orderId): Order
    {
        abort_unless($orderId === $this->order->id, 404);

        return $this->order;
    }

    protected function canOperateKeeta(): bool
    {
        return $this->canUpdate && ! $this->userStation;
    }

    public function openCancelModal(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $this->cancelReason = '';
        $this->resetErrorBag('cancelReason');
        $this->rejectingOrder = false;
        $this->showCancelModal = true;
    }

    public function closeCancelModal(): void
    {
        $this->showCancelModal = false;
        $this->cancelReason = '';
    }

    /**
     * Confirma o cancelamento do pedido. O motivo é obrigatório e o usuário logado
     * (atendente/admin) fica registrado como operador do cancelamento — ver
     * `OrderService::cancelOrderAsAdmin()` e `Order::statusHistories()`.
     */
    public function confirmCancel(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $this->validate([
            'cancelReason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        // Regra de cancelamento por status (§6.6 do plano de estoque geral):
        // - ready/out_for_delivery/delivered: mantém insumos sem perguntar
        // - preparing, PDV pago, ou comanda enviada à produção: pergunta "Já foi produzido?"
        // - demais (pending/awaiting_payment/scheduled/paid online): devolve sem perguntar
        $order = $this->order;
        if ($order->company?->canUseSupplyStock() && $order->company?->stock_module_enabled) {
            if (in_array($order->status, \App\Support\Stock\OrderSupplyCancelPolicy::ALWAYS_KEEP_STATUSES, true)) {
                $this->doCancelOrder(supplyKeptOnCancel: true);

                return;
            }

            if (\App\Support\Stock\OrderSupplyCancelPolicy::requiresProductionPrompt($order)) {
                $this->showCancelModal = false;
                $this->showProductionKeptModal = true;

                return;
            }
        }

        $this->doCancelOrder(supplyKeptOnCancel: false);
    }

    public function closeProductionKeptModal(): void
    {
        $this->showProductionKeptModal = false;
        $this->showCancelModal = true;
    }

    public function confirmCancelWithProductionKept(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);
        $this->validate([
            'cancelReason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $this->showProductionKeptModal = false;
        $this->doCancelOrder(supplyKeptOnCancel: true);
    }

    public function confirmCancelWithoutProductionKept(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);
        $this->validate([
            'cancelReason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $this->showProductionKeptModal = false;
        $forceKeep = in_array($this->order->status, \App\Support\Stock\OrderSupplyCancelPolicy::ALWAYS_KEEP_STATUSES, true);
        $this->doCancelOrder(supplyKeptOnCancel: $forceKeep);
    }

    private function doCancelOrder(bool $supplyKeptOnCancel): void
    {
        $supplyDecision = ($this->order->company?->canUseSupplyStock() && $this->order->company?->stock_module_enabled)
            ? $supplyKeptOnCancel
            : null;

        try {
            $cancelled = app(OrderService::class)->cancelOrderAsAdmin($this->order, auth()->id(), $this->cancelReason, $supplyDecision);
        } catch (\RuntimeException $e) {
            $this->closeCancelModal();
            session()->flash('error', $e->getMessage());

            return;
        }

        $this->closeCancelModal();
        $this->order->refresh();

        if (! $cancelled) {
            $this->order->load('payments');
            session()->flash('status', 'Estorno enviado à maquininha. O pedido só é cancelado quando ela confirmar.');

            return;
        }

        OrderStatusUpdated::dispatch($this->order);

        session()->flash('status', 'Pedido cancelado.');
    }

    public function openIfoodCancelModal(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $this->ifoodCancelReason = '';
        $this->ifoodCancelAsksProduction = \App\Support\Stock\OrderSupplyCancelPolicy::requiresProductionPrompt($this->order);
        $this->ifoodCancelProductionKept = true;
        try {
            $this->ifoodCancellationReasons = app(IfoodOrderActionService::class)->getCancellationReasons($this->order);
        } catch (Throwable $e) {
            session()->flash('error', IfoodApiException::messageFor($e));

            return;
        }
        $this->showIfoodCancelModal = true;
    }

    public function closeIfoodCancelModal(): void
    {
        $this->showIfoodCancelModal = false;
        $this->ifoodCancelReason = '';
        $this->ifoodCancelAsksProduction = false;
        $this->ifoodCancelProductionKept = true;
    }

    /**
     * Recusa (pedido ainda não aceito) ou solicita cancelamento (pedido já
     * aceito, aguarda confirmação assíncrona do iFood — status local não muda
     * aqui, ver IfoodOrderActionService::requestCancellation) do pedido iFood.
     */
    public function confirmIfoodCancel(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        if ($this->ifoodCancelReason === '') {
            return;
        }

        $reason = $this->ifoodCancelReason;
        $wasAccepted = ! $this->order->ifoodDetails()?->awaitingConfirmation();
        $asksProduction = $this->ifoodCancelAsksProduction;
        $productionKept = $this->ifoodCancelProductionKept;

        $this->closeIfoodCancelModal();

        try {
            $service = app(IfoodOrderActionService::class);

            if ($wasAccepted) {
                if ($asksProduction) {
                    $this->order->update(['supply_kept_on_cancel' => $productionKept]);
                }
                $service->requestCancellation($this->order, $reason, auth()->id());
                session()->flash('status', 'Cancelamento solicitado ao iFood — aguardando confirmação.');
            } else {
                $service->reject($this->order, $reason, auth()->id());
                session()->flash('status', 'Recusa solicitada ao iFood — aguardando confirmação.');
            }
        } catch (Throwable $e) {
            session()->flash('error', IfoodApiException::messageFor($e));

            return;
        }

        $this->order->refresh();

        Log::channel('ifood')->info('iFood: recusa/cancelamento acionado pelo admin via tela do pedido', [
            'order_id' => $this->order->id,
            'admin_id' => auth()->id(),
            'reason' => $reason,
            'ja_aceito' => $wasAccepted,
        ]);
    }

    /**
     * Negociações iFood deste pedido, abertas primeiro.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, IfoodDispute>
     */
    #[Computed]
    public function ifoodDisputes(): \Illuminate\Database\Eloquent\Collection
    {
        if ($this->order->channel !== OrderChannel::Ifood->value || $this->userStation) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return IfoodDispute::where('order_id', $this->order->id)->latest()->get()
            ->sortByDesc(fn (IfoodDispute $dispute) => $dispute->isOpen())->values();
    }

    public function openDisputeResponse(int $disputeId, string $mode, string $alternativeId = ''): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);
        abort_unless(in_array($mode, ['accept', 'reject', 'alternative'], true), 404);

        $this->findDispute($disputeId);
        $this->resetErrorBag();
        $this->disputeId = $disputeId;
        $this->disputeMode = $mode;
        $this->disputeReason = '';
        $this->disputeAlternativeId = $alternativeId;
        $this->disputeAmount = '';
        $this->disputeMinutes = '';
        $this->disputeTimeReason = '';
    }

    public function closeDisputeResponse(): void
    {
        $this->disputeId = null;
        $this->disputeMode = '';
        $this->resetErrorBag();
    }

    public function submitDisputeResponse(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && $this->disputeId, 403);

        $dispute = $this->findDispute($this->disputeId);
        $service = app(IfoodOrderActionService::class);

        try {
            match ($this->disputeMode) {
                'accept' => $service->acceptDispute($dispute, $this->disputeReason ?: null, auth()->id()),
                'reject' => $service->rejectDispute($dispute, $this->disputeReason, auth()->id()),
                'alternative' => $service->proposeAlternative($dispute, $this->disputeAlternativeId, [
                    'amount' => $this->disputeAmount,
                    'minutes' => $this->disputeMinutes,
                    'reason' => $this->disputeTimeReason,
                ], auth()->id()),
            };
        } catch (\InvalidArgumentException $e) {
            $this->addError('disputeReason', $e->getMessage());

            return;
        } catch (Throwable $e) {
            $this->closeDisputeResponse();
            session()->flash('error', IfoodApiException::messageFor($e));

            return;
        }

        $this->closeDisputeResponse();
        unset($this->ifoodDisputes);
        session()->flash('status', 'Resposta enviada ao iFood.');
    }

    private function findDispute(int $disputeId): IfoodDispute
    {
        return IfoodDispute::where('order_id', $this->order->id)->findOrFail($disputeId);
    }

    /**
     * Confirma pagamento coletado na entrega (PDV "receber na entrega" ou chat "pagar na entrega").
     * Restrito a esses pedidos pra não abranger pedidos online aguardando webhook Vindi/Asaas (mesmo
     * status 'awaiting_payment' é usado nesse fluxo, mas ali quem confirma é o gateway, não o admin).
     */
    public function openConfirmPaymentModal(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $this->showConfirmPaymentModal = true;
    }

    public function closeConfirmPaymentModal(): void
    {
        $this->showConfirmPaymentModal = false;
    }

    public function confirmPayment(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation, 403);

        $this->showConfirmPaymentModal = false;

        if (($this->order->order_type !== 'pdv' && ! $this->order->payment_on_delivery) || in_array($this->order->status, ['cancelled', 'refunded'], true)) {
            $this->addError('status', 'Este pedido não está aguardando confirmação de pagamento na entrega.');

            return;
        }

        if (! $this->order->needsPdvPaymentConfirmation()) {
            $this->addError('status', 'Já existe um pagamento registrado para este pedido.');

            return;
        }

        $isKiosk = $this->order->channel === OrderChannel::Totem->value;

        if ($isKiosk) {
            if (! in_array($this->receivedAs, ['cash', 'credit_card', 'pix'], true)) {
                $this->addError('status', 'Escolha como o pagamento foi recebido.');

                return;
            }

            if ($this->order->coupon && ! $this->order->coupon->allowsReceivedMethod($this->receivedAs)) {
                $this->addError('status', 'O cupom deste pedido vale só no '.$this->order->coupon->paymentMethodLabel().'.');

                return;
            }

            // O recebimento entra no fechamento do caixa de quem recebeu: sem caixa aberto não há onde lançar.
            $hasOpenCashSession = \App\Models\PdvCashSession::withoutGlobalScopes()
                ->where('company_id', $this->order->company_id)
                ->where('branch_id', $this->order->branch_id)
                ->where('user_id', auth()->id())
                ->whereNull('closed_at')
                ->exists();

            if (! $hasOpenCashSession) {
                $this->addError('status', 'Abra o seu caixa no PDV para receber pedidos do totem.');

                return;
            }
        }

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($isKiosk) {
                // Mesmo recebimento pode estar aberto no PDV › Comandas: trava a linha e reconfere dentro da transação.
                $locked = Order::withoutGlobalScopes()->whereKey($this->order->id)->lockForUpdate()->first();
                $this->order->refresh();

                if (! $locked || ! $this->order->needsPdvPaymentConfirmation()) {
                    throw new \App\Exceptions\PdvPaymentException('Já existe um pagamento registrado para este pedido.');
                }

                app(PaymentOrchestrator::class)->confirmDeliveryPayment($this->order, $isKiosk ? $this->receivedAs : null);
            });
        } catch (\App\Exceptions\PdvPaymentException $e) {
            $this->addError('status', $e->getMessage());

            return;
        }

        $this->order->refresh();

        OrderStatusUpdated::dispatch($this->order);

        // Totem: o recebimento no caixa é o que libera cozinha e impressão.
        app(\App\Services\Kiosk\KioskPaidHandler::class)->handle($this->order);

        Log::channel('orders')->info('Pagamento na entrega confirmado pelo admin', [
            'order_id' => $this->order->id,
            'admin_id' => auth()->id(),
        ]);

        session()->flash('status', 'Pagamento confirmado.');
    }

    // ── Address editing ──────────────────────────────────────────────────────

    public function startEditAddress(): void
    {
        // Endereço continua editável pelas estações (entregador corrige número/complemento).
        abort_unless($this->canUpdate && $this->order->isEditable(), 403);

        $this->editDeliveryAddress = $this->order->delivery_address ?? $this->order->customer?->address ?? '';
        $this->editDeliveryNumber = $this->order->delivery_number ?? $this->order->customer?->number ?? '';
        $this->editDeliveryNeighborhood = $this->order->delivery_neighborhood ?? $this->order->customer?->neighborhood ?? '';
        $this->editDeliveryCity = $this->order->delivery_city ?? $this->order->customer?->city ?? '';
        $this->editDeliveryCep = $this->order->delivery_cep ?? $this->order->customer?->cep ?? '';
        $this->editDeliveryComplement = $this->order->delivery_complement ?? $this->order->customer?->complement ?? '';
        $this->editingAddress = true;
    }

    public function cancelEditAddress(): void
    {
        $this->editingAddress = false;
        $this->resetErrorBag();
        $this->dispatch('deliveryAddressUpdated');
    }

    public function saveAddress(): void
    {
        abort_unless($this->canUpdate && $this->order->isEditable(), 403);

        $validated = $this->validate([
            'editDeliveryAddress' => ['required', 'string', 'max:255'],
            'editDeliveryNumber' => ['nullable', 'string', 'max:20'],
            'editDeliveryNeighborhood' => ['nullable', 'string', 'max:255'],
            'editDeliveryCity' => ['required', 'string', 'max:255'],
            'editDeliveryCep' => ['nullable', 'string', 'max:9'],
            'editDeliveryComplement' => ['nullable', 'string', 'max:100'],
        ]);

        $this->order->delivery_address = $validated['editDeliveryAddress'];
        $this->order->delivery_number = $validated['editDeliveryNumber'];
        $this->order->delivery_neighborhood = $validated['editDeliveryNeighborhood'];
        $this->order->delivery_city = $validated['editDeliveryCity'];
        $this->order->delivery_cep = $validated['editDeliveryCep'];
        $this->order->delivery_complement = $validated['editDeliveryComplement'];
        $this->order->save();

        $this->order->refresh();
        $this->editingAddress = false;
        $this->dispatch('deliveryAddressUpdated');

        Log::channel('orders')->info('Endereço de entrega editado pelo admin', [
            'order_id' => $this->order->id,
            'admin_id' => auth()->id(),
        ]);

        session()->flash('status', 'Endereço atualizado.');
    }

    // ── Items editing ────────────────────────────────────────────────────────

    public function startEditItems(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && $this->order->isEditable(), 403);

        $this->order->loadMissing('items');

        $this->editableItems = $this->order->items->map(fn (OrderItem $item) => [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'product_name' => $item->product_name,
            'unit_price' => (float) $item->unit_price,
            'quantity' => $item->quantity,
            'subtotal' => (float) $item->subtotal,
            'options' => $item->options,
        ])->values()->toArray();

        $this->productSearch = '';
        $this->productResults = [];
        $this->editingItems = true;
    }

    public function cancelEditItems(): void
    {
        $this->editingItems = false;
        $this->productSearch = '';
        $this->productResults = [];
        $this->resetErrorBag();
    }

    public function updatedProductSearch(): void
    {
        if (strlen(trim($this->productSearch)) < 2) {
            $this->productResults = [];

            return;
        }

        $company = app()->bound('current.company') ? app('current.company') : null;

        $query = Product::query()
            ->where('active', true)
            ->where('name', 'like', '%'.trim($this->productSearch).'%')
            ->whereHas('branches', fn ($q) => $q->where('branches.id', $this->order->branch_id)->where('branch_product.available', true)->whereNull('branch_product.system_paused_at'));

        if ($company) {
            $query->where('company_id', $company->id);
        }

        $this->productResults = $query->limit(8)
            ->get(['id', 'name', 'price', 'promo_price_enabled', 'promo_price_type', 'promo_price_value'])
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'price' => (float) $p->effective_price,
            ])
            ->toArray();
    }

    // ── Swap item (same unit price) ─────────────────────────────────────────

    public function openSwapItem(int $index): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && $this->order->isEditable(), 403);

        if (! isset($this->editableItems[$index])) {
            return;
        }

        $this->swapError = null;
        $this->swapItemIndex = $index;
        $this->swapProductSearch = '';
        $this->swapProductResults = [];
        $this->swapProductId = null;
        $this->swapGroups = [];
        $this->swapSelections = [];
        $this->swapCalculatedUnitPrice = 0.0;
        $this->swapQuantity = 1;
        $this->swappingItem = true;
    }

    public function cancelSwapItem(): void
    {
        $this->swappingItem = false;
        $this->swapItemIndex = null;
        $this->swapProductSearch = '';
        $this->swapProductResults = [];
        $this->swapProductId = null;
        $this->swapGroups = [];
        $this->swapSelections = [];
        $this->swapCalculatedUnitPrice = 0.0;
        $this->swapError = null;
        $this->swapQuantity = 1;
    }

    public function updateSwapQuantity(int $quantity): void
    {
        if (! $this->swappingItem || $this->swapItemIndex === null || ! isset($this->editableItems[$this->swapItemIndex])) {
            return;
        }

        $max = max(1, (int) ($this->editableItems[$this->swapItemIndex]['quantity'] ?? 1));
        $this->swapQuantity = min($max, max(1, $quantity));
    }

    public function updatedSwapProductSearch(): void
    {
        if (! $this->swappingItem) {
            return;
        }

        if (strlen(trim($this->swapProductSearch)) < 2) {
            $this->swapProductResults = [];
            $this->swapProductId = null;
            $this->swapGroups = [];
            $this->swapSelections = [];
            $this->swapCalculatedUnitPrice = 0.0;

            return;
        }

        $company = app()->bound('current.company') ? app('current.company') : null;

        $query = Product::query()
            ->where('active', true)
            ->where('name', 'like', '%'.trim($this->swapProductSearch).'%')
            ->whereHas('branches', fn ($q) => $q->where('branches.id', $this->order->branch_id)->where('branch_product.available', true)->whereNull('branch_product.system_paused_at'));

        if ($company) {
            $query->where('company_id', $company->id);
        }

        $this->swapProductResults = $query->limit(8)
            ->get(['id', 'name', 'price', 'promo_price_enabled', 'promo_price_type', 'promo_price_value', 'is_variant'])
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'base_price' => (float) $p->effective_price,
            ])
            ->toArray();
    }

    public function selectSwapProduct(int $productId): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && $this->order->isEditable(), 403);

        if ($this->swapItemIndex === null || ! isset($this->editableItems[$this->swapItemIndex])) {
            return;
        }

        $product = Product::query()
            ->where('id', $productId)
            ->where('active', true)
            ->whereHas('branches', fn ($q) => $q->where('branches.id', $this->order->branch_id)->where('branch_product.available', true)->whereNull('branch_product.system_paused_at'))
            ->with(['optionGroups.options', 'optionGroups.inactiveOptions'])
            ->first();

        if (! $product) {
            return;
        }

        $this->swapError = null;
        $this->swapProductId = $product->id;
        $this->swapProductSearch = $product->name;
        $this->swapProductResults = [];

        $this->swapGroups = $product->optionGroups->values()->map(function ($g, $gi) use ($product) {
            $isVariantPriceGroup = (bool) $product->is_variant && $gi === 0;
            $resolvePrice = fn ($o) => ($isVariantPriceGroup || ! $g->fixed) ? (float) $o->additional_price : 0.0;

            return [
                'id' => $g->id,
                'name' => $g->name,
                'total_qty' => (int) $g->total_qty,
                'fixed' => (bool) $g->fixed,
                'options' => [
                    ...$g->options->map(fn ($o) => [
                        'id' => $o->id,
                        'name' => $o->name,
                        'additional_price' => $resolvePrice($o),
                        'paused' => false,
                    ])->toArray(),
                    ...$g->inactiveOptions->map(fn ($o) => [
                        'id' => $o->id,
                        'name' => $o->name,
                        'additional_price' => $resolvePrice($o),
                        'paused' => true,
                    ])->toArray(),
                ],
            ];
        })->toArray();

        // Prefill selections if same product as current item (when possible)
        $current = $this->editableItems[$this->swapItemIndex];
        $prefill = [];
        if (! empty($current['product_id']) && (int) $current['product_id'] === (int) $product->id && ! empty($current['options'])) {
            foreach (($current['options'] ?? []) as $gId => $gData) {
                foreach (($gData['selections'] ?? []) as $oId => $sel) {
                    $prefill[(int) $gId][(int) $oId] = (int) ($sel['qty'] ?? 0);
                }
            }
        }

        $selections = [];
        foreach ($this->swapGroups as $group) {
            $gid = (int) $group['id'];
            $selections[$gid] = [];
            foreach (($group['options'] ?? []) as $opt) {
                $oid = (int) $opt['id'];
                $selections[$gid][$oid] = (int) ($prefill[$gid][$oid] ?? 0);
            }
        }
        $this->swapSelections = $selections;

        $this->recalculateSwapUnitPrice();
    }

    public function closeSwapProductResults(): void
    {
        $this->swapProductResults = [];
    }

    public function updateSwapSelection(int $groupId, int $optionId, int $qty): void
    {
        if (! $this->swappingItem || $this->swapProductId === null) {
            return;
        }

        foreach ($this->swapGroups as $group) {
            if ((int) ($group['id'] ?? 0) !== $groupId) {
                continue;
            }
            foreach (($group['options'] ?? []) as $opt) {
                if ((int) ($opt['id'] ?? 0) !== $optionId) {
                    continue;
                }
                if ((bool) ($opt['paused'] ?? false)) {
                    $qty = 0;
                }
                break 2;
            }
        }

        $qty = max(0, $qty);
        $this->swapSelections[$groupId][$optionId] = $qty;
        $this->recalculateSwapUnitPrice();
    }

    #[Computed]
    public function statusMap(): array
    {
        return [
            'awaiting_payment' => ['label' => 'Ag. Pagamento', 'active' => 'bg-yellow-700 text-white',  'inactive' => 'bg-yellow-50 text-yellow-700 hover:bg-yellow-100 dark:bg-yellow-900/30 dark:text-yellow-400 dark:hover:bg-yellow-900/50'],
            'paid' => ['label' => 'Pago',          'active' => 'bg-green-700 text-white',   'inactive' => 'bg-green-50 text-green-700 hover:bg-green-100 dark:bg-green-900/30 dark:text-green-400 dark:hover:bg-green-900/50'],
            'preparing' => ['label' => 'Preparando',    'active' => 'bg-blue-700 text-white',    'inactive' => 'bg-blue-50 text-blue-700 hover:bg-blue-100 dark:bg-blue-900/30 dark:text-blue-400 dark:hover:bg-blue-900/50'],
            'ready' => ['label' => 'Pronto',        'active' => 'bg-indigo-600 text-white',  'inactive' => 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-900/30 dark:text-indigo-400 dark:hover:bg-indigo-900/50'],
            'out_for_delivery' => ['label' => 'A caminho',  'active' => 'bg-purple-600 text-white',  'inactive' => 'bg-purple-50 text-purple-700 hover:bg-purple-100 dark:bg-purple-900/30 dark:text-purple-400 dark:hover:bg-purple-900/50'],
            'delivered' => ['label' => 'Entregue',      'active' => 'bg-teal-700 text-white',    'inactive' => 'bg-teal-50 text-teal-700 hover:bg-teal-100 dark:bg-teal-900/30 dark:text-teal-400 dark:hover:bg-teal-900/50'],
            'cancelled' => ['label' => 'Cancelado',     'active' => 'bg-red-700 text-white',     'inactive' => 'bg-red-50 text-red-700 hover:bg-red-100 dark:bg-red-900/30 dark:text-red-400 dark:hover:bg-red-900/50'],
        ];
    }

    /**
     * Status exibidos como botões: papel de estação só vê as etapas dele (Order::stationStatuses);
     * "A caminho" só aparece pra pedidos de entrega (não faz sentido em balcão/retirada).
     */
    #[Computed]
    public function visibleStatusMap(): array
    {
        $map = $this->statusMap;

        if ($stationStatuses = Order::stationStatuses($this->userStation)) {
            $map = array_intersect_key($map, array_flip($stationStatuses));
            if (! $this->order->isDeliveryOrder()) {
                unset($map['out_for_delivery']);
            }

            return $map;
        }

        if (! $this->order->isDeliveryOrder()) {
            unset($map['out_for_delivery']);
        }

        // Pagar ao receber não tem etapa de pagamento: o recebimento é o "Confirmar pagamento".
        if ($this->order->payment_on_delivery) {
            unset($map['awaiting_payment'], $map['paid']);
        }

        return $map;
    }

    private function recalculateSwapUnitPrice(): void
    {
        if ($this->swapProductId === null) {
            $this->swapCalculatedUnitPrice = 0.0;

            return;
        }

        $product = Product::find($this->swapProductId);
        if (! $product) {
            $this->swapCalculatedUnitPrice = 0.0;

            return;
        }

        $extra = 0.0;
        foreach ($this->swapGroups as $group) {
            $gid = (int) ($group['id'] ?? 0);
            foreach (($group['options'] ?? []) as $opt) {
                $oid = (int) ($opt['id'] ?? 0);
                $qty = (int) ($this->swapSelections[$gid][$oid] ?? 0);
                $extra += $qty * (float) ($opt['additional_price'] ?? 0);
            }
        }

        $this->swapCalculatedUnitPrice = round(((float) $product->effective_price) + $extra, 2);
    }

    private function normalizeSwapOptionsForStorage(): ?array
    {
        if ($this->swapProductId === null) {
            return null;
        }

        if (empty($this->swapGroups)) {
            return null;
        }

        $out = [];
        foreach ($this->swapGroups as $group) {
            $gid = (int) ($group['id'] ?? 0);
            $gName = (string) ($group['name'] ?? '');
            $gTotal = (int) ($group['total_qty'] ?? 0);

            $selections = [];
            foreach (($group['options'] ?? []) as $opt) {
                $oid = (int) ($opt['id'] ?? 0);
                $qty = (int) ($this->swapSelections[$gid][$oid] ?? 0);
                if ($qty <= 0) {
                    continue;
                }
                $selections[$oid] = [
                    'name' => (string) ($opt['name'] ?? ''),
                    'qty' => $qty,
                    'additional_price' => (float) ($opt['additional_price'] ?? 0),
                ];
            }

            if (empty($selections)) {
                continue;
            }

            $out[$gid] = [
                'group_name' => $gName,
                'total_qty' => $gTotal,
                'selections' => $selections,
            ];
        }

        return empty($out) ? null : $out;
    }

    public function applySwapItem(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && $this->order->isEditable(), 403);

        $this->swapError = null;

        if (! $this->swappingItem || $this->swapItemIndex === null || ! isset($this->editableItems[$this->swapItemIndex])) {
            return;
        }

        if ($this->swapProductId === null) {
            $this->swapError = 'Selecione um produto.';

            return;
        }

        // Validate group totals
        foreach ($this->swapGroups as $group) {
            $gid = (int) ($group['id'] ?? 0);
            $isFixed = (bool) ($group['fixed'] ?? false);
            if ($isFixed) {
                continue;
            }
            $limit = (int) ($group['total_qty'] ?? 0);
            if ($limit <= 0) {
                continue;
            }
            $total = array_sum(array_map('intval', $this->swapSelections[$gid] ?? []));
            if ($total > $limit) {
                $this->swapError = 'Revise as opções: você selecionou mais do que o permitido em "'.$group['name'].'".';

                return;
            }
        }

        $this->recalculateSwapUnitPrice();

        $targetUnit = (float) ($this->editableItems[$this->swapItemIndex]['unit_price'] ?? 0.0);
        $candidateUnit = (float) $this->swapCalculatedUnitPrice;

        if (abs($targetUnit - $candidateUnit) > 0.009) {
            $this->swapError = 'A troca só é permitida quando o valor unitário permanece o mesmo.';

            return;
        }

        $product = Product::find($this->swapProductId);
        if (! $product) {
            $this->swapError = 'Produto inválido.';

            return;
        }

        $newOptions = $this->normalizeSwapOptionsForStorage();

        $originalQty = max(1, (int) ($this->editableItems[$this->swapItemIndex]['quantity'] ?? 1));
        $swapQty = min($originalQty, max(1, (int) $this->swapQuantity));

        if ($swapQty < $originalQty) {
            // Split: swap only part of the quantity into a new line item
            $this->editableItems[$this->swapItemIndex]['quantity'] = $originalQty - $swapQty;
            $this->editableItems[$this->swapItemIndex]['subtotal'] = round($targetUnit * ($originalQty - $swapQty), 2);

            $this->editableItems[] = [
                'id' => null,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'unit_price' => $targetUnit, // must remain equal
                'quantity' => $swapQty,
                'subtotal' => round($targetUnit * $swapQty, 2),
                'options' => $newOptions,
            ];
        } else {
            // Full replace
            $this->editableItems[$this->swapItemIndex]['product_id'] = $product->id;
            $this->editableItems[$this->swapItemIndex]['product_name'] = $product->name;
            $this->editableItems[$this->swapItemIndex]['options'] = $newOptions;
            $this->editableItems[$this->swapItemIndex]['subtotal'] = round($targetUnit * $originalQty, 2);
        }

        $this->cancelSwapItem();
    }

    public function addProductToEdit(int $productId): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && $this->order->isEditable(), 403);

        $product = collect($this->productResults)->firstWhere('id', $productId);

        if (! $product) {
            return;
        }

        // Check if already in list — increase quantity instead
        foreach ($this->editableItems as $i => $item) {
            if (isset($item['product_id']) && $item['product_id'] === $productId) {
                $this->editableItems[$i]['quantity']++;
                $this->editableItems[$i]['subtotal'] = $item['unit_price'] * $this->editableItems[$i]['quantity'];
                $this->productSearch = '';
                $this->productResults = [];

                return;
            }
        }

        $this->editableItems[] = [
            'id' => null, // new item, no DB id yet
            'product_id' => $productId,
            'product_name' => $product['name'],
            'unit_price' => $product['price'],
            'quantity' => 1,
            'subtotal' => $product['price'],
        ];

        $this->productSearch = '';
        $this->productResults = [];
    }

    public function updateItemQuantity(int $index, int $quantity): void
    {
        if ($quantity < 1) {
            return;
        }

        if (! isset($this->editableItems[$index])) {
            return;
        }

        $this->editableItems[$index]['quantity'] = $quantity;
        $this->editableItems[$index]['subtotal'] = $this->editableItems[$index]['unit_price'] * $quantity;
    }

    public function removeItem(int $index): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && $this->order->isEditable(), 403);

        unset($this->editableItems[$index]);
        $this->editableItems = array_values($this->editableItems);
    }

    public function saveItems(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && $this->order->isEditable(), 403);

        if (empty($this->editableItems)) {
            $this->addError('editableItems', 'O pedido deve ter pelo menos um item.');

            return;
        }

        $this->order->refresh();
        $itemsBeforeEdit = $this->order->items->keyBy('id');
        $originalSubtotal = round((float) $this->order->subtotal, 2);
        $newSubtotal = round(collect($this->editableItems)->sum(function ($item) {
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unit = (float) ($item['unit_price'] ?? 0.0);

            return $qty * $unit;
        }), 2);

        if (abs($originalSubtotal - $newSubtotal) > 0.009) {
            $this->addError('editableItems', 'Você só pode salvar se o subtotal permanecer igual ao original.');

            return;
        }

        $productIds = collect($this->editableItems)->pluck('product_id')->filter()->unique();
        if ($productIds->isNotEmpty()) {
            $validCount = Product::whereIn('id', $productIds)->count();
            if ($validCount !== $productIds->count()) {
                $this->addError('editableItems', 'Um ou mais produtos são inválidos para esta empresa.');

                return;
            }
        }

        try {
            DB::transaction(function () use ($itemsBeforeEdit) {
                $existingIds = collect($this->editableItems)
                    ->filter(fn ($item) => ! empty($item['id']))
                    ->pluck('id')
                    ->all();

                // Delete removed items
                $this->order->items()->whereNotIn('id', $existingIds)->delete();

                foreach ($this->editableItems as $item) {
                    $quantity = max(1, (int) $item['quantity']);
                    $unitPrice = (float) $item['unit_price'];
                    $subtotal = round($unitPrice * $quantity, 2);

                    if (! empty($item['id'])) {
                        // Sempre via relação: o id vem do navegador e não pode apontar item de outro pedido.
                        $this->order->items()->whereKey($item['id'])->update([
                            'product_id' => $item['product_id'] ?? null,
                            'product_name' => $item['product_name'],
                            'quantity' => $quantity,
                            'unit_price' => $unitPrice,
                            'subtotal' => $subtotal,
                            'options' => $item['options'] ?? null,
                        ]);
                    } else {
                        OrderItem::create([
                            'order_id' => $this->order->id,
                            'product_id' => $item['product_id'],
                            'product_name' => $item['product_name'],
                            'unit_price' => $unitPrice,
                            'quantity' => $quantity,
                            'subtotal' => $subtotal,
                            'options' => $item['options'] ?? null,
                        ]);
                    }
                }

                $this->order->refresh();

                app(OrderService::class)->recalculateTotalsFromItems($this->order);

                $this->syncStockWithEditedItems($itemsBeforeEdit);
                \App\Jobs\SyncOrderSuppliesJob::dispatch($this->order->id)->afterCommit();
            });
        } catch (InsufficientStockException $e) {
            $this->addError('editableItems', $e->getMessage());

            return;
        }

        $this->order->refresh();
        $this->editingItems = false;
        $this->productSearch = '';
        $this->productResults = [];

        $summary = $this->buildItemsChangeSummary($itemsBeforeEdit, $this->editableItems);

        OrderItemsUpdated::dispatch($this->order, $summary);

        Log::channel('orders')->info('Itens do pedido editados pelo admin', [
            'order_id' => $this->order->id,
            'admin_id' => auth()->id(),
            'novo_total' => $this->order->total,
        ]);

        session()->flash('status', 'Itens atualizados.');
    }

    /**
     * Trocar/adicionar/remover item mexe no estoque pela diferença de quantidade por produto
     * (antes só o total era recalculado e o estoque ficava com o produto antigo).
     *
     * @param  \Illuminate\Support\Collection<int, OrderItem>  $itemsBefore
     */
    private function syncStockWithEditedItems($itemsBefore): void
    {
        $before = $itemsBefore->filter(fn ($item) => $item->product_id)
            ->groupBy('product_id')->map(fn ($items) => (int) $items->sum('quantity'));
        $after = collect($this->editableItems)->filter(fn ($item) => ! empty($item['product_id']))
            ->groupBy('product_id')->map(fn ($items) => (int) $items->sum(fn ($item) => max(1, (int) $item['quantity'])));

        $stock = app(StockService::class);

        foreach ($before->keys()->merge($after->keys())->unique() as $productId) {
            $delta = ($after[$productId] ?? 0) - ($before[$productId] ?? 0);

            if ($delta > 0) {
                $stock->deductQuantity($this->order, (int) $productId, $delta);
            } elseif ($delta < 0) {
                $stock->restoreQuantity($this->order, (int) $productId, -$delta);
            }
        }
    }

    /**
     * Monta um resumo legível do que mudou entre os itens antes e depois da edição
     * (adicionados, removidos, quantidade alterada), para alimentar a notificação de pedido.
     *
     * @param  \Illuminate\Support\Collection<int, OrderItem>  $itemsBefore
     * @param  array<int, array{id: ?int, product_name: string, quantity: int}>  $itemsAfter
     */
    private function buildItemsChangeSummary($itemsBefore, array $itemsAfter): ?string
    {
        $changes = [];
        $seenIds = [];

        foreach ($itemsAfter as $item) {
            $id = $item['id'] ?? null;

            if ($id === null) {
                $changes[] = "{$item['product_name']} adicionado";

                continue;
            }

            $seenIds[] = $id;
            $before = $itemsBefore->get($id);

            if (! $before) {
                continue;
            }

            if ($before->product_name !== $item['product_name']) {
                $changes[] = "{$before->product_name} trocado por {$item['product_name']}";
            } elseif ((int) $before->quantity !== (int) $item['quantity']) {
                $changes[] = "{$item['product_name']}: quantidade alterada para {$item['quantity']}x";
            }
        }

        foreach ($itemsBefore as $id => $before) {
            if (! in_array($id, $seenIds, true)) {
                $changes[] = "{$before->product_name} removido";
            }
        }

        return $changes === [] ? null : implode('; ', $changes);
    }

    // ── Manual refund ────────────────────────────────────────────────────────

    public function openManualRefundModal(): void
    {
        // Reembolso de pedido de marketplace é feito pela plataforma (cancelamento ou negociação).
        abort_unless($this->canUpdate && ! $this->userStation && ! $this->order->isMarketplaceOrder(), 403);

        $this->order->loadMissing('payments');

        if ($this->order->payments->where('status', 'paid')->isEmpty()) {
            session()->flash('error', 'Pagamento não elegível para reembolso.');

            return;
        }

        $this->manualRefundType = $this->order->payments->where('status', 'paid')
            ->whereNotIn('payment_gateway', \App\Models\Payment::OFFLINE_GATEWAYS)->isNotEmpty() ? 'gateway' : 'offline';
        $this->manualRefundJustification = '';
        $this->manualRefundAsksProduction = \App\Support\Stock\OrderSupplyCancelPolicy::requiresProductionPrompt($this->order);
        $this->manualRefundProductionKept = true;
        $this->showManualRefundModal = true;
    }

    public function closeManualRefundModal(): void
    {
        $this->showManualRefundModal = false;
    }

    public function manualRefund(): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && ! $this->order->isMarketplaceOrder(), 403);

        $this->validate([
            'manualRefundType' => ['required', 'in:gateway,offline'],
            'manualRefundJustification' => $this->manualRefundType === 'offline'
                ? ['required', 'string', 'min:10']
                : ['nullable'],
        ]);

        $this->order->loadMissing('payments');

        $payments = $this->order->payments->where('status', 'paid');

        if ($payments->isEmpty()) {
            session()->flash('error', 'Pagamento não elegível para reembolso.');
            $this->showManualRefundModal = false;

            return;
        }

        // Estorno em andamento: não registrar outro por cima nem fechar o pedido antes do resultado.
        if ($this->order->refunds()->whereIn('status', ['requested', 'in_progress'])->where('gateway', 'connecttef')->exists()) {
            session()->flash('error', 'Já há um estorno aguardando a maquininha neste pedido.');
            $this->showManualRefundModal = false;

            return;
        }

        $reason = $this->manualRefundType === 'offline'
            ? 'store_issue'
            : 'customer_request';

        // Maquininha: quem confirma o estorno é ela, e pode falhar. O pedido só muda em
        // RefundService::markSucceeded; até lá segue pago, sem devolver estoque.
        $awaitsTerminal = $this->manualRefundType === 'gateway' && $payments->contains('payment_gateway', 'connecttef');

        if ($awaitsTerminal && $this->manualRefundAsksProduction && $this->order->status !== 'cancelled') {
            // Guarda a escolha de insumos ("Já foi produzido?") agora para que RefundService::markSucceeded
            // respeite exatamente o que o operador escolheu quando a maquininha confirmar o estorno.
            $this->order->update(['supply_kept_on_cancel' => $this->manualRefundProductionKept]);
            $this->order->refresh();
        } elseif (! $awaitsTerminal && $this->order->status !== 'cancelled') {
            $previousStatus = $this->order->status;
            $cancellationReason = $this->manualRefundType === 'offline'
                ? $this->manualRefundJustification
                : 'Reembolso via gateway solicitado pelo admin.';

            DB::transaction(function () use ($previousStatus, $cancellationReason) {
                $update = [
                    'status' => 'cancelled',
                    'cancellation_reason' => $cancellationReason,
                    'cancelled_by' => auth()->id(),
                    'cancelled_at' => now(),
                ];

                if ($this->manualRefundAsksProduction) {
                    $update['supply_kept_on_cancel'] = $this->manualRefundProductionKept;
                } elseif ($this->order->supply_kept_on_cancel === null) {
                    $update['supply_kept_on_cancel'] = SupplyStockService::shouldKeepOnCancel($previousStatus, $this->order);
                }

                $this->order->update($update);
                $this->order->refresh();
                app(StockService::class)->restoreForOrder($this->order);

                app(OrderService::class)->recordStatusHistory($this->order, auth()->id(), $previousStatus, 'cancelled', $cancellationReason, [
                    'source' => 'manual_refund',
                    'refund_type' => $this->manualRefundType,
                ]);
            });

            OrderStatusUpdated::dispatch($this->order);
        }

        // Venda dividida: dinheiro, PIX e cartão passado por fora não têm o que estornar na máquina. Ficam como
        // pagos até o operador devolver na mão e registrar o reembolso offline.
        $byHand = $awaitsTerminal
            ? $payments->whereIn('payment_gateway', \App\Models\Payment::OFFLINE_GATEWAYS)
            : collect();

        foreach ($payments->diff($byHand) as $payment) {
            // Offline: a loja já devolveu o dinheiro — registra sem nunca acionar o gateway.
            $refund = $this->manualRefundType === 'offline'
                ? app(RefundServiceInterface::class)->recordOfflineRefund(
                    $this->order,
                    $payment,
                    'admin',
                    auth()->id(),
                    $reason,
                    ['justification' => $this->manualRefundJustification],
                )
                : app(RefundServiceInterface::class)->initiateRefund(
                    $this->order,
                    $payment,
                    (float) $payment->amount,
                    'admin',
                    auth()->id(),
                    $reason,
                );

            Log::channel('payments')->info('Reembolso manual iniciado pelo admin', [
                'order_id' => $this->order->id,
                'admin_id' => auth()->id(),
                'refund_id' => $refund->id,
                'payment_id' => $payment->id,
                'type' => $this->manualRefundType,
                'amount' => $payment->amount,
            ]);
        }

        $this->showManualRefundModal = false;
        session()->flash('status', match (true) {
            $this->manualRefundType === 'offline' => 'Reembolso offline registrado com sucesso.',
            $awaitsTerminal && $byHand->isNotEmpty() => sprintf(
                'Estorno enviado à maquininha. Devolva também R$ %s por fora e registre em Iniciar Reembolso › offline.',
                number_format((float) $byHand->sum('amount'), 2, ',', '.'),
            ),
            $awaitsTerminal => 'Estorno enviado à maquininha. O pedido só muda quando ela confirmar.',
            default => 'Reembolso via gateway iniciado. Acompanhe o status abaixo.',
        });
    }

    /** Estorno da maquininha ainda sem retorno: o operador informa se o valor foi devolvido. */
    public function resolveTerminalRefund(int $refundId, bool $refunded): void
    {
        abort_unless($this->canUpdate && ! $this->userStation && ! $this->order->isMarketplaceOrder(), 403);

        $refund = $this->order->refunds()->where('gateway', 'connecttef')->findOrFail($refundId);
        $resolved = app(CardTerminalRefundResolver::class)->resolveByOperator($refund, $refunded, (int) auth()->id());

        $this->order->refresh()->load('payments');

        session()->flash($resolved ? 'status' : 'error', match (true) {
            ! $resolved => 'Este estorno já mudou de situação. Confira o histórico abaixo.',
            $refunded => 'Estorno registrado como devolvido.',
            default => 'Estorno marcado como não devolvido. O pedido segue pago.',
        });
    }

    // ── Fiscal note ──────────────────────────────────────────────────────────

    public function openFiscalModal(bool $editRecipient = false): void
    {
        abort_unless($this->canIssueFiscal, 403);

        $this->resetValidation();
        $this->showFiscalRecipient = false;
        $this->fiscalCustomerDocument = FiscalRecipient::formatDocument($this->effectiveFiscalRecipient()['document'] ?? '');
        $this->fiscalDocumentChoice = $this->order->fresh()->fiscal_document_preference ?? '';
        $this->showFiscalModal = true;

        if ($editRecipient) {
            $this->openFiscalRecipient();
        }
    }

    public function closeFiscalModal(): void
    {
        $this->showFiscalModal = false;
        $this->showFiscalRecipient = false;
    }

    /** Completa o comprador do CPF/CNPJ visível no modal, sem reutilizar dados de outro documento. */
    public function editFiscalBuyer(): void
    {
        $this->openFiscalRecipient();
        $document = FiscalRecipient::normalizeDocument($this->fiscalCustomerDocument);
        if ($document !== FiscalRecipient::normalizeDocument($this->fiscalRecipientDraft['document'] ?? '')) {
            $this->fiscalRecipientDraft = ['document' => $document];
            $this->updatedFiscalRecipientDraft($document, 'document');
        }
    }

    public function updatedFiscalDocumentChoice(): void
    {
        $this->resetValidation(['fiscalCustomerDocument', 'fiscalEmission']);
        if ($this->showFiscalRecipient) {
            return;
        }
        if ($this->fiscalDocumentChoice === 'nfe') {
            $check = app(FiscalNoteService::class)->check($this->order->fresh(), $this->fiscalCustomerDocument, preference: 'nfe', usePreference: false);
            if (collect($check['issues'])->contains(fn ($issue) => $issue['group'] === 'recipient')) {
                $this->editFiscalBuyer();
            }
        }
    }

    #[Computed]
    public function fiscalDraftReadiness(): ?array
    {
        if (! $this->showFiscalRecipient || ! $this->canIssueFiscal) {
            return null;
        }
        $order = $this->order->fresh();
        $order->fiscal_recipient = [...$this->fiscalRecipientDraft, 'ie_confirmed' => true];

        return app(FiscalNoteService::class)->check($order, preference: $this->fiscalDocumentChoice ?: null, usePreference: false);
    }

    public function saveFiscalRecipientAndIssue(string $confirmedModel): void
    {
        $this->saveFiscalRecipientAndContinue();
        $this->issueFiscalNote($confirmedModel);
    }

    /**
     * CNPJ novo digitado no modal abre a conferência da empresa já preenchida pela consulta
     * pública; voltar ao documento salvo fecha o formulário. Trocar o documento volta a escolha
     * do modelo para automático (a escolha anterior era para outro comprador).
     */
    public function updatedFiscalCustomerDocument(): void
    {
        $this->resetValidation(['fiscalCustomerDocument', 'fiscalEmission']);
        $this->fiscalDocumentChoice = '';
        $typed = FiscalRecipient::normalizeDocument($this->fiscalCustomerDocument);
        $stored = FiscalRecipient::normalizeDocument($this->effectiveFiscalRecipient()['document'] ?? '');

        if ($typed === $stored) {
            $this->showFiscalRecipient = false;

            return;
        }

        if (FiscalRecipient::documentType($typed) === FiscalRecipient::TYPE_CNPJ && FiscalRecipient::isValidDocument($typed)) {
            $this->resetValidation();
            $this->rememberFiscalRecipient = false;
            $this->fiscalRecipientDraft = ['document' => FiscalRecipient::formatDocument($typed)];
            $this->updatedFiscalRecipientDraft($typed, 'document');
            $this->showFiscalRecipient = true;
        } else {
            $this->showFiscalRecipient = false;
        }
    }

    /** Depois de salvar a empresa no modal, o documento da emissão passa a ser o salvo. */
    public function saveFiscalRecipientAndContinue(): void
    {
        $this->saveFiscalRecipient();
        $this->fiscalCustomerDocument = FiscalRecipient::formatDocument($this->effectiveFiscalRecipient()['document'] ?? '');
        $this->resetValidation(['fiscalCustomerDocument', 'fiscalEmission']);
    }

    /**
     * Situação da emissão no modal: emitente, decisão da política (modelo e alternativas) e
     * pendências agrupadas. Recalculada a cada interação, só com o modal aberto.
     */
    #[Computed]
    public function fiscalReadiness(): ?array
    {
        if (! $this->showFiscalModal || ! $this->canIssueFiscal) {
            return null;
        }

        $order = $this->order->fresh();
        $document = $this->fiscalCustomerDocument;
        if ($this->showFiscalRecipient) {
            // Prévia do que será salvo e confirmado pelo operador, sem gravar nem emitir.
            $order->fiscal_recipient = [...$this->fiscalRecipientDraft, 'ie_confirmed' => true];
            $document = $this->fiscalRecipientDraft['document'] ?? '';
        }
        $check = app(FiscalNoteService::class)->check($order, $document, null, $this->fiscalDocumentChoice ?: null, usePreference: false);
        $config = app(\App\Services\Fiscal\FiscalConfigResolver::class)->forBranch(app('current.company'), $order->branch_id);
        $issuerBranch = $config ? \App\Models\Branch::find($config->branch_id ?? $order->branch_id) : null;

        return [
            ...$check,
            'issuer' => $config ? [
                'branch' => $issuerBranch?->name,
                'cnpj' => FiscalRecipient::formatDocument($config->issuer_cnpj ?: $issuerBranch?->cnpj),
                'environment' => FiscalNoteService::resolveEmissionEnvironment($config->emission_environment),
            ] : null,
            'recipient' => FiscalEmissionPolicy::recipientFor($order, $document),
        ];
    }

    /**
     * Pendências de agora para o cartão "Nota fiscal" (sem modal aberto). Substitui a mensagem
     * da última tentativa (orders.fiscal_error), que fica velha depois que o cadastro é corrigido.
     * Null quando o cartão não oferece emissão.
     */
    #[Computed]
    public function fiscalCardIssues(): ?array
    {
        if (! $this->canIssueFiscal || $this->order->isStaffConsumption() || $this->order->activeFiscalNote || ! in_array($this->order->status, Order::FISCAL_ISSUABLE_STATUSES, true)) {
            return null;
        }

        return app(FiscalNoteService::class)->check($this->order)['issues'];
    }

    /** Documento previsto para o cartão "Nota fiscal" do pedido (sem modal aberto). */
    #[Computed]
    public function fiscalDocumentPreview(): ?\App\DTOs\FiscalEmissionDecision
    {
        // $this->order já reflete o destinatário salvo (saveFiscalRecipient troca a instância).
        return $this->canIssueFiscal && ! $this->order->activeFiscalNote ? app(FiscalEmissionPolicy::class)->forOrder($this->order) : null;
    }

    public function issueFiscalNote(?string $confirmedModel = null): void
    {
        abort_unless($this->canIssueFiscal, 403);
        abort_unless(in_array($this->order->status, Order::FISCAL_ISSUABLE_STATUSES, true), 422);
        abort_if($this->order->isStaffConsumption(), 422);

        $this->resetValidation(['fiscalCustomerDocument', 'fiscalEmission']);
        $this->validate([
            'fiscalCustomerDocument' => ['nullable', 'string', 'max:20'],
            'fiscalDocumentChoice' => ['nullable', 'in:nfce,nfe'],
        ]);

        if ($this->showFiscalRecipient) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'fiscalCustomerDocument' => 'Confira e salve os dados da empresa antes de emitir.',
            ]);
        }

        // CNPJ diferente do destinatário salvo no pedido não tem razão social nem endereço da empresa:
        // exige conferir a empresa (consulta do CNPJ) e salvar antes de enfileirar.
        $typed = FiscalRecipient::normalizeDocument($this->fiscalCustomerDocument);
        $stored = FiscalRecipient::normalizeDocument($this->effectiveFiscalRecipient()['document'] ?? '');
        if (FiscalRecipient::documentType($typed) === FiscalRecipient::TYPE_CNPJ && $typed !== $stored) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'fiscalCustomerDocument' => 'Confira e salve os dados da empresa deste CNPJ antes de emitir.',
            ]);
        }

        // Mesma pré-checagem do Controle de notas e do job: política, destinatário, produtos e
        // emitente aparecem aqui, juntos, em vez de virar "enfileirada" e falhar depois no sino.
        $preference = $this->fiscalDocumentChoice ?: null;
        ['decision' => $decision, 'issues' => $issues] = app(FiscalNoteService::class)
            ->check($this->order->fresh(), $this->fiscalCustomerDocument, $confirmedModel, $preference, usePreference: false);
        if ($issues !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'fiscalEmission' => (new \App\Exceptions\FiscalPreflightException($issues))->getMessage(),
            ]);
        }

        // Preferência gravada no pedido (o job relê) e modelo confirmado no job: se algo mudar até
        // a execução, a emissão para em vez de sair em outro modelo.
        $updated = Order::whereKey($this->order->id)
            ->whereDoesntHave('fiscalNotes', fn ($q) => $q->whereIn('status', ['pending', 'authorized']))
            ->update(['fiscal_document_preference' => $preference, 'fiscal_error' => null]);
        if ($updated === 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['fiscalEmission' => 'Este pedido já tem uma nota ativa.']);
        }

        $this->fiscalPendingAfterNoteId = (int) $this->order->fiscalNotes()->max('id');
        $this->fiscalEmissionQueuedAt = now()->timestamp;
        IssueFiscalNote::dispatch($this->order->id, $this->fiscalCustomerDocument, auth()->id(), $decision->model);

        $this->showFiscalModal = false;
        session()->flash('status', 'Emissão da '.FiscalEmissionDecision::label($decision->model).' enfileirada.');
    }

    public function refreshFiscalStatus(): void
    {
        $this->order = $this->order->fresh(['activeFiscalNote']);
        if ($this->fiscalPendingAfterNoteId === null) {
            return;
        }
        $latest = $this->order->fiscalNotes()->latest('id')->first();
        $finished = $latest && $latest->id > $this->fiscalPendingAfterNoteId && $latest->status !== 'pending';
        if ($finished || $this->order->fiscal_error || now()->timestamp - ($this->fiscalEmissionQueuedAt ?? 0) >= 900) {
            $this->fiscalPendingAfterNoteId = null;
            $this->fiscalEmissionQueuedAt = null;
        }
    }

    public function render()
    {
        if ($this->fiscalPendingAfterNoteId !== null) {
            $this->refreshFiscalStatus();
        } else {
            $this->order->load('activeFiscalNote');
        }

        return view('livewire.admin.orders.show')
            ->layout('layouts.app', ['title' => "Pedido {$this->order->order_number}"]);
    }
}
