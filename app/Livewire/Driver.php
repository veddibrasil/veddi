<?php

namespace App\Livewire;

use App\Models\DeliveryDriver;
use App\Models\DeliveryRun;
use App\Models\DeliveryRunStop;
use App\Models\Order;
use App\Services\Delivery\DispatchService;
use App\Support\CompanyFeature;
use Livewire\Component;

/**
 * App do entregador (/entregador, PWA): a rota atual, uma parada por vez. Só o usuário com papel
 * Entrega, preso à filial e ligado a um entregador ativo; nunca mostra o telefone inteiro do cliente.
 */
class Driver extends Component
{
    public string $reason = '';

    public string $code = '';

    public static function current(): DeliveryDriver
    {
        $company = app('current.company');
        $user = auth()->user();
        $branchId = $user->lockedBranchId($company);

        abort_unless(
            CompanyFeature::enabled('delivery', $company->id)
                && $user->roleForCompany($company) === 'entrega'
                && $branchId
                && $user->canReachModule($company, 'delivery'),
            403,
        );

        $driver = DeliveryDriver::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('branch_id', $branchId)
            ->where('user_id', $user->id)
            ->where('active', true)
            ->first();

        abort_unless($driver, 403);

        return $driver;
    }

    public function mount(): void
    {
        self::current();
    }

    public function getListeners(): array
    {
        return ['echo-private:App.Models.User.'.auth()->id().',DeliveryAssigned' => '$refresh'];
    }

    public function start(): void
    {
        $driver = self::current();

        DeliveryRun::withoutGlobalScopes()
            ->where('company_id', $driver->company_id)
            ->where('branch_id', $driver->branch_id)
            ->where('driver_id', $driver->id)
            ->where('status', 'assigned')
            ->update(['status' => 'in_progress']);
    }

    public function change(int $stop, string $action, DispatchService $service): void
    {
        $this->validate(
            ['reason' => 'nullable|string|max:500', 'code' => 'nullable|digits_between:4,8'],
            ['code.digits_between' => 'O código tem de 4 a 8 números.'],
        );

        $service->advanceStop(self::current(), $stop, $action, $this->reason, $this->code, auth()->id());

        $this->reset('code', 'reason');
    }

    public function render()
    {
        $driver = self::current();

        $run = DeliveryRun::withoutGlobalScopes()
            ->where('company_id', $driver->company_id)
            ->where('branch_id', $driver->branch_id)
            ->where('driver_id', $driver->id)
            ->whereIn('status', DeliveryRun::OPEN_STATUSES)
            ->first();

        $stops = $run
            ? DeliveryRunStop::withoutGlobalScopes()
                ->where('company_id', $driver->company_id)
                ->where('delivery_run_id', $run->id)
                ->whereIn('status', DeliveryRunStop::OPEN_STATUSES)
                ->orderBy('sequence')
                ->get()
            : collect();

        $orders = Order::withoutGlobalScopes()
            ->where('company_id', $driver->company_id)
            ->where('branch_id', $driver->branch_id)
            ->whereIn('id', $stops->pluck('order_id'))
            ->with(['customer', 'deliveryAddressRecord'])
            ->get()
            ->keyBy('id');

        return view('livewire.driver', [
            'd' => $driver,
            'run' => $run,
            'stops' => $stops,
            'orders' => $orders,
        ])->layout('layouts.operations', ['title' => 'Entregas', 'scope' => 'entregador']);
    }

    /** Endereço completo para o entregador (rua, número, complemento, bairro, cidade). */
    public function addressOf(Order $order): string
    {
        $record = $order->deliveryAddressRecord ?? $order->customer?->addressRecord;

        if (! $record) {
            return 'Endereço não informado';
        }

        return implode(', ', array_filter([
            trim($record->line1.' '.$record->number),
            $record->complement,
            $record->neighborhood,
            $record->city,
        ]));
    }
}
