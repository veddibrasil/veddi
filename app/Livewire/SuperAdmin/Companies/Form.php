<?php

namespace App\Livewire\SuperAdmin\Companies;

use App\Contracts\AsaasServiceInterface;
use App\Enums\Plan;
use App\Jobs\CreateAsaasSubscription;
use App\Jobs\CreateVindiPartnerAccount;
use App\Livewire\SuperAdmin\Concerns\RequiresSuperAdmin;
use App\Mail\WelcomeUser;
use App\Models\Company;
use App\Models\PaymentTerminal;
use App\Models\Subscription;
use App\Models\User;
use App\Rules\ReservedSlug;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\BranchModuleService;
use App\Services\Company\UserPermissionService;
use App\Services\SuperAdmin\AuditLog;
use App\Support\Modules\ModuleAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithFileUploads;

class Form extends Component
{
    use RequiresSuperAdmin;
    use WithFileUploads;

    public ?Company $company = null;

    public bool $isEditing = false;

    public string $name = '';

    public string $slug = '';

    public ?string $subdomain = '';

    public ?string $tagline = '';

    public ?string $footer_text = '';

    public string $primary_color = '#5c347f';

    public string $primary_color_dark = '#19273c';

    public string $primary_color_light = '#5c347f';

    public string $secondary_color = '#e36831';

    public string $secondary_color_light = '#D97706';

    public string $accent_color = '#cad1d8';

    public string $order_prefix = 'ORD';

    public bool $active = true;

    public bool $fiscal_notes_enabled = false;

    public bool $pdv_module_enabled = false;

    public bool $kiosk_module_enabled = false;

    public bool $stock_module_enabled = false;

    public ?int $kiosk_max_units = null;

    // Módulos por filial (edição): filial => módulo => off|paid|complimentary.
    // Sem filial ativa, valem os checkboxes da empresa, que a primeira filial herda.
    /** @var array<int, array<string, string>> */
    public array $branchModules = [];

    /** @var array<int, bool> Maquininha vinculada => isenta de cobrança. */
    public array $terminalExempt = [];

    public string $plan = 'veddi';

    public string $status = 'ACTIVE';

    public $logo = null;

    // Vindi Intermediador — split de pagamento
    public ?string $vindi_affiliate_token = null;

    public ?string $email = null;

    // Vindi Recorrência — conta parceira
    public ?string $vindi_partner_id = null;

    // Controle de alteração de plano
    public string $originalPlan = 'veddi';

    public bool $bypassPayment = false;

    // Gerente da empresa (apenas na criação)
    public bool $create_manager = false;

    public string $manager_name = '';

    public string $manager_email = '';

    protected function rules(): array
    {
        $ignoreId = $this->company?->id ?? 'NULL';
        $rules = [
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9\-]+$/', new ReservedSlug, "unique:companies,slug,{$ignoreId}"],
            'subdomain' => ['nullable', 'string', 'max:63', 'regex:/^[a-z0-9\-]*$/', "unique:companies,subdomain,{$ignoreId}"],
            'tagline' => ['nullable', 'string', 'max:255'],
            'footer_text' => ['nullable', 'string', 'max:255'],
            'primary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'primary_color_dark' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'primary_color_light' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'secondary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'secondary_color_light' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'accent_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'order_prefix' => ['required', 'string', 'max:10', 'regex:/^[A-Z0-9]+$/', "unique:companies,order_prefix,{$ignoreId}"],
            'active' => ['boolean'],
            'fiscal_notes_enabled' => ['boolean'],
            'pdv_module_enabled' => ['boolean'],
            'kiosk_module_enabled' => ['boolean'],
            'stock_module_enabled' => ['boolean'],
            'kiosk_max_units' => ['nullable', 'integer', 'min:1', 'max:50'],
            'plan' => ['required', 'in:'.implode(',', Plan::values())],
            'status' => ['required', 'in:ACTIVE,PENDING_PAYMENT,BLOCKED,CANCELLED'],
            'logo' => ['nullable', 'image', 'max:2048'],
            'vindi_affiliate_token' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'branchModules.*.*' => ['in:off,paid,complimentary'],
        ];

        if (! $this->isEditing && $this->create_manager) {
            $rules['manager_name'] = ['required', 'string', 'max:255'];
            $rules['manager_email'] = ['required', 'email', 'max:255', 'unique:users,email'];
        }

        return $rules;
    }

    protected function validationAttributes(): array
    {
        return [
            'name' => 'nome da empresa',
            'slug' => 'endereço da loja (slug)',
            'subdomain' => 'subdomínio',
            'tagline' => 'slogan',
            'footer_text' => 'texto do rodapé',
            'primary_color' => 'cor primária',
            'primary_color_dark' => 'cor primária escura',
            'primary_color_light' => 'cor primária clara',
            'secondary_color' => 'cor secundária',
            'secondary_color_light' => 'cor secundária clara',
            'accent_color' => 'cor de destaque',
            'order_prefix' => 'prefixo dos pedidos',
            'kiosk_max_units' => 'limite de totens',
            'plan' => 'plano',
            'status' => 'situação',
            'logo' => 'logo',
            'vindi_affiliate_token' => 'token de afiliado Vindi',
            'email' => 'e-mail da empresa',
            'manager_name' => 'nome do administrador',
            'manager_email' => 'e-mail do administrador',
            'manager_password' => 'senha do administrador',
        ];
    }

    public function mount(?Company $company = null): void
    {
        if ($company?->exists) {
            $this->company = $company;
            $this->isEditing = true;
            $this->fill($company->only(
                'name', 'slug', 'subdomain', 'tagline', 'footer_text',
                'primary_color', 'primary_color_dark', 'primary_color_light',
                'secondary_color', 'secondary_color_light', 'accent_color',
                'order_prefix', 'active'
            ));
            $this->plan = $company->plan?->value ?? 'veddi';
            $this->originalPlan = $this->plan;
            $this->status = $company->status ?? 'ACTIVE';
            $this->fiscal_notes_enabled = (bool) $company->fiscal_notes_enabled;
            $this->pdv_module_enabled = (bool) $company->pdv_module_enabled;
            $this->kiosk_module_enabled = (bool) $company->kiosk_module_enabled;
            $this->stock_module_enabled = (bool) $company->stock_module_enabled;
            $this->kiosk_max_units = $company->kiosk_max_units;
            $this->vindi_affiliate_token = $company->vindi_affiliate_token;
            $this->email = $company->email;
            $this->vindi_partner_id = $company->vindi_partner_id;
            $this->loadBranchModules($company);
            $this->loadTerminals($company);
        }
    }

    private function loadBranchModules(Company $company): void
    {
        $access = app(ModuleAccess::class);
        $this->branchModules = [];

        foreach ($access->activeBranches($company) as $branch) {
            $contracted = $access->modulesOf($branch->id);

            foreach (array_keys(AddonModulePricing::MODULES) as $module) {
                $this->branchModules[$branch->id][$module] = match ($contracted[$module] ?? null) {
                    null => 'off',
                    true => 'complimentary',
                    false => 'paid',
                };
            }
        }
    }

    /**
     * Grava a grade de módulos sem cobrar nada: o valor das filiais "cobradas" entra no próximo
     * recálculo da assinatura. Só filiais ativas desta empresa são lidas da grade.
     */
    private function saveBranchModules(): void
    {
        $access = app(ModuleAccess::class);
        $service = app(BranchModuleService::class);

        foreach ($access->activeBranches($this->company) as $branch) {
            $desired = $this->branchModules[$branch->id] ?? null;

            if ($desired === null) {
                continue;
            }

            $disable = function () use ($access, $service, $branch, $desired) {
                foreach (array_keys(AddonModulePricing::MODULES) as $module) {
                    if (($desired[$module] ?? null) === 'off' && array_key_exists($module, $access->modulesOf($branch->id))) {
                        $service->disable($branch, $module);
                    }
                }
            };

            $disable();

            // PDV vem antes do Garçom na lista de módulos, que depende dele.
            foreach (array_keys(AddonModulePricing::MODULES) as $module) {
                $state = $desired[$module] ?? 'off';

                if ($state !== 'off' && ($access->modulesOf($branch->id)[$module] ?? null) !== ($state === 'complimentary')) {
                    $service->enable($branch, $module, $state === 'complimentary');
                }
            }

            // O combo PDV + Fiscal religa o estoque sozinho; o que foi desmarcado continua desligado.
            $disable();
        }
    }

    /** Maquininhas que ficariam na fatura com a grade como está na tela. */
    private function billedTerminalsPreview(): int
    {
        return $this->licensedTerminals($this->company)->filter(fn (PaymentTerminal $terminal) => ! ($this->terminalExempt[$terminal->id] ?? $terminal->billing_exempt)
            && ($terminal->branch_id === null || (($terminal->branch?->active ?? false) && ($this->branchModules[$terminal->branch_id]['pdv'] ?? null) !== 'off')))->count();
    }

    private function loadTerminals(Company $company): void
    {
        $this->terminalExempt = $this->licensedTerminals($company)
            ->mapWithKeys(fn (PaymentTerminal $terminal) => [$terminal->id => $terminal->billing_exempt])
            ->all();
    }

    /** @return Collection<int, PaymentTerminal> */
    private function licensedTerminals(Company $company): Collection
    {
        return PaymentTerminal::withoutGlobalScopes()->with(['branch' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('company_id', $company->id)->licensed()->orderBy('id')->get();
    }

    private function saveTerminals(): void
    {
        foreach ($this->licensedTerminals($this->company) as $terminal) {
            if (array_key_exists($terminal->id, $this->terminalExempt)) {
                $terminal->update(['billing_exempt' => (bool) $this->terminalExempt[$terminal->id]]);
            }
        }

        // Filial sem PDV não usa a maquininha: a cobrada sai da fatura.
        foreach (app(ModuleAccess::class)->activeBranches($this->company) as $branch) {
            if (($this->branchModules[$branch->id]['pdv'] ?? null) === 'off') {
                $branch->releaseBilledCardTerminals();
            }
        }
    }

    public function provisionVindiAccount(): void
    {
        if (! $this->isEditing || ! $this->company?->exists) {
            session()->flash('error', 'Salve a empresa antes de provisionar a conta Vindi.');

            return;
        }

        CreateVindiPartnerAccount::dispatch($this->company->fresh());

        session()->flash('status', 'Job de provisionamento Vindi Recorrência despachado para a fila.');
    }

    public function save(): void
    {
        $validated = $this->validate($this->rules());

        $companyData = collect($validated)
            ->except(['logo', 'manager_name', 'manager_email', 'manager_password', 'manager_password_confirmation'])
            ->toArray();
        unset($companyData['branchModules']);
        $companyData['subdomain'] = $this->subdomain ?: null;

        if ($this->logo) {
            if ($this->isEditing && $this->company->logo_path) {
                Storage::disk('s3')->delete($this->company->logo_path);
            }
            $companyData['logo_path'] = $this->logo->store('logos', 's3');
        }

        if ($this->isEditing) {
            $planChanged = $this->plan !== $this->originalPlan;
            $perBranch = $this->branchModules !== [];
            $pdvModuleChanged = ! $perBranch && $this->pdv_module_enabled !== (bool) $this->company->pdv_module_enabled;

            foreach ($this->branchModules as $branchId => $modules) {
                if (($modules['waiter'] ?? 'off') !== 'off' && ($modules['pdv'] ?? 'off') === 'off') {
                    $this->addError("branchModules.{$branchId}.waiter", 'O Garçom exige o PDV na mesma filial.');

                    return;
                }
            }

            if ($perBranch) {
                // O agregado da empresa é calculado a partir das filiais.
                $companyData = array_diff_key($companyData, array_flip(array_column(AddonModulePricing::MODULES, 'column')));
            } elseif ($this->stock_module_enabled && ! $this->company->stock_module_enabled_at) {
                $companyData['stock_module_enabled_at'] = now();
            }

            // Reativação manual: sem isto o companies:enforce-billing-status suspenderia de novo.
            if ($this->status === 'ACTIVE') {
                if ($this->company->trial_ends_at?->isPast()) {
                    $companyData['trial_ends_at'] = null;
                }

                if ($this->company->cancels_at?->isPast()) {
                    $companyData['cancels_at'] = null;
                }
            }

            if ($planChanged && ($error = $this->company->planChangeBranchError(Plan::from($this->plan)))) {
                $this->addError('plan', $error);

                return;
            }

            // Antes da troca de plano: a assinatura nova já nasce com os módulos da grade.
            if ($perBranch) {
                $this->saveBranchModules();
                $this->company->refresh();
            }

            $this->saveTerminals();

            if ($planChanged) {
                $this->handlePlanChange($companyData);
            } else {
                $companyData['active'] = $this->status === 'ACTIVE';
                $this->company->update($companyData);
            }

            if ($pdvModuleChanged) {
                $this->pdv_module_enabled
                    ? UserPermissionService::grantPdvPermissions($this->company->fresh())
                    : UserPermissionService::revokePdvPermissions($this->company->fresh());
            }

            session()->flash('status', 'Empresa atualizada.');
        } else {
            if ($this->stock_module_enabled) {
                $companyData['stock_module_enabled_at'] = now();
            }

            $company = Company::create($companyData);

            if ($this->create_manager) {
                $temporaryPassword = Str::password(12, symbols: false);

                $user = User::create([
                    'name' => $this->manager_name,
                    'email' => $this->manager_email,
                    'password' => Hash::make($temporaryPassword),
                ]);

                $user->companies()->attach($company->id, [
                    'role' => 'company_admin',
                    'branch_id' => null,
                ]);

                UserPermissionService::assignRolePermissions($user, $company, 'company_admin');

                Mail::to($user)->queue(new WelcomeUser($user, $company, $temporaryPassword));
            }

            session()->flash('status', 'Empresa criada.'.($this->create_manager ? ' Gerente cadastrado e vinculado.' : ''));
        }

        Cache::forget('companies:active');

        $this->redirect(route('superadmin.companies.index'));
    }

    private function handlePlanChange(array $baseData): void
    {
        $asaasService = app(AsaasServiceInterface::class);
        $company = $this->company;
        $inTrial = $company->trial_ends_at !== null && ! array_key_exists('trial_ends_at', $baseData);

        // Em teste (ou teste vencido) nada foi pago: só troca o plano, sem mexer na cobrança.
        if ($inTrial && ! $this->bypassPayment) {
            $baseData['active'] = $this->status === 'ACTIVE';
            $company->update($baseData);

            return;
        }

        // Cancel existing subscription if any
        if ($company->asaas_subscription_id) {
            try {
                $asaasService->cancelSubscription($company->asaas_subscription_id);
            } catch (\Throwable) {
                // Log already handled inside AsaasService; proceed anyway
            }

            Subscription::where('company_id', $company->id)
                ->where('asaas_subscription_id', $company->asaas_subscription_id)
                ->whereIn('status', ['active', 'pending'])
                ->update(['status' => 'cancelled']);
        }

        $baseData['asaas_subscription_id'] = null;
        $baseData['trial_ends_at'] = null;
        $baseData['cancels_at'] = null;

        if ($this->bypassPayment) {
            // SuperAdmin override: activate immediately, no Asaas subscription
            $baseData['active'] = true;
            $baseData['status'] = 'ACTIVE';
            $company->update($baseData);

            AuditLog::paymentBypassed(auth()->user(), $company, $this->plan);

            return;
        }

        // Normal flow: await payment via Asaas
        $baseData['active'] = false;
        $baseData['status'] = 'PENDING_PAYMENT';
        $company->update($baseData);

        if ($company->asaas_customer_id) {
            CreateAsaasSubscription::dispatch($company->fresh());
        }
    }

    public function render()
    {
        $moduleBranches = collect();
        $calculatedMonthly = null;
        $subscriptionAmount = null;

        if ($this->branchModules !== []) {
            $moduleBranches = app(ModuleAccess::class)->activeBranches($this->company);
            $overrides = array_map(
                fn (array $modules) => array_map(fn (string $state) => $state === 'paid', $modules),
                $this->branchModules,
            );
            $plan = Plan::tryFrom($this->plan) ?? $this->company->plan;
            $calculatedMonthly = ($plan?->monthlyPrice() ?? 0.0)
                + AddonModulePricing::extraFor($this->company, $overrides, $plan, terminals: $this->billedTerminalsPreview())['amount'];
            $subscriptionAmount = $this->company->asaas_subscription_id
                ? Subscription::where('company_id', $this->company->id)
                    ->where('asaas_subscription_id', $this->company->asaas_subscription_id)
                    ->value('amount')
                : null;
        }

        $terminals = $this->terminalExempt !== [] ? $this->licensedTerminals($this->company) : collect();

        return view('livewire.super-admin.companies.form', compact('moduleBranches', 'calculatedMonthly', 'subscriptionAmount', 'terminals'))
            ->layout('layouts.app', ['title' => $this->isEditing ? 'Super Admin — Editar empresa' : 'Super Admin — Nova empresa']);
    }
}
