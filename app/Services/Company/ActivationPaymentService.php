<?php

namespace App\Services\Company;

use App\Contracts\AsaasServiceInterface;
use App\DTOs\AsaasCustomerDTO;
use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Enums\Plan;
use App\Exceptions\ActivationPendingException;
use App\Exceptions\AsaasCircuitOpenException;
use App\Exceptions\CardPaymentDeclinedException;
use App\Models\Company;
use App\Models\Subscription;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Pagamento inicial (taxa de ativação + 1º mês) no cartão. Usado pelo /cadastro e pela tela de
 * Assinatura de quem saiu do cadastro sem pagar.
 *
 * Nunca cobra duas vezes: antes de cobrar pergunta ao Asaas se esta empresa já tem a cobrança (gravação que
 * falhou, resposta que se perdeu) e reaproveita; a assinatura segue a mesma regra.
 */
class ActivationPaymentService
{
    public function __construct(
        private AsaasServiceInterface $asaas,
        private SubscriptionBillingService $billing,
        private CompanyService $companies,
    ) {}

    /**
     * Referência da cobrança da ativação no Asaas. Quem já pagou uma vez (cancelou e voltou, ou
     * veio do antigo plano grátis) tem uma referência por ciclo: a cobrança antiga, já aprovada,
     * seria reaproveitada e reativaria a conta de graça.
     */
    public static function chargeReference(Company $company): string
    {
        $cycle = $company->setup_fee_paid_at !== null ? ($company->cancels_at ?? $company->trial_ends_at) : null;

        return $cycle ? "activation_{$company->id}_{$cycle->format('Ymd')}" : "setup_fee_{$company->id}";
    }

    /** Referência própria da assinatura: as mensalidades a herdam e não podem passar por taxa de ativação. */
    public static function subscriptionReference(Company $company): string
    {
        return "activation_sub_{$company->id}";
    }

    /** Trava compartilhada com quem cria a assinatura em segundo plano (webhook). */
    public static function lockKey(Company $company): string
    {
        return "activation-payment:{$company->id}";
    }

    /** Valor cobrado hoje: taxa de ativação (só na primeira vez) + 1º mês + módulos ligados. */
    public static function amountFor(Company $company): float
    {
        $plan = $company->plan ?? Plan::Veddi;

        return ($company->setup_fee_paid_at === null ? $plan->setupFee() : 0.0)
            + $plan->monthlyPrice()
            + AddonModulePricing::extraFor($company)['amount'];
    }

    /**
     * Quem precisa pagar pelo checkout da ativação: em teste, teste encerrado, cancelada ou
     * cadastro antigo que nunca pagou. Bloqueada por inadimplência não entra: paga a fatura.
     */
    public static function isAwaitingActivation(Company $company): bool
    {
        if ($company->isBlocked()) {
            return false;
        }

        return $company->trial_ends_at !== null
            || $company->isCancelled()
            || ($company->status === 'PENDING_PAYMENT' && $company->setup_fee_paid_at === null);
    }

    /**
     * Assinatura de ativação que já existe no Asaas e segue valendo, ou null.
     *
     * @return array{id: string, value: float, nextDueDate: ?string}|null
     */
    public function existingSubscription(Company $company): ?array
    {
        foreach ($this->asaas->getSubscriptionsByReference($company->asaas_customer_id, self::subscriptionReference($company)) as $subscription) {
            if (($subscription['status'] ?? null) === 'ACTIVE' && ! ($subscription['deleted'] ?? false)) {
                return [
                    'id' => (string) $subscription['id'],
                    'value' => (float) ($subscription['value'] ?? 0),
                    'nextDueDate' => $subscription['nextDueDate'] ?? null,
                ];
            }
        }

        return null;
    }

    /**
     * @return bool false quando outra tentativa está em andamento ou a empresa já não espera pagamento
     *
     * @throws CardPaymentDeclinedException
     * @throws ActivationPendingException
     */
    public function payByCard(Company $company, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo): bool
    {
        // Duas abas (cadastro e Assinatura) não podem cobrar a mesma ativação duas vezes.
        $lock = Cache::lock(self::lockKey($company), 120);

        if (! $lock->get()) {
            return false;
        }

        try {
            $company->refresh();

            if (! self::isAwaitingActivation($company)) {
                return false;
            }

            $this->pay($company, $creditCard, $holderInfo);

            return true;
        } finally {
            $lock->release();
        }
    }

    private function pay(Company $company, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo): void
    {
        // Empresa criada pelo Super Admin pode chegar aqui sem cliente no Asaas.
        if (! $company->asaas_customer_id) {
            $company->update(['asaas_customer_id' => $this->asaas->findOrCreateCustomer(new AsaasCustomerDTO(
                name: $company->name,
                email: $holderInfo->email,
                cpfCnpj: preg_replace('/\D/', '', (string) ($company->owner_cpf_cnpj ?: $holderInfo->cpfCnpj)),
            ))]);
        }

        // Falha na consulta interrompe aqui: sem saber se já foi cobrado, não se cobra.
        $charge = $this->existingCharge($company);

        if ($charge !== null) {
            Log::channel('payments')->warning('Ativação: cobrança já aprovada no Asaas, reaproveitada sem cobrar de novo', [
                'company_id' => $company->id,
                'charge_id' => $charge['id'],
            ]);

            $subscription = $this->existingSubscription($company) ?? $this->createSubscription($company, $creditCard, $holderInfo);
        } else {
            if (Cache::has($this->unconfirmedKey($company))) {
                throw new ActivationPendingException('Seu pagamento anterior ainda está sendo confirmado. Aguarde alguns minutos antes de tentar de novo.');
            }

            try {
                ['subscription' => $subscription, 'charge' => $charge] = $this->charge($company, $creditCard, $holderInfo);
            } catch (CardPaymentDeclinedException|AsaasCircuitOpenException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                // Conexão ou 5xx: o Asaas pode ter cobrado e ainda não mostrar. Segura novas tentativas por pouco tempo.
                if ($e->getCode() === 0 || $e->getCode() >= 500) {
                    Cache::put($this->unconfirmedKey($company), true, now()->addMinutes(3));
                }

                throw $e;
            }
        }

        $this->persist($company, $charge, $subscription);
    }

    /**
     * Cobrança de ativação já paga (ou em análise) desta empresa no Asaas.
     *
     * @return array<string, mixed>|null
     *
     * @throws ActivationPendingException
     */
    private function existingCharge(Company $company): ?array
    {
        $charges = array_filter(
            $this->asaas->getPaymentsByReference($company->asaas_customer_id, self::chargeReference($company)),
            fn (array $charge) => ! ($charge['deleted'] ?? false) && empty($charge['refunds']),
        );

        foreach ($charges as $charge) {
            if (($charge['status'] ?? null) === 'AWAITING_RISK_ANALYSIS') {
                throw new ActivationPendingException('Seu pagamento está em análise. Assim que for aprovado a conta é ativada; não é preciso pagar de novo.');
            }

            if (! in_array($charge['status'] ?? null, ['CONFIRMED', 'RECEIVED', 'RECEIVED_IN_CASH'], true)) {
                continue;
            }

            // Paga, mas de outro valor (plano mudou no meio): não cobra por cima nem ativa sozinho.
            if ((float) ($charge['value'] ?? 0) < self::amountFor($company) - 0.009) {
                Log::channel('discord')->error('Ativação: cobrança paga com valor diferente do plano — conferir no Asaas', [
                    'type' => 'payments',
                    'company_id' => $company->id,
                    'charge_id' => $charge['id'],
                ]);

                throw new ActivationPendingException('Já existe um pagamento seu em conferência. Fale com o suporte antes de pagar de novo.');
            }

            return $charge;
        }

        return null;
    }

    /**
     * @return array{subscription: array{id: string, value: float, nextDueDate: ?string}, charge: array<string, mixed>}
     *
     * @throws CardPaymentDeclinedException
     */
    private function charge(Company $company, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo): array
    {
        $plan = $company->plan;
        $extra = AddonModulePricing::extraFor($company);
        $label = $company->setup_fee_paid_at === null ? 'Ativação + 1º mês' : '1º mês';
        $description = "{$label} ({$plan->label()}) — {$company->name}";
        if ($extra['description'] !== '') {
            $description .= " + {$extra['description']}";
        }

        // Sobra de tentativa sem cobrança (resposta perdida): sai antes, senão ficariam duas mensalidades.
        if ($orphan = $this->existingSubscription($company)) {
            $this->asaas->cancelSubscription($orphan['id']);
        }

        // Assinatura antes da cobrança: se o cartão for recusado em qualquer dos dois
        // passos, nada fica cobrado (antes a taxa era cobrada e a assinatura recusada
        // depois, deixando a empresa paga, pendente e sem como tentar de novo).
        return $this->billing->subscribeThenCharge(
            company: $company,
            plan: $plan,
            extra: $extra,
            chargeAmount: self::amountFor($company),
            description: $description,
            externalReference: self::chargeReference($company),
            creditCard: $creditCard,
            holderInfo: $holderInfo,
            subscriptionReference: self::subscriptionReference($company),
        );
    }

    /** Assinatura para uma cobrança que já foi paga: o 1º mês está nela, a mensalidade começa no mês seguinte. */
    private function createSubscription(Company $company, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo): array
    {
        $extra = AddonModulePricing::extraFor($company);

        return $this->asaas->createSubscription(
            customerId: $company->asaas_customer_id,
            plan: $company->plan,
            billingType: 'CREDIT_CARD',
            creditCard: $creditCard,
            holderInfo: $holderInfo,
            nextDueDate: now()->addMonthNoOverflow()->toDateString(),
            extraAmount: $extra['amount'],
            extraDescription: $extra['description'],
            externalReference: self::subscriptionReference($company),
        );
    }

    /**
     * Grava tudo ou nada. Se falhar, a cobrança e a assinatura ficam no Asaas e a próxima tentativa (ou o
     * webhook) as reaproveita: nada é estornado nem cobrado de novo.
     */
    private function persist(Company $company, array $charge, array $subscription): void
    {
        // Assinatura só de módulos (conta que veio do plano grátis): sai depois de gravar a nova.
        $previousSubscriptionId = $company->asaas_subscription_id;

        try {
            DB::transaction(function () use ($company, $charge, $subscription) {
                // Tudo numa gravação só: o webhook da taxa usa asaas_subscription_id para não
                // criar uma segunda assinatura.
                $company->update([
                    'asaas_setup_charge_id' => $charge['id'],
                    'setup_fee_paid_at' => $company->setup_fee_paid_at ?? now(),
                    'trial_ends_at' => null,
                    'cancels_at' => null,
                    'pending_plan' => null,
                    'asaas_subscription_id' => $subscription['id'],
                    'subscription_payment_method' => 'CREDIT_CARD',
                ]);
                $company->saveAsaasCreditCardFromCharge($charge);

                Subscription::updateOrCreate(
                    ['company_id' => $company->id, 'asaas_subscription_id' => $subscription['id']],
                    [
                        'plan' => $company->plan->value,
                        'status' => 'active',
                        'amount' => $subscription['value'],
                        'billing_cycle' => 'MONTHLY',
                        'next_due_date' => $subscription['nextDueDate'],
                    ],
                );
            });
        } catch (\Throwable $e) {
            $company->refresh();

            Log::channel('discord')->error('Ativação: cobrança aprovada sem registro no sistema — será reaproveitada na próxima tentativa', [
                'type' => 'payments',
                'company_id' => $company->id,
                'charge_id' => $charge['id'],
                'exception' => $e::class,
            ]);

            throw new ActivationPendingException('Seu pagamento foi aprovado, mas a ativação não terminou. Tente de novo em instantes: o cartão não será cobrado outra vez.', previous: $e);
        }

        if ($previousSubscriptionId && $previousSubscriptionId !== $subscription['id']) {
            $this->billing->retireSubscription($company, $previousSubscriptionId);
        }

        $this->companies->activate($company);
    }

    private function unconfirmedKey(Company $company): string
    {
        return "activation-unconfirmed:{$company->id}";
    }
}
