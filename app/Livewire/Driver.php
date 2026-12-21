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

    /** Confirmação da última ação (a rota some da tela quando a última parada fecha). */
    public string $notice = '';

    public static function current(): DeliveryDriver
    {
        abort_unless(app()->bound('current.company'), 403);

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
        $this->notice = '';
        $driver = self::current();
        $stopRecord = DeliveryRunStop::withoutGlobalScopes()
            ->where('company_id', $driver->company_id)
            ->find($stop);
        $orderClosed = $stopRecord && Order::withoutGlobalScopes()
            ->where('company_id', $driver->company_id)
            ->where('branch_id', $driver->branch_id)
            ->whereKey($stopRecord->order_id)
            ->value('status') === 'cancelled';

        if ($action === 'delivered' && ! $orderClosed) {
            $this->validate(
                ['code' => 'nullable|digits_between:4,8'],
                ['code.digits_between' => 'O código tem de 4 a 8 números.'],
            );
        } elseif ($action === 'failed') {
            $this->validate(['reason' => 'nullable|string|max:500']);
        }

        $service->advanceStop(
            $driver,
            $stop,
            $action,
            $action === 'failed' ? $this->reason : null,
            ($action === 'delivered' && ! $orderClosed) ? $this->code : null,
            auth()->id(),
        );

        if ($action !== 'arrive') {
            $this->reset('code', 'reason');
        }

        $this->notice = match (true) {
            $orderClosed => 'Retorno do pedido cancelado registrado.',
            $action === 'delivered' => 'Entrega registrada.',
            $action === 'failed' => 'A loja foi avisada do problema.',
            default => 'Chegada registrada.',
        };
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
            ->with(['customer.addressRecord', 'deliveryAddressRecord'])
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

    /** Link do Google Maps quando há endereço ou coordenadas reais. */
    public function mapsUrlOf(Order $order): ?string
    {
        $record = $order->deliveryAddressRecord ?? $order->customer?->addressRecord;

        if (! $record) {
            return null;
        }

        if ($record->latitude !== null && $record->longitude !== null) {
            return 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($record->latitude.','.$record->longitude);
        }

        $address = $this->addressOf($order);

        return $address !== 'Endereço não informado'
            ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($address)
            : null;
    }

    /**
     * Telefone real do cliente (evita extrair dígitos de hashes internos de 99Food/Keeta).
     *
     * @return array{digits: string, last4: string, localizer: ?string}|null
     */
    public function contactPhoneOf(Order $order): ?array
    {
        $raw = $order->isMarketplaceOrder()
            ? $order->marketplaceDetails()?->customerPhone()
            : $order->customer?->phone;

        if (! is_string($raw) || str_contains($raw, ':') || $raw === 'pdv-guest') {
            return null;
        }

        $digits = preg_replace('/\D/', '', $raw) ?? '';
        if (strlen($digits) < 8) {
            return null;
        }

        return [
            'digits' => $digits,
            'last4' => substr($digits, -4),
            'localizer' => $order->isMarketplaceOrder() ? $order->marketplaceDetails()?->phoneLocalizer() : null,
        ];
    }
}
