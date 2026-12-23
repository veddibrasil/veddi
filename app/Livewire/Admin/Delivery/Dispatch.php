<?php

namespace App\Livewire\Admin\Delivery;

use App\Livewire\Admin\Concerns\EmbeddedInSetup;
use App\Models\Branch;
use App\Models\DeliveryDriver;
use App\Models\DeliveryDriverSettlement;
use App\Models\DeliveryRun;
use App\Models\DeliveryRunStop;
use App\Models\Order;
use App\Services\Delivery\DispatchService;
use App\Services\Delivery\DriverSettlementService;
use App\Support\CompanyFeature;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Despacho (N3 fase 1): pedidos prontos → romaneio → entregador. Também cadastra entregadores,
 * trata ocorrências e fecha o acerto. Só filiais com o módulo `delivery`.
 */
class Dispatch extends Component
{
    use EmbeddedInSetup;

    #[Url(as: 'filial')]
    public int $branchId = 0;

    public int $driverId = 0;

    /** @var array<int, int|string> */
    public array $ids = [];

    /** Vales por entregador, em reais digitados ("10,50"). */
    public array $advances = [];

    public array $form = [];

    #[Locked]
    public ?int $editingDriverId = null;

    public function mount(?int $initialBranchId = null): void
    {
        $this->authorizeScreen();
        $this->resetForm();

        $branches = $this->branches();
        if ($initialBranchId && $branches->contains('id', $initialBranchId)) {
            $this->branchId = $initialBranchId;
        } elseif (! $branches->contains('id', $this->branchId)) {
            $this->branchId = $this->defaultBranchId($branches);
        }
    }

    /** Última filial usada nesta sessão; senão a que tem rota na rua; senão a primeira. */
    private function defaultBranchId(Collection $branches): int
    {
        $remembered = (int) session('dispatch.branch_id', 0);
        if ($branches->contains('id', $remembered)) {
            return $remembered;
        }

        $busiest = DeliveryRun::whereIn('branch_id', $branches->pluck('id'))
            ->whereIn('status', DeliveryRun::OPEN_STATUSES)
            ->selectRaw('branch_id, count(*) as total')
            ->groupBy('branch_id')
            ->orderByDesc('total')
            ->value('branch_id');

        return (int) ($busiest ?: ($branches->first()?->id ?? 0));
    }

    public function getListeners(): array
    {
        if (! app()->bound('current.company')) {
            return [];
        }

        return [
            'echo-private:orders.'.app('current.company')->id.',OrderStatusUpdated' => '$refresh',
        ];
    }

    public function updatedBranchId(): void
    {
        session(['dispatch.branch_id' => $this->branchId]);
        $this->reset('driverId', 'ids', 'advances', 'editingDriverId', 'externalQuote', 'externalQuoteOrderId');
        $this->resetForm();
        $this->resetErrorBag();
    }

    public function suggestGroup(DispatchService $service): void
    {
        $this->ids = array_map('strval', $service->suggest($service->readyOrders($this->branch())));
    }

    public function sendRun(DispatchService $service): void
    {
        $this->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.DispatchService::MAX_STOPS],
            'ids.*' => ['integer', 'distinct'],
            'driverId' => ['required', 'integer', 'min:1'],
        ], [
            'ids.required' => 'Marque os pedidos que vão sair.',
            'ids.max' => 'Uma rota leva no máximo '.DispatchService::MAX_STOPS.' pedidos.',
            'driverId.min' => 'Escolha o entregador.',
        ]);

        $run = $service->dispatch($this->branch(), $this->driverId, array_map('intval', $this->ids), auth()->id());

        $this->reset('ids', 'driverId');
        session()->flash('status', 'Rota enviada com '.$run->stops()->count().' entrega(s).');
    }

    /** Entregador avulso (sem app): o despacho registra a entrega. */
    public function completeStop(int $driverId, int $stopId, DispatchService $service): void
    {
        $driver = $this->drivers()->whereNull('user_id')->findOrFail($driverId);
        $service->advanceStop($driver, $stopId, 'delivered', userId: auth()->id());

        $stop = DeliveryRunStop::withoutGlobalScopes()
            ->where('company_id', $driver->company_id)
            ->find($stopId);

        session()->flash('status', $stop?->status === 'failed'
            ? 'Pedido cancelado registrado como ocorrência.'
            : 'Entrega confirmada.');
    }

    /** Entregador avulso (sem app): o despacho registra ocorrência quando não houve entrega. */
    public function failStop(int $driverId, int $stopId, DispatchService $service): void
    {
        $driver = $this->drivers()->whereNull('user_id')->findOrFail($driverId);
        $service->advanceStop($driver, $stopId, 'failed', 'Não entregue (registrado pelo despacho).', userId: auth()->id());
        session()->flash('status', 'Ocorrência registrada. Trate ou devolva à fila abaixo.');
    }

    /** Contingência administrativa: libera entregador com app travado em rota (ex.: sem bateria/sinal). */
    public function forceFailStop(int $driverId, int $stopId, DispatchService $service): void
    {
        $driver = $this->drivers()->whereNotNull('user_id')->findOrFail($driverId);
        $service->advanceStop($driver, $stopId, 'failed', 'Encerrada pelo despacho (contingência).', userId: auth()->id());
        session()->flash('status', 'Parada encerrada por contingência. Trate ou devolva à fila abaixo.');
    }

    public function resolveFailure(int $stopId, bool $requeue, DispatchService $service): void
    {
        $requeued = $service->resolveFailure($this->branch(), $stopId, $requeue, auth()->id());
        session()->flash('status', $requeued ? 'Pedido devolvido para a fila de prontos.' : 'Ocorrência marcada como tratada.');
    }

    public function saveDriver(): void
    {
        $branch = $this->branch();

        $data = $this->validate([
            'form.name' => ['required', 'string', 'max:100'],
            'form.phone' => ['required', 'string', 'max:22'],
            'form.vehicle_type' => ['required', Rule::in(array_keys(DeliveryDriver::VEHICLES))],
            'form.user_id' => ['nullable', 'integer'],
            'form.payout_model' => ['required', Rule::in(array_keys(DeliveryDriver::PAYOUT_MODELS))],
            'form.payout_fixed' => ['nullable', 'string', 'max:12'],
            'form.payout_per_delivery' => ['nullable', 'string', 'max:12'],
            'form.payout_per_km' => ['nullable', 'string', 'max:12'],
        ], [], [
            'form.name' => 'nome', 'form.phone' => 'telefone',
        ])['form'];

        $phoneDigits = preg_replace('/\D/', '', (string) $data['phone']);
        if (strlen($phoneDigits) < 10 || strlen($phoneDigits) > 13) {
            $this->addError('form.phone', 'Informe o telefone com DDD (10 ou 11 dígitos).');

            return;
        }

        $userId = $data['user_id'] ? (int) $data['user_id'] : null;
        if ($userId && ! $this->entregaUsers()->contains('id', $userId)) {
            abort(403);
        }

        $duplicate = $userId && DeliveryDriver::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('user_id', $userId)
            ->when($this->editingDriverId, fn ($q) => $q->whereKeyNot($this->editingDriverId))
            ->exists();
        if ($duplicate) {
            $this->addError('form.user_id', 'Este usuário já está ligado a outro entregador.');

            return;
        }

        $activeFields = match ($data['payout_model']) {
            'shift_fixed' => ['payout_fixed'],
            'per_delivery' => ['payout_per_delivery'],
            'per_km' => ['payout_per_km'],
            default => ['payout_fixed', 'payout_per_delivery', 'payout_per_km'],
        };

        $amounts = [
            'payout_fixed_cents' => 0,
            'payout_per_delivery_cents' => 0,
            'payout_per_km_cents' => 0,
        ];
        foreach ($activeFields as $field) {
            try {
                $amounts[$field.'_cents'] = max(0, Money::toCents($data[$field] ?: 0));
            } catch (InvalidArgumentException) {
                $this->addError('form.'.$field, 'Valor inválido. Use o formato 7,50.');

                return;
            }
        }

        $attributes = [
            'name' => trim($data['name']),
            'phone' => $data['phone'],
            'vehicle_type' => $data['vehicle_type'],
            'user_id' => $userId,
            'payout_model' => $data['payout_model'],
        ] + $amounts;

        if ($this->editingDriverId) {
            $driver = $this->drivers()->findOrFail($this->editingDriverId);
            if ($driver->status === 'on_route' && $driver->user_id !== $userId) {
                $this->addError('form.user_id', 'Conclua a rota atual antes de trocar o usuário do app deste entregador.');

                return;
            }
            $driver->update($attributes);
            session()->flash('status', 'Entregador atualizado.');
        } else {
            DeliveryDriver::create($attributes + [
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'active' => true,
                'status' => 'available',
            ]);
            session()->flash('status', 'Entregador cadastrado.');
        }

        $this->editingDriverId = null;
        $this->resetForm();
        $this->returnToSetup();
    }

    public function editDriver(int $id): void
    {
        $driver = $this->drivers()->findOrFail($id);
        $this->resetErrorBag();
        $this->editingDriverId = $driver->id;
        $this->form = [
            'name' => $driver->name,
            'phone' => $driver->phone,
            'vehicle_type' => $driver->vehicle_type,
            'user_id' => $driver->user_id ? (string) $driver->user_id : '',
            'payout_model' => $driver->payout_model,
            'payout_fixed' => $this->reais($driver->payout_fixed_cents),
            'payout_per_delivery' => $this->reais($driver->payout_per_delivery_cents),
            'payout_per_km' => $this->reais($driver->payout_per_km_cents),
        ];
        $this->dispatch('scroll-to-driver-form');
    }

    public function cancelEdit(): void
    {
        $this->editingDriverId = null;
        $this->resetForm();
        $this->resetErrorBag();
    }

    public function toggleDriver(int $id): void
    {
        $driver = $this->drivers()->findOrFail($id);

        if ($driver->active && $driver->status === 'on_route') {
            $this->addError('drivers', 'Este entregador está em rota. Conclua a rota antes de desativar.');

            return;
        }

        $driver->update(['active' => ! $driver->active, 'status' => 'available']);
    }

    public function closeShift(int $driverId, DriverSettlementService $service): void
    {
        $driver = $this->drivers()->findOrFail($driverId);

        try {
            $advances = Money::toCents($this->advances[$driverId] ?? 0);
        } catch (InvalidArgumentException) {
            $this->addError('advances.'.$driverId, 'Valor inválido. Use o formato 10,00.');

            return;
        }

        try {
            $settlement = $service->settle($driver, $advances, auth()->id());
        } catch (ValidationException $e) {
            $this->addError('advances.'.$driverId, collect($e->errors())->flatten()->first());

            return;
        }

        if (! $settlement) {
            $this->addError('advances.'.$driverId, 'Nenhuma rota concluída sem acerto para este entregador.');

            return;
        }

        unset($this->advances[$driverId]);

        $company = app('current.company');
        $branch = $this->branch();
        $expectsFinance = $company->hasFinanceModule() && $branch->hasModule('finance');

        if ($expectsFinance && $settlement->net_cents > 0 && ! $settlement->finance_entry_id) {
            session()->flash('error', 'Acerto de '.$driver->name.' fechado ('.Money::format($settlement->net_cents).'), mas não foi possível lançar no Financeiro (verifique se o mês está fechado).');

            return;
        }

        session()->flash('status', 'Acerto de '.$driver->name.' fechado: '.Money::format($settlement->net_cents).' a pagar.');
    }

    public function render(DispatchService $service)
    {
        $branches = $this->branches();
        $branch = $branches->firstWhere('id', $this->branchId);

        if (! $branch) {
            return view('livewire.admin.delivery.dispatch', ['branch' => null, 'branches' => $branches])
                ->layout('layouts.app', ['title' => 'Despacho']);
        }

        $orders = $service->readyOrders($branch);
        $readyIds = $orders->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->ids = array_values(array_intersect(array_map('strval', $this->ids), $readyIds));
        $drivers = $this->drivers()->with('user:id,name')->orderByDesc('active')->orderBy('name')->get();

        $openRuns = DeliveryRun::where('branch_id', $branch->id)
            ->whereIn('status', DeliveryRun::OPEN_STATUSES)
            ->with(['stops.order.deliveryAddressRecord', 'stops.order.customer.addressRecord'])
            ->oldest('dispatched_at')
            ->get();

        $failures = DeliveryRunStop::where('status', 'failed')
            ->whereNull('resolved_at')
            ->whereIn('delivery_run_id', DeliveryRun::where('branch_id', $branch->id)->select('id'))
            ->with(['order', 'run.driver:id,name'])
            ->latest('updated_at')
            ->limit(50)
            ->get();

        $pending = DeliveryRun::where('branch_id', $branch->id)
            ->where('status', 'completed')
            ->whereNull('settlement_id')
            ->selectRaw('driver_id, count(*) as runs, sum(driver_fee_cents) as fees')
            ->groupBy('driver_id')
            ->get()
            ->keyBy('driver_id');

        $settlements = DeliveryDriverSettlement::where('branch_id', $branch->id)
            ->with('driver:id,name')
            ->latest()
            ->limit(10)
            ->get();

        $hasFinanceModule = app('current.company')->hasFinanceModule() && $branch->hasModule('finance');

        return view('livewire.admin.delivery.dispatch', [
            'branch' => $branch,
            'branches' => $branches,
            'orders' => $orders,
            'drivers' => $drivers,
            'openRuns' => $openRuns,
            'failures' => $failures,
            'pending' => $pending,
            'settlements' => $settlements,
            'users' => $this->entregaUsers(),
            'canSuggest' => count($service->suggest($orders)) > 1,
            'hasFinanceModule' => $hasFinanceModule,
            'externalEnabled' => \App\Services\Delivery\ExternalDeliveryService::enabledFor((int) $branch->company_id),
            'externalDeliveries' => \App\Models\ExternalDelivery::withoutGlobalScopes()
                ->where('company_id', $branch->company_id)
                ->where('branch_id', $branch->id)
                ->whereIn('status', \App\Models\ExternalDelivery::ACTIVE_STATUSES)
                ->with('order')
                ->latest('id')
                ->limit(20)
                ->get(),
            'canManageBilling' => auth()->user()->isCompanyAdmin(app('current.company')),
        ])->layout('layouts.app', ['title' => 'Despacho']);
    }

    public function orderLabel(?Order $order): string
    {
        return $order ? $order->displayNumber() : 'Pedido removido';
    }

    /** Cotação aberta de entrega sob demanda (N3 fase 2). */
    #[Locked]
    public ?array $externalQuote = null;

    #[Locked]
    public ?int $externalQuoteOrderId = null;

    public function cancelExternalQuote(): void
    {
        $this->externalQuote = null;
        $this->externalQuoteOrderId = null;
    }

    public function quoteExternalDelivery(int $orderId, \App\Services\Delivery\ExternalDeliveryService $service): void
    {
        $this->authorizeScreen();
        $branch = $this->branch();
        $order = \App\Models\Order::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->where('status', 'ready')
            ->where('order_type', 'delivery')
            ->find($orderId);

        if (! $order) {
            $this->addError('ids', 'Este pedido não está mais pronto para entrega.');

            return;
        }

        try {
            $this->externalQuote = $service->quote($order);
            $this->externalQuoteOrderId = $order->id;
        } catch (\RuntimeException) {
            $this->addError('ids', 'Não foi possível cotar o entregador parceiro agora. Tente de novo ou use um entregador próprio.');
        }
    }

    public function confirmExternalDelivery(\App\Services\Delivery\ExternalDeliveryService $service): void
    {
        $this->authorizeScreen();
        if (! $this->externalQuote || ! $this->externalQuoteOrderId) {
            return;
        }

        $branch = $this->branch();
        $order = \App\Models\Order::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->findOrFail($this->externalQuoteOrderId);

        try {
            $service->request($order, (string) $this->externalQuote['quote_id'], (int) $this->externalQuote['fee_cents']);
        } catch (\RuntimeException) {
            $this->addError('ids', 'O parceiro não aceitou a solicitação. Faça uma nova cotação ou use um entregador próprio.');

            return;
        }
        $this->externalQuote = null;
        $this->externalQuoteOrderId = null;
        session()->flash('status', "Entregador parceiro solicitado para o pedido {$order->displayNumber()}.");
    }

    public function cancelExternalDelivery(int $id, \App\Services\Delivery\ExternalDeliveryService $service): void
    {
        $this->authorizeScreen();
        $branch = $this->branch();
        $delivery = \App\Models\ExternalDelivery::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->findOrFail($id);

        $service->cancel($delivery);
        session()->flash('status', 'Entrega parceira cancelada. Se o pedido ainda estiver na rua, trate-o em Pedidos.');
    }

    private function authorizeScreen(): void
    {
        abort_unless(app()->bound('current.company'), 403);

        $company = app('current.company');
        $user = auth()->user();

        abort_unless(
            CompanyFeature::enabled('delivery', $company->id)
                && $user->canAccessDashboard($company)
                && $user->hasPermission('orders.update', $company),
            403,
        );
    }

    /** @return Collection<int, Branch> filiais do usuário com o módulo Entregas */
    private function branches(): Collection
    {
        $this->authorizeScreen();
        $company = app('current.company');

        return Branch::where('company_id', $company->id)
            ->where('active', true)
            ->when(auth()->user()->lockedBranchId($company), fn ($q, $id) => $q->whereKey($id))
            ->withModule('delivery')
            ->orderBy('name')
            ->get();
    }

    private function branch(): Branch
    {
        $branch = $this->branches()->firstWhere('id', $this->branchId);
        abort_unless($branch, 403);

        return $branch;
    }

    private function drivers()
    {
        return DeliveryDriver::where('branch_id', $this->branch()->id);
    }

    /** Usuários com o papel Entrega nesta filial (os que podem abrir o app do entregador). */
    private function entregaUsers(): Collection
    {
        return app('current.company')->users()
            ->wherePivot('role', 'entrega')
            ->wherePivot('branch_id', $this->branchId)
            ->orderBy('name')
            ->get(['users.id', 'users.name']);
    }

    private function resetForm(): void
    {
        $this->form = [
            'name' => '',
            'phone' => '',
            'vehicle_type' => 'moto',
            'user_id' => '',
            'payout_model' => 'per_delivery',
            'payout_fixed' => '',
            'payout_per_delivery' => '',
            'payout_per_km' => '',
        ];
    }

    private function reais(int $cents): string
    {
        return $cents ? number_format($cents / 100, 2, ',', '.') : '';
    }
}
