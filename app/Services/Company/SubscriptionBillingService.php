<?php

namespace App\Services\Company;

use App\Contracts\AsaasServiceInterface;
use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Enums\Plan;
use App\Exceptions\CardPaymentDeclinedException;
use App\Exceptions\SavedCardUnavailableException;
use App\Exceptions\SubscriptionBillingException;
use App\Mail\BillingNotice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\Kiosk;
use App\Models\PaymentTerminal;
use App\Models\Subscription;
use App\Support\Modules\ModuleAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * Cobranças no cartão que mexem na assinatura da empresa: ativar módulo, trocar de
 * plano, trocar o cartão da assinatura (pagando as faturas vencidas) e o checkout do
 * onboarding.
 *
 * Regra de ordem: primeiro o que não move dinheiro e pode ser desfeito (criar ou
 * atualizar a assinatura), por último a cobrança. Se a cobrança é recusada, o passo
 * anterior é desfeito; se algo falha depois dela, ela é estornada. Assim o cliente
 * nunca fica cobrado sem o que pagou — foi o que aconteceu com a empresa 5 em 24/10,
 * quando o cartão foi cobrado e a nova assinatura recusada em seguida.
 */
class SubscriptionBillingService
{
    /** O Asaas não aceita cobrança abaixo de R$ 5,00: proporcional menor que isso não é cobrado. */
    public const MIN_CHARGE = 5.00;

    public function __construct(
        private AsaasServiceInterface $asaas,
        private CompanyService $companies,
        private BranchModuleService $modules,
        private ModuleAccess $access,
    ) {}

    /**
     * Quanto a troca de cartão cobra agora: as faturas vencidas da assinatura.
     *
     * @return array{overdue_total: float, overdue_count: int}
     *
     * @throws SubscriptionBillingException assinatura ausente, inativa ou fora do cartão
     */
    public function quoteCardUpdate(Company $company): array
    {
        $overdue = $this->overdueInvoices($company, $this->cardSubscriptionId($company));
        $overdueTotal = round((float) collect($overdue)->sum('value'), 2);
        $overdueCount = count($overdue);

        if ($this->hasPendingDeclinedSetupFee($company)) {
            $overdueTotal = round($overdueTotal + (float) ($company->plan?->setupFee() ?? 0.0), 2);
            $overdueCount++;
        }

        return [
            'overdue_total' => $overdueTotal,
            'overdue_count' => $overdueCount,
        ];
    }

    /**
     * Troca o cartão da assinatura e paga com ele as faturas vencidas dela.
     *
     * As vencidas vêm primeiro: recusa ali não muda nada e o cliente tenta outro cartão.
     * Depois o cartão vai para a assinatura — o Asaas não cobra nada nessa troca e passa a
     * usar o cartão nas faturas pendentes e nas próximas. Sem fatura vencida, só troca o
     * cartão. Assinatura criada sem cartão (empresa 5, 26/10) nunca é cobrada sozinha:
     * este é o caminho para o cliente colocar o cartão nela.
     *
     * @return array{paid_count: int, paid_total: float, card_updated: bool, reactivated: bool}
     *
     * @throws CardPaymentDeclinedException nada foi cobrado nem trocado
     * @throws SubscriptionBillingException regra impediu, pagamento parcial ou resultado incerto
     */
    public function updateCard(Company $company, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo, string $remoteIp): array
    {
        return $this->withCompanyLock($company, function () use ($company, $creditCard, $holderInfo, $remoteIp) {
            $company->refresh();

            $subscriptionId = $this->cardSubscriptionId($company);
            $paid = [];

            foreach ($this->overdueInvoices($company, $subscriptionId) as $invoice) {
                $this->payOverdueInvoice($company, $invoice, $paid, $creditCard, $holderInfo);
                $paid[] = $invoice;
            }

            if ($this->hasPendingDeclinedSetupFee($company)) {
                $setupPaid = $this->payPendingDeferredSetupFee($company, $paid, $creditCard, $holderInfo);
                if ($setupPaid !== null) {
                    $paid[] = $setupPaid;
                }
            }

            $cardUpdated = $this->replaceSubscriptionCard($company, $subscriptionId, $paid, $creditCard, $holderInfo, $remoteIp);
            $reactivated = $paid !== [] && $this->reactivateAfterOverduePaid($company, $paid);

            return [
                'paid_count' => count($paid),
                'paid_total' => round((float) collect($paid)->sum('value'), 2),
                'card_updated' => $cardUpdated,
                'reactivated' => $reactivated,
            ];
        });
    }

    /**
     * Cancela a assinatura no Asaas mantendo o acesso até o fim do ciclo já pago
     * (companies:enforce-billing-status suspende a conta na data).
     *
     * @return CarbonImmutable último dia de acesso
     *
     * @throws SubscriptionBillingException
     */
    public function cancelPlan(Company $company): CarbonImmutable
    {
        return $this->withCompanyLock($company, function () use ($company) {
            $company->refresh();

            // Cancelar com fatura vencida seria um jeito de sair do bloqueio sem pagar.
            if ($company->isOverdue() || $company->isBlocked()) {
                throw new SubscriptionBillingException('Regularize a fatura em aberto antes de cancelar.');
            }

            $this->assertHasPaidPlan($company);

            $subscriptionId = $company->asaas_subscription_id;

            if (! $subscriptionId) {
                throw new SubscriptionBillingException('Esta conta não tem assinatura ativa. Fale com o suporte.');
            }

            $endsAt = $this->nextChargeDate($subscriptionId);

            $this->asaas->cancelSubscription($subscriptionId);

            DB::transaction(function () use ($company, $subscriptionId, $endsAt) {
                // Cancela também a taxa de ativação agendada (D+7): se cancelar antes, nada é cobrado.
                $company->update([
                    'cancels_at' => $endsAt,
                    'asaas_subscription_id' => null,
                    'pending_plan' => null,
                    'setup_fee_due_at' => null,
                ]);

                Subscription::where('company_id', $company->id)
                    ->where('asaas_subscription_id', $subscriptionId)
                    ->update(['status' => 'cancelled']);
            });

            return $endsAt;
        });
    }

    /**
     * Desfaz o cancelamento antes do fim do ciclo: recria a assinatura com o 1º vencimento na
     * data em que o acesso acabaria. Nada é cobrado agora.
     *
     * @return array{id: string, value: float, nextDueDate: string}
     *
     * @throws SubscriptionBillingException
     */
    public function resumePlan(Company $company): array
    {
        return $this->withCompanyLock($company, function () use ($company) {
            $company->refresh();

            if (! $company->cancels_at || $company->cancels_at->isPast() || $company->isCancelled()) {
                throw new SubscriptionBillingException('Não há cancelamento para desfazer.');
            }

            $billingType = $company->subscription_payment_method ?? 'PIX';

            if ($billingType === 'CREDIT_CARD' && ! $company->hasSavedAsaasCard()) {
                throw new SubscriptionBillingException('Não há cartão salvo para retomar a assinatura. Fale com o suporte.');
            }

            $extra = AddonModulePricing::extraFor($company);

            $subscription = $this->asaas->createSubscription(
                customerId: $company->asaas_customer_id,
                plan: $company->plan,
                billingType: $billingType,
                nextDueDate: $company->cancels_at->toDateString(),
                extraAmount: $extra['amount'],
                extraDescription: $extra['description'],
                creditCardToken: $billingType === 'CREDIT_CARD' ? $company->asaas_credit_card_token : null,
            );

            DB::transaction(function () use ($company, $subscription) {
                $restoreSetupFeeDueAt = ($company->setup_fee_paid_at === null
                    && ($company->plan?->setupFee() ?? 0.0) > 0
                    && ! isset($company->billing_notices['deferred_setup_failed']))
                    ? $company->cancels_at->copy()->startOfDay()
                    : $company->setup_fee_due_at;

                $company->update([
                    'cancels_at' => null,
                    'asaas_subscription_id' => $subscription['id'],
                    'setup_fee_due_at' => $restoreSetupFeeDueAt,
                ]);

                Subscription::create([
                    'company_id' => $company->id,
                    'asaas_subscription_id' => $subscription['id'],
                    'plan' => $company->plan->value,
                    'status' => 'active',
                    'amount' => $subscription['value'],
                    'billing_cycle' => 'MONTHLY',
                    'next_due_date' => $subscription['nextDueDate'],
                ]);
            });

            return $subscription;
        });
    }

    /**
     * Em teste, sem primeiro pagamento ou com cancelamento agendado, a assinatura não muda.
     *
     * @throws SubscriptionBillingException
     */
    private function assertHasPaidPlan(Company $company): void
    {
        if (ActivationPaymentService::isAwaitingActivation($company)) {
            throw new SubscriptionBillingException('Assine o plano antes de fazer esta alteração.');
        }

        if ($company->cancels_at !== null) {
            throw new SubscriptionBillingException('Sua assinatura está cancelada ao fim do ciclo. Desfaça o cancelamento antes de alterar.');
        }
    }

    /**
     * Se uma filial ativa a mais mexe na assinatura: plano que vende filial extra com as inclusas
     * ocupadas, ou plano antigo, que passa para o atual.
     */
    public function billsExtraBranch(Company $company): bool
    {
        if ($company->asaas_subscription_id === null || ActivationPaymentService::isAwaitingActivation($company)) {
            return false;
        }

        $active = AddonModulePricing::activeBranchCount($company);

        // Reativar a única filial não conta como adicionar: o preço antigo continua.
        if ($company->plan?->isLegacy()) {
            return $active > 0;
        }

        return AddonModulePricing::extraBranches($company, activeBranches: $active + 1) > 0;
    }

    /** Plano em que a empresa fica depois de adicionar uma filial. */
    private function planWithNewBranch(Company $company): Plan
    {
        return $company->plan->isLegacy() ? Plan::Veddi : $company->plan;
    }

    /**
     * @return array{charge_now: float, monthly_total: float, next_due_date: CarbonImmutable, new_plan: ?string}
     *
     * @throws SubscriptionBillingException
     */
    public function quoteExtraBranch(Company $company): array
    {
        $this->assertHasPaidPlan($company);

        $plan = $this->planWithNewBranch($company);
        $active = AddonModulePricing::activeBranchCount($company);
        $monthlyBefore = $this->monthlyTotal($company, AddonModulePricing::extraFor($company, activeBranches: $active));
        $monthlyTotal = $plan->monthlyPrice() + AddonModulePricing::extraFor($company, plan: $plan, activeBranches: $active + 1)['amount'];
        $nextChargeDate = $this->nextChargeDate($company->asaas_subscription_id);

        return [
            'charge_now' => $this->proratedCharge(max(0.0, round($monthlyTotal - $monthlyBefore, 2)), $nextChargeDate),
            'monthly_total' => $monthlyTotal,
            'next_due_date' => $nextChargeDate,
            'new_plan' => $plan !== $company->plan ? $plan->label() : null,
        ];
    }

    /**
     * Cria ou reativa uma filial. Passando das inclusas no plano, soma a filial extra à assinatura e
     * cobra o proporcional no cartão salvo (plano antigo passa para o atual); `$persist` grava a
     * filial junto e, se falhar, a cobrança é desfeita.
     *
     * @param  callable(): void  $persist
     *
     * @throws CardPaymentDeclinedException|SubscriptionBillingException
     */
    public function addBranch(Company $company, callable $persist): void
    {
        $this->withCompanyLock($company, function () use ($company, $persist) {
            $company->refresh();

            if (! $this->billsExtraBranch($company)) {
                DB::transaction($persist);

                return;
            }

            $this->assertHasPaidPlan($company);

            if (! $company->asaas_credit_card_token && $this->quoteExtraBranch($company)['charge_now'] > 0) {
                throw new SubscriptionBillingException('Não há cartão salvo para cobrar a filial extra. Atualize o cartão em Assinatura e tente de novo.');
            }

            $plan = $this->planWithNewBranch($company);
            $active = AddonModulePricing::activeBranchCount($company);

            $result = $this->applyExtraToSubscription(
                company: $company,
                before: AddonModulePricing::extraFor($company, activeBranches: $active),
                after: AddonModulePricing::extraFor($company, plan: $plan, activeBranches: $active + 1),
                chargeLabel: 'Filial extra',
                externalReference: "extra_branch_{$company->id}",
                creditCard: null,
                holderInfo: null,
                creditCardToken: $company->asaas_credit_card_token,
                columns: [],
                persist: $persist,
                targetPlan: $plan,
            );

            Cache::forget("asaas_payments_{$result['subscription_id']}");

            Log::channel('payments')->info('Filial extra somada à assinatura', [
                'company_id' => $company->id,
                'plan' => $plan->value,
                'charged' => $result['charged'],
                'monthly_total' => $result['monthly_total'],
                'subscription_id' => $result['subscription_id'],
            ]);
        });
    }

    /** Se vincular ou desvincular maquininha mexe na assinatura (conta sem assinatura não é cobrada aqui). */
    public function billsCardTerminals(Company $company): bool
    {
        return $company->asaas_subscription_id !== null && AddonModulePricing::terminalPrice() > 0;
    }

    /**
     * Maquininha nova só entra em conta paga, sem cancelamento agendado.
     *
     * @throws SubscriptionBillingException
     */
    public function assertCanLinkCardTerminal(Company $company): void
    {
        $this->assertHasPaidPlan($company);
    }

    /**
     * @return array{charge_now: float, monthly_total: float, next_due_date: CarbonImmutable}
     *
     * @throws SubscriptionBillingException
     */
    public function quoteCardTerminal(Company $company): array
    {
        $this->assertHasPaidPlan($company);

        $count = AddonModulePricing::billableTerminalCount($company);
        $monthlyBefore = $this->monthlyTotal($company, AddonModulePricing::extraFor($company, terminals: $count));
        $monthlyTotal = $this->monthlyTotal($company, AddonModulePricing::extraFor($company, terminals: $count + 1));
        $nextChargeDate = $this->nextChargeDate($company->asaas_subscription_id);

        return [
            'charge_now' => $this->proratedCharge(round($monthlyTotal - $monthlyBefore, 2), $nextChargeDate),
            'monthly_total' => $monthlyTotal,
            'next_due_date' => $nextChargeDate,
        ];
    }

    /**
     * Soma uma maquininha à assinatura e cobra o proporcional no cartão salvo. `$persist` passa a
     * maquininha para a fatura (aguardando vínculo) e, se falhar, a cobrança é desfeita.
     *
     * @param  callable(): void  $persist
     *
     * @throws CardPaymentDeclinedException|SubscriptionBillingException
     */
    public function addCardTerminal(Company $company, callable $persist): void
    {
        $this->withCompanyLock($company, function () use ($company, $persist) {
            $company->refresh();
            $this->assertHasPaidPlan($company);

            if (! $this->billsCardTerminals($company)) {
                DB::transaction($persist);

                return;
            }

            if (! $company->asaas_credit_card_token && $this->quoteCardTerminal($company)['charge_now'] > 0) {
                throw new SubscriptionBillingException('Não há cartão salvo para cobrar a maquininha. Atualize o cartão em Assinatura e tente de novo.');
            }

            $count = AddonModulePricing::billableTerminalCount($company);

            $result = $this->applyExtraToSubscription(
                company: $company,
                before: AddonModulePricing::extraFor($company, terminals: $count),
                after: AddonModulePricing::extraFor($company, terminals: $count + 1),
                chargeLabel: 'Maquininha',
                externalReference: "card_terminal_{$company->id}",
                creditCard: null,
                holderInfo: null,
                creditCardToken: $company->asaas_credit_card_token,
                columns: [],
                persist: $persist,
            );

            Cache::forget("asaas_payments_{$result['subscription_id']}");

            Log::channel('payments')->info('Maquininha somada à assinatura', [
                'company_id' => $company->id,
                'charged' => $result['charged'],
                'monthly_total' => $result['monthly_total'],
                'subscription_id' => $result['subscription_id'],
            ]);
        });
    }

    /**
     * Desvincula uma maquininha. A mensalidade cai a partir do próximo vencimento, sem estorno.
     * Só reduz: nunca aumenta uma assinatura que já esteja mais barata.
     *
     * @param  callable(): void  $persist
     *
     * @throws SubscriptionBillingException
     */
    public function removeCardTerminal(Company $company, PaymentTerminal $terminal, callable $persist): void
    {
        $this->withCompanyLock($company, function () use ($company, $terminal, $persist) {
            $company->refresh();

            $billed = PaymentTerminal::withoutGlobalScopes()->where('company_id', $company->id)
                ->billable()->whereKey($terminal->id)->exists();

            if (! $billed || ! $this->billsCardTerminals($company) || ActivationPaymentService::isAwaitingActivation($company)) {
                DB::transaction($persist);

                return;
            }

            $count = AddonModulePricing::billableTerminalCount($company);

            $this->reduceSubscription(
                $company,
                AddonModulePricing::extraFor($company, terminals: $count),
                AddonModulePricing::extraFor($company, terminals: $count - 1),
                'maquininha desvinculada',
                $persist,
            );
        });
    }

    /**
     * Grava `$persist` e baixa o valor da assinatura quando ela cobra mais que o novo total.
     *
     * @param  array{amount: float, description: string}  $before
     * @param  array{amount: float, description: string}  $after
     * @param  callable(): void  $persist
     */
    private function reduceSubscription(Company $company, array $before, array $after, string $reason, callable $persist): void
    {
        $subscriptionId = $company->asaas_subscription_id;

        if ($after['amount'] >= $before['amount']) {
            DB::transaction($persist);

            return;
        }

        $monthly = $this->monthlyTotal($company, $after);
        $remote = $this->asaas->getSubscription($subscriptionId);

        if (($remote['deleted'] ?? false) || round((float) ($remote['value'] ?? 0), 2) <= round($monthly, 2)) {
            DB::transaction($persist);

            return;
        }

        $this->updateSubscriptionAmount($company, $subscriptionId, $after, $monthly, [], $reason, $persist);
    }

    /**
     * Quanto a mensalidade cai se a filial sair de operação, para o aviso antes de confirmar.
     * Não consulta o Asaas. Null quando o valor não muda.
     *
     * @return array{current_total: float, monthly_total: float}|null
     */
    public function quoteBranchRemoval(Company $company, Branch $branch): ?array
    {
        if (! $company->asaas_subscription_id || ActivationPaymentService::isAwaitingActivation($company)) {
            return null;
        }

        $this->assertOwnBranch($company, $branch);
        $this->access->flush();

        $plan = $this->modules->planRemoveBranch($branch);
        $active = AddonModulePricing::activeBranchCount($company);
        $current = $this->monthlyTotal($company, AddonModulePricing::extraFor($company, activeBranches: $active));
        $after = $this->monthlyTotal($company, AddonModulePricing::extraFor($company, BranchModuleService::overrides($plan), activeBranches: max(0, $active - 1), terminals: $this->terminalsWithout($company, $branch)));

        return round($after, 2) < round($current, 2)
            ? ['current_total' => $current, 'monthly_total' => $after]
            : null;
    }

    /**
     * Desativa ou exclui uma filial ativa, levando os módulos dela. A mensalidade cai a partir do
     * próximo vencimento, sem estorno. Só reduz: filial criada pelo super admin sem cobrança nunca
     * aumenta a fatura aqui.
     *
     * @param  callable(): void  $persist
     *
     * @throws SubscriptionBillingException
     */
    public function removeBranch(Company $company, callable $persist, ?Branch $branch = null): void
    {
        $this->withCompanyLock($company, function () use ($company, $persist, $branch) {
            $company->refresh();
            $this->access->flush();

            $plan = ['remove' => [], 'promote' => []];

            // As linhas saem pelo evento da filial dentro de $persist; aqui o plano só simula a fatura.
            if ($branch) {
                $this->assertOwnBranch($company, $branch);
                $plan = $this->modules->planRemoveBranch($branch);
            }

            $subscriptionId = $company->asaas_subscription_id;

            if (! $subscriptionId || ActivationPaymentService::isAwaitingActivation($company)) {
                DB::transaction($persist);

                return;
            }

            $active = AddonModulePricing::activeBranchCount($company);

            $this->reduceSubscription(
                $company,
                AddonModulePricing::extraFor($company, activeBranches: $active),
                // A filial que sai ainda conta como ativa aqui: módulos e maquininhas dela saem pelas sobrescritas.
                AddonModulePricing::extraFor(
                    $company,
                    BranchModuleService::overrides($plan),
                    activeBranches: max(0, $active - 1),
                    terminals: $branch ? $this->terminalsWithout($company, $branch) : null,
                ),
                'filial removida',
                $persist,
            );
        });
    }

    private function terminalsWithout(Company $company, Branch $branch): int
    {
        return AddonModulePricing::billableTerminalCount($company) - AddonModulePricing::billableTerminalCount($company, $branch->id);
    }

    /**
     * Quanto a ativação do módulo na filial cobra agora e quanto passa a ser a mensalidade.
     *
     * @return array{charge_now: float, prorated: bool, monthly_total: float, next_due_date: CarbonImmutable}
     */
    public function quoteModuleActivation(Company $company, string $module, Branch $branch): array
    {
        $this->assertOwnBranch($company, $branch);
        $this->access->flush();

        $monthlyBefore = $this->monthlyTotal($company, AddonModulePricing::extraFor($company));
        $monthlyTotal = $this->monthlyTotal($company, AddonModulePricing::extraFor($company, [$branch->id => [$module => true]]));

        if ($module === 'stock' && $this->access->has($branch, 'stock')) {
            $nextDueDate = $company->asaas_subscription_id
                ? $this->nextChargeDate($company->asaas_subscription_id)
                : CarbonImmutable::today()->addMonthNoOverflow();

            return [
                'charge_now' => 0.0,
                'prorated' => false,
                'monthly_total' => $monthlyTotal,
                'next_due_date' => $nextDueDate,
            ];
        }

        if (! $company->asaas_subscription_id) {
            return [
                'charge_now' => $monthlyTotal,
                'prorated' => false,
                'monthly_total' => $monthlyTotal,
                'next_due_date' => CarbonImmutable::today()->addMonthNoOverflow(),
            ];
        }

        $nextChargeDate = $this->nextChargeDate($company->asaas_subscription_id);
        $monthlyDelta = max(0.0, round($monthlyTotal - $monthlyBefore, 2));

        return [
            'charge_now' => $this->proratedCharge($monthlyDelta, $nextChargeDate),
            'prorated' => true,
            'monthly_total' => $monthlyTotal,
            'next_due_date' => $nextChargeDate,
        ];
    }

    /**
     * Ativa o módulo na filial. Com assinatura ativa, só soma o módulo a ela (sem recriar nem
     * reenviar o cartão) e cobra o proporcional até o próximo vencimento; sem
     * assinatura, cria uma já com o módulo e cobra o 1º mês.
     *
     * @return array{charged: float, monthly_total: float, next_due_date: CarbonImmutable, subscription_id: string}
     *
     * @throws CardPaymentDeclinedException|SubscriptionBillingException
     */
    public function activateModule(
        Company $company,
        string $module,
        Branch $branch,
        ?CreditCardDTO $creditCard,
        ?CreditCardHolderDTO $holderInfo,
        ?string $creditCardToken = null,
    ): array {
        return $this->withCompanyLock($company, function () use ($company, $module, $branch, $creditCard, $holderInfo, $creditCardToken) {
            $company->refresh();
            $this->access->flush();
            $this->assertHasPaidPlan($company);
            $this->assertOwnBranch($company, $branch);

            $contracted = $this->access->modulesOf($branch->id);

            if (array_key_exists($module, $contracted)) {
                throw new SubscriptionBillingException('Este módulo já está ativo nesta filial.');
            }

            if ($module === 'waiter' && ! array_key_exists('pdv', $contracted)) {
                throw new SubscriptionBillingException('Ative o módulo PDV nesta filial antes de ativar o módulo Garçom.');
            }

            if ($module === 'stock' && ! $company->canUseSupplyStock()) {
                throw new SubscriptionBillingException('O módulo Estoque Geral ainda não está disponível para esta empresa.');
            }

            if ($module === 'stock' && ModuleAccess::stockIncluded($contracted)) {
                $this->modules->enable($branch, 'stock');
                $monthlyTotal = $this->monthlyTotal($company, AddonModulePricing::extraFor($company));

                Log::channel('payments')->info('Módulo Estoque Geral ativado gratuitamente pelo combo PDV + Fiscal', [
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'monthly_total' => $monthlyTotal,
                ]);

                $localNextDue = $company->subscriptions()->latest()->value('next_due_date');
                $nextDueDate = $localNextDue
                    ? CarbonImmutable::parse($localNextDue)
                    : CarbonImmutable::today()->addMonthNoOverflow();

                return [
                    'charged' => 0.0,
                    'monthly_total' => $monthlyTotal,
                    'next_due_date' => $nextDueDate,
                    'subscription_id' => (string) ($company->asaas_subscription_id ?? ''),
                ];
            }

            if (! $company->asaas_customer_id) {
                throw new SubscriptionBillingException('Esta empresa não possui cadastro no Asaas. Entre em contato com o suporte.');
            }

            $result = $company->asaas_subscription_id
                ? $this->addModuleToSubscription($company, $module, $branch, $creditCard, $holderInfo, $creditCardToken)
                : $this->subscribeWithModule($company, $module, $branch, $creditCard, $holderInfo, $creditCardToken);

            Log::channel('payments')->info('Módulo ativado na assinatura', [
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'module' => $module,
                'charged' => $result['charged'],
                'monthly_total' => $result['monthly_total'],
                'subscription_id' => $result['subscription_id'],
            ]);

            return $result;
        });
    }

    /**
     * Desativa um módulo na filial. A assinatura passa a cobrar só o plano e os módulos que sobram;
     * sem nada a cobrar, é cancelada. Cartão com fatura paga: o Asaas não muda o valor, então a
     * assinatura é recriada sem o módulo com o cartão salvo. Desativar o PDV desativa o Garçom.
     *
     * @return array{monthly_total: float, subscription_id: ?string}
     *
     * @throws SubscriptionBillingException
     */
    public function cancelModule(Company $company, string $module, Branch $branch): array
    {
        return $this->withCompanyLock($company, function () use ($company, $module, $branch) {
            $company->refresh();
            $this->access->flush();

            // Desligar módulo continua possível no teste (conta que veio do Grátis); só o
            // cancelamento agendado congela a assinatura.
            if ($company->cancels_at !== null) {
                throw new SubscriptionBillingException('Sua assinatura está cancelada ao fim do ciclo. Desfaça o cancelamento antes de alterar.');
            }

            $this->assertOwnBranch($company, $branch);

            if (! array_key_exists($module, $this->access->modulesOf($branch->id))) {
                throw new SubscriptionBillingException('Este módulo não está ativo nesta filial.');
            }

            if ($module === 'pdv' && AddonModulePricing::billableTerminalCount($company, $branch->id) > 0) {
                throw new SubscriptionBillingException('Desvincule as maquininhas desta filial antes de cancelar o módulo PDV.');
            }

            $plan = $this->modules->planDisable($branch, $module);
            $extra = AddonModulePricing::extraFor($company, BranchModuleService::overrides($plan));
            $monthly = $this->monthlyTotal($company, $extra);
            $subscriptionId = $company->asaas_subscription_id;
            $apply = fn () => $this->modules->apply($branch, $plan);

            // Cortesia, estoque incluso ou cortesia promovida a paga: a mensalidade não muda.
            if (round($monthly, 2) >= round($this->monthlyTotal($company, AddonModulePricing::extraFor($company)), 2)) {
                $apply();

                return ['monthly_total' => $monthly, 'subscription_id' => $subscriptionId];
            }

            // Teste com assinatura só de módulos (veio do plano Grátis): recalcular somaria a
            // mensalidade do plano antes da hora. Ela é cancelada e o que sobrar entra na assinatura.
            if ($subscriptionId && ActivationPaymentService::isAwaitingActivation($company)) {
                $this->retireSubscription($company, $subscriptionId);
                $company->update(['asaas_subscription_id' => null]);
                $subscriptionId = null;
            }

            if (! $subscriptionId) {
                $apply();

                return ['monthly_total' => $monthly, 'subscription_id' => null];
            }

            if ($monthly <= 0) {
                // O módulo era o único valor cobrado: cancela a assinatura de fato.
                $this->asaas->cancelSubscription($subscriptionId);

                DB::transaction(function () use ($company, $apply, $subscriptionId) {
                    $apply();
                    $company->update(['asaas_subscription_id' => null]);

                    Subscription::where('company_id', $company->id)
                        ->where('asaas_subscription_id', $subscriptionId)
                        ->whereIn('status', ['active', 'pending'])
                        ->update(['status' => 'cancelled']);
                });

                return ['monthly_total' => 0.0, 'subscription_id' => null];
            }

            $result = $this->updateSubscriptionAmount($company, $subscriptionId, $extra, $monthly, [], "módulo {$module} desativado", $apply);

            return ['monthly_total' => $result['monthly_total'], 'subscription_id' => $result['subscription_id']];
        });
    }

    /**
     * Retira a cobrança legada de maquininhas de uma assinatura ainda ativa.
     * Só reduz o valor remoto; nunca aumenta uma assinatura que já esteja mais barata.
     *
     * @return 'updated'|'already_free'|'inactive'
     */
    public function reconcileFreeCardTerminals(Company $company): string
    {
        return $this->withCompanyLock($company, function () use ($company) {
            $company->refresh();
            $subscriptionId = $company->asaas_subscription_id;

            if (! $subscriptionId) {
                return 'inactive';
            }

            $remote = $this->asaas->getSubscription($subscriptionId);

            if (($remote['deleted'] ?? false) || ($remote['status'] ?? '') !== 'ACTIVE') {
                return 'inactive';
            }

            $extra = AddonModulePricing::extraFor($company);
            $monthly = $this->monthlyTotal($company, $extra);

            if (round((float) $remote['value'], 2) <= round($monthly, 2)) {
                Subscription::where('company_id', $company->id)
                    ->where('asaas_subscription_id', $subscriptionId)
                    ->whereIn('status', ['active', 'pending'])
                    ->update(['amount' => round((float) $remote['value'], 2)]);

                return 'already_free';
            }

            if ($monthly <= 0) {
                $this->asaas->cancelSubscription($subscriptionId);

                DB::transaction(function () use ($company, $subscriptionId) {
                    $company->update(['asaas_subscription_id' => null]);
                    Subscription::where('company_id', $company->id)
                        ->where('asaas_subscription_id', $subscriptionId)
                        ->whereIn('status', ['active', 'pending'])
                        ->update(['status' => 'cancelled']);
                });
            } else {
                $this->updateSubscriptionAmount($company, $subscriptionId, $extra, $monthly, [], 'maquininhas gratuitas');
            }

            Log::channel('payments')->info('Cobrança legada de maquininhas removida da assinatura', [
                'company_id' => $company->id,
                'previous_subscription_id' => $subscriptionId,
                'monthly_total' => $monthly,
            ]);

            return 'updated';
        });
    }

    /**
     * Troca de plano no cartão: cria a assinatura nova, cobra o 1º mês e só então cancela a
     * assinatura antiga.
     *
     * @return array{id: string, value: float, nextDueDate: string}
     *
     * @throws CardPaymentDeclinedException|SubscriptionBillingException
     */
    public function changePlanByCard(
        Company $company,
        Plan $targetPlan,
        ?CreditCardDTO $creditCard,
        ?CreditCardHolderDTO $holderInfo,
        ?string $creditCardToken = null,
    ): array {
        return $this->withCompanyLock($company, function () use ($company, $targetPlan, $creditCard, $holderInfo, $creditCardToken) {
            $company->refresh();

            // Quem está em teste ou nunca pagou entra pelo checkout da ativação, não por aqui.
            $this->assertHasPaidPlan($company);

            if ($error = $company->planChangeBranchError($targetPlan)) {
                throw new SubscriptionBillingException($error);
            }

            $extra = AddonModulePricing::extraFor($company, plan: $targetPlan);
            $chargeAmount = $targetPlan->monthlyPrice() + $extra['amount'];
            $description = "1º mês plano {$targetPlan->label()} — {$company->name}";
            if ($extra['description'] !== '') {
                $description .= " + {$extra['description']}";
            }

            ['subscription' => $subscription, 'charge' => $charge] = $this->subscribeThenCharge(
                company: $company,
                plan: $targetPlan,
                extra: $extra,
                chargeAmount: $chargeAmount,
                description: $description,
                externalReference: "plan_change_{$company->id}_{$targetPlan->value}",
                creditCard: $creditCard,
                holderInfo: $holderInfo,
                creditCardToken: $creditCardToken,
            );

            $oldSubscriptionId = $company->asaas_subscription_id;

            $this->persistAfterCharge($company, $charge, $subscription['id'], function () use ($company, $targetPlan, $subscription) {
                Subscription::create([
                    'company_id' => $company->id,
                    'asaas_subscription_id' => $subscription['id'],
                    'plan' => $targetPlan->value,
                    'status' => 'active',
                    'amount' => $subscription['value'],
                    'billing_cycle' => 'MONTHLY',
                    'next_due_date' => $subscription['nextDueDate'],
                ]);

                $company->update([
                    'plan' => $targetPlan->value,
                    'pending_plan' => null,
                    'status' => 'ACTIVE',
                    'active' => true,
                    'asaas_subscription_id' => $subscription['id'],
                    'subscription_payment_method' => 'CREDIT_CARD',
                ]);
            });

            $company->saveAsaasCreditCardFromCharge($charge);

            if ($oldSubscriptionId && $oldSubscriptionId !== $subscription['id']) {
                $this->retireSubscription($company, $oldSubscriptionId);
            }

            return $subscription;
        });
    }

    /**
     * O que a migração do plano antigo para o atual vai fazer na assinatura. Só lê no Asaas.
     *
     * path: value_update (muda o valor), replace_token (recria com o cartão salvo), needs_card
     * (o cliente precisa informar o cartão), local_only (sem cobrança a mexer) ou blocked.
     *
     * @return array{path: string, blocked_reason: ?string, current_amount: float, next_due_date: ?CarbonImmutable}
     */
    public function migrationTerms(Company $company): array
    {
        $current = Subscription::where('company_id', $company->id)
            ->where('asaas_subscription_id', $company->asaas_subscription_id)
            ->latest('id')
            ->value('amount');
        $current = $current !== null ? (float) $current : $this->monthlyTotal($company, AddonModulePricing::extraFor($company));

        $terms = fn (string $path, ?string $reason = null, ?CarbonImmutable $nextDueDate = null) => [
            'path' => $path,
            'blocked_reason' => $reason,
            'current_amount' => $current,
            'next_due_date' => $nextDueDate,
        ];

        if (! $company->plan?->isLegacy()) {
            return $terms('blocked', 'Esta empresa já está no plano atual.');
        }

        if ($company->isCancelled()) {
            return $terms('blocked', 'A assinatura está cancelada.');
        }

        if (! $company->asaas_subscription_id || $company->cancels_at !== null || ActivationPaymentService::isAwaitingActivation($company)) {
            return $terms('local_only');
        }

        // Recriar a assinatura apagaria a fatura em aberto: quita antes.
        if ($company->isOverdue() || $company->isBlocked()) {
            return $terms('blocked', 'Há mensalidade em atraso. Quite a fatura antes de mudar de plano.');
        }

        try {
            $active = $this->activeSubscription($company->asaas_subscription_id);
        } catch (SubscriptionBillingException) {
            return $terms('blocked', 'A assinatura não está ativa no momento. Fale com o suporte para regularizar.');
        }

        $path = match (true) {
            $active['billing_type'] !== 'CREDIT_CARD' || ! $this->hasPaidInvoices($company->asaas_subscription_id) => 'value_update',
            filled($company->asaas_credit_card_token) => 'replace_token',
            default => 'needs_card',
        };

        return $terms($path, null, $active['next_charge_date']);
    }

    /**
     * Mensalidade no plano atual com a grade escolhida. Cálculo local, sem consultar o Asaas.
     *
     * @param  array<int|string, array<string, mixed>>  $grid
     * @return array{grid: array<int, array<string, string>>, extra: array{amount: float, description: string}, total: float, lines: list<array{label: string, quantity: int, unit: float, total: float}>, error: ?string}
     */
    public function migrationPrice(Company $company, array $grid, bool $allowComplimentary = false): array
    {
        $selection = $this->modules->normalizeSelection($company, $grid, $allowComplimentary);
        $plan = Plan::Veddi;
        $extra = AddonModulePricing::extraFor($company, $selection['overrides'], $plan);

        $lines = [['label' => "Plano {$plan->label()} (1 filial)", 'quantity' => 1, 'unit' => $plan->monthlyPrice(), 'total' => $plan->monthlyPrice()]];
        $line = function (string $label, int $quantity, float $unit) use (&$lines) {
            if ($quantity > 0) {
                $lines[] = ['label' => $label, 'quantity' => $quantity, 'unit' => $unit, 'total' => round($quantity * $unit, 2)];
            }
        };

        $line('Filiais extras', AddonModulePricing::extraBranches($company, $plan), (float) $plan->extraBranchPrice());

        foreach (AddonModulePricing::billableCounts($company, $selection['overrides']) as $module => $count) {
            $line(AddonModulePricing::MODULES[$module]['label'], $count, AddonModulePricing::price($module));
        }

        if (AddonModulePricing::terminalPrice() > 0) {
            $line('Maquininhas', AddonModulePricing::billableTerminalCount($company), AddonModulePricing::terminalPrice());
        }

        $error = null;

        foreach ($selection['grid'] as $branchId => $states) {
            if (($states['pdv'] ?? null) === 'off' && AddonModulePricing::billableTerminalCount($company, $branchId) > 0) {
                $error = 'Desvincule as maquininhas da filial antes de remover o PDV dela.';
            }
        }

        return [
            'grid' => $selection['grid'],
            'extra' => $extra,
            'total' => round($plan->monthlyPrice() + $extra['amount'], 2),
            'lines' => $lines,
            'error' => $error,
        ];
    }

    /**
     * Passa a empresa do plano antigo para o atual com os módulos escolhidos por filial. Nada é
     * cobrado agora: o valor novo vale a partir da próxima fatura. Sem cartão salvo para recriar a
     * assinatura, nada muda e o cliente é avisado para informar o cartão (path needs_card).
     *
     * @param  array<int|string, array<string, mixed>>  $grid
     * @return array{path: string, monthly_total: float}
     *
     * @throws SubscriptionBillingException
     */
    public function migrateToCurrentPlan(Company $company, array $grid, bool $allowComplimentary = false): array
    {
        return $this->withCompanyLock($company, function () use ($company, $grid, $allowComplimentary) {
            $company->refresh();

            $terms = $this->migrationTerms($company);

            if ($terms['path'] === 'blocked') {
                throw new SubscriptionBillingException($terms['blocked_reason']);
            }

            $price = $this->migrationPrice($company, $grid, $allowComplimentary);

            if ($price['error']) {
                throw new SubscriptionBillingException($price['error']);
            }

            $columns = ['plan' => Plan::Veddi->value, 'pending_plan' => null, 'plan_migration_requested_at' => null, 'plan_migration_selection' => null];

            if ($terms['path'] === 'local_only') {
                DB::transaction(function () use ($company, $columns, $price) {
                    $company->update($columns);
                    $this->applyMigrationModules($company, $price['grid']);
                });

                $this->logMigration($company, 'local_only', $price['total']);

                return ['path' => 'local_only', 'monthly_total' => $price['total']];
            }

            $previousPlan = $company->plan;
            $company->plan = Plan::Veddi;

            try {
                $this->updateSubscriptionAmount(
                    $company,
                    $company->asaas_subscription_id,
                    $price['extra'],
                    $price['total'],
                    $columns,
                    'migração para o plano VEDDI',
                    function () use ($company, $price) {
                        $this->applyMigrationModules($company, $price['grid']);

                        Subscription::where('company_id', $company->id)
                            ->where('asaas_subscription_id', $company->asaas_subscription_id)
                            ->update(['plan' => Plan::Veddi->value]);
                    },
                );
            } catch (SavedCardUnavailableException) {
                $company->refresh();
                $this->awaitMigrationCard($company, $price);

                return ['path' => 'needs_card', 'monthly_total' => $price['total']];
            } catch (\Throwable $e) {
                $company->plan = $previousPlan;

                throw $e;
            }

            Cache::forget("asaas_payments_{$company->asaas_subscription_id}");
            $this->logMigration($company, $terms['path'], $price['total']);

            return ['path' => $terms['path'], 'monthly_total' => $price['total']];
        });
    }

    /**
     * Migração de quem paga no cartão e não tem cartão salvo: cria a assinatura nova no mesmo
     * vencimento da atual, sem cobrar, e só então cancela a antiga.
     *
     * @param  array<int|string, array<string, mixed>>  $grid
     * @return array{path: string, monthly_total: float}
     *
     * @throws CardPaymentDeclinedException|SubscriptionBillingException
     */
    public function confirmMigrationCard(Company $company, array $grid, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo, bool $allowComplimentary = false): array
    {
        return $this->withCompanyLock($company, function () use ($company, $grid, $creditCard, $holderInfo, $allowComplimentary) {
            $company->refresh();

            $terms = $this->migrationTerms($company);

            if ($terms['path'] === 'blocked') {
                throw new SubscriptionBillingException($terms['blocked_reason']);
            }

            if ($terms['path'] === 'local_only') {
                throw new SubscriptionBillingException('Não há assinatura no cartão para confirmar.');
            }

            $oldSubscriptionId = $this->cardSubscriptionId($company);

            if ($this->overdueInvoices($company, $oldSubscriptionId) !== []) {
                throw new SubscriptionBillingException('Há fatura vencida. Use "Atualizar cartão e pagar" antes de mudar de plano.');
            }

            $price = $this->migrationPrice($company, $grid, $allowComplimentary);

            if ($price['error']) {
                throw new SubscriptionBillingException($price['error']);
            }

            $previousPlan = $company->plan;
            $company->plan = Plan::Veddi;

            try {
                $this->replaceSubscription(
                    company: $company,
                    oldSubscriptionId: $oldSubscriptionId,
                    extra: $price['extra'],
                    monthlyAmount: $price['total'],
                    nextChargeDate: $terms['next_due_date'],
                    creditCard: $creditCard,
                    holderInfo: $holderInfo,
                    creditCardToken: null,
                    chargeNow: 0.0,
                    chargeDescription: '',
                    externalReference: '',
                    persist: function (string $newId) use ($company, $price) {
                        $company->update([
                            'plan' => Plan::Veddi->value,
                            'pending_plan' => null,
                            'asaas_subscription_id' => $newId,
                            'subscription_payment_method' => 'CREDIT_CARD',
                            'plan_migration_requested_at' => null,
                            'plan_migration_selection' => null,
                        ]);
                        $this->applyMigrationModules($company, $price['grid']);
                    },
                );
            } catch (\Throwable $e) {
                $company->plan = $previousPlan;

                throw $e;
            }

            Cache::forget("asaas_payments_{$oldSubscriptionId}");
            $this->logMigration($company, 'card_confirmed', $price['total']);

            return ['path' => 'card_confirmed', 'monthly_total' => $price['total']];
        });
    }

    /**
     * Grava a grade da migração. Filial que perde o Totem tem os aparelhos desativados, como no
     * cancelamento do módulo.
     *
     * @param  array<int, array<string, string>>  $grid
     */
    private function applyMigrationModules(Company $company, array $grid): void
    {
        $this->modules->applySelection($company, $grid);

        $withoutKiosk = array_keys(array_filter($grid, fn (array $states) => ($states['kiosk'] ?? null) === 'off'));

        if ($withoutKiosk !== []) {
            Kiosk::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereIn('branch_id', $withoutKiosk)
                ->update(['status' => Kiosk::STATUS_DISABLED]);
        }
    }

    /**
     * Guarda a grade escolhida e avisa os administradores no sino e por e-mail.
     *
     * @param  array{grid: array<int, array<string, string>>, total: float}  $price
     */
    private function awaitMigrationCard(Company $company, array $price): void
    {
        $company->update([
            'plan_migration_requested_at' => now(),
            'plan_migration_selection' => $price['grid'],
        ]);

        $heading = 'Confirme o cartão da assinatura';
        $body = 'Para concluir a mudança para o plano VEDDI (R$ '.number_format($price['total'], 2, ',', '.')
            .'/mês), abra Assinatura no painel e confirme o cartão. Nada é cobrado na confirmação e, até lá, o valor atual continua.';

        CompanyNotification::create([
            'company_id' => $company->id,
            'type' => 'billing_plan_migration',
            'title' => $heading,
            'subtitle' => $body,
            'link' => route('admin.billing'),
        ]);

        foreach ($company->users()->wherePivot('role', 'company_admin')->get() as $admin) {
            try {
                Mail::to($admin->email)->queue(new BillingNotice($admin, $company, $heading, $body));
            } catch (\Throwable $e) {
                Log::channel('payments')->warning('Migração de plano: falha ao enfileirar o e-mail', [
                    'company_id' => $company->id,
                    'user_id' => $admin->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->logMigration($company, 'needs_card', $price['total']);
    }

    private function logMigration(Company $company, string $path, float $monthlyTotal): void
    {
        Log::channel('payments')->info('Migração para o plano VEDDI', [
            'company_id' => $company->id,
            'path' => $path,
            'monthly_total' => $monthlyTotal,
            'subscription_id' => $company->asaas_subscription_id,
        ]);
    }

    /**
     * Cria a assinatura no cartão e só depois cobra o valor imediato. Recusa em qualquer
     * dos dois passos não deixa nada para trás: a assinatura recém-criada é apagada.
     * Não grava nada no banco — quem chama persiste o resultado.
     *
     * @param  array{amount: float, description: string}  $extra
     * @return array{subscription: array{id: string, value: float, nextDueDate: string}, charge: array}
     *
     * @throws CardPaymentDeclinedException
     */
    public function subscribeThenCharge(
        Company $company,
        Plan $plan,
        array $extra,
        float $chargeAmount,
        string $description,
        string $externalReference,
        ?CreditCardDTO $creditCard,
        ?CreditCardHolderDTO $holderInfo,
        ?string $creditCardToken = null,
        ?string $subscriptionReference = null,
    ): array {
        try {
            $subscription = $this->asaas->createSubscription(
                customerId: $company->asaas_customer_id,
                plan: $plan,
                billingType: 'CREDIT_CARD',
                creditCard: $creditCardToken ? null : $creditCard,
                holderInfo: $creditCardToken ? null : $holderInfo,
                nextDueDate: CarbonImmutable::today()->addMonthNoOverflow()->toDateString(),
                extraAmount: $extra['amount'],
                extraDescription: $extra['description'],
                creditCardToken: $creditCardToken,
                externalReference: $subscriptionReference,
            );
        } catch (RuntimeException $e) {
            // 4xx na criação com cartão é o Asaas/banco recusando o cartão (invalid_creditCard).
            if ($e->getCode() >= 400 && $e->getCode() < 500) {
                throw new CardPaymentDeclinedException(previous: $e);
            }

            throw $e;
        }

        try {
            $charge = $this->asaas->createCreditCardCharge(
                customerId: $company->asaas_customer_id,
                amount: $chargeAmount,
                description: $description,
                externalReference: $externalReference,
                creditCard: $creditCardToken ? null : $creditCard,
                holderInfo: $creditCardToken ? null : $holderInfo,
                creditCardToken: $creditCardToken,
            );
        } catch (\Throwable $e) {
            $this->undo($company, 'assinatura criada antes da cobrança', fn () => $this->asaas->cancelSubscription($subscription['id']));

            throw $e;
        }

        if (($charge['status'] ?? '') !== 'CONFIRMED') {
            $this->undo($company, 'assinatura criada antes da cobrança recusada', fn () => $this->asaas->cancelSubscription($subscription['id']));

            throw CardPaymentDeclinedException::fromCharge($charge);
        }

        return ['subscription' => $subscription, 'charge' => $charge];
    }

    /**
     * @return array{charged: float, monthly_total: float, next_due_date: CarbonImmutable, subscription_id: string}
     */
    private function addModuleToSubscription(
        Company $company,
        string $module,
        Branch $branch,
        ?CreditCardDTO $creditCard,
        ?CreditCardHolderDTO $holderInfo,
        ?string $creditCardToken,
    ): array {
        return $this->applyExtraToSubscription(
            company: $company,
            before: AddonModulePricing::extraFor($company),
            after: AddonModulePricing::extraFor($company, [$branch->id => [$module => true]]),
            chargeLabel: AddonModulePricing::MODULES[$module]['label'],
            externalReference: "{$module}_module_activation_{$company->id}",
            creditCard: $creditCard,
            holderInfo: $holderInfo,
            creditCardToken: $creditCardToken,
            columns: [],
            persist: fn () => $this->modules->contract($branch, $module),
        );
    }

    /** @throws SubscriptionBillingException */
    private function assertOwnBranch(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id || ! $branch->active) {
            throw new SubscriptionBillingException('Filial inválida ou inativa.');
        }
    }

    /**
     * Aplica um novo conjunto de extras à assinatura ativa: cobra o proporcional da diferença até o
     * próximo vencimento e grava as colunas. Sem cobrança a pagar, só atualiza o valor.
     *
     * @param  array{amount: float, description: string}  $before
     * @param  array{amount: float, description: string}  $after
     * @param  array<string, mixed>  $columns
     * @param  ?Plan  $targetPlan  plano em que a empresa fica junto com os extras (null = o mesmo)
     * @return array{charged: float, monthly_total: float, next_due_date: CarbonImmutable, subscription_id: string}
     *
     * @throws CardPaymentDeclinedException|SubscriptionBillingException
     */
    private function applyExtraToSubscription(
        Company $company,
        array $before,
        array $after,
        string $chargeLabel,
        string $externalReference,
        ?CreditCardDTO $creditCard,
        ?CreditCardHolderDTO $holderInfo,
        ?string $creditCardToken,
        array $columns,
        ?callable $persist = null,
        ?Plan $targetPlan = null,
    ): array {
        $subscriptionId = $company->asaas_subscription_id;
        $previousPlan = $company->plan;
        $targetPlan ??= $previousPlan;
        $monthlyBefore = $this->monthlyTotal($company, $before);
        $monthlyAfter = $targetPlan->monthlyPrice() + $after['amount'];

        $current = $this->activeSubscription($subscriptionId);
        $nextChargeDate = $current['next_charge_date'];
        $chargeNow = $this->proratedCharge(round($monthlyAfter - $monthlyBefore, 2), $nextChargeDate);

        if ($chargeNow > 0 && ! $creditCardToken && ! $creditCard) {
            throw new SubscriptionBillingException('Informe o cartão para cobrar o proporcional.');
        }

        $chargeDescription = "{$chargeLabel} — proporcional até {$nextChargeDate->format('d/m/Y')} — {$company->name}";

        // Plano trocado só em memória até gravar: o update() abaixo salva junto, e qualquer falha devolve.
        $company->plan = $targetPlan;

        try {
            // O Asaas não muda o valor de assinatura no cartão que já tem fatura paga: nesse caso
            // a assinatura é recriada já com o extra (mesmo caminho da troca de plano).
            if ($current['billing_type'] === 'CREDIT_CARD' && $this->hasPaidInvoices($subscriptionId)) {
                $replaced = $this->replaceSubscription(
                    company: $company,
                    oldSubscriptionId: $subscriptionId,
                    extra: $after,
                    monthlyAmount: $monthlyAfter,
                    nextChargeDate: $nextChargeDate,
                    creditCard: $creditCard,
                    holderInfo: $holderInfo,
                    creditCardToken: $creditCardToken,
                    chargeNow: $chargeNow,
                    chargeDescription: $chargeDescription,
                    externalReference: $externalReference,
                    persist: function (string $newId) use ($company, $columns, $persist) {
                        $company->update($columns + ['asaas_subscription_id' => $newId]);

                        if ($persist) {
                            $persist();
                        }
                    },
                );

                return [
                    'charged' => $chargeNow,
                    'monthly_total' => $monthlyAfter,
                    'next_due_date' => $nextChargeDate,
                    'subscription_id' => $replaced['subscription_id'],
                ];
            }

            $this->asaas->updateSubscriptionValue($subscriptionId, $monthlyAfter, $this->subscriptionDescription($company->plan, $after));

            $restoreValue = fn () => $this->asaas->updateSubscriptionValue(
                $subscriptionId,
                $monthlyBefore,
                $this->subscriptionDescription($previousPlan, $before),
            );

            $charge = null;

            if ($chargeNow > 0) {
                try {
                    $charge = $this->asaas->createCreditCardCharge(
                        customerId: $company->asaas_customer_id,
                        amount: $chargeNow,
                        description: $chargeDescription,
                        externalReference: $externalReference,
                        creditCard: $creditCardToken ? null : $creditCard,
                        holderInfo: $creditCardToken ? null : $holderInfo,
                        creditCardToken: $creditCardToken,
                    );
                } catch (\Throwable $e) {
                    $this->undo($company, 'valor da assinatura após falha na cobrança', $restoreValue);

                    throw $e;
                }

                if (($charge['status'] ?? '') !== 'CONFIRMED') {
                    $this->undo($company, 'valor da assinatura após cartão recusado', $restoreValue);

                    throw CardPaymentDeclinedException::fromCharge($charge);
                }
            }

            try {
                DB::transaction(function () use ($company, $columns, $subscriptionId, $monthlyAfter, $nextChargeDate, $persist) {
                    $company->update($columns);

                    if ($persist) {
                        $persist();
                    }

                    Subscription::where('company_id', $company->id)
                        ->where('asaas_subscription_id', $subscriptionId)
                        ->update(['plan' => $company->plan->value, 'amount' => $monthlyAfter, 'next_due_date' => $nextChargeDate->toDateString()]);
                });
            } catch (\Throwable $e) {
                if ($charge) {
                    $this->undo($company, 'cobrança do módulo (estorno)', fn () => $this->asaas->refundPayment($charge['id']));
                }
                $this->undo($company, 'valor da assinatura após falha ao gravar', $restoreValue);

                throw $e;
            }

            if ($charge) {
                $company->saveAsaasCreditCardFromCharge($charge);
            }

            return [
                'charged' => $chargeNow,
                'monthly_total' => $monthlyAfter,
                'next_due_date' => $nextChargeDate,
                'subscription_id' => $subscriptionId,
            ];
        } catch (\Throwable $e) {
            $company->plan = $previousPlan;

            throw $e;
        }
    }

    /**
     * Muda o valor da assinatura ativa sem cobrança (redução de módulo/licença). Cartão com fatura
     * paga recria a assinatura com o cartão salvo; os demais casos atualizam o valor no Asaas.
     *
     * @param  array{amount: float, description: string}  $extra
     * @param  array<string, mixed>  $columns
     * @return array{monthly_total: float, subscription_id: string}
     *
     * @throws SubscriptionBillingException
     */
    private function updateSubscriptionAmount(Company $company, string $subscriptionId, array $extra, float $monthly, array $columns, string $reason, ?callable $persist = null): array
    {
        $billingType = $this->asaas->getSubscription($subscriptionId)['billingType'] ?? null;

        if ($billingType === 'CREDIT_CARD' && $this->hasPaidInvoices($subscriptionId)) {
            if (! $company->asaas_credit_card_token) {
                throw new SavedCardUnavailableException('Não há cartão salvo para atualizar a assinatura. Cadastre um cartão em Faturamento e tente de novo.');
            }

            try {
                $replaced = $this->replaceSubscription(
                    company: $company,
                    oldSubscriptionId: $subscriptionId,
                    extra: $extra,
                    monthlyAmount: $monthly,
                    nextChargeDate: $this->nextChargeDate($subscriptionId),
                    creditCard: null,
                    holderInfo: null,
                    creditCardToken: $company->asaas_credit_card_token,
                    chargeNow: 0.0,
                    chargeDescription: '',
                    externalReference: '',
                    persist: function (string $newId) use ($company, $columns, $persist) {
                        $company->update($columns + ['asaas_subscription_id' => $newId]);

                        if ($persist) {
                            $persist();
                        }
                    },
                );
            } catch (CardPaymentDeclinedException) {
                throw new SavedCardUnavailableException('Não foi possível atualizar a assinatura com o cartão salvo. Atualize o cartão e tente de novo.');
            }

            Log::channel('payments')->info('Assinatura recriada ('.$reason.')', [
                'company_id' => $company->id,
                'subscription_id' => $replaced['subscription_id'],
            ]);

            return ['monthly_total' => $monthly, 'subscription_id' => $replaced['subscription_id']];
        }

        $result = $this->asaas->updateSubscriptionValue(
            $subscriptionId,
            $monthly,
            $this->subscriptionDescription($company->plan, $extra),
        );
        $monthlyAfter = (float) ($result['value'] ?? $monthly);

        DB::transaction(function () use ($company, $columns, $subscriptionId, $monthlyAfter, $persist) {
            $company->update($columns);

            if ($persist) {
                $persist();
            }

            Subscription::where('company_id', $company->id)
                ->where('asaas_subscription_id', $subscriptionId)
                ->whereIn('status', ['active', 'pending'])
                ->update(['amount' => $monthlyAfter]);
        });

        Cache::forget("asaas_payments_{$subscriptionId}");

        return ['monthly_total' => $monthlyAfter, 'subscription_id' => $subscriptionId];
    }

    /**
     * @return array{charged: float, monthly_total: float, next_due_date: CarbonImmutable, subscription_id: string}
     */
    private function subscribeWithModule(
        Company $company,
        string $module,
        Branch $branch,
        ?CreditCardDTO $creditCard,
        ?CreditCardHolderDTO $holderInfo,
        ?string $creditCardToken,
    ): array {
        $plan = $company->plan;
        $after = AddonModulePricing::extraFor($company, [$branch->id => [$module => true]]);
        $monthlyAfter = $this->monthlyTotal($company, $after);

        ['subscription' => $subscription, 'charge' => $charge] = $this->subscribeThenCharge(
            company: $company,
            plan: $plan,
            extra: $after,
            chargeAmount: $monthlyAfter,
            description: "{$this->subscriptionDescription($plan, $after)} — {$company->name}",
            externalReference: "{$module}_module_activation_{$company->id}",
            creditCard: $creditCard,
            holderInfo: $holderInfo,
            creditCardToken: $creditCardToken,
        );

        $this->persistAfterCharge($company, $charge, $subscription['id'], function () use ($company, $branch, $module, $plan, $subscription) {
            Subscription::create([
                'company_id' => $company->id,
                'asaas_subscription_id' => $subscription['id'],
                'plan' => $plan->value,
                'status' => 'active',
                'amount' => $subscription['value'],
                'billing_cycle' => 'MONTHLY',
                'next_due_date' => $subscription['nextDueDate'],
            ]);

            $company->update([
                'asaas_subscription_id' => $subscription['id'],
                'subscription_payment_method' => 'CREDIT_CARD',
            ]);

            $this->modules->contract($branch, $module);
        });

        $company->saveAsaasCreditCardFromCharge($charge);

        return [
            'charged' => $monthlyAfter,
            'monthly_total' => (float) $subscription['value'],
            'next_due_date' => CarbonImmutable::parse($subscription['nextDueDate']),
            'subscription_id' => $subscription['id'],
        ];
    }

    /**
     * Data da próxima cobrança da assinatura: o vencimento da fatura pendente já gerada
     * ou, se ainda não houver, o nextDueDate da assinatura.
     *
     * @throws SubscriptionBillingException quando a assinatura não está ativa no Asaas
     */
    private function nextChargeDate(string $subscriptionId): CarbonImmutable
    {
        return $this->activeSubscription($subscriptionId)['next_charge_date'];
    }

    /**
     * @return array{billing_type: ?string, next_charge_date: CarbonImmutable}
     *
     * @throws SubscriptionBillingException quando a assinatura não está ativa no Asaas
     */
    private function activeSubscription(string $subscriptionId): array
    {
        $subscription = $this->asaas->getSubscription($subscriptionId);

        if ($subscription['deleted'] || $subscription['status'] !== 'ACTIVE' || ! $subscription['nextDueDate']) {
            throw new SubscriptionBillingException('Sua assinatura não está ativa no momento. Fale com o suporte para regularizar antes de ativar módulos.');
        }

        $today = CarbonImmutable::today();

        $pendingDueDate = collect($this->asaas->getPendingSubscriptionPayments($subscriptionId))
            ->filter(fn (array $payment) => ($payment['status'] ?? null) === 'PENDING' && ! empty($payment['dueDate']))
            ->map(fn (array $payment) => CarbonImmutable::parse($payment['dueDate'])->startOfDay())
            ->filter(fn (CarbonImmutable $dueDate) => $dueDate->gte($today))
            ->sort()
            ->first();

        return [
            'billing_type' => $subscription['billingType'] ?? null,
            'next_charge_date' => $pendingDueDate ?? CarbonImmutable::parse($subscription['nextDueDate'])->startOfDay(),
        ];
    }

    /** Cobranças já recebidas: com alguma, o Asaas bloqueia a troca de valor no cartão. */
    private function hasPaidInvoices(string $subscriptionId): bool
    {
        return collect($this->asaas->getSubscriptionPayments($subscriptionId))
            ->contains(fn (array $payment) => in_array($payment['status'] ?? null, ['RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH'], true));
    }

    /**
     * Troca a assinatura no cartão por outra com `$monthlyAmount`, com 1º vencimento em
     * `$nextChargeDate` (a próxima cobrança da antiga). Cobra `$chargeNow` (0 = sem cobrança),
     * grava o novo estado e só então cancela a antiga. Falha antes de gravar: apaga a nova e
     * estorna a cobrança; a antiga segue como estava.
     *
     * @param  array{amount: float, description: string}  $extra
     * @param  callable(string): void  $persist  grava na empresa o id da assinatura nova (dentro da transação)
     * @return array{subscription_id: string}
     *
     * @throws CardPaymentDeclinedException|SubscriptionBillingException
     */
    private function replaceSubscription(
        Company $company,
        string $oldSubscriptionId,
        array $extra,
        float $monthlyAmount,
        CarbonImmutable $nextChargeDate,
        ?CreditCardDTO $creditCard,
        ?CreditCardHolderDTO $holderInfo,
        ?string $creditCardToken,
        float $chargeNow,
        string $chargeDescription,
        string $externalReference,
        callable $persist,
    ): array {
        try {
            $subscription = $this->asaas->createSubscription(
                customerId: $company->asaas_customer_id,
                plan: $company->plan,
                billingType: 'CREDIT_CARD',
                creditCard: $creditCardToken ? null : $creditCard,
                holderInfo: $creditCardToken ? null : $holderInfo,
                nextDueDate: $nextChargeDate->toDateString(),
                extraAmount: $extra['amount'],
                extraDescription: $extra['description'],
                creditCardToken: $creditCardToken,
            );
        } catch (RuntimeException $e) {
            if ($e->getCode() >= 400 && $e->getCode() < 500) {
                throw new CardPaymentDeclinedException(previous: $e);
            }

            throw $e;
        }

        $newSubscriptionId = $subscription['id'];
        $cancelNew = fn () => $this->undo($company, 'assinatura nova', fn () => $this->asaas->cancelSubscription($newSubscriptionId));

        $charge = null;

        if ($chargeNow > 0) {
            try {
                $charge = $this->asaas->createCreditCardCharge(
                    customerId: $company->asaas_customer_id,
                    amount: $chargeNow,
                    description: $chargeDescription,
                    externalReference: $externalReference,
                    creditCard: $creditCardToken ? null : $creditCard,
                    holderInfo: $creditCardToken ? null : $holderInfo,
                    creditCardToken: $creditCardToken,
                );
            } catch (\Throwable $e) {
                $cancelNew();

                throw $e;
            }

            if (($charge['status'] ?? '') !== 'CONFIRMED') {
                $cancelNew();

                throw CardPaymentDeclinedException::fromCharge($charge);
            }
        }

        try {
            DB::transaction(function () use ($company, $persist, $newSubscriptionId, $monthlyAmount, $nextChargeDate) {
                $persist($newSubscriptionId);

                Subscription::create([
                    'company_id' => $company->id,
                    'asaas_subscription_id' => $newSubscriptionId,
                    'plan' => $company->plan->value,
                    'status' => 'active',
                    'amount' => $monthlyAmount,
                    'billing_cycle' => 'MONTHLY',
                    'next_due_date' => $nextChargeDate->toDateString(),
                ]);
            });
        } catch (\Throwable $e) {
            if ($charge) {
                $this->undo($company, 'cobrança (estorno)', fn () => $this->asaas->refundPayment($charge['id']));
            }
            $cancelNew();

            throw $e;
        }

        // Cartão digitado: guarda o token para as próximas mudanças de valor da assinatura.
        $company->saveAsaasCreditCardFromCharge($charge ?? $subscription);

        $this->retireSubscription($company, $oldSubscriptionId);

        return ['subscription_id' => $newSubscriptionId];
    }

    private function proratedCharge(float $monthlyAmount, CarbonImmutable $nextChargeDate): float
    {
        $amount = AddonModulePricing::prorate($monthlyAmount, CarbonImmutable::today(), $nextChargeDate);

        return $amount >= self::MIN_CHARGE ? $amount : 0.0;
    }

    /**
     * @param  array{amount: float, description: string}  $extra
     */
    private function monthlyTotal(Company $company, array $extra): float
    {
        return ($company->plan?->monthlyPrice() ?? 0.0) + $extra['amount'];
    }

    /**
     * Mesmo formato que AsaasService::createSubscription usa na descrição da assinatura.
     *
     * @param  array{amount: float, description: string}  $extra
     */
    private function subscriptionDescription(Plan $plan, array $extra): string
    {
        return $extra['description'] !== ''
            ? "{$plan->asaasDescription()} + {$extra['description']}"
            : $plan->asaasDescription();
    }

    /**
     * Grava no banco o resultado de uma cobrança já aprovada. Se a gravação falhar, a
     * cobrança é estornada e a assinatura nova apagada, para não ficar cobrança sem registro.
     */
    private function persistAfterCharge(Company $company, array $charge, string $subscriptionId, callable $persist): void
    {
        try {
            DB::transaction($persist);
        } catch (\Throwable $e) {
            $this->undo($company, 'cobrança aprovada (estorno)', fn () => $this->asaas->refundPayment($charge['id']));
            $this->undo($company, 'assinatura criada', fn () => $this->asaas->cancelSubscription($subscriptionId));

            throw $e;
        }
    }

    /**
     * Cancela a assinatura substituída. A nova já está paga e gravada, então uma falha
     * aqui não desfaz a troca: vira alerta, porque o cliente ficaria com duas assinaturas.
     */
    public function retireSubscription(Company $company, string $subscriptionId): void
    {
        try {
            $this->asaas->cancelSubscription($subscriptionId);

            Subscription::where('company_id', $company->id)
                ->where('asaas_subscription_id', $subscriptionId)
                ->whereIn('status', ['active', 'pending', 'overdue'])
                ->update(['status' => 'cancelled']);
        } catch (\Throwable $e) {
            Log::channel('discord')->error('Assinatura antiga não foi cancelada no Asaas — conferir cobrança em duplicidade', [
                'type' => 'payments',
                'company_id' => $company->id,
                'subscription_id' => $subscriptionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Desfaz um passo já executado no Asaas. Se o próprio desfazer falhar, o caso precisa
     * de ação manual: vai para o Discord com o que ficou pendurado.
     */
    private function undo(Company $company, string $step, callable $undo): void
    {
        try {
            $undo();
        } catch (\Throwable $e) {
            Log::channel('discord')->error("Cobrança de assinatura: falha ao desfazer {$step} — verificar no Asaas", [
                'type' => 'payments',
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @throws SubscriptionBillingException assinatura ausente, inativa ou fora do cartão
     */
    private function cardSubscriptionId(Company $company): string
    {
        $subscriptionId = $company->asaas_subscription_id;

        if (! $subscriptionId || ! $company->asaas_customer_id) {
            throw new SubscriptionBillingException('Sua empresa não tem assinatura para atualizar o cartão. Fale com o suporte.');
        }

        $subscription = $this->asaas->getSubscription($subscriptionId);

        if ($subscription['deleted'] || $subscription['status'] !== 'ACTIVE') {
            throw new SubscriptionBillingException('Sua assinatura não está ativa no momento. Fale com o suporte para regularizar.');
        }

        if (($subscription['billingType'] ?? null) !== 'CREDIT_CARD') {
            throw new SubscriptionBillingException('Sua assinatura não é cobrada no cartão de crédito. Pague a fatura em aberto pelo link em "Cobranças recentes" ou fale com o suporte.');
        }

        return $subscriptionId;
    }

    /**
     * Faturas vencidas da assinatura, da mais antiga para a mais nova.
     *
     * @return array<int, array{id: string, value: float, dueDate: string}>
     */
    private function overdueInvoices(Company $company, string $subscriptionId): array
    {
        return collect($this->asaas->getCustomerOverduePayments($company->asaas_customer_id))
            ->filter(fn (array $payment) => ($payment['subscription'] ?? null) === $subscriptionId
                && ($payment['status'] ?? null) === 'OVERDUE'
                && ! empty($payment['id']))
            ->sortBy('dueDate')
            ->map(fn (array $payment) => [
                'id' => $payment['id'],
                'value' => (float) ($payment['value'] ?? 0),
                'dueDate' => (string) ($payment['dueDate'] ?? ''),
            ])
            ->values()
            ->all();
    }

    /**
     * Paga uma fatura vencida com o cartão. Recusa sem nada pago antes sobe como
     * CardPaymentDeclinedException (nada mudou); recusa depois de outra fatura paga vira
     * mensagem dizendo o que ficou pago. Erro de comunicação não é retentado: o pagamento
     * com cartão do Asaas não é idempotente.
     *
     * @param  array{id: string, value: float, dueDate: string}  $invoice
     * @param  array<int, array{id: string, value: float, dueDate: string}>  $alreadyPaid
     */
    private function payOverdueInvoice(Company $company, array $invoice, array $alreadyPaid, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo): void
    {
        try {
            $payment = $this->asaas->payWithCreditCard($invoice['id'], $creditCard, $holderInfo);
        } catch (CardPaymentDeclinedException $e) {
            throw $alreadyPaid === [] ? $e : $this->partialPaymentException($invoice, $alreadyPaid, $e->reason);
        } catch (\Throwable $e) {
            Log::channel('discord')->error('Troca de cartão: resultado incerto ao pagar fatura vencida — conferir no Asaas antes de tentar de novo', [
                'type' => 'payments',
                'company_id' => $company->id,
                'payment_id' => $invoice['id'],
                'error' => $e->getMessage(),
            ]);

            throw new SubscriptionBillingException('Não conseguimos confirmar o pagamento da fatura com o Asaas. Aguarde alguns minutos e recarregue a página antes de tentar de novo.');
        }

        if (! in_array($payment['status'] ?? null, ['CONFIRMED', 'RECEIVED'], true)) {
            $declined = CardPaymentDeclinedException::fromCharge($payment);

            throw $alreadyPaid === [] ? $declined : $this->partialPaymentException($invoice, $alreadyPaid, $declined->reason);
        }

        $company->saveAsaasCreditCardFromCharge($payment);
    }

    /**
     * @param  array{id: string, value: float, dueDate: string}  $declinedInvoice
     * @param  array<int, array{id: string, value: float, dueDate: string}>  $paid
     */
    private function partialPaymentException(array $declinedInvoice, array $paid, ?string $reason): SubscriptionBillingException
    {
        $paidTotal = number_format((float) collect($paid)->sum('value'), 2, ',', '.');
        $dueDate = CarbonImmutable::parse($declinedInvoice['dueDate'])->format('d/m/Y');

        return new SubscriptionBillingException(
            "Pagamos R$ {$paidTotal} em faturas vencidas, mas a fatura de {$dueDate} foi recusada"
            .($reason ? ": {$reason}" : '')
            .'. O cartão da assinatura não foi trocado. Tente outro cartão para quitar o restante.'
        );
    }

    /**
     * Põe o cartão na assinatura. Sem fatura paga antes, falha sobe (nada mudou). Com fatura
     * já paga, falha aqui não desfaz o pagamento: vira alerta e o resultado avisa a tela.
     *
     * @param  array<int, array{id: string, value: float, dueDate: string}>  $paid
     */
    private function replaceSubscriptionCard(Company $company, string $subscriptionId, array $paid, CreditCardDTO $creditCard, CreditCardHolderDTO $holderInfo, string $remoteIp): bool
    {
        try {
            $response = $this->asaas->updateSubscriptionCreditCard($subscriptionId, $creditCard, $holderInfo, $remoteIp);
            $company->saveAsaasCreditCardFromCharge($response);

            return true;
        } catch (\Throwable $e) {
            if ($paid === []) {
                throw $e;
            }

            Log::channel('discord')->error('Troca de cartão: fatura vencida paga, mas o cartão não foi para a assinatura', [
                'type' => 'payments',
                'company_id' => $company->id,
                'subscription_id' => $subscriptionId,
                'paid_payment_ids' => collect($paid)->pluck('id')->all(),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function hasPendingDeclinedSetupFee(Company $company): bool
    {
        return $company->setup_fee_paid_at === null
            && isset($company->billing_notices['deferred_setup_failed'])
            && ($company->plan?->setupFee() ?? 0.0) > 0;
    }

    /**
     * Quita a taxa de ativação D+7 recusada anteriormente usando o novo cartão durante `updateCard()`.
     *
     * @param  array<int, array{id: string, value: float, dueDate: string}>  $alreadyPaid
     * @return array{id: string, value: float, dueDate: string}|null
     */
    private function payPendingDeferredSetupFee(
        Company $company,
        array $alreadyPaid,
        CreditCardDTO $creditCard,
        CreditCardHolderDTO $holderInfo,
    ): ?array {
        $plan = $company->plan ?? Plan::Veddi;
        $fee = $plan->setupFee();

        if ($fee <= 0) {
            return null;
        }

        $reference = ActivationPaymentService::chargeReference($company);
        $existing = collect($this->asaas->getPaymentsByReference($company->asaas_customer_id, $reference))
            ->first(fn (array $c) => ! ($c['deleted'] ?? false)
                && empty($c['refunds'])
                && in_array($c['status'] ?? null, ['CONFIRMED', 'RECEIVED', 'RECEIVED_IN_CASH'], true));

        if ($existing) {
            $notices = $company->billing_notices ?? [];
            unset($notices['deferred_setup_failed']);

            $company->update([
                'asaas_setup_charge_id' => $existing['id'],
                'setup_fee_paid_at' => now(),
                'setup_fee_due_at' => null,
                'billing_notices' => $notices ?: null,
            ]);

            return ['id' => (string) $existing['id'], 'value' => $fee, 'dueDate' => now()->toDateString()];
        }

        $invoice = ['id' => $reference, 'value' => $fee, 'dueDate' => now()->toDateString()];

        try {
            $charge = $this->asaas->createCreditCardCharge(
                customerId: $company->asaas_customer_id,
                amount: $fee,
                description: "Taxa de ativação ({$plan->label()}) — {$company->name}",
                externalReference: $reference,
                creditCard: $creditCard,
                holderInfo: $holderInfo,
            );
        } catch (CardPaymentDeclinedException $e) {
            throw $alreadyPaid === [] ? $e : $this->partialPaymentException($invoice, $alreadyPaid, $e->reason);
        } catch (RuntimeException $e) {
            if ($e->getCode() === 400) {
                $declined = new CardPaymentDeclinedException($e->getMessage(), previous: $e);

                throw $alreadyPaid === [] ? $declined : $this->partialPaymentException($invoice, $alreadyPaid, $declined->reason);
            }

            throw new SubscriptionBillingException('Não conseguimos confirmar o pagamento da taxa de ativação com o Asaas. Aguarde alguns minutos e tente de novo.');
        }

        if (! in_array($charge['status'] ?? null, ['CONFIRMED', 'RECEIVED', 'RECEIVED_IN_CASH'], true)) {
            $declined = CardPaymentDeclinedException::fromCharge($charge);

            throw $alreadyPaid === [] ? $declined : $this->partialPaymentException($invoice, $alreadyPaid, $declined->reason);
        }

        $notices = $company->billing_notices ?? [];
        unset($notices['deferred_setup_failed']);

        $company->update([
            'asaas_setup_charge_id' => $charge['id'],
            'setup_fee_paid_at' => now(),
            'setup_fee_due_at' => null,
            'billing_notices' => $notices ?: null,
        ]);
        $company->saveAsaasCreditCardFromCharge($charge);

        return ['id' => (string) $charge['id'], 'value' => $fee, 'dueDate' => now()->toDateString()];
    }

    /**
     * Sai do atraso/bloqueio na hora, sem esperar o webhook — mas só se não sobrou nada
     * vencido no Asaas. Se a conferência falhar, o webhook PAYMENT_CONFIRMED reativa depois.
     *
     * @param  array<int, array{id: string, value: float, dueDate: string}>  $paid
     */
    private function reactivateAfterOverduePaid(Company $company, array $paid): bool
    {
        if (! $company->isOverdue() && ! $company->isBlocked()) {
            return false;
        }

        try {
            return $this->companies->reactivateIfNothingOverdue($company, $this->asaas, collect($paid)->pluck('id')->all());
        } catch (\Throwable $e) {
            Log::channel('payments')->warning('Troca de cartão: fatura paga, reativação fica para o webhook', [
                'company_id' => $company->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Uma operação de cobrança por empresa por vez: clique duplo ou duas abas não podem
     * cobrar duas vezes.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withCompanyLock(Company $company, callable $callback): mixed
    {
        $lock = Cache::lock("subscription-billing:company:{$company->id}", 120);

        if (! $lock->get()) {
            throw new SubscriptionBillingException('Já existe um pagamento em processamento para esta empresa. Aguarde alguns segundos e atualize a página.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
