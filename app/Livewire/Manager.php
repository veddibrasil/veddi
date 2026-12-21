<?php

namespace App\Livewire;

use App\Models\ManagerAlert;
use App\Models\ManagerAlertPreference;
use App\Models\Order;
use App\Models\PushSubscription;
use App\Services\Admin\OperationalAlertsService;
use App\Support\CompanyFeature;
use App\Support\Money;
use InvalidArgumentException;
use Livewire\Component;

/**
 * App do gestor (/gestor, PWA, N8): o turno de hoje, o que precisa de ação, preferências de alerta
 * e inscrição do aparelho no Web Push. Só quem abre o dashboard.
 */
class Manager extends Component
{
    public array $prefs = [];

    /** Diferença de caixa em reais digitados ("10,00"). */
    public string $cashDiscrepancy = '';

    public function mount(): void
    {
        $company = $this->company();
        $user = auth()->user();

        $prefs = ManagerAlertPreference::firstOrCreate(
            ['user_id' => $user->id, 'company_id' => $company->id],
            ['branch_id' => $user->lockedBranchId($company)],
        )->refresh();

        $this->prefs = $prefs->only([
            'order_waiting_minutes', 'critical_stock_enabled', 'fiscal_rejected_enabled',
            'sales_drop_pct', 'quiet_hours_start', 'quiet_hours_end',
        ]);
        $this->prefs['critical_stock_enabled'] = (bool) $this->prefs['critical_stock_enabled'];
        $this->prefs['fiscal_rejected_enabled'] = (bool) $this->prefs['fiscal_rejected_enabled'];
        foreach (['quiet_hours_start', 'quiet_hours_end'] as $key) {
            $this->prefs[$key] = substr((string) $this->prefs[$key], 0, 5);
        }
        $this->cashDiscrepancy = number_format($prefs->cash_discrepancy_cents / 100, 2, ',', '.');
    }

    public function save(): void
    {
        $company = $this->company();

        $data = $this->validate([
            'prefs.order_waiting_minutes' => 'required|integer|between:1,180',
            'prefs.critical_stock_enabled' => 'boolean',
            'prefs.fiscal_rejected_enabled' => 'boolean',
            'prefs.sales_drop_pct' => 'required|integer|between:1,100',
            'prefs.quiet_hours_start' => 'nullable|required_with:prefs.quiet_hours_end|date_format:H:i',
            'prefs.quiet_hours_end' => 'nullable|required_with:prefs.quiet_hours_start|date_format:H:i',
            'cashDiscrepancy' => 'required|string|max:12',
        ], [], [
            'prefs.order_waiting_minutes' => 'espera',
            'prefs.sales_drop_pct' => 'queda de vendas',
            'prefs.quiet_hours_start' => 'início do silêncio',
            'prefs.quiet_hours_end' => 'fim do silêncio',
            'cashDiscrepancy' => 'diferença de caixa',
        ]);

        try {
            $cash = Money::toCents($data['cashDiscrepancy']);
        } catch (InvalidArgumentException) {
            $cash = 0;
        }
        if ($cash < 1) {
            $this->addError('cashDiscrepancy', 'Informe a diferença em reais, por exemplo 10,00.');

            return;
        }

        $prefs = $data['prefs'];
        ManagerAlertPreference::where('user_id', auth()->id())->where('company_id', $company->id)->update([
            ...$prefs,
            'cash_discrepancy_cents' => $cash,
            'quiet_hours_start' => $prefs['quiet_hours_start'] ?: null,
            'quiet_hours_end' => $prefs['quiet_hours_end'] ?: null,
            'branch_id' => auth()->user()->lockedBranchId($company),
        ]);

        session()->flash('status', 'Preferências salvas.');
    }

    /** Inscrição do aparelho no Web Push; só endpoints dos serviços de push conhecidos. */
    public function subscribe(array $subscription): void
    {
        abort_unless($this->pushConfigured(), 422);

        $company = $this->company();

        $data = validator($subscription, [
            'endpoint' => ['required', 'url:https', 'max:2048', 'regex:~^https://(?:fcm\.googleapis\.com|(?:[a-z0-9-]+\.)*push\.services\.mozilla\.com|(?:[a-z0-9-]+\.)*push\.apple\.com|(?:[a-z0-9-]+\.)*notify\.windows\.com)/~i'],
            'keys.auth' => 'required|string|max:128',
            'keys.p256dh' => 'required|string|max:256',
        ])->validate();

        $sub = PushSubscription::withoutGlobalScopes()->firstOrNew(['endpoint_hash' => hash('sha256', $data['endpoint'])]);

        // O mesmo aparelho de outro usuário nunca é sequestrado; o próprio usuário pode alternar empresa.
        abort_if($sub->exists && (int) $sub->user_id !== auth()->id(), 403);

        $sub->fill([
            'company_id' => $company->id,
            'user_id' => auth()->id(),
            'endpoint' => $data['endpoint'],
            'auth_token' => $data['keys']['auth'],
            'public_key' => $data['keys']['p256dh'],
            'device_label' => mb_substr(request()->userAgent() ?? 'Web', 0, 120),
            'last_used_at' => now(),
        ])->save();
    }

    public function unsubscribe(string $endpoint): void
    {
        $this->company();

        PushSubscription::withoutGlobalScopes()
            ->where('user_id', auth()->id())
            ->where('endpoint_hash', hash('sha256', $endpoint))
            ->delete();
    }

    public function render(OperationalAlertsService $service)
    {
        $company = $this->company();
        $user = auth()->user();
        $branch = $user->lockedBranchId($company);

        $orders = Order::where('company_id', $company->id)
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->excludingStaffConsumption()
            ->whereDate('created_at', today())
            ->get(['id', 'branch_id', 'status', 'order_type', 'channel', 'created_at', 'total', 'preparing_started_at', 'ready_at', 'dispatched_at', 'delivered_at']);

        $shift = $service->shift($company, $branch, $orders);

        $history = ManagerAlert::where('company_id', $company->id)
            ->where('user_id', $user->id)
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->latest()
            ->limit(15)
            ->get();

        return view('livewire.manager', [
            'shift' => $shift,
            'count' => $orders->whereIn('status', Order::CONFIRMED_STATUSES)->count(),
            'alerts' => $service->alerts($company, $user, $branch, $shift),
            'history' => $history,
            'devices' => PushSubscription::where('company_id', $company->id)->where('user_id', $user->id)->count(),
            'pushConfigured' => $this->pushConfigured(),
        ])->layout('layouts.operations', ['title' => 'Hoje', 'scope' => 'gestor']);
    }

    private function pushConfigured(): bool
    {
        return filled(config('manager.public_key'))
            && filled(config('manager.private_key'))
            && filled(config('manager.subject'));
    }

    private function company()
    {
        abort_unless(app()->bound('current.company'), 403);

        $company = app('current.company');
        $user = auth()->user();

        abort_unless(
            CompanyFeature::enabled('manager', $company->id)
                && $user->canAccessDashboard($company)
                && $user->hasPermission('orders.view', $company),
            403,
        );

        return $company;
    }
}
