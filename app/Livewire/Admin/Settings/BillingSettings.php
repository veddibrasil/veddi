<?php

namespace App\Livewire\Admin\Settings;

use App\Contracts\AsaasServiceInterface;
use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Enums\Plan;
use App\Exceptions\CardPaymentDeclinedException;
use App\Exceptions\SubscriptionBillingException;
use App\Jobs\CreateAsaasSubscription;
use App\Livewire\Concerns\ManagesPlanMigration;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Kiosk;
use App\Models\PaymentTerminal;
use App\Models\Subscription;
use App\Services\Company\ActivationPaymentService;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\SubscriptionBillingService;
use App\Services\Legal\LegalAcceptanceService;
use App\Support\Modules\ModuleAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

// Assinatura da empresa: troca de plano e módulos adicionais, contratados por filial.
// Todo valor cobrado é calculado no servidor a partir da empresa e do config
// (AddonModulePricing) — as propriedades #[Locked] abaixo são só exibição e não
// podem ser alteradas pelo navegador.
class BillingSettings extends Component
{
    use ManagesPlanMigration;

    #[Locked]
    public string $plan = 'veddi';

    #[Locked]
    public string $status = 'ACTIVE';

    #[Locked]
    public ?string $nextDueDate = null;

    #[Locked]
    public ?string $lastPaymentAt = null;

    #[Locked]
    public ?string $setupFeePaidAt = null;

    #[Locked]
    public ?string $setupFeeDueAt = null;

    /** Conta criada e ainda sem pagar a ativação: a tela só oferece o pagamento. */
    #[Locked]
    public bool $awaitingActivation = false;

    #[Locked]
    public ?string $activationInvoiceUrl = null;

    /** Dias que faltam do teste grátis (0 = não está em teste). */
    #[Locked]
    public int $trialDaysLeft = 0;

    /** Data em que o acesso termina quando a assinatura foi cancelada. */
    #[Locked]
    public ?string $cancelsAt = null;

    #[Locked]
    public ?float $amount = null;

    #[Locked]
    public ?string $asaasSubscriptionId = null;

    #[Locked]
    public array $payments = [];

    /** Chegou pelo guia de primeiros passos: mostra o caminho de volta. */
    #[Locked]
    public bool $fromSetup = false;

    /** Passo do guia para onde o botão de volta leva. */
    #[Locked]
    public string $setupReturn = 'modulos';

    public bool $confirmingPlanChange = false;

    public string $targetPlan = '';

    public string $paymentMethod = 'credit_card';

    // Credit card fields — limpos ao fim de toda tentativa de cobrança (ver clearCardData)
    public string $cardNumber = '';

    public string $cardExpiry = '';

    public string $cardCvv = '';

    public string $cardHolderName = '';

    public string $cardCpfCnpj = '';

    public string $cardPostalCode = '';

    public string $cardAddressNumber = '';

    public bool $cardProcessing = false;

    public ?string $cardError = null;

    public bool $cardSuccess = false;

    public bool $acceptedTerms = false;

    // Cartão salvo (token Asaas) — permite reusar sem redigitar PAN/CVV
    public bool $useSavedCard = false;

    #[Locked]
    public ?string $savedCardLabel = null;

    public ?string $planChangeError = null;

    // Módulos por filial: cobrados na mesma fatura da assinatura (AddonModulePricing)
    #[Locked]
    public float $combinedMonthlyAmount = 0.0;

    /** @var list<array{id: int, name: string, modules: array<string, string>}> */
    #[Locked]
    public array $moduleBranches = [];

    #[Locked]
    public bool $canUseSupplyStock = false;

    // Módulo e filial da confirmação aberta (um modal por vez).
    #[Locked]
    public ?string $selectedModule = null;

    #[Locked]
    public ?int $selectedBranchId = null;

    // Cotação do módulo em ativação, calculada no servidor ao abrir a confirmação.
    // null = Asaas indisponível, valor sai na confirmação.
    #[Locked]
    public ?float $activationChargeNow = null;

    #[Locked]
    public bool $activationProrated = false;

    #[Locked]
    public float $activationMonthlyTotal = 0.0;

    #[Locked]
    public ?string $activationNextDueDate = null;

    public bool $confirmingModuleActivation = false;

    public bool $confirmingModuleCancellation = false;

    public bool $moduleAcceptedTerms = false;

    public bool $moduleProcessing = false;

    public ?string $moduleError = null;

    public bool $moduleSuccess = false;

    // Cartão da assinatura: a troca paga as faturas vencidas com o cartão novo e deixa as
    // próximas mensalidades no automático (ver SubscriptionBillingService::updateCard).
    #[Locked]
    public bool $subscriptionOnCard = false;

    // Faturas vencidas cobradas na troca, consultadas ao abrir o modal. null = Asaas
    // indisponível na abertura (as vencidas são consultadas de novo na confirmação).
    #[Locked]
    public ?float $cardUpdateOverdueTotal = null;

    #[Locked]
    public int $cardUpdateOverdueCount = 0;

    public bool $cardUpdateProcessing = false;

    public ?string $cardUpdateError = null;

    public bool $cardUpdateSuccess = false;

    #[Locked]
    public ?string $cardUpdateMessage = null;

    // Migração do plano antigo: o card some para quem já está no plano atual.
    #[Locked]
    public bool $canMigrate = false;

    /** Data em que a plataforma pediu o cartão para concluir a migração. */
    #[Locked]
    public ?string $migrationRequestedAt = null;

    /** Passo do cartão: só quando a assinatura precisa ser recriada e não há cartão salvo. */
    #[Locked]
    public bool $migrationNeedsCard = false;

    #[Locked]
    public ?string $migrationDone = null;

    public bool $migrationAcceptedTerms = false;

    public ?string $migrationError = null;

    private const CANCELLATION_MESSAGES = [
        'pdv' => 'Módulo PDV cancelado (o módulo Garçom, que depende dele, também foi cancelado).',
        'fiscal' => 'Módulo Fiscal cancelado.',
        'waiter' => 'Módulo Garçom cancelado.',
        'kiosk' => 'Módulo Totem cancelado. Os totens da filial foram desativados.',
        'stock' => 'Módulo Estoque Geral cancelado. O histórico permanece salvo.',
        'delivery' => 'Entregas canceladas. O histórico foi preservado.',
        'finance' => 'Módulo Financeiro cancelado. O histórico permanece salvo, mas o financeiro deixa de receber lançamentos.',
    ];

    public function mount(AsaasServiceInterface $asaasService): void
    {
        $company = app('current.company');
        $this->fromSetup = request()->query('origem') === 'guia';
        $volta = (string) request()->query('volta');
        $this->setupReturn = in_array($volta, ['pronto', 'filial', 'nova-filial'], true) ? $volta : 'modulos';

        $this->plan = $company->plan?->value ?? 'veddi';
        $this->status = $company->status ?? 'ACTIVE';
        $this->asaasSubscriptionId = $company->asaas_subscription_id;
        $this->setupFeePaidAt = $company->setup_fee_paid_at?->format('d/m/Y');
        $this->setupFeeDueAt = ($company->setup_fee_paid_at === null && $company->setup_fee_due_at !== null)
            ? $company->setup_fee_due_at->format('d/m/Y')
            : null;
        $this->awaitingActivation = ActivationPaymentService::isAwaitingActivation($company);
        // Fatura de ativação antiga de quem já pagou não vale mais.
        $this->activationInvoiceUrl = $company->setup_fee_paid_at === null ? $company->asaas_setup_invoice_url : null;
        $this->trialDaysLeft = $company->trialDaysLeft();
        $this->cancelsAt = $company->isCancelled() ? null : $company->cancels_at?->format('d/m/Y');
        $this->canUseSupplyStock = $company->canUseSupplyStock();
        $this->canMigrate = $company->canMigratePlan() && $company->cancels_at === null;
        $this->migrationRequestedAt = $this->canMigrate ? $company->plan_migration_requested_at?->format('d/m/Y') : null;
        $this->refreshModules($company);
        $this->savedCardLabel = $company->savedAsaasCardLabel();
        $this->subscriptionOnCard = $company->asaas_subscription_id !== null
            && $company->subscription_payment_method === 'CREDIT_CARD';

        /** @var Subscription|null $subscription */
        $subscription = $company->subscriptions()->latest()->first();

        if ($subscription) {
            $this->amount = (float) $subscription->amount;
            $this->nextDueDate = $subscription->next_due_date?->format('d/m/Y');
            $this->lastPaymentAt = $subscription->last_payment_at?->format('d/m/Y');
        }

        if ($this->asaasSubscriptionId) {
            try {
                $this->payments = Cache::remember(
                    "asaas_payments_{$this->asaasSubscriptionId}",
                    now()->addMinutes(5),
                    fn () => $asaasService->getSubscriptionPayments($this->asaasSubscriptionId),
                );
            } catch (\Throwable $e) {
                // Asaas fora do ar não pode derrubar a tela de assinatura — só o histórico some.
                Log::channel('payments')->warning('Assinatura: falha ao carregar histórico de cobranças do Asaas', [
                    'company_id' => $company->id,
                    'error' => $e->getMessage(),
                ]);
                $this->payments = [];
            }
        }
    }

    public function confirmChangePlan(string $plan): void
    {
        if ($plan === $this->plan) {
            return;
        }

        $this->targetPlan = $plan;
        $this->paymentMethod = 'credit_card';
        $this->cardError = null;
        $this->planChangeError = null;
        $this->cardSuccess = false;
        $this->acceptedTerms = false;
        $this->useSavedCard = app('current.company')->hasSavedAsaasCard();
        $this->confirmingPlanChange = true;
    }

    public function changePlan(AsaasServiceInterface $asaasService): void
    {
        $company = app('current.company');
        $targetPlan = Plan::tryFrom($this->targetPlan);

        // Plano antigo não se contrata mais.
        if (! $targetPlan || $targetPlan->isLegacy()) {
            $this->confirmingPlanChange = false;

            return;
        }

        if ($company->cancels_at !== null && ! $company->isCancelled()) {
            $this->confirmingPlanChange = false;
            session()->flash('error', 'Desfaça o cancelamento antes de trocar de plano.');

            return;
        }

        if ($error = $company->planChangeBranchError($targetPlan)) {
            $this->confirmingPlanChange = false;
            session()->flash('error', $error);

            return;
        }

        // Em teste (ou sem o primeiro pagamento) só troca o plano: a cobrança sai na assinatura.
        if (ActivationPaymentService::isAwaitingActivation($company)) {
            if ($company->asaas_setup_charge_id !== null && $company->setup_fee_paid_at === null) {
                $this->confirmingPlanChange = false;
                session()->flash('error', 'Há uma cobrança em aberto. Pague-a antes de trocar de plano.');

                return;
            }

            $company->update(['plan' => $targetPlan->value, 'pending_plan' => null]);
            session()->flash('status', "Plano alterado para {$targetPlan->label()}.");
            $this->redirectRoute('admin.billing');

            return;
        }

        if (! $this->acceptedTerms) {
            session()->flash('error', 'Você precisa aceitar os Termos de Responsabilidade para continuar.');

            return;
        }

        if (! $this->upgradeToPaidPlan($asaasService, $company, $targetPlan)) {
            return;
        }

        $this->confirmingPlanChange = false;
        $this->targetPlan = '';
    }

    public function cancelSubscription(SubscriptionBillingService $billing): void
    {
        $company = app('current.company');
        try {
            $endsAt = $billing->cancelPlan($company);
        } catch (SubscriptionBillingException $e) {
            session()->flash('error', $e->getMessage());

            return;
        } catch (\Throwable $e) {
            $this->logBillingFailure('cancelamento da assinatura', $company, $e);
            session()->flash('error', 'Não foi possível cancelar agora. Tente novamente em alguns minutos.');

            return;
        }

        $this->cancelsAt = $endsAt->format('d/m/Y');
        $this->asaasSubscriptionId = null;
        $this->setupFeeDueAt = null;
        $this->subscriptionOnCard = false;
        $this->nextDueDate = null;
        $this->payments = [];
        session()->flash('status', "Assinatura cancelada. Seu acesso continua até {$this->cancelsAt}.");
    }

    public function resumeSubscription(SubscriptionBillingService $billing): void
    {
        $company = app('current.company');

        try {
            $subscription = $billing->resumePlan($company);
        } catch (SubscriptionBillingException $e) {
            session()->flash('error', $e->getMessage());

            return;
        } catch (\Throwable $e) {
            $this->logBillingFailure('retomada da assinatura', $company, $e);
            session()->flash('error', 'Não foi possível retomar a assinatura agora. Tente novamente em alguns minutos.');

            return;
        }

        session()->flash('status', 'Cancelamento desfeito. Nada foi cobrado agora.');
        $this->redirectRoute('admin.billing');
    }

    public function submitCardForSubscription(SubscriptionBillingService $billing): void
    {
        if (! $this->acceptedTerms) {
            session()->flash('error', 'Você precisa aceitar os Termos de Responsabilidade para continuar.');

            return;
        }

        $company = app('current.company');
        $useSavedCard = $this->useSavedCard && $company->hasSavedAsaasCard();

        if (! $useSavedCard) {
            $this->validateCard();
        }

        $this->cardProcessing = true;
        $this->cardError = null;

        try {
            $targetPlan = $company->pending_plan;

            if (! $targetPlan) {
                $this->cardError = 'Nenhum plano pendente encontrado. Tente novamente.';

                return;
            }

            [$creditCard, $holderInfo, $creditCardToken] = $this->cardPayload($company, $useSavedCard);

            // Valores, ordem (assinatura nova → cobrança → cancela a antiga) e desfazer em
            // caso de recusa ficam no serviço; aqui só a tela.
            $result = $billing->changePlanByCard($company, $targetPlan, $creditCard, $holderInfo, $creditCardToken);

            $this->persistTermsAcceptance($company, LegalAcceptanceService::CONTEXT_SUBSCRIPTION);

            // Refresh component state
            $this->plan = $targetPlan->value;
            $this->status = 'ACTIVE';
            $this->applySubscriptionResult($result);
            $this->combinedMonthlyAmount = (float) $result['value'];

            $this->cardSuccess = true;
        } catch (CardPaymentDeclinedException $e) {
            $this->cardError = $this->declineMessage($e);
        } catch (SubscriptionBillingException $e) {
            $this->cardError = $e->getMessage();
        } catch (\Throwable $e) {
            $this->logBillingFailure('troca de plano', $company, $e);
            $this->cardError = 'Erro ao processar pagamento. Por favor, tente novamente.';
        } finally {
            $this->cardProcessing = false;
            $this->clearCardData();
        }
    }

    public function cancelPlanChange(): void
    {
        $this->confirmingPlanChange = false;
        $this->targetPlan = '';
        $this->acceptedTerms = false;
        $this->planChangeError = null;
    }

    // ---------------------------------------------------------------------
    // Migração do plano antigo
    // ---------------------------------------------------------------------

    public function openPlanMigration(): void
    {
        $company = app('current.company');
        abort_unless($company->canMigratePlan() && $company->cancels_at === null, 404);

        $this->migrationError = null;
        $this->migrationDone = null;
        $this->migrationAcceptedTerms = false;
        $this->resetErrorBag();
        $this->clearCardData();

        try {
            $this->loadPlanMigration($company, allowComplimentary: false);
        } catch (\Throwable $e) {
            $this->logBillingFailure('consulta da migração de plano', $company, $e);
            session()->flash('error', 'Não foi possível consultar a assinatura agora. Tente novamente em alguns minutos.');

            return;
        }

        if ($this->migrationTerms['path'] === 'blocked') {
            session()->flash('error', $this->migrationTerms['blocked_reason']);
            $this->migrationTerms = null;

            return;
        }

        // Já pediram o cartão (ou não há cartão salvo): a confirmação pede direto.
        $this->migrationNeedsCard = $this->migrationTerms['path'] === 'needs_card'
            || $company->plan_migration_requested_at !== null;

        $this->modal('plan-migration')->show();
    }

    public function migratePlan(SubscriptionBillingService $billing): void
    {
        $company = app('current.company');
        abort_unless($company->canMigratePlan() && $company->cancels_at === null, 404);

        if (! $this->migrationAcceptedTerms) {
            $this->migrationError = 'Você precisa aceitar os Termos de Responsabilidade para continuar.';

            return;
        }

        if ($this->migrationNeedsCard) {
            $this->validateCard();
        }

        $this->migrationError = null;
        $choice = $this->migrationChoice($company, allowComplimentary: false);

        try {
            if ($this->migrationNeedsCard) {
                [$creditCard, $holderInfo] = $this->cardPayload($company, useSavedCard: false);
                $result = $billing->confirmMigrationCard($company, $choice, $creditCard, $holderInfo, allowComplimentary: true);
            } else {
                $result = $billing->migrateToCurrentPlan($company, $choice, allowComplimentary: true);
            }
        } catch (CardPaymentDeclinedException $e) {
            $this->migrationError = $this->declineMessage($e);
            $this->clearCardData();

            return;
        } catch (SubscriptionBillingException $e) {
            $this->migrationError = $e->getMessage();
            $this->clearCardData();

            return;
        } catch (\Throwable $e) {
            $this->logBillingFailure('migração de plano', $company, $e);
            $this->migrationError = 'Não foi possível mudar de plano agora. Nada foi alterado.';
            $this->clearCardData();

            return;
        }

        $this->clearCardData();

        if ($result['path'] === 'needs_card') {
            $this->migrationNeedsCard = true;
            $this->migrationRequestedAt = now()->format('d/m/Y');

            return;
        }

        $this->persistTermsAcceptance($company, LegalAcceptanceService::CONTEXT_PLAN_MIGRATION);
        Cache::forget("asaas_payments_{$company->asaas_subscription_id}");

        $this->migrationDone = 'Plano alterado para o VEDDI: R$ '.number_format($result['monthly_total'], 2, ',', '.').'/mês. Nada foi cobrado agora.';
    }

    // ---------------------------------------------------------------------
    // Módulos por filial
    // ---------------------------------------------------------------------

    public function confirmModuleActivation(string $module, int $branchId): void
    {
        $company = app('current.company');
        $branch = $this->moduleBranch($company, $module, $branchId);

        if (ActivationPaymentService::isAwaitingActivation($company)) {
            session()->flash('error', 'Assine o plano antes de contratar módulos.');

            return;
        }

        // Sem isso o modal calculava a mensalidade inteira como "cobrado agora" (não há assinatura ativa).
        if ($company->cancels_at !== null) {
            session()->flash('error', 'Sua assinatura está cancelada ao fim do ciclo. Desfaça o cancelamento antes de contratar módulos.');

            return;
        }

        if ($module === 'waiter' && ! $branch->hasModule('pdv')) {
            session()->flash('error', 'Ative o módulo PDV nesta filial antes de ativar o módulo Garçom.');

            return;
        }

        $this->selectedModule = $module;
        $this->selectedBranchId = $branch->id;
        $this->moduleError = null;
        $this->moduleSuccess = false;
        $this->moduleAcceptedTerms = false;

        if ($module === 'stock') {
            if (! $company->canUseSupplyStock()) {
                session()->flash('error', 'O módulo Estoque Geral ainda não está liberado para esta empresa.');

                return;
            }

            if ($branch->hasModule('stock')) {
                $this->activateIncludedStock($company, $branch);

                return;
            }
        }

        try {
            $quote = app(SubscriptionBillingService::class)->quoteModuleActivation($company, $module, $branch);

            $this->activationChargeNow = $quote['charge_now'];
            $this->activationProrated = $quote['prorated'];
            $this->activationMonthlyTotal = $quote['monthly_total'];
            $this->activationNextDueDate = $quote['next_due_date']->format('d/m/Y');
        } catch (SubscriptionBillingException $e) {
            session()->flash('error', $e->getMessage());

            return;
        } catch (\Throwable $e) {
            // Asaas fora do ar: o modal abre sem o valor proporcional, que é recalculado
            // (e só então cobrado) na confirmação.
            $this->activationChargeNow = null;
            $this->activationProrated = false;
            $this->activationMonthlyTotal = ($company->plan?->monthlyPrice() ?? 0.0)
                + AddonModulePricing::extraFor($company, [$branch->id => [$module => true]])['amount'];
            $this->activationNextDueDate = null;
        }

        $this->confirmingModuleActivation = true;
    }

    public function cancelModuleActivation(): void
    {
        $this->confirmingModuleActivation = false;
        $this->moduleAcceptedTerms = false;
    }

    public function proceedToCardModal(): void
    {
        if (! $this->moduleAcceptedTerms) {
            session()->flash('error', 'Você precisa aceitar os Termos de Responsabilidade para continuar.');

            return;
        }

        $this->useSavedCard = app('current.company')->hasSavedAsaasCard();
        $this->confirmingModuleActivation = false;
        $this->dispatch('open-module-card-modal');
    }

    public function activateModule(SubscriptionBillingService $billing): void
    {
        abort_if($this->selectedModule === null || $this->selectedBranchId === null, 404);

        $company = app('current.company');
        $module = $this->selectedModule;
        $branch = $this->moduleBranch($company, $module, $this->selectedBranchId);

        if (ActivationPaymentService::isAwaitingActivation($company)) {
            $this->moduleError = 'Assine o plano antes de contratar módulos.';

            return;
        }

        $useSavedCard = $this->useSavedCard && $company->hasSavedAsaasCard();

        if (! $useSavedCard) {
            $this->validateCard();
        }

        $this->moduleProcessing = true;
        $this->moduleError = null;

        try {
            [$creditCard, $holderInfo, $creditCardToken] = $this->cardPayload($company, $useSavedCard);

            // O módulo entra na MESMA fatura da assinatura do plano. Com assinatura ativa ela só
            // ganha o valor do módulo (sem recriar nem reautorizar o cartão) e o cartão paga o
            // proporcional até o próximo vencimento — o plano já pago não é cobrado de novo.
            $result = $billing->activateModule($company, $module, $branch, $creditCard, $holderInfo, $creditCardToken);

            $this->persistTermsAcceptance($company, LegalAcceptanceService::CONTEXT_MODULE);

            Cache::forget("asaas_payments_{$result['subscription_id']}");

            $this->refreshModules($company->refresh());
            $this->asaasSubscriptionId = $result['subscription_id'];
            $this->amount = $result['monthly_total'];
            $this->nextDueDate = $result['next_due_date']->format('d/m/Y');
            $this->combinedMonthlyAmount = $result['monthly_total'];
            $this->moduleSuccess = true;
        } catch (CardPaymentDeclinedException $e) {
            $this->moduleError = $this->declineMessage($e);
        } catch (SubscriptionBillingException $e) {
            $this->moduleError = $e->getMessage();
        } catch (\Throwable $e) {
            $this->logBillingFailure("ativação do módulo {$module}", $company, $e);
            $this->moduleError = 'Não foi possível ativar o módulo agora. Tente novamente em alguns minutos ou fale com o suporte.';
        } finally {
            $this->moduleProcessing = false;
            $this->clearCardData();
        }
    }

    public function confirmModuleCancellation(string $module, int $branchId): void
    {
        $branch = $this->moduleBranch(app('current.company'), $module, $branchId);

        $this->selectedModule = $module;
        $this->selectedBranchId = $branch->id;
        $this->moduleError = null;
        $this->confirmingModuleCancellation = true;
    }

    public function keepModule(): void
    {
        $this->confirmingModuleCancellation = false;
    }

    public function cancelModule(SubscriptionBillingService $billing): void
    {
        abort_if($this->selectedModule === null || $this->selectedBranchId === null, 404);

        $company = app('current.company');
        $module = $this->selectedModule;
        $branch = $this->moduleBranch($company, $module, $this->selectedBranchId);
        $hadStock = $branch->hasModule('stock') && $company->stock_module_enabled;

        try {
            $result = $billing->cancelModule($company, $module, $branch);
        } catch (SubscriptionBillingException $e) {
            $this->moduleError = $e->getMessage();

            return;
        } catch (\Throwable $e) {
            $this->logBillingFailure("cancelamento do módulo {$module}", $company, $e);
            $this->moduleError = 'Erro ao cancelar o módulo no Asaas. Tente novamente em alguns instantes.';

            return;
        }

        $previousSubscriptionId = $this->asaasSubscriptionId;
        $this->asaasSubscriptionId = $result['subscription_id'];
        $this->amount = $result['subscription_id'] ? $result['monthly_total'] : null;

        if ($previousSubscriptionId) {
            Cache::forget("asaas_payments_{$previousSubscriptionId}");
        }

        if ($module === 'kiosk') {
            // Totens saem do ar já; pedidos em aberto seguem o fluxo normal (pagamento, cozinha).
            Kiosk::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->update(['status' => Kiosk::STATUS_DISABLED]);
        }

        $this->refreshModules($company->refresh());
        $this->combinedMonthlyAmount = $result['monthly_total'];
        $this->confirmingModuleCancellation = false;

        $message = self::CANCELLATION_MESSAGES[$module]." Filial: {$branch->name}. A mensalidade passa a valer a partir do próximo vencimento.";

        if (in_array($module, ['pdv', 'fiscal'], true) && $hadStock && ! $branch->hasModule('stock')) {
            $message .= ' O módulo Estoque Geral (incluso no combo PDV + Fiscal) também foi desativado nesta filial e pode ser contratado avulso.';
        }

        session()->flash('status', $message);
    }

    /** Estoque de graça pelo combo PDV + Fiscal da filial: liga sem cobrança. */
    private function activateIncludedStock(Company $company, Branch $branch): void
    {
        try {
            $result = app(SubscriptionBillingService::class)->activateModule($company, 'stock', $branch, null, null);
        } catch (SubscriptionBillingException $e) {
            session()->flash('error', $e->getMessage());

            return;
        }

        $this->refreshModules($company->refresh());
        $this->combinedMonthlyAmount = $result['monthly_total'];
        session()->flash('status', 'Módulo Estoque Geral ativado gratuitamente (incluso no combo PDV + Nota Fiscal).');
    }

    private function moduleBranch(Company $company, string $module, int $branchId): Branch
    {
        abort_if($module === 'delivery' && ! \App\Support\CompanyFeature::enabled('delivery', $company->id), 403);
        abort_unless(array_key_exists($module, AddonModulePricing::MODULES), 404);

        return Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->findOrFail($branchId);
    }

    /** Estado de cada módulo em cada filial ativa e a mensalidade total, só para exibição. */
    private function refreshModules(Company $company): void
    {
        $access = app(ModuleAccess::class);
        $access->flush();
        $trialService = app(\App\Services\Company\ModuleTrialService::class);

        $this->moduleBranches = $access->activeBranches($company)->map(function (Branch $branch) use ($access, $company, $trialService) {
            $contracted = $access->modulesOf($branch->id);
            $activeTrials = $access->activeTrialsOf($branch->id);
            $states = [];
            $trialMeta = [];

            foreach (array_keys(AddonModulePricing::MODULES) as $module) {
                $complimentary = $contracted[$module] ?? null;
                $included = $module === 'stock' && ModuleAccess::stockIncluded($contracted);
                $trialEnd = $activeTrials[$module] ?? null;

                $states[$module] = match (true) {
                    $trialEnd !== null => 'trial',
                    $included && $company->stock_module_enabled => 'included',
                    $included => 'included_off',
                    $complimentary === true => 'complimentary',
                    $complimentary === false => 'active',
                    $module === 'waiter' && ! array_key_exists('pdv', $contracted) => 'needs_pdv',
                    default => 'off',
                };

                $trialMeta[$module] = [
                    'ends_at' => $trialEnd?->format('d/m/Y'),
                    'days_left' => $trialEnd ? max(0, (int) ceil(now()->floatDiffInDays($trialEnd, false))) : null,
                    'can_trial' => $trialService->canStartTrial($company, $branch, $module),
                ];
            }

            return [
                'id' => $branch->id,
                'name' => $branch->name,
                'modules' => $states,
                'trials' => $trialMeta,
                'terminals' => PaymentTerminal::withoutGlobalScopes()->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)->licensed()->count(),
                'billed_terminals' => AddonModulePricing::billableTerminalCount($company, $branch->id),
            ];
        })->values()->all();

        $this->combinedMonthlyAmount = ($company->plan?->monthlyPrice() ?? 0.0)
            + AddonModulePricing::extraFor($company)['amount'];
    }

    public function startModuleTrial(string $module, int $branchId): void
    {
        $company = app('current.company');
        $branch = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('active', true)
            ->findOrFail($branchId);

        try {
            app(\App\Services\Company\ModuleTrialService::class)->startTrial($company, $branch, $module);
            $this->refreshModules($company->fresh());
            $label = AddonModulePricing::MODULES[$module]['label'] ?? $module;
            $days = (int) config('plans.module_trial_days', 14);
            session()->flash('status', "Teste grátis de {$days} dias ativado para {$label} em {$branch->name}. Nenhuma cobrança será feita automaticamente.");
        } catch (\InvalidArgumentException $e) {
            $this->moduleError = $e->getMessage();
        }
    }

    public function cancelModuleTrial(string $module, int $branchId): void
    {
        $company = app('current.company');
        $branch = Branch::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($branchId);

        app(\App\Services\Company\ModuleTrialService::class)->cancelTrial($company, $branch, $module);
        $this->refreshModules($company->fresh());
        session()->flash('status', 'Teste grátis cancelado sem cobrança.');
    }

    public function openCardUpdate(SubscriptionBillingService $billing): void
    {
        $company = app('current.company');

        try {
            $quote = $billing->quoteCardUpdate($company);

            $this->cardUpdateOverdueTotal = $quote['overdue_total'];
            $this->cardUpdateOverdueCount = $quote['overdue_count'];
        } catch (SubscriptionBillingException $e) {
            session()->flash('error', $e->getMessage());

            return;
        } catch (\Throwable $e) {
            $this->cardUpdateOverdueTotal = null;
            $this->cardUpdateOverdueCount = 0;
        }

        $this->cardUpdateError = null;
        $this->cardUpdateSuccess = false;
        $this->cardUpdateMessage = null;
        $this->resetErrorBag();
        $this->clearCardData();
        $this->dispatch('open-card-update-modal');
    }

    public function updateSubscriptionCard(SubscriptionBillingService $billing): void
    {
        $company = app('current.company');

        $this->validateCard();

        $this->cardUpdateProcessing = true;
        $this->cardUpdateError = null;

        try {
            [$creditCard, $holderInfo] = $this->cardPayload($company, useSavedCard: false);

            // remoteIp é obrigatório no Asaas e tem de ser o IP de quem está pagando.
            $result = $billing->updateCard($company, $creditCard, $holderInfo, (string) request()->ip());

            Cache::forget("asaas_payments_{$company->asaas_subscription_id}");

            if ($result['reactivated']) {
                $this->status = 'ACTIVE';
            }

            $this->cardUpdateMessage = $this->cardUpdateResultMessage($result);
            $this->cardUpdateSuccess = true;
        } catch (CardPaymentDeclinedException $e) {
            $reason = $e->reason ?? 'verifique os dados e tente novamente';
            $this->cardUpdateError = "Cartão recusado: {$reason}. Nada foi cobrado e o cartão da assinatura continua o mesmo.";
        } catch (SubscriptionBillingException $e) {
            $this->cardUpdateError = $e->getMessage();
        } catch (\Throwable $e) {
            $this->logBillingFailure('troca do cartão da assinatura', $company, $e);
            $this->cardUpdateError = 'Não foi possível atualizar o cartão agora. Tente novamente em alguns minutos ou fale com o suporte.';
        } finally {
            $this->cardUpdateProcessing = false;
            $this->clearCardData();
        }
    }

    public function render(): View
    {
        return view('livewire.admin.settings.billing-settings', [
            'migration' => $this->migrationTerms && $this->migrationDone === null
                ? $this->planMigrationView(app('current.company'), allowComplimentary: false)
                : null,
        ])->layout('layouts.app', ['title' => 'Assinatura']);
    }

    // ---------------------------------------------------------------------
    // Troca de plano
    // ---------------------------------------------------------------------

    /**
     * @return bool false quando o fluxo não termina aqui: erro (modal continua aberto com
     *              a mensagem) ou cartão (segue no modal do cartão)
     */
    private function upgradeToPaidPlan(AsaasServiceInterface $asaasService, Company $company, Plan $targetPlan): bool
    {
        // Upgrade or cross-grade to a paid plan (Essencial or PRO)
        if (! $company->asaas_customer_id) {
            $this->planChangeError = 'Esta empresa não possui cadastro no Asaas. Entre em contato com o suporte.';

            return false;
        }

        $this->persistTermsAcceptance($company, LegalAcceptanceService::CONTEXT_SUBSCRIPTION);

        $billingType = match ($this->paymentMethod) {
            'credit_card' => 'CREDIT_CARD',
            'boleto' => 'BOLETO',
            default => 'PIX',
        };

        if ($billingType === 'CREDIT_CARD') {
            // A assinatura atual só é cancelada em submitCardForSubscription, depois que o
            // cartão do novo plano for aprovado.
            $company->update([
                'pending_plan' => $targetPlan->value,
                'subscription_payment_method' => $billingType,
            ]);

            $this->confirmingPlanChange = false;
            $this->targetPlan = '';
            $this->dispatch('open-plan-card-modal');

            return false;
        }

        // Cancel existing subscription if switching between paid plans
        if ($company->asaas_subscription_id) {
            $this->cancelCurrentSubscription($asaasService, $company);
        }

        $company->update([
            'pending_plan' => $targetPlan->value,
            'asaas_subscription_id' => null,
            'subscription_payment_method' => $billingType,
        ]);

        $this->asaasSubscriptionId = null;
        $this->amount = null;
        $this->nextDueDate = null;
        $this->lastPaymentAt = null;
        $this->payments = [];

        CreateAsaasSubscription::dispatch($company->fresh());

        return true;
    }

    private function persistTermsAcceptance(Company $company, string $context): void
    {
        app(LegalAcceptanceService::class)->record($company, auth()->id(), $context);
    }

    // ---------------------------------------------------------------------
    // Assinatura e cartão
    // ---------------------------------------------------------------------

    private function cancelCurrentSubscription(AsaasServiceInterface $asaasService, Company $company): void
    {
        $asaasService->cancelSubscription($company->asaas_subscription_id);

        Subscription::where('company_id', $company->id)
            ->where('asaas_subscription_id', $company->asaas_subscription_id)
            ->whereIn('status', ['active', 'pending'])
            ->update(['status' => 'cancelled']);
    }

    private function applySubscriptionResult(array $result): void
    {
        $this->asaasSubscriptionId = $result['id'];
        $this->amount = (float) $result['value'];
        $this->nextDueDate = Carbon::parse($result['nextDueDate'])->format('d/m/Y');
        $this->lastPaymentAt = now()->format('d/m/Y');
        $this->payments = [];
    }

    /**
     * Erro inesperado no meio de uma cobrança: o serviço já desfez o que dava (estorno,
     * assinatura); aqui fica o registro, que antes se perdia no catch genérico.
     */
    private function logBillingFailure(string $operation, Company $company, \Throwable $e): void
    {
        Log::channel('discord')->error("Assinatura: falha inesperada na {$operation}", [
            'type' => 'payments',
            'company_id' => $company->id,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);
    }

    private function validateCard(): void
    {
        $this->validate([
            'cardNumber' => ['required', 'string', 'min:13'],
            'cardExpiry' => ['required', 'regex:/^\d{2}\/\d{2}$/', function ($attr, $value, $fail) {
                [$month, $year] = explode('/', $value);
                $month = (int) $month;
                $year = (int) ('20'.$year);
                if ($month < 1 || $month > 12) {
                    $fail('Mês de validade inválido.');

                    return;
                }
                if ($year < now()->year || ($year === now()->year && $month < now()->month)) {
                    $fail('Cartão vencido.');
                }
            }],
            'cardCvv' => ['required', 'digits_between:3,4'],
            'cardHolderName' => ['required', 'string', 'min:3'],
            'cardCpfCnpj' => ['required', 'string', function ($attr, $value, $fail) {
                $digits = preg_replace('/\D/', '', $value);
                if (strlen($digits) !== 11 && strlen($digits) !== 14) {
                    $fail('CPF deve ter 11 dígitos e CNPJ 14 dígitos.');
                }
            }],
            'cardPostalCode' => ['required', 'string', 'min:8'],
            'cardAddressNumber' => ['required', 'string'],
        ], [
            'cardNumber.required' => 'Informe o número do cartão.',
            'cardNumber.min' => 'Número do cartão inválido.',
            'cardExpiry.required' => 'Informe a validade.',
            'cardExpiry.regex' => 'Use o formato MM/AA.',
            'cardCvv.required' => 'Informe o CVV.',
            'cardCvv.digits_between' => 'CVV deve ter 3 ou 4 dígitos.',
            'cardHolderName.required' => 'Informe o nome conforme está no cartão.',
            'cardCpfCnpj.required' => 'Informe o CPF ou CNPJ do titular.',
            'cardPostalCode.required' => 'Informe o CEP de cobrança.',
            'cardPostalCode.min' => 'CEP inválido.',
            'cardAddressNumber.required' => 'Informe o número do endereço.',
        ]);
    }

    /**
     * @return array{0: ?CreditCardDTO, 1: ?CreditCardHolderDTO, 2: ?string}
     */
    private function cardPayload(Company $company, bool $useSavedCard): array
    {
        if ($useSavedCard) {
            return [null, null, $company->asaas_credit_card_token];
        }

        $admin = $company->users()->first();
        $phone = preg_replace('/\D/', '', $company->branches()->withoutGlobalScopes()->value('phone') ?? '');

        [$month, $year] = explode('/', $this->cardExpiry);

        $creditCard = new CreditCardDTO(
            holderName: $this->cardHolderName,
            number: $this->cardNumber,
            expiryMonth: $month,
            expiryYear: '20'.$year,
            ccv: $this->cardCvv,
        );

        $holderInfo = new CreditCardHolderDTO(
            name: $admin?->name ?? $this->cardHolderName,
            email: $admin?->email ?? '',
            cpfCnpj: $this->cardCpfCnpj,
            postalCode: $this->cardPostalCode,
            addressNumber: $this->cardAddressNumber,
            mobilePhone: $phone,
            phone: $phone,
        );

        return [$creditCard, $holderInfo, null];
    }

    /**
     * @param  array{paid_count: int, paid_total: float, card_updated: bool, reactivated: bool}  $result
     */
    private function cardUpdateResultMessage(array $result): string
    {
        if ($result['paid_count'] === 0) {
            return 'Cartão atualizado. As próximas mensalidades serão cobradas nele automaticamente.';
        }

        $paid = 'R$ '.number_format($result['paid_total'], 2, ',', '.');
        $access = match (true) {
            $result['reactivated'] => ' Seu acesso foi liberado.',
            in_array($this->status, ['OVERDUE', 'BLOCKED'], true) => ' A liberação do acesso pode levar alguns minutos.',
            default => '',
        };

        if (! $result['card_updated']) {
            return "Pagamento de {$paid} confirmado.{$access} Não conseguimos salvar o cartão para as próximas mensalidades: tente atualizar o cartão de novo mais tarde (nada será cobrado).";
        }

        return "Pagamento de {$paid} confirmado e cartão salvo: as próximas mensalidades serão cobradas nele automaticamente.{$access}";
    }

    private function declineMessage(CardPaymentDeclinedException $e): string
    {
        $reason = $e->reason ?? 'verifique os dados e tente novamente';

        return "Pagamento recusado: {$reason}. Nenhum valor foi cobrado.";
    }

    /**
     * PAN/CVV não podem ficar no snapshot do Livewire depois da tentativa — o snapshot
     * é assinado, mas não criptografado, e volta pro navegador a cada requisição.
     */
    private function clearCardData(): void
    {
        $this->cardNumber = '';
        $this->cardExpiry = '';
        $this->cardCvv = '';
        $this->cardHolderName = '';
        $this->cardCpfCnpj = '';
        $this->cardPostalCode = '';
        $this->cardAddressNumber = '';
    }
}
