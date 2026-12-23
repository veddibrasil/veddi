<?php

namespace App\Models;

use App\Enums\Plan;
use App\Services\Company\ActivationPaymentService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Cache;

class Company extends Model
{
    protected static function booted(): void
    {
        static::saved(function (Company $company) {
            Cache::forget("company:slug:{$company->slug}");
            Cache::forget("company:subdomain:{$company->subdomain}");

            if (($original = $company->getOriginal('slug')) && $original !== $company->slug) {
                Cache::forget("company:slug:{$original}");
            }
            if (($original = $company->getOriginal('subdomain')) && $original !== $company->subdomain) {
                Cache::forget("company:subdomain:{$original}");
            }
        });

        // Produto salvo sem o módulo nasce fora do PDV; sem isto o terminal abriria vazio na ativação.
        static::updated(function (Company $company) {
            if ($company->wasChanged('pdv_module_enabled') && $company->pdv_module_enabled) {
                app(\App\Services\Company\PdvCatalogActivation::class)->handle($company);
            }
        });

        static::deleted(function (Company $company) {
            Cache::forget("company:slug:{$company->slug}");
            Cache::forget("company:subdomain:{$company->subdomain}");
        });
    }

    /** Diferenciais mostrados no chat enquanto a empresa não cadastra os próprios. */
    public const DEFAULT_CHAT_HIGHLIGHTS = [
        ['icon' => '🛍️', 'title' => 'Cardápio na mão',  'description' => 'Escolha os itens e monte seu pedido'],
        ['icon' => '⚡', 'title' => 'Pedido rápido',     'description' => 'Faça seu pedido em poucos cliques pelo chat'],
        ['icon' => '💳', 'title' => 'Pagamento simples', 'description' => 'Escolha como pagar ao finalizar'],
    ];

    /**
     * Loja criada pelo cadastro público (só ele grava a chave `redirect`): o chat só vende em
     * filial com endereço e horários confirmados. Lojas anteriores seguem como estavam.
     */
    public function requiresCompleteBranch(): bool
    {
        return array_key_exists('redirect', (array) $this->setup_state);
    }

    /** @return array<int, array{icon: string, title: string, description: string}> */
    public function chatHighlights(): array
    {
        return $this->chat_highlights ?: self::DEFAULT_CHAT_HIGHLIGHTS;
    }

    protected $fillable = [
        'name',
        'slug',
        'subdomain',
        'primary_color',
        'primary_color_dark',
        'primary_color_light',
        'secondary_color',
        'secondary_color_light',
        'accent_color',
        'logo_path',
        'tagline',
        'footer_text',
        'chat_highlights',
        'facebook_pixel_id',
        'google_analytics_id',
        'google_ads_id',
        'order_prefix',
        'active',
        'plan',
        'pending_plan',
        'status',
        'asaas_customer_id',
        'asaas_subscription_id',
        'setup_fee_paid_at',
        'setup_fee_due_at',
        'trial_ends_at',
        'cancels_at',
        'plan_migration_requested_at',
        'plan_migration_selection',
        'billing_notices',
        'owner_cpf_cnpj',
        'asaas_setup_charge_id',
        'subscription_payment_method',
        'asaas_setup_invoice_url',
        'asaas_setup_pix_qr_code',
        'asaas_setup_pix_copy_paste',
        'overdue_since',
        'asaas_setup_bank_slip_url',
        'asaas_credit_card_token',
        'asaas_credit_card_last_four',
        'asaas_credit_card_brand',
        'terms_accepted_at',
        'terms_accepted_by_user_id',
        'terms_version',
        'pix_fee_absorbed_by_company',
        'card_fee_absorbed_by_company',
        'schedule_min_advance_minutes',
        'chat_acceptance_timeout_minutes',
        'fiscal_notes_enabled',
        'fiscal_addon_asaas_id',
        'pdv_module_enabled',
        'pdv_manual_discount_enabled',
        'pdv_card_details_mode',
        'waiter_module_enabled',
        'kiosk_module_enabled',
        'kiosk_max_units',
        'card_terminal_provisioned_at',
        'vindi_affiliate_token',
        'vindi_partner_id',
        'email',
        'stock_module_enabled',
        'stock_module_enabled_at',
        'delivery_module_enabled',
        'finance_module_enabled',
        'finance_settings',
        'public_store_enabled',
    ];

    protected $attributes = [
        // Mesmo default do banco: sem isso a empresa recém-criada fica sem status até recarregar.
        'status' => 'ACTIVE',
        'pix_fee_absorbed_by_company' => true,
        'card_fee_absorbed_by_company' => true,
        'public_store_enabled' => true,
    ];

    protected $casts = [
        'active' => 'boolean',
        'public_store_enabled' => 'boolean',
        'setup_state' => 'array',
        'pix_fee_absorbed_by_company' => 'boolean',
        'card_fee_absorbed_by_company' => 'boolean',
        'fiscal_notes_enabled' => 'boolean',
        'pdv_module_enabled' => 'boolean',
        'pdv_manual_discount_enabled' => 'boolean',
        'waiter_module_enabled' => 'boolean',
        'kiosk_module_enabled' => 'boolean',
        'stock_module_enabled' => 'boolean',
        'stock_module_enabled_at' => 'datetime',
        'delivery_module_enabled' => 'boolean',
        'finance_module_enabled' => 'boolean',
        'finance_settings' => 'array',
        'kiosk_max_units' => 'integer',
        'card_terminal_provisioned_at' => 'datetime',
        'schedule_min_advance_minutes' => 'integer',
        'chat_acceptance_timeout_minutes' => 'integer',
        'chat_highlights' => 'array',
        'sales_notifications_state' => 'array',
        'stock_notifications_state' => 'array',
        'plan' => Plan::class,
        'pending_plan' => Plan::class,
        'status' => 'string',
        'setup_fee_paid_at' => 'datetime',
        'setup_fee_due_at' => 'datetime',
        'trial_ends_at' => 'datetime',
        'cancels_at' => 'datetime',
        'plan_migration_requested_at' => 'datetime',
        'plan_migration_selection' => 'array',
        'billing_notices' => 'array',
        'terms_accepted_at' => 'datetime',
        'overdue_since' => 'date',
    ];

    public function getScheduleMinAdvanceMinutesAttribute($value): int
    {
        return (int) ($value ?? 60);
    }

    /**
     * E-mail sempre em minúsculas e sem espaços: é o `account_email` do afiliado no split da
     * Vindi. Com maiúsculas a Vindi não achava a conta, criava a transação sem afiliado e sem
     * PIX, e o cliente ficava sem QR no chat.
     */
    public function setEmailAttribute(?string $value): void
    {
        $email = mb_strtolower(trim((string) $value));

        $this->attributes['email'] = $email === '' ? null : $email;
    }

    public function getLogoUrlAttribute(): ?string
    {
        if (! $this->logo_path) {
            return null;
        }
        $base = rtrim(config('filesystems.disks.s3.url', ''), '/');

        return $base.'/'.ltrim($this->logo_path, '/');
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /** Alguma filial ativa oferece Pix ou cartão online no chat. Sem filial, assume que sim. */
    public function offersOnlinePayment(): bool
    {
        $branches = Branch::withoutGlobalScopes()->where('company_id', $this->id)->where('active', true)->get();

        return $branches->isEmpty() || $branches->contains(fn (Branch $branch) => array_intersect(['pix_online', 'card_online'], [
            ...$branch->paymentMethodsFor('chat', 'delivery'),
            ...$branch->paymentMethodsFor('chat', 'pickup'),
        ]) !== []);
    }

    /** Pagamento online sem e-mail da conta Vindi não tem para onde repassar. */
    public function lacksPayoutEmail(): bool
    {
        return blank($this->email) && $this->offersOnlinePayment();
    }

    public function productCategories(): HasMany
    {
        return $this->hasMany(ProductCategory::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'company_user')
            ->withPivot(['role', 'branch_id'])
            ->withTimestamps();
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function cardTerminalCustomer(): HasOne
    {
        return $this->hasOne(CardTerminalCustomer::class);
    }

    public function walletEntries(): HasMany
    {
        return $this->hasMany(CompanyWalletEntry::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(CompanyTransaction::class);
    }

    public function whatsappSetting(): HasOne
    {
        return $this->hasOne(WhatsAppSetting::class);
    }

    public function whatsappConnection(): HasOne
    {
        return $this->hasOne(WhatsAppConnection::class);
    }

    public function isPro(): bool
    {
        return $this->plan === Plan::Pro;
    }

    public function isEssencial(): bool
    {
        return $this->plan === Plan::Essencial;
    }

    public function isVeddi(): bool
    {
        return $this->plan === Plan::Veddi;
    }

    /** Teste grátis em andamento (os campos são limpos assim que o primeiro pagamento entra). */
    public function isOnTrial(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
    }

    public function trialDaysLeft(): int
    {
        return $this->isOnTrial() ? (int) ceil(now()->diffInDays($this->trial_ends_at)) : 0;
    }

    public function isCancelled(): bool
    {
        return $this->status === 'CANCELLED';
    }

    /**
     * Whether this company's plan includes a recurring monthly subscription.
     */
    public function hasMonthlySubscription(): bool
    {
        return $this->plan instanceof Plan && $this->plan->hasMonthlySubscription();
    }

    /**
     * Whether the one-time setup fee has been paid.
     */
    public function hasSetupFeePaid(): bool
    {
        return $this->setup_fee_paid_at !== null;
    }

    public function feePercentageForOrder(?Order $order = null): float
    {
        return $this->plan instanceof Plan ? $this->plan->feePercentage() : 0.0;
    }

    /**
     * Maximum number of branches allowed by this company's plan.
     */
    /** Limite de filiais da empresa agora. Null = sem limite. */
    public function maxBranches(): ?int
    {
        if (! $this->plan instanceof Plan) {
            return 1;
        }

        // Plano antigo com assinatura: filial a mais não é barrada, leva ao plano atual com confirmação.
        if ($this->switchesPlanOnNewBranch()) {
            return null;
        }

        // Plano ilimitado no teste ativo libera configurar mais filiais sem sair do guia (teto de
        // segurança no formulário); teste encerrado ou conta sem 1º pagamento restringe às inclusas.
        if ($this->plan->maxBranches() === null && $this->isOnTrial()) {
            return null;
        }

        return $this->plan->maxBranches()
            ?? (ActivationPaymentService::isAwaitingActivation($this) ? $this->plan->includedBranches() : null);
    }

    /** Assinante de plano antigo: adicionar filial troca para o plano atual (Plan::Veddi). */
    public function switchesPlanOnNewBranch(): bool
    {
        return $this->plan instanceof Plan
            && $this->plan->isLegacy()
            && $this->asaas_subscription_id !== null
            && $this->cancels_at === null
            && ! ActivationPaymentService::isAwaitingActivation($this);
    }

    /** Assinante de plano antigo com assinatura ativa: sai dele pela migração, sem pagar de novo. */
    public function canMigratePlan(): bool
    {
        return $this->plan instanceof Plan
            && $this->plan->isLegacy()
            && $this->asaas_subscription_id !== null
            && ! $this->isCancelled()
            && ! ActivationPaymentService::isAwaitingActivation($this);
    }

    public function canAddBranch(): bool
    {
        $max = $this->maxBranches();

        return $max === null || $this->branches()->count() < $max;
    }

    /**
     * Motivo para recusar a troca para $target, ou null. Sair do plano sem limite exige que as
     * filiais ativas caibam no plano de destino.
     */
    public function planChangeBranchError(Plan $target): ?string
    {
        $max = $target->maxBranches();

        if ($max === null || ! $this->plan instanceof Plan || $this->plan->maxBranches() !== null) {
            return null;
        }

        $active = Branch::withoutGlobalScopes()->where('company_id', $this->id)->where('active', true)->count();

        return $active > $max
            ? "O plano {$target->label()} permite até {$max} filial(is) e há {$active} ativas. Desative filiais antes de trocar."
            : null;
    }

    public function schedulingEnabled(): bool
    {
        return $this->schedule_min_advance_minutes > 0;
    }

    public function hasSavedAsaasCard(): bool
    {
        return filled($this->asaas_credit_card_token);
    }

    public function savedAsaasCardLabel(): ?string
    {
        if (! $this->hasSavedAsaasCard()) {
            return null;
        }

        return trim(($this->asaas_credit_card_brand ?: 'Cartão').' •••• '.($this->asaas_credit_card_last_four ?: '****'));
    }

    /**
     * Persiste o token de cartão retornado pelo Asaas após uma cobrança aprovada,
     * para reuso em cobranças futuras sem re-enviar PAN/CVV. Não faz nada se o
     * Asaas não retornar token (tokenização não habilitada na conta).
     *
     * @param  array  $charge  Resposta de createCreditCardCharge/createSubscription do AsaasService
     */
    public function saveAsaasCreditCardFromCharge(array $charge): void
    {
        $token = $charge['creditCard']['creditCardToken'] ?? null;

        if (! $token) {
            return;
        }

        $this->update([
            'asaas_credit_card_token' => $token,
            'asaas_credit_card_last_four' => $charge['creditCard']['creditCardNumber'] ?? $this->asaas_credit_card_last_four,
            'asaas_credit_card_brand' => $charge['creditCard']['creditCardBrand'] ?? $this->asaas_credit_card_brand,
        ]);
    }

    public function isActive(): bool
    {
        return $this->status === 'ACTIVE';
    }

    public function isOverdue(): bool
    {
        return $this->status === 'OVERDUE';
    }

    public function isBlocked(): bool
    {
        return $this->status === 'BLOCKED';
    }

    /** Módulo Totem de autoatendimento contratado (cartão ainda exige o módulo PDV: maquininha). */
    public function statusLabel(): string
    {
        return match ($this->status) {
            'ACTIVE' => 'Ativa',
            'PENDING_PAYMENT' => 'Aguardando pagamento',
            'OVERDUE' => 'Em atraso',
            'BLOCKED' => 'Bloqueada',
            'CANCELLED' => 'Cancelada',
            default => (string) $this->status,
        };
    }

    public function canUseKiosk(): bool
    {
        return (bool) $this->kiosk_module_enabled;
    }

    /**
     * Módulo financeiro liberado na plataforma (FINANCE_ENABLED + FINANCE_COMPANY_IDS opcional).
     * Ainda exige o módulo contratado (finance_module_enabled): ver hasFinanceModule().
     */
    public function canUseFinance(): bool
    {
        if (! config('finance.enabled')) {
            return false;
        }

        $allowed = (array) config('finance.company_ids', []);

        return $allowed === [] || in_array($this->id, $allowed, true);
    }

    /** Liberado na plataforma e contratado em alguma filial. */
    public function hasFinanceModule(): bool
    {
        return $this->canUseFinance() && (bool) $this->finance_module_enabled;
    }

    public function financeSetting(string $key, mixed $default = null): mixed
    {
        return data_get($this->finance_settings, $key, $default);
    }

    /** Limite de totens por filial: sobrescrita do Super Admin ou o padrão de config('kiosk.max_per_branch'). */
    public function kioskLimit(): int
    {
        return (int) ($this->kiosk_max_units ?? config('kiosk.max_per_branch', 3));
    }

    public function canUseFiscalNotes(): bool
    {
        return (bool) $this->fiscal_notes_enabled;
    }

    /**
     * Pode vender direto (chat público e API de pedidos por WhatsApp): mesma régua do painel
     * (EnsureCompanyIsActive), só ACTIVE ou OVERDUE, com e-mail de repasse e, quando exigido, ao
     * menos uma filial completa.
     */
    public function acceptsDirectOrders(): bool
    {
        return $this->active && ($this->isActive() || $this->isOverdue())
            && ! $this->lacksPayoutEmail()
            && (! $this->requiresCompleteBranch() || Branch::withoutGlobalScopes()
                ->where('company_id', $this->id)->where('active', true)->get()
                ->contains(fn (Branch $branch) => $branch->canReceiveChatOrders($this)));
    }

    /**
     * API de pedidos para sistema externo de WhatsApp: ligada na plataforma e empresa em
     * EXTERNAL_API_COMPANY_IDS (vazia = todas). Mesmo critério da 99Food e da Keeta.
     */
    public function canUseExternalApi(): bool
    {
        $allowed = (array) config('external_api.company_ids', []);

        return (bool) config('external_api.enabled')
            && ($allowed === [] || in_array($this->id, $allowed, true));
    }

    /** Integrações de marketplace (iFood, 99Food, Keeta): incluídas em todo plano, inclusive no teste. */
    public function canUseMarketplaceIntegrations(): bool
    {
        return true;
    }

    /**
     * Quem vê a tela da 99Food e pode conectar: plataforma ligada, módulo liberado e empresa em
     * FOOD99_COMPANY_IDS (vazia = todas). Só abre a homologação aos poucos: loja já ligada segue
     * operando por Food99Integration::isOperational(), senão tirar a empresa da lista congelaria
     * pedidos em andamento e o monitor fecharia a loja na 99.
     */
    public function canUseFood99Integration(): bool
    {
        $allowed = (array) config('food99.company_ids', []);

        return config('food99.enabled')
            && $this->canUseMarketplaceIntegrations()
            && ($allowed === [] || in_array($this->id, $allowed, true));
    }

    /**
     * Quem vê a tela da Keeta e pode conectar: plataforma ligada, módulo liberado e empresa em
     * KEETA_COMPANY_IDS (vazia = todas). Mesmo critério da 99Food: loja já ligada segue operando
     * por KeetaIntegration::isOperational().
     */
    public function canUseKeetaIntegration(): bool
    {
        $allowed = (array) config('keeta.company_ids', []);

        return config('keeta.enabled')
            && $this->canUseMarketplaceIntegrations()
            && ($allowed === [] || in_array($this->id, $allowed, true));
    }

    public function canUseIfoodIntegration(): bool
    {
        return $this->canUseMarketplaceIntegrations();
    }

    /**
     * Verifica se a empresa ganha o módulo de estoque geral gratuitamente pelo combo PDV + Nota Fiscal.
     */
    public function hasStockIncludedByBundle(): bool
    {
        $access = app(\App\Support\Modules\ModuleAccess::class);

        return $access->activeBranches($this)
            ->contains(fn (Branch $branch) => \App\Support\Modules\ModuleAccess::stockIncluded($access->modulesOf($branch->id)));
    }

    public function branchModules(): HasMany
    {
        return $this->hasMany(BranchModule::class);
    }

    /**
     * Verifica se a empresa possui direito ao módulo de estoque geral (contratado avulso ou incluso no combo).
     */
    public function hasSupplyStockModule(): bool
    {
        return (bool) $this->stock_module_enabled || $this->hasStockIncludedByBundle();
    }

    /**
     * Verifica se a empresa pode acessar o módulo de estoque geral.
     * Flag global STOCK_ENABLED + lista opcional STOCK_COMPANY_IDS (vazia = todas).
     * A empresa ainda precisa ter stock_module_enabled = true para o módulo funcionar.
     */
    public function canUseSupplyStock(): bool
    {
        if (! config('stock.enabled')) {
            return false;
        }

        $allowed = (array) config('stock.company_ids', []);

        return $allowed === [] || in_array($this->id, $allowed, true);
    }

    /**
     * @deprecated Ambígua desde que passou a existir 1 config por filial — retorna
     * qualquer uma das configs da empresa sem garantia de qual. Use
     * FiscalConfigResolver::forBranch()/forNote(), Branch::fiscalConfig() ou
     * Company::defaultFiscalConfig() em código de negócio novo.
     */
    public function fiscalConfig(): HasOne
    {
        return $this->hasOne(CompanyFiscalConfig::class);
    }

    public function fiscalConfigs(): HasMany
    {
        return $this->hasMany(CompanyFiscalConfig::class);
    }

    public function defaultFiscalConfig(): HasOne
    {
        return $this->hasOne(CompanyFiscalConfig::class)->where('is_default', true);
    }

    public function fiscalNotes(): HasMany
    {
        return $this->hasMany(FiscalNote::class);
    }
}
