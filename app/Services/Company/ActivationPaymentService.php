<?php

namespace App\Services\Company;

use App\Contracts\AsaasServiceInterface;
use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Enums\Plan;
use App\Exceptions\CardPaymentDeclinedException;
use App\Models\Company;
use App\Models\Subscription;
use Illuminate\Support\Facades\Cache;

/**
 * Pagamento inicial (taxa de ativação + 1º mês) no cartão. Usado pelo /cadastro e pela tela de
 * Assinatura de quem saiu do cadastro sem pagar.
 */
class ActivationPaymentService
{
    public function __construct(
        private AsaasServiceInterface $asaas,
        private SubscriptionBillingService $billing,
        private CompanyService $companies,
    ) {}

    /** Valor cobrado hoje, calculado no servidor a partir do plano gravado. */
    public static function amountFor(?Plan $plan): float
    {
        $monthly = $plan?->hasMonthlySubscription() ? $plan->monthlyPrice() : 0.0;

        return ($plan?->setupFee() ?? 99.00) + $monthly;
    }

    /** Só empresa que nunca pagou a ativação: nunca reativa nem troca assinatura de BLOCKED/ACTIVE. */
    public static function isAwaitingActivation(Company $company): bool
    {
        return $company->status === 'PENDING_PAYMENT'
            && $company->setup_fee_paid_at === null
            && $company->plan !== Plan::Free
            && $company->asaas_customer_id !== null;
    }

    /**
     * @return bool false quando outra tentativa está em andamento ou a empresa já não espera pagamento
     *
     * @throws CardPaymentDeclinedException
     */
    public function payByCard(Company $company, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo): bool
    {
        // Duas abas (cadastro e Assinatura) não podem cobrar a mesma ativação duas vezes.
        $lock = Cache::lock("activation-payment:{$company->id}", 120);

        if (! $lock->get()) {
            return false;
        }

        try {
            $company->refresh();

            if (! self::isAwaitingActivation($company)) {
                return false;
            }

            $this->charge($company, $creditCard, $holderInfo);

            return true;
        } finally {
            $lock->release();
        }
    }

    private function charge(Company $company, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo): void
    {
        $plan = $company->plan;
        $amount = self::amountFor($plan);
        $description = $plan?->hasMonthlySubscription()
            ? "Ativação + 1º mês ({$plan->label()}) — {$company->name}"
            : "Taxa de ativação — {$plan?->label()} — {$company->name}";

        $subscription = null;

        if ($plan?->hasMonthlySubscription()) {
            // Assinatura antes da cobrança: se o cartão for recusado em qualquer dos dois
            // passos, nada fica cobrado (antes a taxa era cobrada e a assinatura recusada
            // depois, deixando a empresa paga, pendente e sem como tentar de novo).
            ['subscription' => $subscription, 'charge' => $charge] = $this->billing->subscribeThenCharge(
                company: $company,
                plan: $plan,
                extra: AddonModulePricing::extraFor($company),
                chargeAmount: $amount,
                description: $description,
                externalReference: "setup_fee_{$company->id}",
                creditCard: $creditCard,
                holderInfo: $holderInfo,
            );
        } else {
            $charge = $this->asaas->createCreditCardCharge(
                customerId: $company->asaas_customer_id,
                amount: $amount,
                description: $description,
                externalReference: "setup_fee_{$company->id}",
                creditCard: $creditCard,
                holderInfo: $holderInfo,
            );

            if (($charge['status'] ?? '') !== 'CONFIRMED') {
                throw CardPaymentDeclinedException::fromCharge($charge);
            }
        }

        // Tudo numa gravação só: o webhook da taxa usa asaas_subscription_id para não
        // criar uma segunda assinatura.
        $company->update(array_merge([
            'asaas_setup_charge_id' => $charge['id'],
            'setup_fee_paid_at' => now(),
        ], $subscription ? [
            'asaas_subscription_id' => $subscription['id'],
            'subscription_payment_method' => 'CREDIT_CARD',
        ] : []));
        $company->saveAsaasCreditCardFromCharge($charge);

        if ($subscription) {
            Subscription::create([
                'company_id' => $company->id,
                'asaas_subscription_id' => $subscription['id'],
                'plan' => $plan->value,
                'status' => 'active',
                'amount' => $subscription['value'],
                'billing_cycle' => 'MONTHLY',
                'next_due_date' => $subscription['nextDueDate'],
            ]);
        }

        $this->companies->activate($company);
    }
}
