<?php

namespace App\Livewire\Admin\Delivery;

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
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Despacho (N3 fase 1): pedidos prontos → romaneio → entregador. Também cadastra entregadores,
 * trata ocorrências e fecha o acerto. Só filiais com o módulo `delivery`.
 */
class Dispatch extends Component
{
    #[Url(as: 'filial')]
    public int $branchId = 0;

    public int $driverId = 0;

    /** @var array<int, int|string> */
    public array $ids = [];

    /** Vales por entregador, em reais digitados ("10,50"). */
    public array $advances = [];

    public array $form = [];

    public ?int $editingDriverId = null;

    public function mount(): void
    {
        $this->authorizeScreen();
        $this->resetForm();

        $branches = $this->branches();
        if (! $branches->contains('id', $this->branchId)) {
            $this->branchId = (int) ($branches->first()?->id ?? 0);
        }
    }

    public function updatedBranchId(): void
    {
        $this->reset('driverId', 'ids', 'advances', 'editingDriverId');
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
    }

    public function resolveFailure(int $stopId, bool $requeue, DispatchService $service): void
    {
        $service->resolveFailure($this->branch(), $stopId, $requeue, auth()->id());
        session()->flash('status', $requeue ? 'Pedido devolvido para a fila de prontos.' : 'Ocorrência marcada como tratada.');
    }

    public function saveDriver(): void
    {
        $branch = $this->branch();

        $data = $this->validate([
            'form.name' => ['required', 'string', 'max:100'],
            'form.phone' => ['required', 'regex:/^[0-9+ ()-]{8,22}$/'],
            'form.vehicle_type' => ['required', Rule::in(array_keys(DeliveryDriver::VEHICLES))],
            'form.user_id' => ['nullable', 'integer'],
            'form.payout_model' => ['required', Rule::in(array_keys(DeliveryDriver::PAYOUT_MODELS))],
            'form.payout_fixed' => ['nullable', 'string', 'max:12'],
            'form.payout_per_delivery' => ['nullable', 'string', 'max:12'],
            'form.payout_per_km' => ['nullable', 'string', 'max:12'],
        ], [
            'form.phone.regex' => 'Informe o telefone com DDD, só números.',
        ], [
            'form.name' => 'nome', 'form.phone' => 'telefone',
        ])['form'];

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

        $amounts = [];
        foreach (['payout_fixed', 'payout_per_delivery', 'payout_per_km'] as $field) {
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
            $this->drivers()->findOrFail($this->editingDriverId)->update($attributes);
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
    }

    public function editDriver(int $id): void
    {
        $driver = $this->drivers()->findOrFail($id);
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
        $drivers = $this->drivers()->with('user:id,name')->orderByDesc('active')->orderBy('name')->get();

        $openRuns = DeliveryRun::where('branch_id', $branch->id)
            ->whereIn('status', DeliveryRun::OPEN_STATUSES)
            ->with('stops.order')
            ->oldest('dispatched_at')
            ->get();

        $failures = DeliveryRunStop::where('status', 'failed')
            ->whereNull('resolved_at')
            ->whereIn('delivery_run_id', DeliveryRun::where('branch_id', $branch->id)->select('id'))
            ->with(['order', 'run.driver:id,name'])
            ->latest('updated_at')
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
        ])->layout('layouts.app', ['title' => 'Despacho']);
    }

    public function orderLabel(?Order $order): string
    {
        return $order ? $order->displayNumber() : 'Pedido removido';
    }

    /** Cotação aberta de entrega sob demanda (N3 fase 2). */
    public ?array $externalQuote = null;

    public ?int $externalQuoteOrderId = null;

    public function quoteExternalDelivery(int $orderId, \App\Services\Delivery\ExternalDeliveryService $service): void
    {
        $this->authorizeScreen();
        $branch = $this->branch();
        $order = \App\Models\Order::withoutGlobalScopes()
            ->where('company_id', $branch->company_id)
            ->where('branch_id', $branch->id)
            ->findOrFail($orderId);

        $this->externalQuote = $service->quote($order);
        $this->externalQuoteOrderId = $order->id;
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

        $service->request($order, (string) $this->externalQuote['quote_id'], (int) $this->externalQuote['fee_cents']);
        $this->externalQuote = null;
        $this->externalQuoteOrderId = null;
        session()->flash('status', "Entregador parceiro solicitado para o pedido {$order->displayNumber()}.");
    }

    private function authorizeScreen(): void
    {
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
