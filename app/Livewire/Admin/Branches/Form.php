<?php

namespace App\Livewire\Admin\Branches;

use App\Exceptions\CardPaymentDeclinedException;
use App\Exceptions\SubscriptionBillingException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Scopes\CompanyScope;
use App\Services\Company\AddonModulePricing;
use App\Services\Company\BranchMenuCopier;
use App\Services\Company\SetupProgress;
use App\Services\Company\SubscriptionBillingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Form extends Component
{
    use \App\Livewire\Admin\Concerns\EmbeddedInSetup;

    public const STATES = [
        'AC' => 'Acre', 'AL' => 'Alagoas', 'AP' => 'Amapá', 'AM' => 'Amazonas', 'BA' => 'Bahia',
        'CE' => 'Ceará', 'DF' => 'Distrito Federal', 'ES' => 'Espírito Santo', 'GO' => 'Goiás',
        'MA' => 'Maranhão', 'MT' => 'Mato Grosso', 'MS' => 'Mato Grosso do Sul', 'MG' => 'Minas Gerais',
        'PA' => 'Pará', 'PB' => 'Paraíba', 'PR' => 'Paraná', 'PE' => 'Pernambuco', 'PI' => 'Piauí',
        'RJ' => 'Rio de Janeiro', 'RN' => 'Rio Grande do Norte', 'RS' => 'Rio Grande do Sul',
        'RO' => 'Rondônia', 'RR' => 'Roraima', 'SC' => 'Santa Catarina', 'SP' => 'São Paulo',
        'SE' => 'Sergipe', 'TO' => 'Tocantins',
    ];

    public ?Branch $branch = null;

    #[Locked]
    public bool $isEditing = false;

    public string $name = '';

    /** Iniciais dos pedidos desta filial (ex.: MGA). Vazio = usa o prefixo da empresa. */
    public string $order_prefix = '';

    public string $address = '';

    public string $number = '';

    public string $complement = '';

    public string $neighborhood = '';

    public string $city = '';

    public string $state = '';

    public string $cep = '';

    public string $phone = '';

    public bool $active = true;

    public int $default_prep_time_minutes = 20;

    public ?string $google_review_url = null;

    public bool $reviews_enabled = true;

    public int $sla_warning_pct = 75;

    public int $default_delivery_time_minutes = 25;

    public array $available_days = [0, 1, 2, 3, 4, 5, 6];

    public array $day_hours = [
        0 => ['opens_at' => '08:00', 'closes_at' => '20:00'],
        1 => ['opens_at' => '08:00', 'closes_at' => '20:00'],
        2 => ['opens_at' => '08:00', 'closes_at' => '20:00'],
        3 => ['opens_at' => '08:00', 'closes_at' => '20:00'],
        4 => ['opens_at' => '08:00', 'closes_at' => '20:00'],
        5 => ['opens_at' => '08:00', 'closes_at' => '20:00'],
        6 => ['opens_at' => '08:00', 'closes_at' => '20:00'],
    ];

    public array $scheduling_slots = [0 => [], 1 => [], 2 => [], 3 => [], 4 => [], 5 => [], 6 => []];

    public array $newSlotOpensAt = [0 => '', 1 => '', 2 => '', 3 => '', 4 => '', 5 => '', 6 => ''];

    public array $newSlotClosesAt = [0 => '', 1 => '', 2 => '', 3 => '', 4 => '', 5 => '', 6 => ''];

    #[Locked]
    public bool $needsCompanySelect = false;

    #[Locked]
    public bool $canSave = false;

    /** Criação barrada pelo limite do plano (o motivo do bloqueio não é permissão). */
    #[Locked]
    public bool $planLimitReached = false;

    /**
     * Filial acima das inclusas no plano: valores que o administrador confirma antes de salvar.
     *
     * @var array{charge_now: float, monthly_total: float, next_due_date: string}|null
     */
    #[Locked]
    public ?array $extraBranchQuote = null;

    /**
     * Desativação que baixa a mensalidade: valores que o administrador confirma antes de salvar.
     *
     * @var array{current_total: float, monthly_total: float}|null
     */
    #[Locked]
    public ?array $deactivationQuote = null;

    private bool $deactivationAccepted = false;

    /** Aceite do valor; privado para só valer na requisição de confirmExtraBranch(). */
    private bool $extraBranchAccepted = false;

    // Sem #[Locked]: o select de empresa do super admin grava aqui. Para os demais papéis o
    // valor é ignorado ao gravar (a filial fica sempre no tenant atual).
    public ?int $company_id = null;

    // Só na criação: filial cujo cardápio a nova passa a vender ('' = começar sem produtos).
    // Validada contra copySourceBranches(), que nunca sai da empresa da filial criada.
    public string $copyMenuFromBranchId = '';

    // Só na criação: copiar também as formas de pagamento já salvas da filial de origem.
    public bool $copyPaymentsFromSource = false;

    protected function rules(): array
    {
        $companyRule = $this->needsCompanySelect
            ? ['required', 'integer', 'exists:companies,id']
            : ['nullable'];

        $effectiveCompanyId = $this->needsCompanySelect
            ? $this->company_id
            : (app()->bound('current.company') ? app('current.company')->id : $this->branch?->company_id);

        return [
            'company_id' => $companyRule,
            'name' => ['required', 'string', 'max:100'],
            'order_prefix' => [
                'nullable', 'string', 'max:10', 'regex:/^[A-Z0-9]+$/',
                Rule::unique('branches', 'order_prefix')
                    ->where('company_id', $effectiveCompanyId)
                    ->ignore($this->branch?->id),
            ],
            'address' => ['required', 'string', 'max:255'],
            'number' => ['nullable', 'string', 'max:20'],
            'complement' => ['nullable', 'string', 'max:100'],
            'neighborhood' => ['nullable', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:100'],
            // CEP e UF vão no endereço da cobrança PIX/cartão de pedido de retirada (a Vindi recusa sem eles).
            'state' => ['required', 'string', 'size:2', 'in:'.implode(',', array_keys(self::STATES))],
            'cep' => ['required', 'regex:/^\\d{5}-?\\d{3}$/'],
            'phone' => ['nullable', 'regex:/^\(?\d{2}\)?[\s\-]?\d{4,5}[\-]?\d{4}$/'],
            'active' => ['boolean'],
            'default_prep_time_minutes' => ['required', 'integer', 'between:5,1440'],
            'google_review_url' => ['nullable', 'url:https', 'max:500', 'regex:~^https://(?:g\.page|maps\.app\.goo\.gl|(?:www\.|search\.|maps\.)?google\.com(?:\.br)?)/~i'], 'reviews_enabled' => ['boolean'],
            'sla_warning_pct' => ['required', 'integer', 'between:1,100'],
            'default_delivery_time_minutes' => ['required', 'integer', 'between:5,1440'],
            'available_days' => ['required', 'array', 'min:1'],
            'available_days.*' => ['integer', 'between:0,6'],
            'day_hours' => ['required', 'array'],
            'copyMenuFromBranchId' => ['nullable', Rule::in($this->copySourceBranches()->pluck('id')->all())],
        ] + $this->dayHoursRules();
    }

    protected function dayHoursRules(): array
    {
        $rules = [];

        foreach ($this->available_days as $day) {
            $rules["day_hours.{$day}.opens_at"] = ['required', 'date_format:H:i'];
            $rules["day_hours.{$day}.closes_at"] = ['required', 'date_format:H:i'];
        }

        return $rules;
    }

    protected function messages(): array
    {
        return [
            'company_id.required' => 'Selecione uma empresa.',
            'company_id.exists' => 'Empresa inválida.',
            'name.required' => 'Informe o nome da filial.',
            'order_prefix.regex' => 'Use só letras e números (ex: MGA).',
            'order_prefix.max' => 'O prefixo pode ter no máximo 10 caracteres.',
            'order_prefix.unique' => 'Outra filial desta empresa já usa esse prefixo.',
            'address.required' => 'Informe o endereço.',
            'city.required' => 'Informe a cidade.',
            'state.required' => 'Selecione a UF.',
            'cep.required' => 'Informe o CEP: sem ele o cliente não consegue pagar retirada com PIX ou cartão.',
            'state.size' => 'UF inválida. Use 2 letras (ex: SP).',
            'state.in' => 'UF inválida. Selecione um estado da lista.',
            'cep.regex' => 'CEP inválido. Use o formato 00000-000.',
            'phone.regex' => 'Telefone inválido.',
            'copyMenuFromBranchId.in' => 'Selecione uma filial da empresa para copiar o cardápio.',
            'available_days.required' => 'Selecione ao menos um dia de funcionamento.',
            'available_days.min' => 'Selecione ao menos um dia de funcionamento.',
            'day_hours.*.opens_at.required' => 'Informe o horário de abertura.',
            'day_hours.*.closes_at.required' => 'Informe o horário de fechamento.',
            'google_review_url.url' => 'Informe um link válido começando com https://.',
            'google_review_url.regex' => 'Use o link oficial do Google (g.page, maps.app.goo.gl ou google.com).',
        ];
    }

    public function mount(?Branch $branch = null): void
    {
        $this->resolvePermissions($branch);

        if ($branch?->exists) {
            $this->fillFromBranch($branch);

            return;
        }

        // No guia "Nova filial", pré-seleciona atalhos (cardápio, horários e pagamentos) da loja
        // existente para o administrador cadastrar uma nova filial em poucos cliques.
        if ($this->setupStep === 'nova-filial') {
            $this->prefillFromReferenceSource();
        }
    }

    /** Aplica os horários e prazos padrão da filial escolhida para cópia (editável antes de salvar). */
    public function applyHoursFromSource(): void
    {
        if ($this->isEditing || $this->copyMenuFromBranchId === '') {
            return;
        }

        $source = $this->copySourceBranches()->firstWhere('id', (int) $this->copyMenuFromBranchId);
        if (! $source) {
            return;
        }

        $this->available_days = $source->available_days ?? [0, 1, 2, 3, 4, 5, 6];
        $this->loadBusinessHours($source);
        $this->default_prep_time_minutes = $source->default_prep_time_minutes ?? $this->default_prep_time_minutes;
        $this->default_delivery_time_minutes = $source->default_delivery_time_minutes ?? $this->default_delivery_time_minutes;
        session()->flash('status', "Horários e prazos copiados de {$source->name}. Confira antes de salvar.");
    }

    public function updatedCopyMenuFromBranchId(): void
    {
        if ($this->copyMenuFromBranchId === '') {
            $this->copyPaymentsFromSource = false;

            return;
        }

        $source = $this->copySourceBranches()->firstWhere('id', (int) $this->copyMenuFromBranchId);
        if (! $source || $source->payment_methods === null) {
            $this->copyPaymentsFromSource = false;
        }
    }

    public function save(): void
    {
        abort_unless($this->canSave && $this->userCanSave(), 403);

        $validated = $this->validate($this->rules(), $this->messages());
        $validated['available_days'] = array_map('intval', $validated['available_days']);
        $validated['order_prefix'] = $validated['order_prefix'] !== '' ? $validated['order_prefix'] : null;
        $validated['google_review_url'] = filled($validated['google_review_url'] ?? null) ? trim((string) $validated['google_review_url']) : null;

        $businessHours = $this->buildBusinessHours($validated['available_days']);
        $validated['business_hours'] = $businessHours;
        $validated['scheduling_slots'] = $this->buildSchedulingSlots($validated['available_days']);

        $opens = array_column(array_values($businessHours), 'opens_at');
        $closes = array_column(array_values($businessHours), 'closes_at');
        $validated['opens_at'] = min($opens);
        $validated['closes_at'] = max($closes);
        $copyFromBranchId = $this->isEditing ? 0 : (int) ($validated['copyMenuFromBranchId'] ?? 0);
        unset($validated['day_hours'], $validated['copyMenuFromBranchId']);

        $billingCompany = $this->billingCompany();
        $addsActiveBranch = $billingCompany && $validated['active'] && (! $this->isEditing || ! $this->storedActive());
        $removesActiveBranch = $billingCompany && ! $validated['active'] && $this->isEditing && $this->storedActive();

        if ($addsActiveBranch && ! $this->mayAddActiveBranch($billingCompany)) {
            return;
        }

        if ($removesActiveBranch && ! $this->deactivationAccepted) {
            $this->deactivationQuote = app(SubscriptionBillingService::class)->quoteBranchRemoval($billingCompany, $this->branch);

            if ($this->deactivationQuote !== null) {
                return;
            }
        }

        // Filial e cardápio copiado entram juntos: se a cópia falhar, a filial não fica criada pela metade.
        $copiedFrom = null;
        $copiedProducts = 0;
        $copiedPayments = false;
        $branch = null;
        $persist = function () use ($validated, $copyFromBranchId, &$branch, &$copiedFrom, &$copiedProducts, &$copiedPayments) {
            $branch = $this->persistBranch($validated);

            $copiedFrom = $copyFromBranchId ? $this->copySourceBranches()->firstWhere('id', $copyFromBranchId) : null;
            if ($copiedFrom) {
                $copiedProducts = app(BranchMenuCopier::class)->copy($copiedFrom, $branch);

                if ($this->copyPaymentsFromSource && $copiedFrom->payment_methods !== null) {
                    $branch->forceFill(['payment_methods' => $copiedFrom->payment_methods])->save();
                    $copiedPayments = true;
                }
            }
        };

        if (! $this->persistWithBilling($billingCompany, $addsActiveBranch, $removesActiveBranch, $persist)) {
            return;
        }

        $this->extraBranchQuote = null;
        $this->deactivationQuote = null;
        $companyId = $branch->company_id;

        session()->forget('chat_state');

        Cache::forget("branches:company:{$companyId}");
        Cache::forget("open_branches:company:{$companyId}");

        if ($companyForNotice = Company::withoutGlobalScopes()->find($companyId)) {
            app(SetupProgress::class)->forgetNotice($companyForNotice);
        }

        if ($this->setupStep === 'nova-filial') {
            $progress = app(SetupProgress::class);
            $steps = $companyForNotice ? $progress->steps($companyForNotice, $branch->fresh()) : [];
            $nextStep = collect($steps)->where('required', true)->first(fn (array $s) => ! $s['done'])['key'] ?? 'pronto';

            $copiedParts = [];
            if ($copiedFrom && $copiedProducts > 0) {
                $copiedParts[] = "{$copiedProducts} produto(s)";
            }
            if ($copiedPayments) {
                $copiedParts[] = 'formas de pagamento';
            }

            $copiedLabel = $copiedParts !== []
                ? ' com '.implode(' e ', $copiedParts)." de {$copiedFrom->name}"
                : '';

            $tail = $nextStep === 'pronto'
                ? 'Ela já está pronta para vender.'
                : 'Agora conclua os ajustes abaixo para esta filial.';

            $branchLabel = str_starts_with(mb_strtolower($branch->name), 'filial ')
                ? $branch->name
                : "Filial {$branch->name}";

            session()->flash('status', "{$branchLabel} criada{$copiedLabel}! {$tail}");
            $this->redirect(route('admin.setup', ['passo' => $nextStep, 'filial' => $branch->id]));

            return;
        }

        if ($this->setupStep !== null) {
            session()->flash('status', 'Filial salva.');
            $this->returnToSetup($branch->id);

            return;
        }

        if ($this->isEditing) {
            // Fica na tela: as abas da filial levam direto à próxima configuração.
            session()->flash('status', 'Filial atualizada.');

            return;
        }

        $created = $copiedFrom
            ? "Filial criada com {$copiedProducts} produto(s) do cardápio de {$copiedFrom->name}!"
            : 'Filial criada!';
        session()->flash('status', "{$created} Próximo passo: configure a entrega e as pausas nas abas abaixo.");

        $this->redirect(route('admin.branches.edit', $branch));
    }

    public function confirmExtraBranch(): void
    {
        abort_unless($this->extraBranchQuote !== null, 403);

        $this->extraBranchAccepted = true;
        $this->save();
    }

    public function cancelExtraBranch(): void
    {
        $this->extraBranchQuote = null;
    }

    public function confirmDeactivation(): void
    {
        abort_unless($this->deactivationQuote !== null, 403);

        $this->deactivationAccepted = true;
        $this->save();
    }

    public function cancelDeactivation(): void
    {
        $this->deactivationQuote = null;
        $this->active = true;
    }

    /** Empresa cuja assinatura a filial afeta. Super admin gerencia filiais sem gerar cobrança. */
    private function billingCompany(): ?Company
    {
        if (auth()->user()->isSuperAdmin()) {
            return null;
        }

        return app()->bound('current.company') ? app('current.company') : auth()->user()->companies()->first();
    }

    private function storedActive(): bool
    {
        return (bool) Branch::withoutGlobalScope(CompanyScope::class)->whereKey($this->branch->id)->value('active');
    }

    /** Limite do plano na reativação e, havendo cobrança de filial extra, o aceite do valor. */
    private function mayAddActiveBranch(Company $company): bool
    {
        $billing = app(SubscriptionBillingService::class);
        $max = $company->maxBranches();

        // Reativar não pode passar do limite (ex.: filiais inativas além do limite de um plano antigo).
        if ($this->isEditing && $max !== null && AddonModulePricing::activeBranchCount($company) >= $max) {
            $this->addError('active', "O plano atual permite até {$max} filial(is) ativa(s).");

            return false;
        }

        if (! $billing->billsExtraBranch($company) || $this->extraBranchAccepted) {
            return true;
        }

        if (! auth()->user()->isCompanyAdmin($company)) {
            $this->addError('active', 'Essa filial é cobrada à parte: só o administrador da empresa pode adicioná-la.');

            return false;
        }

        try {
            $quote = $billing->quoteExtraBranch($company);
            $this->extraBranchQuote = [
                'charge_now' => $quote['charge_now'],
                'monthly_total' => $quote['monthly_total'],
                'next_due_date' => $quote['next_due_date']->format('d/m/Y'),
                'new_plan' => $quote['new_plan'],
            ];
        } catch (SubscriptionBillingException $e) {
            $this->addError('active', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            $this->addError('active', 'Não foi possível consultar sua assinatura agora. Tente novamente em alguns minutos.');
        }

        return false;
    }

    /** @param  callable(): void  $persist */
    private function persistWithBilling(?Company $company, bool $adds, bool $removes, callable $persist): bool
    {
        // Plano sem filial extra não passa pela cobrança ao somar filial: erro de gravação segue
        // como erro normal. Ao desativar, os módulos da filial saem da fatura em qualquer plano.
        $adds = $adds && ($company->plan?->extraBranchPrice() !== null || $company->switchesPlanOnNewBranch());

        try {
            $billing = app(SubscriptionBillingService::class);

            match (true) {
                $adds => $billing->addBranch($company, $persist),
                $removes => $billing->removeBranch($company, $persist, $this->branch),
                default => DB::transaction($persist),
            };

            return true;
        } catch (CardPaymentDeclinedException) {
            $this->addError('active', 'O cartão salvo foi recusado. Atualize o cartão em Assinatura e tente de novo.');
        } catch (SubscriptionBillingException $e) {
            $this->addError('active', $e->getMessage());
        } catch (\Throwable $e) {
            if (! $adds && ! $removes) {
                throw $e;
            }

            report($e);
            $this->addError('active', 'Não foi possível atualizar sua assinatura agora. Tente novamente em alguns minutos.');
        }

        $this->extraBranchQuote = null;

        return false;
    }

    /** Prefixo é gravado em maiúsculas, como o da empresa. */
    public function updatedOrderPrefix(): void
    {
        $this->order_prefix = strtoupper(trim($this->order_prefix));
    }

    /** Lista de origem do cardápio é por empresa: trocar a empresa (super admin) desfaz a escolha. */
    public function updatedCompanyId(): void
    {
        $this->copyMenuFromBranchId = '';
    }

    public function render()
    {
        $companies = $this->needsCompanySelect
            ? Company::withoutGlobalScope(CompanyScope::class)
                ->where('active', true)
                ->orderBy('name')
                ->get()
            : collect();

        $company = ! $this->needsCompanySelect && app()->bound('current.company') ? app('current.company') : null;
        $schedulingEnabled = (bool) $company?->schedulingEnabled();
        $canCompanySettings = $company && auth()->user()->hasPermission('company.settings', $company);
        $copySources = $this->copySourceBranches();
        $copySourceProductCounts = $this->productCountsByBranch($copySources);
        $selectedCopySource = $this->copyMenuFromBranchId !== ''
            ? $copySources->firstWhere('id', (int) $this->copyMenuFromBranchId)
            : null;

        // Prefixo da empresa, mostrado como fallback no campo da filial (não confiar em $this->company_id fora do super admin).
        $effectiveCompanyId = $this->needsCompanySelect
            ? $this->company_id
            : ($company?->id ?? $this->branch?->company_id);
        $companyOrderPrefix = $effectiveCompanyId
            ? Company::withoutGlobalScope(CompanyScope::class)->whereKey($effectiveCompanyId)->value('order_prefix')
            : null;

        return view('livewire.admin.branches.form', compact('companies', 'schedulingEnabled', 'canCompanySettings', 'copySources', 'copySourceProductCounts', 'selectedCopySource', 'companyOrderPrefix'))
            ->layout('layouts.app', ['title' => $this->isEditing ? 'Editar filial' : 'Nova filial']);
    }

    /**
     * Filiais que podem emprestar o cardápio para a nova: as da empresa onde ela será criada (o
     * super admin escolhe no formulário; os demais ficam no tenant atual, nunca no company_id
     * vindo do cliente) e, para papel preso a uma filial, só a própria.
     *
     * @return Collection<int, Branch>
     */
    private function copySourceBranches(): Collection
    {
        if ($this->isEditing) {
            return collect();
        }

        $user = auth()->user();
        $lockedBranchId = null;

        if ($user->isSuperAdmin()) {
            $companyId = $this->company_id;
        } else {
            $company = app()->bound('current.company') ? app('current.company') : $user->companies()->first();
            $companyId = $company?->id;
            $lockedBranchId = $company ? $user->lockedBranchId($company) : null;
        }

        if (! $companyId) {
            return collect();
        }

        // withoutGlobalScope: o super admin opera fora do tenant; o filtro por empresa é explícito.
        return Branch::withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $companyId)
            ->when($lockedBranchId, fn ($q) => $q->whereKey($lockedBranchId))
            ->orderBy('name')
            ->get([
                'id',
                'company_id',
                'name',
                'active',
                'opens_at',
                'closes_at',
                'available_days',
                'business_hours',
                'payment_methods',
                'default_prep_time_minutes',
                'default_delivery_time_minutes',
            ]);
    }

    private function prefillFromReferenceSource(): void
    {
        $sources = $this->copySourceBranches();
        if ($sources->isEmpty()) {
            return;
        }

        $productCounts = $this->productCountsByBranch($sources);
        $hasReusableData = fn (Branch $b): bool => ($productCounts[$b->id] ?? 0) > 0
            || $b->payment_methods !== null
            || ! empty($b->business_hours);

        $preferred = $this->setupBranchId ? $sources->firstWhere('id', $this->setupBranchId) : null;
        $source = ($preferred && $hasReusableData($preferred))
            ? $preferred
            : $sources
                ->sortByDesc(fn (Branch $b) => (($productCounts[$b->id] ?? 0) * 10)
                    + ($b->payment_methods !== null ? 3 : 0)
                    + (! empty($b->business_hours) ? 2 : 0))
                ->first();

        if (! $source || ! $hasReusableData($source)) {
            return;
        }

        if (($productCounts[$source->id] ?? 0) > 0 || $source->payment_methods !== null) {
            $this->copyMenuFromBranchId = (string) $source->id;
        }

        if ($source->payment_methods !== null) {
            $this->copyPaymentsFromSource = true;
        }

        if (! empty($source->business_hours)) {
            $this->available_days = $source->available_days ?? [0, 1, 2, 3, 4, 5, 6];
            $this->loadBusinessHours($source);
            $this->default_prep_time_minutes = $source->default_prep_time_minutes ?? $this->default_prep_time_minutes;
            $this->default_delivery_time_minutes = $source->default_delivery_time_minutes ?? $this->default_delivery_time_minutes;
        }
    }

    /**
     * Quantos produtos cada filial vende hoje (o mesmo recorte que BranchMenuCopier copia).
     *
     * @param  Collection<int, Branch>  $branches
     * @return array<int, int>
     */
    private function productCountsByBranch(Collection $branches): array
    {
        if ($branches->isEmpty()) {
            return [];
        }

        return DB::table('branch_product')
            ->join('products', 'products.id', '=', 'branch_product.product_id')
            ->whereIn('branch_product.branch_id', $branches->pluck('id'))
            ->where('products.company_id', $branches->first()->company_id)
            ->whereNull('products.deleted_at')
            ->groupBy('branch_product.branch_id')
            ->selectRaw('branch_product.branch_id, count(*) as total')
            ->pluck('total', 'branch_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    private function resolvePermissions(?Branch $branch): void
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            $this->canSave = true;
            $this->needsCompanySelect = true;
            $this->company_id = Company::withoutGlobalScope(CompanyScope::class)
                ->where('active', true)
                ->orderBy('name')
                ->value('id');

            return;
        }

        $company = app()->bound('current.company') ? app('current.company') : $user->companies()->first();
        $this->company_id = $company?->id;

        if (! $company) {
            return;
        }

        $isEditing = $branch?->exists ?? false;

        if ($isEditing && $user->isBranchScoped($company) && $user->branchIdForCompany($company) !== $branch->id) {
            abort(403);
        }

        $permission = $isEditing ? 'branches.update' : 'branches.create';
        $this->canSave = $user->hasPermission($permission, $company);

        // Criar exige branches.create (ou o limite do plano barra); editar abre em modo leitura com branches.view.
        abort_unless($this->canSave || ($isEditing && $user->hasPermission('branches.view', $company)), 403);

        // O botão "Nova filial" só some da listagem quando o limite do plano é atingido;
        // sem essa checagem aqui, a rota de criação continuava aceitando o POST direto.
        if (! $isEditing && $this->canSave && ! $company->canAddBranch()) {
            $this->canSave = false;
            $this->planLimitReached = true;
        }
    }

    /**
     * Refaz no servidor a checagem do mount: permissão do papel e, na criação, o limite de
     * filiais do plano (conta também filiais criadas depois de a tela abrir).
     */
    private function userCanSave(): bool
    {
        $user = auth()->user();

        if ($user->isSuperAdmin()) {
            return true;
        }

        $company = app()->bound('current.company') ? app('current.company') : $user->companies()->first();

        if (! $company) {
            return false;
        }

        if ($this->isEditing) {
            return $user->hasPermission('branches.update', $company)
                && (int) $this->branch?->company_id === (int) $company->id
                && $user->canAccessBranch($company, $this->branch->id);
        }

        return $user->hasPermission('branches.create', $company)
            && $company->canAddBranch();
    }

    private function fillFromBranch(Branch $branch): void
    {
        $this->branch = $branch;
        $this->isEditing = true;
        $this->company_id = $branch->company_id;

        $branch->loadMissing('addressRecord');

        $this->name = (string) ($branch->name ?? '');
        $this->order_prefix = (string) ($branch->order_prefix ?? '');
        $this->address = (string) ($branch->address ?? '');
        $this->number = (string) ($branch->number ?? '');
        $this->complement = (string) ($branch->complement ?? '');
        $this->neighborhood = (string) ($branch->neighborhood ?? '');
        $this->city = (string) ($branch->city ?? '');
        $this->state = strtoupper((string) ($branch->state ?? ''));
        $this->cep = (string) ($branch->cep ?? '');
        $this->phone = (string) ($branch->phone ?? '');
        $this->active = (bool) ($branch->active ?? true);
        $this->default_prep_time_minutes = $branch->default_prep_time_minutes ?? 20;
        $this->google_review_url = $branch->google_review_url;
        $this->reviews_enabled = (bool) $branch->reviews_enabled;
        $this->sla_warning_pct = $branch->sla_warning_pct ?? 75;
        $this->default_delivery_time_minutes = $branch->default_delivery_time_minutes ?? 25;
        $this->available_days = $branch->available_days ?? [0, 1, 2, 3, 4, 5, 6];

        $this->loadBusinessHours($branch);
        $this->loadSchedulingSlots($branch);
    }

    public function addSchedulingSlot(int $day): void
    {
        $this->validate([
            "newSlotOpensAt.{$day}" => ['required', 'date_format:H:i'],
            "newSlotClosesAt.{$day}" => ['required', 'date_format:H:i', 'after:newSlotOpensAt.'.$day],
        ], [
            "newSlotOpensAt.{$day}.required" => 'Informe o horário de início.',
            "newSlotClosesAt.{$day}.required" => 'Informe o horário de fim.',
            "newSlotClosesAt.{$day}.after" => 'O horário de fim deve ser após o início.',
        ]);

        $this->scheduling_slots[$day][] = [
            'opens_at' => $this->newSlotOpensAt[$day],
            'closes_at' => $this->newSlotClosesAt[$day],
        ];

        $this->newSlotOpensAt[$day] = '';
        $this->newSlotClosesAt[$day] = '';
    }

    public function removeSchedulingSlot(int $day, int $index): void
    {
        unset($this->scheduling_slots[$day][$index]);
        $this->scheduling_slots[$day] = array_values($this->scheduling_slots[$day]);
    }

    private function loadSchedulingSlots(Branch $branch): void
    {
        $stored = $branch->scheduling_slots ?? [];

        foreach (range(0, 6) as $day) {
            $this->scheduling_slots[$day] = $stored[$day] ?? $stored[(string) $day] ?? [];
        }
    }

    private function buildSchedulingSlots(array $availableDays): array
    {
        $slots = [];

        foreach ($availableDays as $day) {
            $slots[$day] = $this->scheduling_slots[$day] ?? [];
        }

        return $slots;
    }

    private function loadBusinessHours(Branch $branch): void
    {
        $globalOpens = (string) ($branch->opens_at ?? '08:00');
        $globalCloses = (string) ($branch->closes_at ?? '20:00');
        $stored = $branch->business_hours ?? [];

        foreach (range(0, 6) as $day) {
            $perDay = $stored[$day] ?? $stored[(string) $day] ?? null;
            $this->day_hours[$day] = [
                'opens_at' => $perDay['opens_at'] ?? $globalOpens,
                'closes_at' => $perDay['closes_at'] ?? $globalCloses,
            ];
        }
    }

    private function buildBusinessHours(array $availableDays): array
    {
        $hours = [];

        foreach ($availableDays as $day) {
            $hours[$day] = [
                'opens_at' => $this->day_hours[$day]['opens_at'],
                'closes_at' => $this->day_hours[$day]['closes_at'],
            ];
        }

        return $hours;
    }

    private function persistBranch(array $validated): Branch
    {
        return $this->isEditing
            ? $this->updateBranch($validated)
            : $this->createBranch($validated);
    }

    private function updateBranch(array $validated): Branch
    {
        $data = collect($validated)->except('company_id')->toArray();

        if (auth()->user()->isSuperAdmin() && $this->company_id) {
            $data['company_id'] = $this->company_id;
        }

        $branch = Branch::withoutGlobalScope(CompanyScope::class)->findOrFail($this->branch->id);
        $branch->fill($data)->save();

        return $branch;
    }

    private function createBranch(array $validated): Branch
    {
        $data = collect($validated)->except('company_id')->toArray();

        if (auth()->user()->isSuperAdmin()) {
            $data['company_id'] = $this->company_id;

            return Branch::withoutGlobalScope(CompanyScope::class)->create($data);
        }

        // Filial nova só oferece entrega depois de ter o frete configurado.
        return Branch::create([...$data, 'requires_delivery_config' => true]);
    }
}
