<?php

namespace App\Livewire\Admin\Settings;

use App\Contracts\AsaasServiceInterface;
use App\DTOs\CreditCardDTO;
use App\DTOs\CreditCardHolderDTO;
use App\Enums\Plan;
use App\Exceptions\CardPaymentDeclinedException;
use App\Exceptions\SubscriptionBillingException;
use App\Jobs\CreateAsaasSubscription;
use App\Models\Company;
use App\Models\Subscription;
use App\Services\Company\ActivationPaymentService;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\CompanyService;
use App\Services\Company\SubscriptionBillingService;
use App\Services\Company\UserPermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

// Assinatura da empresa: troca de plano e módulos adicionais (PDV, Fiscal, Garçom).
// Todo valor cobrado é calculado no servidor a partir da empresa e do config
// (AddonModulePricing) — as propriedades #[Locked] abaixo são só exibição e não
// podem ser alteradas pelo navegador.
class BillingSettings extends Component
{
    #[Locked]
    public string $plan = 'free';

    #[Locked]
    public string $status = 'ACTIVE';

    #[Locked]
    public ?string $nextDueDate = null;

    #[Locked]
    public ?string $lastPaymentAt = null;

    #[Locked]
    public ?string $setupFeePaidAt = null;

    /** Conta criada e ainda sem pagar a ativação: a tela só oferece o pagamento. */
    #[Locked]
    public bool $awaitingActivation = false;

    #[Locked]
    public ?string $activationInvoiceUrl = null;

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

    // Módulo PDV (cobrado junto com a assinatura do plano, mesma fatura)
    #[Locked]
    public bool $pdvModuleEnabled = false;

    #[Locked]
    public float $pdvAddonAmount = 99.00;

    #[Locked]
    public float $combinedMonthlyAmount = 0.0;

    // Cotação do módulo em ativação (PDV, Fiscal ou Garçom — um modal por vez), calculada
    // no servidor ao abrir a confirmação. null = Asaas indisponível, valor sai na confirmação.
    #[Locked]
    public ?float $activationChargeNow = null;

    #[Locked]
    public bool $activationProrated = false;

    #[Locked]
    public float $activationMonthlyTotal = 0.0;

    #[Locked]
    public ?string $activationNextDueDate = null;

    public bool $confirmingPdvActivation = false;

    public bool $confirmingPdvCancellation = false;

    public bool $pdvAcceptedTerms = false;

    public bool $pdvProcessing = false;

    public ?string $pdvError = null;

    public bool $pdvSuccess = false;

    // Módulo Fiscal (cobrado junto com a assinatura do plano, mesma fatura — mesmo padrão do PDV)
    #[Locked]
    public bool $fiscalModuleEnabled = false;

    #[Locked]
    public float $fiscalAddonAmount = 149.00;

    public bool $confirmingFiscalActivation = false;

    public bool $confirmingFiscalCancellation = false;

    public bool $fiscalAcceptedTerms = false;

    public bool $fiscalProcessing = false;

    public ?string $fiscalError = null;

    public bool $fiscalSuccess = false;

    // Módulo Garçom (cobrado junto com a assinatura do plano, mesma fatura — mesmo padrão do PDV/Fiscal).
    // Exige o módulo PDV já ativo, pois o garçom só opera dentro de mesas/comandas do PDV.
    #[Locked]
    public bool $waiterModuleEnabled = false;

    #[Locked]
    public float $waiterAddonAmount = 99.00;

    public bool $confirmingWaiterActivation = false;

    public bool $confirmingWaiterCancellation = false;

    public bool $waiterAcceptedTerms = false;

    public bool $waiterProcessing = false;

    public ?string $waiterError = null;

    public bool $waiterSuccess = false;

    // Módulo Totem (cobrado junto com a assinatura do plano, mesma fatura — mesmo padrão do PDV/Fiscal/Garçom).
    // Preço por empresa, não por aparelho; Pix e pagar no caixa não exigem PDV (cartão exige).
    #[Locked]
    public bool $kioskModuleEnabled = false;

    #[Locked]
    public float $kioskAddonAmount = 199.00;

    public bool $confirmingKioskActivation = false;

    public bool $confirmingKioskCancellation = false;

    public bool $kioskAcceptedTerms = false;

    public bool $kioskProcessing = false;

    public ?string $kioskError = null;

    public bool $kioskSuccess = false;

    // Módulo Estoque Geral: R$ 49,00/mês avulso, ou grátis quando PDV + Fiscal estão ativos.
    #[Locked]
    public bool $canUseSupplyStock = false;

    #[Locked]
    public bool $stockModuleEnabled = false;

    #[Locked]
    public bool $stockIncludedByBundle = false;

    #[Locked]
    public float $stockAddonAmount = 49.00;

    public bool $confirmingStockActivation = false;

    public bool $confirmingStockCancellation = false;

    public bool $stockAcceptedTerms = false;

    public bool $stockProcessing = false;

    public ?string $stockError = null;

    public bool $stockSuccess = false;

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

    private const CANCELLATION_MESSAGES = [
        'pdv' => 'Módulo PDV cancelado (o módulo Garçom, que depende dele, também foi cancelado). O valor foi debitado da sua assinatura a partir do próximo vencimento.',
        'fiscal' => 'Módulo Fiscal cancelado. O valor foi debitado da sua assinatura a partir do próximo vencimento.',
        'waiter' => 'Módulo Garçom cancelado. O valor foi debitado da sua assinatura a partir do próximo vencimento.',
        'kiosk' => 'Módulo Totem cancelado. Os totens são desativados e o valor foi debitado da sua assinatura a partir do próximo vencimento.',
        'stock' => 'Módulo Estoque Geral cancelado. O histórico permanece salvo e o valor foi debitado da sua assinatura a partir do próximo vencimento.',
    ];

    public function mount(AsaasServiceInterface $asaasService): void
    {
        $company = app('current.company');
        $this->fromSetup = request()->query('origem') === 'guia';
        $this->setupReturn = request()->query('volta') === 'pronto' ? 'pronto' : 'modulos';

        $this->plan = $company->plan?->value ?? 'free';
        $this->status = $company->status ?? 'ACTIVE';
        $this->asaasSubscriptionId = $company->asaas_subscription_id;
        $this->setupFeePaidAt = $company->setup_fee_paid_at?->format('d/m/Y');
        $this->awaitingActivation = ActivationPaymentService::isAwaitingActivation($company);
        $this->activationInvoiceUrl = $company->asaas_setup_invoice_url;
        $this->pdvModuleEnabled = (bool) $company->pdv_module_enabled;
        $this->pdvAddonAmount = AddonModulePricing::price('pdv');
        $this->fiscalModuleEnabled = (bool) $company->fiscal_notes_enabled;
        $this->fiscalAddonAmount = AddonModulePricing::price('fiscal');
        $this->waiterModuleEnabled = (bool) $company->waiter_module_enabled;
        $this->waiterAddonAmount = AddonModulePricing::price('waiter');
        $this->kioskModuleEnabled = (bool) $company->kiosk_module_enabled;
        $this->kioskAddonAmount = AddonModulePricing::price('kiosk');
        $this->canUseSupplyStock = $company->canUseSupplyStock();
        $this->stockModuleEnabled = (bool) $company->stock_module_enabled;
        $this->stockIncludedByBundle = AddonModulePricing::isIncludedByBundle('stock', $company);
        $this->stockAddonAmount = AddonModulePricing::price('stock');
        $this->savedCardLabel = $company->savedAsaasCardLabel();
        $this->subscriptionOnCard = $company->asaas_subscription_id !== null
            && $company->subscription_payment_method === 'CREDIT_CARD';
        $this->combinedMonthlyAmount = ($company->plan?->monthlyPrice() ?? 0.0)
            + AddonModulePricing::extraFor($company)['amount'];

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

        if (! $targetPlan) {
            $this->confirmingPlanChange = false;

            return;
        }

        $goingToFree = $targetPlan === Plan::Free;

        if (! $goingToFree && ActivationPaymentService::isAwaitingActivation($company)) {
            $this->confirmingPlanChange = false;
            session()->flash('error', 'Pague a ativação da conta antes de trocar de plano.');

            return;
        }

        if (! $goingToFree && ! $this->acceptedTerms) {
            session()->flash('error', 'Você precisa aceitar os Termos de Responsabilidade para continuar.');

            return;
        }

        $completed = $goingToFree
            ? $this->downgradeToFree($asaasService, $company)
            : $this->upgradeToPaidPlan($asaasService, $company, $targetPlan);

        if (! $completed) {
            return;
        }

        $this->confirmingPlanChange = false;
        $this->targetPlan = '';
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

            $this->persistTermsAcceptance($company);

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

    public function confirmPdvActivation(): void
    {
        $this->openActivationConfirmation('pdv');
    }

    public function cancelPdvActivation(): void
    {
        $this->closeActivationConfirmation('pdv');
    }

    public function confirmPdvCancellation(): void
    {
        $this->pdvError = null;
        $this->confirmingPdvCancellation = true;
    }

    public function cancelPdvCancellation(): void
    {
        $this->confirmingPdvCancellation = false;
    }

    public function proceedToPdvCardModal(): void
    {
        $this->proceedToCardModal('pdv');
    }

    public function activatePdvModule(SubscriptionBillingService $billing): void
    {
        $this->activateModule('pdv', $billing);
    }

    public function cancelPdvModule(SubscriptionBillingService $billing): void
    {
        $this->cancelModule('pdv', $billing);
    }

    public function confirmFiscalActivation(): void
    {
        $this->openActivationConfirmation('fiscal');
    }

    public function cancelFiscalActivation(): void
    {
        $this->closeActivationConfirmation('fiscal');
    }

    public function confirmFiscalCancellation(): void
    {
        $this->fiscalError = null;
        $this->confirmingFiscalCancellation = true;
    }

    public function cancelFiscalCancellation(): void
    {
        $this->confirmingFiscalCancellation = false;
    }

    public function proceedToFiscalCardModal(): void
    {
        $this->proceedToCardModal('fiscal');
    }

    public function activateFiscalModule(SubscriptionBillingService $billing): void
    {
        $this->activateModule('fiscal', $billing);
    }

    public function cancelFiscalModule(SubscriptionBillingService $billing): void
    {
        $this->cancelModule('fiscal', $billing);
    }

    public function confirmWaiterActivation(): void
    {
        if (! app('current.company')->pdv_module_enabled) {
            session()->flash('error', 'Ative o módulo PDV antes de ativar o módulo Garçom.');

            return;
        }

        $this->openActivationConfirmation('waiter');
    }

    public function cancelWaiterActivation(): void
    {
        $this->closeActivationConfirmation('waiter');
    }

    public function confirmWaiterCancellation(): void
    {
        $this->waiterError = null;
        $this->confirmingWaiterCancellation = true;
    }

    public function cancelWaiterCancellation(): void
    {
        $this->confirmingWaiterCancellation = false;
    }

    public function proceedToWaiterCardModal(): void
    {
        $this->proceedToCardModal('waiter');
    }

    public function activateWaiterModule(SubscriptionBillingService $billing): void
    {
        $this->activateModule('waiter', $billing);
    }

    public function cancelWaiterModule(SubscriptionBillingService $billing): void
    {
        $this->cancelModule('waiter', $billing);
    }

    public function confirmKioskActivation(): void
    {
        $this->openActivationConfirmation('kiosk');
    }

    public function cancelKioskActivation(): void
    {
        $this->closeActivationConfirmation('kiosk');
    }

    public function confirmKioskCancellation(): void
    {
        $this->kioskError = null;
        $this->confirmingKioskCancellation = true;
    }

    public function cancelKioskCancellation(): void
    {
        $this->confirmingKioskCancellation = false;
    }

    public function proceedToKioskCardModal(): void
    {
        $this->proceedToCardModal('kiosk');
    }

    public function activateKioskModule(SubscriptionBillingService $billing): void
    {
        $this->activateModule('kiosk', $billing);
    }

    public function cancelKioskModule(SubscriptionBillingService $billing): void
    {
        $this->cancelModule('kiosk', $billing);
    }

    public function confirmStockActivation(): void
    {
        $company = app('current.company');

        if (! $company->canUseSupplyStock()) {
            session()->flash('error', 'O módulo Estoque Geral ainda não está liberado para esta empresa.');

            return;
        }

        if (AddonModulePricing::isIncludedByBundle('stock', $company)) {
            $this->activateIncludedStockModule(app(SubscriptionBillingService::class));

            return;
        }

        $this->openActivationConfirmation('stock');
    }

    public function cancelStockActivation(): void
    {
        $this->closeActivationConfirmation('stock');
    }

    public function confirmStockCancellation(): void
    {
        $this->stockError = null;
        $this->confirmingStockCancellation = true;
    }

    public function cancelStockCancellation(): void
    {
        $this->confirmingStockCancellation = false;
    }

    public function proceedToStockCardModal(): void
    {
        $this->proceedToCardModal('stock');
    }

    public function activateStockModule(SubscriptionBillingService $billing): void
    {
        $this->activateModule('stock', $billing);
    }

    public function activateIncludedStockModule(SubscriptionBillingService $billing): void
    {
        $company = app('current.company');

        if (! $company->canUseSupplyStock()) {
            session()->flash('error', 'O módulo Estoque Geral ainda não está liberado para esta empresa.');

            return;
        }

        if (! AddonModulePricing::isIncludedByBundle('stock', $company)) {
            session()->flash('error', 'O módulo Estoque Geral gratuito está disponível apenas com PDV + Nota Fiscal ativos.');

            return;
        }

        try {
            $result = $billing->activateModule($company, 'stock', null, null);
            $company->refresh();
            $this->canUseSupplyStock = $company->canUseSupplyStock();
            $this->stockModuleEnabled = (bool) $company->stock_module_enabled;
            $this->stockIncludedByBundle = AddonModulePricing::isIncludedByBundle('stock', $company);
            $this->combinedMonthlyAmount = $result['monthly_total'];
            session()->flash('status', 'Módulo Estoque Geral ativado gratuitamente (incluso no combo PDV + Nota Fiscal).');
        } catch (SubscriptionBillingException $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function cancelStockModule(SubscriptionBillingService $billing): void
    {
        $this->cancelModule('stock', $billing);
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
        return view('livewire.admin.settings.billing-settings')
            ->layout('layouts.app', ['title' => 'Assinatura']);
    }

    // ---------------------------------------------------------------------
    // Troca de plano
    // ---------------------------------------------------------------------

    /**
     * @return bool false quando o downgrade foi recusado (o modal continua aberto com o erro)
     */
    private function downgradeToFree(AsaasServiceInterface $asaasService, Company $company): bool
    {
        // Mudar para o gratuito cancela a assinatura e reativaria a empresa — com fatura
        // em atraso isso viraria um jeito de sair do bloqueio sem pagar.
        if ($company->isOverdue() || $company->isBlocked()) {
            $this->planChangeError = 'Regularize a fatura em aberto antes de mudar para o plano gratuito.';

            return false;
        }

        // Quem nunca pagou a ativação não está fazendo downgrade: é a primeira ativação da conta.
        if (ActivationPaymentService::isAwaitingActivation($company)) {
            $this->activateOnFreePlan($company);

            return true;
        }

        // Downgrade to free: cancel subscription, keep ACTIVE (setup fee already paid)
        if ($company->asaas_subscription_id) {
            $this->cancelCurrentSubscription($asaasService, $company);
        }

        $company->update([
            'plan' => 'free',
            'status' => 'ACTIVE',
            'active' => true,
            'asaas_subscription_id' => null,
        ]);

        // Módulos adicionais são plano-independentes: se ainda há cobrança de módulos, recria a
        // assinatura (agora só dos módulos, já que o plano gratuito não tem mensalidade).
        if (AddonModulePricing::extraFor($company)['amount'] > 0) {
            CreateAsaasSubscription::dispatch($company->fresh());
        }

        $this->plan = 'free';
        $this->status = 'ACTIVE';
        $this->asaasSubscriptionId = null;
        $this->amount = null;
        $this->nextDueDate = null;
        $this->lastPaymentAt = null;
        $this->payments = [];
        $this->combinedMonthlyAmount = AddonModulePricing::extraFor($company)['amount'];

        return true;
    }

    /**
     * Mesmo caminho do cadastro no plano Grátis: CompanyService::activate() dispara
     * CompanyActivated (e-mail de boas-vindas e conta Vindi).
     */
    private function activateOnFreePlan(Company $company): void
    {
        $company->update([
            'plan' => 'free',
            'pending_plan' => null,
            'setup_fee_paid_at' => now(),
        ]);

        app(CompanyService::class)->activate($company);

        $this->plan = 'free';
        $this->status = 'ACTIVE';
        $this->awaitingActivation = false;

        session()->flash('status', 'Conta ativada no plano Grátis.');
        $this->redirectRoute('admin.dashboard');
    }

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

        $this->persistTermsAcceptance($company);

        // Plano atual sempre do banco: o estado da tela vem do navegador e decidia se a
        // taxa de ativação era cobrada.
        $isFromFree = $company->plan === Plan::Free;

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

        if ($isFromFree) {
            // Upgrade from free: charge setup fee + first month (+ módulos ativos) as one-time charge.
            // After webhook confirms, ProcessAsaasWebhook will apply pending_plan and create subscription
            // (CreateAsaasSubscription já soma os módulos automaticamente a partir do 2º mês).
            $extra = AddonModulePricing::extraFor($company);
            $firstAmount = $targetPlan->setupFee() + $targetPlan->monthlyPrice() + $extra['amount'];
            $description = "Taxa de ativação + 1º mês ({$targetPlan->label()}) — {$company->name}";
            if ($extra['amount'] > 0) {
                $description .= ' + '.$extra['description'];
            }

            $charge = $asaasService->createCharge(
                $company->asaas_customer_id,
                $firstAmount,
                $description,
                $billingType,
            );

            $company->update(['asaas_setup_charge_id' => $charge['id']]);

            session()->flash('success', 'Cobrança gerada! Você receberá um e-mail com as instruções de pagamento para concluir o upgrade.');
        } else {
            // Cross-grade between paid plans: create subscription directly (no setup fee)
            CreateAsaasSubscription::dispatch($company->fresh());
        }

        return true;
    }

    private function persistTermsAcceptance(Company $company): void
    {
        $company->update([
            'terms_accepted_at' => now(),
            'terms_accepted_by_user_id' => auth()->id(),
            'terms_version' => now()->format('Y-m-d'),
        ]);
    }

    // ---------------------------------------------------------------------
    // Módulos adicionais (pdv, fiscal, waiter) — mesmo fluxo para os três
    // ---------------------------------------------------------------------

    private function openActivationConfirmation(string $module): void
    {
        $company = app('current.company');

        if (ActivationPaymentService::isAwaitingActivation($company)) {
            session()->flash('error', 'Pague a ativação da conta antes de contratar módulos.');

            return;
        }

        try {
            $quote = app(SubscriptionBillingService::class)->quoteModuleActivation($company, $module);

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
                + AddonModulePricing::extraFor($company, [$module => true])['amount'];
            $this->activationNextDueDate = null;
        }

        $this->{"{$module}Error"} = null;
        $this->{"{$module}Success"} = false;
        $this->{"{$module}AcceptedTerms"} = false;
        $this->{'confirming'.ucfirst($module).'Activation'} = true;
    }

    private function closeActivationConfirmation(string $module): void
    {
        $this->{'confirming'.ucfirst($module).'Activation'} = false;
        $this->{"{$module}AcceptedTerms"} = false;
    }

    private function proceedToCardModal(string $module): void
    {
        if (! $this->{"{$module}AcceptedTerms"}) {
            session()->flash('error', 'Você precisa aceitar os Termos de Responsabilidade para continuar.');

            return;
        }

        $this->useSavedCard = app('current.company')->hasSavedAsaasCard();
        $this->{'confirming'.ucfirst($module).'Activation'} = false;
        $this->dispatch("open-{$module}-card-modal");
    }

    private function activateModule(string $module, SubscriptionBillingService $billing): void
    {
        $company = app('current.company');

        if (ActivationPaymentService::isAwaitingActivation($company)) {
            $this->{"{$module}Error"} = 'Pague a ativação da conta antes de contratar módulos.';

            return;
        }

        if ($module === 'waiter' && ! $company->pdv_module_enabled) {
            $this->waiterError = 'Ative o módulo PDV antes de ativar o módulo Garçom.';

            return;
        }

        if ($module === 'stock' && ! $company->canUseSupplyStock()) {
            $this->stockError = 'O módulo Estoque Geral ainda não está liberado para esta empresa.';

            return;
        }

        $useSavedCard = $this->useSavedCard && $company->hasSavedAsaasCard();

        if (! $useSavedCard) {
            $this->validateCard();
        }

        $this->{"{$module}Processing"} = true;
        $this->{"{$module}Error"} = null;

        try {
            [$creditCard, $holderInfo, $creditCardToken] = $this->cardPayload($company, $useSavedCard);

            // O módulo entra na MESMA fatura da assinatura do plano. Com assinatura ativa ela só
            // ganha o valor do módulo (sem recriar nem reautorizar o cartão) e o cartão paga o
            // proporcional até o próximo vencimento — o plano já pago não é cobrado de novo.
            $result = $billing->activateModule($company, $module, $creditCard, $holderInfo, $creditCardToken);

            $this->persistTermsAcceptance($company);

            Cache::forget("asaas_payments_{$result['subscription_id']}");

            $this->{"{$module}ModuleEnabled"} = true;
            $company->refresh();
            $this->canUseSupplyStock = $company->canUseSupplyStock();
            $this->stockModuleEnabled = (bool) $company->stock_module_enabled;
            $this->stockIncludedByBundle = AddonModulePricing::isIncludedByBundle('stock', $company);
            $this->asaasSubscriptionId = $result['subscription_id'];
            $this->amount = $result['monthly_total'];
            $this->nextDueDate = $result['next_due_date']->format('d/m/Y');
            $this->combinedMonthlyAmount = $result['monthly_total'];
            $this->{"{$module}Success"} = true;
        } catch (CardPaymentDeclinedException $e) {
            $this->{"{$module}Error"} = $this->declineMessage($e);
        } catch (SubscriptionBillingException $e) {
            $this->{"{$module}Error"} = $e->getMessage();
        } catch (\Throwable $e) {
            $this->logBillingFailure("ativação do módulo {$module}", $company, $e);
            $this->{"{$module}Error"} = 'Não foi possível ativar o módulo agora. Tente novamente em alguns minutos ou fale com o suporte.';
        } finally {
            $this->{"{$module}Processing"} = false;
            $this->clearCardData();
        }
    }

    private function cancelModule(string $module, SubscriptionBillingService $billing): void
    {
        $company = app('current.company');

        $wasStockIncludedByBundle = AddonModulePricing::isIncludedByBundle('stock', $company) && $company->stock_module_enabled;

        try {
            $result = $billing->cancelModule($company, $module);
        } catch (SubscriptionBillingException $e) {
            $this->{"{$module}Error"} = $e->getMessage();

            return;
        } catch (\Throwable $e) {
            $this->logBillingFailure("cancelamento do módulo {$module}", $company, $e);
            $this->{"{$module}Error"} = 'Erro ao cancelar o módulo no Asaas. Tente novamente em alguns instantes.';

            return;
        }

        $previousSubscriptionId = $this->asaasSubscriptionId;
        $this->asaasSubscriptionId = $result['subscription_id'];
        $this->amount = $result['subscription_id'] ? $result['monthly_total'] : null;

        if ($previousSubscriptionId) {
            Cache::forget("asaas_payments_{$previousSubscriptionId}");
        }

        $company->refresh();
        $this->pdvModuleEnabled = (bool) $company->pdv_module_enabled;
        $this->fiscalModuleEnabled = (bool) $company->fiscal_notes_enabled;
        $this->waiterModuleEnabled = (bool) $company->waiter_module_enabled;
        $this->kioskModuleEnabled = (bool) $company->kiosk_module_enabled;
        $this->canUseSupplyStock = $company->canUseSupplyStock();
        $this->stockModuleEnabled = (bool) $company->stock_module_enabled;
        $this->stockIncludedByBundle = AddonModulePricing::isIncludedByBundle('stock', $company);

        if ($module === 'pdv') {
            UserPermissionService::revokePdvPermissions($company);
        }

        if ($module === 'kiosk') {
            // Totens saem do ar já; pedidos em aberto seguem o fluxo normal (pagamento, cozinha).
            \App\Models\Kiosk::withoutGlobalScopes()->where('company_id', $company->id)->update(['status' => \App\Models\Kiosk::STATUS_DISABLED]);
        }

        $this->combinedMonthlyAmount = $result['monthly_total'];
        $this->{'confirming'.ucfirst($module).'Cancellation'} = false;

        $message = self::CANCELLATION_MESSAGES[$module];
        if (in_array($module, ['pdv', 'fiscal'], true) && $wasStockIncludedByBundle && ! $company->stock_module_enabled) {
            $message .= ' O módulo Estoque Geral (incluso no combo PDV + Fiscal) também foi desativado e pode ser contratado avulso se desejar.';
        }

        session()->flash('status', $message);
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
