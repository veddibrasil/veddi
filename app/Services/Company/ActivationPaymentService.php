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
use App\Mail\BillingNotice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyNotification;
use App\Models\PaymentTerminal;
use App\Models\Subscription;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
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
    public const MAX_TERMINALS_PER_BRANCH = 20;

    public const MAX_PLANNED_BRANCHES = 20;

    public function __construct(
        private AsaasServiceInterface $asaas,
        private SubscriptionBillingService $billing,
        private CompanyService $companies,
        private BranchModuleService $modules,
    ) {}

    /** Dias de carência entre informar o cartão na ativação e a 1ª cobrança (0 = cobra na hora). */
    public static function billingDelayDays(): int
    {
        return max(0, (int) config('plans.activation_billing_delay_days', 7));
    }

    /**
     * Carência de D+7 na ativação só vale uma vez por empresa e nunca para contas canceladas
     * retornando (evita ciclo infinito de ativar, cancelar no D+6 e reativar de graça).
     */
    public static function canUseDeferredActivation(Company $company): bool
    {
        return self::billingDelayDays() > 0
            && ! $company->isCancelled()
            && ! isset($company->billing_notices['deferred_activation_used']);
    }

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

    /**
     * Valor da 1ª cobrança: taxa de ativação (só na primeira vez) + 1º mês + filiais extras + módulos + maquininhas.
     *
     * @param  array<int, array<string, bool|string>>  $overrides
     * @param  array<string, array<string, bool>>  $plannedBranchModules
     */
    public static function amountFor(
        Company $company,
        array $overrides = [],
        ?int $terminals = null,
        ?int $activeBranches = null,
        array $plannedBranchModules = [],
    ): float {
        $plan = $company->plan ?? Plan::Veddi;

        return round(
            ($company->setup_fee_paid_at === null ? $plan->setupFee() : 0.0)
            + $plan->monthlyPrice()
            + AddonModulePricing::extraFor(
                $company,
                $overrides,
                activeBranches: $activeBranches,
                terminals: $terminals,
                plannedBranchModules: $plannedBranchModules,
            )['amount'],
            2,
        );
    }

    /**
     * Quantas filiais novas ainda cabem na ativação (respeita limite do plano e teto de segurança).
     */
    public static function maxAdditionalBranchesOnActivation(Company $company): int
    {
        $plan = $company->plan ?? Plan::Veddi;
        $existingActive = AddonModulePricing::activeBranchCount($company);
        $planMax = $plan->maxBranches();

        if ($planMax !== null) {
            return min(self::MAX_PLANNED_BRANCHES, max(0, $planMax - $existingActive));
        }

        return self::MAX_PLANNED_BRANCHES;
    }

    /**
     * Normaliza filiais planejadas durante a ativação, seus módulos e maquininhas.
     * Ignora excedentes acima do limite do plano, nomes vazios e módulos bloqueados.
     *
     * @param  array<int, array<string, mixed>>  $plannedBranches
     * @param  array<int|string, array<string, mixed>>  $moduleGrid
     * @param  array<int|string, mixed>  $terminalCounts
     * @return array{
     *     branches: list<array{key: string, name: string, phone: string}>,
     *     grid: array<string, array<string, string>>,
     *     billable_modules: array<string, array<string, bool>>,
     *     terminals: array<string, int>,
     *     terminals_total: int,
     *     total_active_branches: int,
     * }
     */
    public function normalizePlannedBranches(
        Company $company,
        array $plannedBranches,
        array $moduleGrid = [],
        array $terminalCounts = [],
    ): array {
        $existingActive = AddonModulePricing::activeBranchCount($company);
        $maxNew = self::maxAdditionalBranchesOnActivation($company);
        $available = BranchModuleService::availableModulesFor($company);

        $branches = [];
        $grid = [];
        $billableModules = [];
        $terminals = [];
        $terminalsTotal = 0;
        $seenKeys = [];

        foreach ($plannedBranches as $index => $item) {
            if (count($branches) >= $maxNew) {
                break;
            }

            if (! is_array($item)) {
                continue;
            }

            $name = mb_substr(trim((string) ($item['name'] ?? '')), 0, 100);
            if ($name === '') {
                continue;
            }

            $rawKey = is_string($item['key'] ?? null) ? trim($item['key']) : '';
            $key = preg_match('/^new_[a-zA-Z0-9_-]{1,32}$/', $rawKey) ? $rawKey : 'new_'.($index + 1);
            if (isset($seenKeys[$key])) {
                continue;
            }
            $seenKeys[$key] = true;

            $phone = mb_substr(trim((string) ($item['phone'] ?? '')), 0, 20);

            $requestedModules = (array) ($moduleGrid[$key] ?? []);
            $picked = [];
            foreach ($available as $module) {
                $raw = $requestedModules[$module] ?? false;
                if ($raw === true || $raw === 'paid' || $raw === '1' || $raw === 1) {
                    $picked[] = $module;
                }
            }

            $normalizedModules = BranchModuleService::normalizeModuleList($picked, $company);
            $states = [];
            $billable = [];
            foreach ($available as $module) {
                $enabled = in_array($module, $normalizedModules, true);
                $states[$module] = $enabled ? 'paid' : 'off';
                if ($enabled) {
                    $billable[$module] = false;
                }
            }

            $hasPdv = ($states['pdv'] ?? 'off') !== 'off';
            $branchTerminals = $hasPdv
                ? max(0, min(self::MAX_TERMINALS_PER_BRANCH, (int) ($terminalCounts[$key] ?? 0)))
                : 0;

            $branches[] = ['key' => $key, 'name' => $name, 'phone' => $phone];
            $grid[$key] = $states;
            $billableModules[$key] = $billable;
            $terminals[$key] = $branchTerminals;
            $terminalsTotal += $branchTerminals;
        }

        return [
            'branches' => $branches,
            'grid' => $grid,
            'billable_modules' => $billableModules,
            'terminals' => $terminals,
            'terminals_total' => $terminalsTotal,
            'total_active_branches' => $existingActive + count($branches),
        ];
    }

    /**
     * Normaliza a quantidade de maquininhas escolhidas por filial ativa na ativação.
     * Exige módulo PDV na filial, ignora filiais de outras empresas e nunca reduz abaixo das
     * maquininhas já fisicamente ativas.
     *
     * @param  array<int|string, mixed>  $terminalCounts  filial_id => quantidade
     * @param  array<int, array<string, string>>  $normalizedGrid
     * @return array{by_branch: array<int, int>, total: int}
     */
    public function normalizeTerminalCounts(Company $company, array $terminalCounts, array $normalizedGrid = []): array
    {
        $access = app(ModuleAccess::class);
        $access->flush();

        $byBranch = [];
        $total = 0;

        foreach ($access->activeBranches($company) as $branch) {
            $hasPdv = array_key_exists($branch->id, $normalizedGrid)
                ? (($normalizedGrid[$branch->id]['pdv'] ?? 'off') !== 'off')
                : $access->has($branch, 'pdv');

            $activeFloor = PaymentTerminal::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('status', PaymentTerminal::STATUS_ACTIVE)
                ->billable()
                ->count();

            $requested = array_key_exists($branch->id, $terminalCounts)
                ? (int) $terminalCounts[$branch->id]
                : AddonModulePricing::billableTerminalCount($company, $branch->id);

            $count = ! $hasPdv && $activeFloor === 0
                ? 0
                : max($activeFloor, min(self::MAX_TERMINALS_PER_BRANCH, $requested));

            $byBranch[$branch->id] = $count;
            $total += $count;
        }

        // Maquininhas cobradas legadas sem filial associada continuam na contagem total.
        $unassigned = PaymentTerminal::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->whereNull('branch_id')
            ->billable()
            ->count();

        return [
            'by_branch' => $byBranch,
            'total' => $total + $unassigned,
        ];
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
     * @param  array<int|string, array<string, mixed>>|null  $moduleGrid  filial => módulo => bool|off|paid|complimentary
     * @param  array<int|string, mixed>|null  $terminalCounts  filial => quantidade de maquininhas
     * @param  array<int, array<string, mixed>>|null  $plannedBranches  filiais novas adicionadas na ativação
     * @return bool false quando outra tentativa está em andamento ou a empresa já não espera pagamento
     *
     * @throws CardPaymentDeclinedException
     * @throws ActivationPendingException
     */
    public function payByCard(
        Company $company,
        CreditCardDTO $creditCard,
        CreditCardHolderDTO $holderInfo,
        ?array $moduleGrid = null,
        ?array $terminalCounts = null,
        ?array $plannedBranches = null,
    ): bool {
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

            $grid = null;
            $overrides = [];

            if ($moduleGrid !== null) {
                $selection = $this->modules->normalizeActivationSelection($company, $moduleGrid);
                $grid = $selection['grid'];
                $overrides = $selection['overrides'];
            }

            $desiredTerminals = null;
            $terminalsTotal = null;

            if ($terminalCounts !== null) {
                $normalizedTerminals = $this->normalizeTerminalCounts($company, $terminalCounts, $grid ?? []);
                $desiredTerminals = $normalizedTerminals['by_branch'];
                $terminalsTotal = $normalizedTerminals['total'];
            }

            $planned = $plannedBranches !== null && $plannedBranches !== []
                ? $this->normalizePlannedBranches($company, $plannedBranches, $moduleGrid ?? [], $terminalCounts ?? [])
                : null;

            $activeBranches = $planned && $planned['branches'] !== [] ? $planned['total_active_branches'] : null;
            $plannedBranchModules = $planned ? $planned['billable_modules'] : [];

            if ($planned && $planned['terminals_total'] > 0) {
                $terminalsTotal = ($terminalsTotal ?? AddonModulePricing::billableTerminalCount($company)) + $planned['terminals_total'];
            }

            if (self::canUseDeferredActivation($company)) {
                $this->activateDeferred(
                    $company,
                    $creditCard,
                    $holderInfo,
                    $grid,
                    $overrides,
                    $desiredTerminals,
                    $terminalsTotal,
                    $planned,
                    $activeBranches,
                    $plannedBranchModules,
                );
            } else {
                $this->pay(
                    $company,
                    $creditCard,
                    $holderInfo,
                    $grid,
                    $overrides,
                    $desiredTerminals,
                    $terminalsTotal,
                    $planned,
                    $activeBranches,
                    $plannedBranchModules,
                );
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Cobra a taxa de ativação adiada quando chega a data `setup_fee_due_at` (D+7).
     * Idempotente por `externalReference` no Asaas: nunca cobra duas vezes.
     *
     * @return 'charged'|'already_paid'|'declined'|'skipped'
     */
    public function chargeDeferredSetupFee(Company $company): string
    {
        $lock = Cache::lock(self::lockKey($company), 120);

        if (! $lock->get()) {
            return 'skipped';
        }

        try {
            $company->refresh();

            if ($company->setup_fee_paid_at !== null
                || $company->setup_fee_due_at === null
                || $company->setup_fee_due_at->isFuture()
                || $company->cancels_at !== null
                || ! $company->asaas_subscription_id
                || ! in_array($company->status, ['ACTIVE', 'OVERDUE'], true)) {
                return 'skipped';
            }

            $plan = $company->plan ?? Plan::Veddi;
            $fee = $plan->setupFee();

            if ($fee <= 0) {
                $company->update(['setup_fee_due_at' => null]);

                return 'skipped';
            }

            $existing = $this->existingCharge($company, $fee);

            if ($existing !== null) {
                $company->update([
                    'asaas_setup_charge_id' => $existing['id'],
                    'setup_fee_paid_at' => now(),
                    'setup_fee_due_at' => null,
                ]);

                return 'already_paid';
            }

            if (! $company->hasSavedAsaasCard()) {
                if (! isset($company->billing_notices['deferred_setup_missing_token'])) {
                    $notices = array_merge($company->billing_notices ?? [], [
                        'deferred_setup_missing_token' => now()->toDateTimeString(),
                    ]);
                    $company->update(['billing_notices' => $notices]);

                    Log::channel('discord')->error('Taxa de ativação D+7 sem cartão tokenizado salvo — conferir no Asaas', [
                        'type' => 'payments',
                        'company_id' => $company->id,
                    ]);
                }

                return 'skipped';
            }

            try {
                $charge = $this->asaas->createCreditCardCharge(
                    customerId: $company->asaas_customer_id,
                    amount: $fee,
                    description: "Taxa de ativação ({$plan->label()}) — {$company->name}",
                    externalReference: self::chargeReference($company),
                    creditCardToken: $company->asaas_credit_card_token,
                );
            } catch (CardPaymentDeclinedException $e) {
                $this->handleDeferredSetupDecline($company, $e->reason);

                return 'declined';
            } catch (RuntimeException $e) {
                // Só 400 é recusa do cartão/banco; 401/403/404/429/5xx sobem para retentar no próximo ciclo.
                if ($e->getCode() === 400) {
                    $this->handleDeferredSetupDecline($company, $e->getMessage());

                    return 'declined';
                }

                throw $e;
            }

            if (($charge['status'] ?? null) === 'AWAITING_RISK_ANALYSIS') {
                $company->update(['asaas_setup_charge_id' => $charge['id'] ?? $company->asaas_setup_charge_id]);

                Log::channel('payments')->info('Taxa de ativação D+7 em análise de risco no Asaas — aguardando webhook', [
                    'company_id' => $company->id,
                    'charge_id' => $charge['id'] ?? null,
                ]);

                return 'skipped';
            }

            if (! in_array($charge['status'] ?? null, ['CONFIRMED', 'RECEIVED', 'RECEIVED_IN_CASH'], true)) {
                $this->handleDeferredSetupDecline($company, $charge['creditCard']['declineReason'] ?? null);

                return 'declined';
            }

            $company->update([
                'asaas_setup_charge_id' => $charge['id'],
                'setup_fee_paid_at' => now(),
                'setup_fee_due_at' => null,
            ]);

            Log::channel('payments')->info('Taxa de ativação adiada (D+7) cobrada com sucesso', [
                'company_id' => $company->id,
                'charge_id' => $charge['id'],
                'amount' => $fee,
            ]);

            return 'charged';
        } finally {
            $lock->release();
        }
    }

    /**
     * Ativação com cobrança após N dias (D+7): valida e tokeniza o cartão criando a assinatura
     * mensal com `nextDueDate` futuro (sem cobrar hoje), libera todos os módulos escolhidos e
     * agenda a taxa de ativação única para o mesmo dia.
     *
     * @param  array<int, array<string, string>>|null  $grid
     * @param  array<int, array<string, bool|string>>  $overrides
     * @param  array<int, int>|null  $desiredTerminals
     * @param  array{branches: list<array{key: string, name: string, phone: string}>, grid: array<string, array<string, string>>, billable_modules: array<string, array<string, bool>>, terminals: array<string, int>, terminals_total: int, total_active_branches: int}|null  $planned
     * @param  array<string, array<string, bool>>  $plannedBranchModules
     */
    private function activateDeferred(
        Company $company,
        CreditCardDTO $creditCard,
        CreditCardHolderDTO $holderInfo,
        ?array $grid,
        array $overrides,
        ?array $desiredTerminals = null,
        ?int $terminalsTotal = null,
        ?array $planned = null,
        ?int $activeBranches = null,
        array $plannedBranchModules = [],
    ): void {
        $this->ensureAsaasCustomer($company, $holderInfo);

        $plan = $company->plan ?? Plan::Veddi;
        $extra = AddonModulePricing::extraFor(
            $company,
            $overrides,
            activeBranches: $activeBranches,
            terminals: $terminalsTotal,
            plannedBranchModules: $plannedBranchModules,
        );
        $monthlyAmount = round($plan->monthlyPrice() + $extra['amount'], 2);
        $billingDate = now()->addDays(self::billingDelayDays());

        $orphan = $this->existingSubscription($company);
        $subscription = null;
        $createdNewSubscription = false;

        if ($orphan !== null) {
            // Se a tentativa anterior criou a assinatura no mesmo valor e o cartão já está salvo,
            // reaproveita sem chamar o Asaas de novo; senão cancela a sobra (nada foi cobrado) e cria limpa.
            if (abs($orphan['value'] - $monthlyAmount) < 0.01 && $company->hasSavedAsaasCard()) {
                $subscription = $orphan;
            } else {
                $this->asaas->cancelSubscription($orphan['id']);
            }
        }

        if ($subscription === null) {
            if (Cache::has($this->unconfirmedKey($company))) {
                throw new ActivationPendingException('Sua ativação anterior ainda está sendo confirmada. Aguarde alguns minutos antes de tentar de novo.');
            }

            try {
                $subscription = $this->asaas->createSubscription(
                    customerId: $company->asaas_customer_id,
                    plan: $plan,
                    billingType: 'CREDIT_CARD',
                    creditCard: $creditCard,
                    holderInfo: $holderInfo,
                    nextDueDate: $billingDate->toDateString(),
                    extraAmount: $extra['amount'],
                    extraDescription: $extra['description'],
                    externalReference: self::subscriptionReference($company),
                );
                $createdNewSubscription = true;
            } catch (CardPaymentDeclinedException|AsaasCircuitOpenException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                if ($e->getCode() >= 400 && $e->getCode() < 500) {
                    throw new CardPaymentDeclinedException(previous: $e);
                }

                if ($e->getCode() === 0 || $e->getCode() >= 500) {
                    Cache::put($this->unconfirmedKey($company), true, now()->addMinutes(3));
                }

                throw $e;
            }
        }

        $this->persistDeferred($company, $subscription, $billingDate, $grid, $createdNewSubscription, $desiredTerminals, $planned);
    }

    /**
     * @param  array<int, array<string, string>>|null  $grid
     * @param  array<int, array<string, bool|string>>  $overrides
     * @param  array<int, int>|null  $desiredTerminals
     * @param  array{branches: list<array{key: string, name: string, phone: string}>, grid: array<string, array<string, string>>, billable_modules: array<string, array<string, bool>>, terminals: array<string, int>, terminals_total: int, total_active_branches: int}|null  $planned
     * @param  array<string, array<string, bool>>  $plannedBranchModules
     */
    private function pay(
        Company $company,
        CreditCardDTO $creditCard,
        CreditCardHolderDTO $holderInfo,
        ?array $grid = null,
        array $overrides = [],
        ?array $desiredTerminals = null,
        ?int $terminalsTotal = null,
        ?array $planned = null,
        ?int $activeBranches = null,
        array $plannedBranchModules = [],
    ): void {
        $this->ensureAsaasCustomer($company, $holderInfo);

        // Falha na consulta interrompe aqui: sem saber se já foi cobrado, não se cobra.
        $charge = $this->existingCharge($company, self::amountFor($company, $overrides, $terminalsTotal, $activeBranches, $plannedBranchModules));

        if ($charge !== null) {
            Log::channel('payments')->warning('Ativação: cobrança já aprovada no Asaas, reaproveitada sem cobrar de novo', [
                'company_id' => $company->id,
                'charge_id' => $charge['id'],
            ]);

            $subscription = $this->existingSubscription($company) ?? $this->createSubscription($company, $creditCard, $holderInfo, $overrides, $terminalsTotal, $activeBranches, $plannedBranchModules);
        } else {
            if (Cache::has($this->unconfirmedKey($company))) {
                throw new ActivationPendingException('Seu pagamento anterior ainda está sendo confirmado. Aguarde alguns minutos antes de tentar de novo.');
            }

            try {
                ['subscription' => $subscription, 'charge' => $charge] = $this->charge($company, $creditCard, $holderInfo, $overrides, $terminalsTotal, $activeBranches, $plannedBranchModules);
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

        $this->persist($company, $charge, $subscription, $grid, $desiredTerminals, $planned);
    }

    private function ensureAsaasCustomer(Company $company, CreditCardHolderDTO $holderInfo): void
    {
        // Empresa criada pelo Super Admin pode chegar aqui sem cliente no Asaas.
        if (! $company->asaas_customer_id) {
            $company->update(['asaas_customer_id' => $this->asaas->findOrCreateCustomer(new AsaasCustomerDTO(
                name: $company->name,
                email: $holderInfo->email,
                cpfCnpj: preg_replace('/\D/', '', (string) ($company->owner_cpf_cnpj ?: $holderInfo->cpfCnpj)),
            ))]);
        }
    }

    /**
     * Cobrança de ativação já paga (ou em análise) desta empresa no Asaas.
     *
     * @return array<string, mixed>|null
     *
     * @throws ActivationPendingException
     */
    private function existingCharge(Company $company, ?float $expectedAmount = null): ?array
    {
        $expectedAmount ??= self::amountFor($company);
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
            if ((float) ($charge['value'] ?? 0) < $expectedAmount - 0.009) {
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
     * @param  array<int, array<string, bool|string>>  $overrides
     * @param  array<string, array<string, bool>>  $plannedBranchModules
     * @return array{subscription: array{id: string, value: float, nextDueDate: ?string}, charge: array<string, mixed>}
     *
     * @throws CardPaymentDeclinedException
     */
    private function charge(
        Company $company,
        CreditCardDTO $creditCard,
        CreditCardHolderDTO $holderInfo,
        array $overrides = [],
        ?int $terminalsTotal = null,
        ?int $activeBranches = null,
        array $plannedBranchModules = [],
    ): array {
        $plan = $company->plan;
        $extra = AddonModulePricing::extraFor(
            $company,
            $overrides,
            activeBranches: $activeBranches,
            terminals: $terminalsTotal,
            plannedBranchModules: $plannedBranchModules,
        );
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
            chargeAmount: self::amountFor($company, $overrides, $terminalsTotal, $activeBranches, $plannedBranchModules),
            description: $description,
            externalReference: self::chargeReference($company),
            creditCard: $creditCard,
            holderInfo: $holderInfo,
            subscriptionReference: self::subscriptionReference($company),
        );
    }

    /**
     * Assinatura para uma cobrança que já foi paga: o 1º mês está nela, a mensalidade começa no mês seguinte.
     *
     * @param  array<int, array<string, bool|string>>  $overrides
     * @param  array<string, array<string, bool>>  $plannedBranchModules
     */
    private function createSubscription(
        Company $company,
        CreditCardDTO $creditCard,
        CreditCardHolderDTO $holderInfo,
        array $overrides = [],
        ?int $terminalsTotal = null,
        ?int $activeBranches = null,
        array $plannedBranchModules = [],
    ): array {
        $extra = AddonModulePricing::extraFor(
            $company,
            $overrides,
            activeBranches: $activeBranches,
            terminals: $terminalsTotal,
            plannedBranchModules: $plannedBranchModules,
        );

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
     * Grava a ativação adiada (D+7). Se o banco falhar, cancela a assinatura recém-criada
     * (nada foi cobrado ainda) para o cliente tentar novamente sem sobras.
     *
     * @param  array<int, array<string, string>>|null  $grid
     * @param  array<int, int>|null  $desiredTerminals
     * @param  array{branches: list<array{key: string, name: string, phone: string}>, grid: array<string, array<string, string>>, billable_modules: array<string, array<string, bool>>, terminals: array<string, int>, terminals_total: int, total_active_branches: int}|null  $planned
     */
    private function persistDeferred(
        Company $company,
        array $subscription,
        \Carbon\CarbonInterface $billingDate,
        ?array $grid,
        bool $createdNewSubscription,
        ?array $desiredTerminals = null,
        ?array $planned = null,
    ): void {
        $previousSubscriptionId = $company->asaas_subscription_id;
        $plan = $company->plan ?? Plan::Veddi;
        $setupFeeDueAt = ($company->setup_fee_paid_at === null && $plan->setupFee() > 0)
            ? $billingDate->copy()->startOfDay()
            : null;

        try {
            DB::transaction(function () use ($company, $subscription, $setupFeeDueAt, $grid, $desiredTerminals, $planned) {
                [$resolvedGrid, $resolvedTerminals] = $this->createPlannedBranches($company, $grid, $desiredTerminals, $planned);

                if ($resolvedGrid !== null) {
                    $this->modules->applySelection($company, $resolvedGrid);
                    $company->refresh();
                }

                if ($resolvedTerminals !== null) {
                    $this->syncActivationTerminals($company, $resolvedTerminals);
                }

                $notices = array_merge($company->billing_notices ?? [], [
                    'deferred_activation_used' => now()->toDateTimeString(),
                ]);

                $company->update([
                    'trial_ends_at' => null,
                    'cancels_at' => null,
                    'pending_plan' => null,
                    'asaas_subscription_id' => $subscription['id'],
                    'subscription_payment_method' => 'CREDIT_CARD',
                    'setup_fee_due_at' => $setupFeeDueAt,
                    'billing_notices' => $notices,
                ]);
                $company->saveAsaasCreditCardFromCharge($subscription);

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
            if ($createdNewSubscription) {
                try {
                    $this->asaas->cancelSubscription($subscription['id']);
                } catch (\Throwable) {
                    // Se o cancelamento também falhar, a próxima tentativa encontra pela referência e substitui.
                }
            }

            $company->refresh();

            Log::channel('discord')->error('Ativação D+7: assinatura criada sem registro no sistema', [
                'type' => 'payments',
                'company_id' => $company->id,
                'subscription_id' => $subscription['id'],
                'exception' => $e::class,
            ]);

            throw new ActivationPendingException('Não foi possível concluir a ativação. Tente novamente em instantes: nada foi cobrado.', previous: $e);
        }

        if ($previousSubscriptionId && $previousSubscriptionId !== $subscription['id']) {
            $this->billing->retireSubscription($company, $previousSubscriptionId);
        }

        $this->companies->activate($company);
        app(SetupProgress::class)->forgetNotice($company);

        Log::channel('payments')->info('Ativação concluída com cobrança agendada (D+7)', [
            'company_id' => $company->id,
            'subscription_id' => $subscription['id'],
            'next_due_date' => $subscription['nextDueDate'],
            'setup_fee_due_at' => $setupFeeDueAt?->toDateString(),
            'monthly_amount' => $subscription['value'],
        ]);
    }

    /**
     * Grava tudo ou nada. Se falhar, a cobrança e a assinatura ficam no Asaas e a próxima tentativa (ou o
     * webhook) as reaproveita: nada é estornado nem cobrado de novo.
     *
     * @param  array<int, array<string, string>>|null  $grid
     * @param  array<int, int>|null  $desiredTerminals
     * @param  array{branches: list<array{key: string, name: string, phone: string}>, grid: array<string, array<string, string>>, billable_modules: array<string, array<string, bool>>, terminals: array<string, int>, terminals_total: int, total_active_branches: int}|null  $planned
     */
    private function persist(
        Company $company,
        array $charge,
        array $subscription,
        ?array $grid = null,
        ?array $desiredTerminals = null,
        ?array $planned = null,
    ): void {
        // Assinatura só de módulos (conta que veio do plano grátis): sai depois de gravar a nova.
        $previousSubscriptionId = $company->asaas_subscription_id;

        try {
            DB::transaction(function () use ($company, $charge, $subscription, $grid, $desiredTerminals, $planned) {
                [$resolvedGrid, $resolvedTerminals] = $this->createPlannedBranches($company, $grid, $desiredTerminals, $planned);

                if ($resolvedGrid !== null) {
                    $this->modules->applySelection($company, $resolvedGrid);
                    $company->refresh();
                }

                if ($resolvedTerminals !== null) {
                    $this->syncActivationTerminals($company, $resolvedTerminals);
                }

                // Tudo numa gravação só: o webhook da taxa usa asaas_subscription_id para não
                // criar uma segunda assinatura.
                $company->update([
                    'asaas_setup_charge_id' => $charge['id'],
                    'setup_fee_paid_at' => $company->setup_fee_paid_at ?? now(),
                    'setup_fee_due_at' => null,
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
        Cache::forget("branches:company:{$company->id}");
        Cache::forget("open_branches:company:{$company->id}");
        app(SetupProgress::class)->forgetNotice($company);
    }

    /**
     * Cria as filiais planejadas dentro da transação da ativação e associa seus módulos/maquininhas.
     *
     * @param  array<int, array<string, string>>|null  $grid
     * @param  array<int, int>|null  $desiredTerminals
     * @param  array{branches: list<array{key: string, name: string, phone: string}>, grid: array<string, array<string, string>>, billable_modules: array<string, array<string, bool>>, terminals: array<string, int>, terminals_total: int, total_active_branches: int}|null  $planned
     * @return array{0: array<int, array<string, string>>|null, 1: array<int, int>|null}
     */
    private function createPlannedBranches(
        Company $company,
        ?array $grid,
        ?array $desiredTerminals,
        ?array $planned,
    ): array {
        if (! $planned || $planned['branches'] === []) {
            return [$grid, $desiredTerminals];
        }

        $resolvedGrid = $grid ?? [];
        $resolvedTerminals = $desiredTerminals ?? [];

        foreach ($planned['branches'] as $item) {
            $branch = Branch::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'name' => $item['name'],
                'phone' => $item['phone'],
                'address' => '',
                'city' => '',
                'active' => true,
                'requires_delivery_config' => true,
            ]);

            if (isset($planned['grid'][$item['key']])) {
                $resolvedGrid[$branch->id] = $planned['grid'][$item['key']];
            }

            if (isset($planned['terminals'][$item['key']])) {
                $resolvedTerminals[$branch->id] = $planned['terminals'][$item['key']];
            }
        }

        app(ModuleAccess::class)->flush();
        Cache::forget("branches:company:{$company->id}");
        Cache::forget("open_branches:company:{$company->id}");

        return [$resolvedGrid, $resolvedTerminals];
    }

    /**
     * Ajusta as vagas de maquininhas (`STATUS_PENDING`) por filial conforme contratado na ativação.
     * Maquininhas já ativas ou isentas nunca são removidas aqui.
     *
     * @param  array<int, int>  $desiredByBranch
     */
    private function syncActivationTerminals(Company $company, array $desiredByBranch): void
    {
        foreach ($desiredByBranch as $branchId => $desired) {
            $current = AddonModulePricing::billableTerminalCount($company, $branchId);

            if ($desired > $current) {
                $existingNames = PaymentTerminal::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branchId)
                    ->whereIn('status', PaymentTerminal::LICENSED_STATUSES)
                    ->pluck('name')
                    ->all();

                $toAdd = $desired - $current;
                $index = 1;

                while ($toAdd > 0) {
                    $name = "Maquininha {$index}";
                    $index++;

                    if (in_array($name, $existingNames, true)) {
                        continue;
                    }

                    PaymentTerminal::withoutGlobalScopes()->create([
                        'company_id' => $company->id,
                        'branch_id' => $branchId,
                        'name' => $name,
                        'mode' => PaymentTerminal::MODE_CONNECTTEF,
                        'status' => PaymentTerminal::STATUS_PENDING,
                        'billing_exempt' => false,
                    ]);

                    $existingNames[] = $name;
                    $toAdd--;
                }
            } elseif ($desired < $current) {
                $toRemove = $current - $desired;

                PaymentTerminal::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branchId)
                    ->where('status', PaymentTerminal::STATUS_PENDING)
                    ->where('billing_exempt', false)
                    ->where('mode', PaymentTerminal::MODE_CONNECTTEF)
                    ->latest('id')
                    ->limit($toRemove)
                    ->update(['status' => PaymentTerminal::STATUS_INACTIVE]);
            }
        }
    }

    private function handleDeferredSetupDecline(Company $company, ?string $reason): void
    {
        $notices = array_merge($company->billing_notices ?? [], [
            'deferred_setup_failed' => now()->toDateTimeString(),
        ]);

        $company->update([
            'setup_fee_due_at' => null,
            'billing_notices' => $notices,
        ]);

        $this->companies->markOverdue($company, \Carbon\Carbon::now());

        $title = 'Cobrança da taxa de ativação recusada';
        $message = 'Não conseguimos cobrar a taxa de ativação no cartão cadastrado. Atualize seu cartão em Assinatura para manter a loja ativa.';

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

        Log::channel('payments')->warning('Taxa de ativação D+7 recusada no cartão salvo', [
            'company_id' => $company->id,
            'reason' => $reason,
        ]);
    }

    private function unconfirmedKey(Company $company): string
    {
        return "activation-unconfirmed:{$company->id}";
    }
}
