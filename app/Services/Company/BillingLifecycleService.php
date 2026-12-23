<?php

namespace App\Services\Company;

use App\Contracts\AsaasServiceInterface;
use App\Mail\BillingNotice;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\Subscription;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Prazos da assinatura que ninguém dispara por webhook: fim do teste grátis e do ciclo de quem
 * cancelou. Roda de hora em hora (companies:enforce-billing-status) e é idempotente: o status
 * barra a repetição da suspensão e companies.billing_notices a dos avisos.
 */
class BillingLifecycleService
{
    private const REMINDER_DAYS = 2;

    public function __construct(private AsaasServiceInterface $asaas) {}

    /**
     * @return array{announced: int, reminded: int, expired: int, cancelled: int, setup_fees_charged: int}
     */
    public function run(): array
    {
        return [
            'announced' => $this->announceFreePlanEnd(),
            'reminded' => $this->remindTrialEnding(),
            'expired' => $this->expireTrials(),
            'cancelled' => $this->finishCancellations(),
            'setup_fees_charged' => $this->chargeDeferredSetupFees(),
        ];
    }

    /** Cobra a taxa de ativação única de contas que ativaram com carência de D+7. */
    private function chargeDeferredSetupFees(): int
    {
        $companies = Company::query()
            ->whereIn('status', ['ACTIVE', 'OVERDUE'])
            ->whereNotNull('setup_fee_due_at')
            ->where('setup_fee_due_at', '<=', now())
            ->whereNull('setup_fee_paid_at')
            ->whereNull('cancels_at')
            ->whereNotNull('asaas_subscription_id')
            ->get();

        $charged = 0;
        $activation = app(ActivationPaymentService::class);

        foreach ($companies as $company) {
            try {
                $outcome = $activation->chargeDeferredSetupFee($company);
                if (in_array($outcome, ['charged', 'already_paid'], true)) {
                    $charged++;
                }
            } catch (\Throwable $e) {
                Log::channel('payments')->warning('Falha temporária ao cobrar taxa de ativação D+7 — será tentada no próximo ciclo', [
                    'company_id' => $company->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $charged;
    }

    /** Avisa quem estava no plano Grátis (marcado pela migration). */
    private function announceFreePlanEnd(): int
    {
        $companies = Company::query()
            ->whereNotNull('trial_ends_at')
            ->whereNotNull('billing_notices')
            ->get()
            ->filter(fn (Company $company) => array_key_exists('free_ended', $company->billing_notices)
                && $company->billing_notices['free_ended'] === null);

        foreach ($companies as $company) {
            $this->notify(
                $company,
                'free_ended',
                'O plano Grátis acabou',
                "Sua loja passou para o plano {$company->plan->label()}. Faça o primeiro pagamento até {$company->trial_ends_at->format('d/m')}, sem taxa de ativação, para continuar vendendo.",
            );
        }

        return $companies->count();
    }

    private function remindTrialEnding(): int
    {
        $companies = Company::query()
            ->whereIn('status', ['ACTIVE', 'OVERDUE'])
            ->where('trial_ends_at', '>', now())
            ->where('trial_ends_at', '<=', now()->addDays(self::REMINDER_DAYS))
            ->get()
            ->reject(fn (Company $company) => isset($company->billing_notices['trial_ending']));

        foreach ($companies as $company) {
            $this->notify(
                $company,
                'trial_ending',
                'Seu teste grátis está acabando',
                "O teste termina em {$company->trial_ends_at->format('d/m \à\s H:i')}. Assine em Assinatura para não interromper a loja.",
            );
        }

        return $companies->count();
    }

    private function expireTrials(): int
    {
        $companies = Company::query()
            ->whereIn('status', ['ACTIVE', 'OVERDUE'])
            ->where('trial_ends_at', '<=', now())
            ->get();

        foreach ($companies as $company) {
            $this->cancelRemainingSubscription($company);

            // trial_ends_at fica: é o que mantém a conta no checkout da primeira assinatura.
            $company->update(['status' => 'PENDING_PAYMENT', 'active' => false, 'overdue_since' => null]);

            $this->notify(
                $company,
                'trial_expired',
                'Teste grátis encerrado',
                'Sua loja está suspensa até o primeiro pagamento. Nada foi apagado: assine em Assinatura para voltar a vender.',
            );

            Log::channel('payments')->info('Teste grátis encerrado sem pagamento', ['company_id' => $company->id]);
        }

        return $companies->count();
    }

    private function finishCancellations(): int
    {
        $companies = Company::query()
            ->whereNotIn('status', ['CANCELLED', 'BLOCKED'])
            ->where('cancels_at', '<=', now())
            ->get();

        foreach ($companies as $company) {
            // cancels_at fica: identifica o ciclo na cobrança de quem voltar.
            $company->update(['status' => 'CANCELLED', 'active' => false, 'overdue_since' => null, 'pending_plan' => null]);

            $this->notify(
                $company,
                'cancelled_'.$company->cancels_at->format('Ymd'),
                'Assinatura encerrada',
                'O período pago terminou e a loja foi suspensa. Seus dados continuam salvos: assine de novo em Assinatura quando quiser.',
            );

            Log::channel('payments')->info('Assinatura cancelada: fim do ciclo pago', ['company_id' => $company->id]);
        }

        return $companies->count();
    }

    /** Quem veio do plano Grátis pode ter uma assinatura só de módulos: sem o plano, ela para. */
    private function cancelRemainingSubscription(Company $company): void
    {
        $subscriptionId = $company->asaas_subscription_id;

        if (! $subscriptionId) {
            return;
        }

        try {
            $this->asaas->cancelSubscription($subscriptionId);
        } catch (\Throwable $e) {
            Log::channel('discord')->error('Teste encerrado: assinatura de módulos não foi cancelada no Asaas — cancelar à mão', [
                'type' => 'payments',
                'company_id' => $company->id,
                'subscription_id' => $subscriptionId,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        Subscription::where('company_id', $company->id)
            ->where('asaas_subscription_id', $subscriptionId)
            ->update(['status' => 'cancelled']);

        $company->update(['asaas_subscription_id' => null]);
    }

    private function notify(Company $company, string $key, string $title, string $message): void
    {
        $company->update(['billing_notices' => array_merge($company->billing_notices ?? [], [$key => now()->toDateTimeString()])]);

        CompanyNotification::create([
            'company_id' => $company->id,
            'type' => 'billing',
            'is_admin_only' => true,
            'title' => $title,
            'subtitle' => $message,
            'link' => route('admin.billing'),
        ]);

        foreach ($company->users()->wherePivot('role', 'company_admin')->get() as $admin) {
            Mail::to($admin->email)->queue(new BillingNotice($admin, $company, $title, $message));
        }
    }
}
