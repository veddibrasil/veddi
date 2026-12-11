<?php

namespace App\Jobs;

use App\Contracts\AsaasServiceInterface;
use App\Exceptions\AsaasCircuitOpenException;
use App\Models\Company;
use App\Models\Subscription;
use App\Services\Company\ActivationPaymentService;
use App\Services\Company\AddonModulePricing;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CreateAsaasSubscription implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public array $backoff = [60, 300, 900];

    public int $uniqueFor = 3600;

    public function uniqueId(): string
    {
        return (string) $this->company->id;
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(24);
    }

    public function __construct(
        public Company $company,
        public ?string $nextDueDate = null,
        /** Disparado pela taxa de ativação: o checkout no cartão pode já ter criado a assinatura no Asaas. */
        public bool $fromActivation = false,
    ) {
        $this->onQueue('default');
    }

    public function handle(AsaasServiceInterface $asaasService): void
    {
        if (! $this->company->asaas_customer_id) {
            Log::channel('discord')->error('CreateAsaasSubscription: empresa sem asaas_customer_id', [
                'type' => 'payments',
                'company_id' => $this->company->id,
            ]);

            return;
        }

        // Checkout da ativação ainda rodando: espera ele terminar antes de decidir criar.
        if ($this->fromActivation) {
            $lock = Cache::lock(ActivationPaymentService::lockKey($this->company), 30);

            if (! $lock->get()) {
                $this->release(60);

                return;
            }

            $lock->release();
            $this->company->refresh();
        }

        // Todo fluxo que despacha este job zera asaas_subscription_id antes. Se ele voltou
        // preenchido, o checkout no cartão criou a assinatura enquanto o job esperava na
        // fila (webhook da taxa chegando antes da gravação): criar outra cobraria em dobro.
        if ($this->company->asaas_subscription_id) {
            Log::channel('payments')->info('CreateAsaasSubscription ignorado: empresa já tem assinatura', [
                'company_id' => $this->company->id,
                'asaas_subscription_id' => $this->company->asaas_subscription_id,
            ]);

            return;
        }

        // Cancelada ou ainda em teste não tem mensalidade: um pagamento antigo que liquida
        // depois (cartão, ~30 dias) não pode recriar a assinatura nem desfazer o cancelamento.
        if ($this->company->isCancelled() || $this->company->cancels_at !== null || $this->company->trial_ends_at !== null) {
            Log::channel('payments')->warning('CreateAsaasSubscription ignorado: conta cancelada ou em teste', [
                'company_id' => $this->company->id,
            ]);

            return;
        }

        $plan = $this->company->pending_plan ?? $this->company->plan;
        $billingType = $this->company->subscription_payment_method ?? 'PIX';

        $extra = AddonModulePricing::extraFor($this->company, plan: $plan);
        $extraAmount = $extra['amount'];
        $extraDescription = $extra['description'];

        try {
            // Criada pelo checkout mas sem registro (gravação que falhou): adota em vez de abrir outra mensalidade.
            $result = $this->fromActivation
                ? app(ActivationPaymentService::class)->existingSubscription($this->company)
                : null;

            $result ??= $asaasService->createSubscription(
                $this->company->asaas_customer_id,
                $plan,
                $billingType,
                nextDueDate: $this->nextDueDate,
                extraAmount: $extraAmount,
                extraDescription: $extraDescription,
                creditCardToken: $billingType === 'CREDIT_CARD' ? $this->company->asaas_credit_card_token : null,
                externalReference: $this->fromActivation ? ActivationPaymentService::subscriptionReference($this->company) : null,
            );
        } catch (AsaasCircuitOpenException $e) {
            Log::channel('payments')->warning('Circuit aberto — CreateAsaasSubscription adiado 15 min', [
                'company_id' => $this->company->id,
            ]);
            $this->release(900);

            return;
        }

        $this->company->update(['asaas_subscription_id' => $result['id']]);

        Subscription::create([
            'company_id' => $this->company->id,
            'asaas_subscription_id' => $result['id'],
            'plan' => $this->company->plan,
            'status' => 'active',
            'amount' => $result['value'],
            'billing_cycle' => 'MONTHLY',
            'next_due_date' => $result['nextDueDate'],
        ]);

        Log::channel('payments')->info('Assinatura Asaas criada', [
            'company_id' => $this->company->id,
            'asaas_subscription_id' => $result['id'],
            'amount' => $result['value'],
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::channel('discord')->error('Falha ao criar assinatura Asaas', [
            'type' => 'payments',
            'company_id' => $this->company->id,
            'error' => $exception->getMessage(),
        ]);
    }
}
