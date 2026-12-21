<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\ManagerAlert;
use App\Models\ManagerAlertPreference;
use App\Models\PushSubscription;
use App\Services\Messaging\WebPushService;
use App\Support\CompanyFeature;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Web Push de um alerta do gestor. Uma vez só (`sent_at` com UPDATE condicional); horário de
 * silêncio mantém o alerta no histórico sem tocar o celular; endpoint 404/410 é removido.
 */
class SendManagerPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $companyId, public int $alertId)
    {
        $this->onQueue('default');
    }

    public function handle(WebPushService $service): void
    {
        if (! CompanyFeature::enabled('manager', $this->companyId) || ! config('manager.public_key') || ! config('manager.private_key')) {
            return;
        }

        $pending = ManagerAlert::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->whereKey($this->alertId)
            ->whereNull('sent_at');

        $alert = (clone $pending)->first();
        if (! $alert) {
            return;
        }

        $company = Company::withoutGlobalScopes()->where('active', true)->find($this->companyId);
        $user = $company?->users()->find($alert->user_id);

        // Perdeu o acesso ou mudou de filial depois do alerta: não envia.
        if (! $user || ! $user->canAccessDashboard($company) || ! $user->hasPermission('orders.view', $company)
            || ($user->lockedBranchId($company) !== null && $user->lockedBranchId($company) !== (int) $alert->branch_id)) {
            return;
        }

        $prefs = ManagerAlertPreference::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('user_id', $user->id)
            ->first();

        if (! $prefs || $service->quiet($prefs) || ! $pending->update(['sent_at' => now()])) {
            return;
        }

        $subscriptions = PushSubscription::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('user_id', $user->id)
            ->get();

        foreach ($subscriptions as $subscription) {
            try {
                $status = $service->send($subscription, $alert);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('manager.push_failed', [
                    'company_id' => $this->companyId,
                    'alert_id' => $alert->id,
                    'subscription_id' => $subscription->id,
                    'error' => class_basename($e),
                ]);

                continue;
            }

            if (in_array($status, [404, 410], true)) {
                PushSubscription::withoutGlobalScopes()
                    ->where('company_id', $this->companyId)
                    ->whereKey($subscription->id)
                    ->delete();
            } elseif ($status >= 200 && $status < 300) {
                PushSubscription::withoutGlobalScopes()
                    ->where('company_id', $this->companyId)
                    ->whereKey($subscription->id)
                    ->update(['last_used_at' => now()]);
            }
        }
    }
}
