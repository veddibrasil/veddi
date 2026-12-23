<?php

namespace App\Services\Company;

use App\Models\AcquirerFeeRule;
use App\Models\Branch;
use App\Models\BranchPrinter;
use App\Models\BranchServiceCharge;
use App\Models\Company;
use App\Models\CompanyFiscalConfig;
use App\Models\DeliveryDriver;
use App\Models\FinanceAccount;
use App\Models\Food99Integration;
use App\Models\IfoodIntegration;
use App\Models\KeetaIntegration;
use App\Models\Kiosk;
use App\Models\KioskDeviceToken;
use App\Models\Order;
use App\Models\PaymentTerminal;
use App\Models\PdvCashSession;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\RestaurantTable;
use App\Models\Role;
use App\Models\Scopes\CompanyScope;
use App\Support\CompanyFeature;
use App\Support\Marketplaces;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Única fonte do estado do guia de configuração inicial (docs/plano-cadastro-inicial.md).
 * Tudo é deduzido dos dados reais; companies.setup_state guarda só passos adiados, aulas
 * marcadas como concluídas e a conclusão dos passos obrigatórios.
 *
 * Roda também fora de request (relatório), por isso as consultas tiram o escopo de empresa e
 * filtram company_id explicitamente.
 */
class SetupProgress
{
    private const ACCEPTED_STATUSES = ['preparing', 'ready', 'out_for_delivery', 'delivered'];

    /** Passos gerados dinamicamente conforme os módulos pagos adquiridos pela empresa. */
    public const ACQUIRED_MODULE_STEPS = ['fiscal', 'pdv', 'maquininha', 'garcom', 'totem', 'estoque', 'entregas', 'financeiro'];

    /** Mapa de chave do módulo (`AddonModulePricing::MODULES`) para passos nos Primeiros Passos. */
    public const MODULE_TO_STEP_KEYS = [
        'pdv' => ['pdv', 'maquininha'],
        'fiscal' => ['fiscal'],
        'waiter' => ['garcom'],
        'kiosk' => ['totem'],
        'stock' => ['estoque'],
        'delivery' => ['entregas'],
        'finance' => ['financeiro'],
    ];

    /** @return Collection<int, Branch> */
    public function branches(Company $company): Collection
    {
        return $this->scoped(Branch::class, $company)->where('active', true)->orderBy('id')->get();
    }

    /** Filial ativa mais adiantada: a empresa está pronta quando ao menos uma está completa. */
    public function referenceBranch(Company $company): ?Branch
    {
        return $this->branches($company)
            ->sortBy(fn (Branch $branch) => count($branch->missingStoreData())
                + count($this->deliveryMissing($branch))
                + ($branch->payment_methods === null ? 1 : 0)
                + ($this->hasSellableProduct($company, $branch) ? 0 : 1))
            ->first();
    }

    /**
     * Passos na ordem em que dependem uns dos outros.
     *
     * @return array<string, array{key: string, title: string, required: bool, done: bool, skipped: bool, missing: array<int, string>}>
     */
    public function steps(Company $company, ?Branch $branch = null): array
    {
        $branch ??= $this->referenceBranch($company);
        $noBranch = ['Cadastrar uma filial'];

        $steps = [
            'empresa' => ['Dados da empresa', true, $this->companyMissing($company)],
            'filial' => ['Filial, endereço e horários', true, $branch ? $branch->missingStoreData() : $noBranch],
            'entrega' => ['Entrega', true, $branch ? $this->deliveryMissing($branch) : $noBranch],
            'pagamentos' => ['Formas de pagamento', true, match (true) {
                ! $branch => $noBranch,
                $branch->payment_methods === null => ['Revisar e salvar as formas de pagamento'],
                default => [],
            }],
            'categorias' => ['Categorias', true, $this->scoped(ProductCategory::class, $company)->where('active', true)->exists()
                ? [] : ['Criar ao menos uma categoria ativa']],
            'produtos' => ['Produtos', true, $branch && $this->hasSellableProduct($company, $branch)
                ? [] : ['Ter um produto ativo, disponível no Delivery, em categoria ativa e marcado nesta filial']],
            'operacao' => ['Operação', false, $this->hasOperationSettings($company, $branch)
                ? [] : [$company->pdv_module_enabled ? 'Prazo de aceite, mesas, taxa de serviço ou couvert' : 'Prazo para aceitar pedidos']],
            'impressora' => ['Impressora', false, $branch && $this->scoped(BranchPrinter::class, $company)->where('branch_id', $branch->id)->where('active', true)->exists()
                ? [] : ['Cadastrar uma impressora']],
            'equipe' => ['Equipe', false, $company->users()->count() > 1 ? [] : ['Cadastrar os logins da equipe']],
        ];

        // Vitrine antes dos passos de cada módulo: quem contratar vê o passo aparecer logo depois.
        $steps['modulos'] = ['Módulos extras', false, array_filter(AddonModulePricing::enabledModules($company))
            ? [] : ['Conhecer os módulos ou seguir sem eles']];

        if ($company->canUseFiscalNotes()) {
            $steps['fiscal'] = ['Nota fiscal', false, $this->fiscalMissing($company, $branch)];
        }

        $steps += $this->moduleSteps($company, $branch);

        $steps['teste'] = ['Pedido de teste e abertura', false, $this->hasAcceptedChatOrder($company)
            ? [] : ['Fazer um pedido pelo link da loja e aceitar no painel']];

        $skipped = (array) ($company->setup_state['skipped'] ?? []);

        return collect($steps)->map(fn (array $step, string $key) => [
            'key' => $key,
            'title' => $step[0],
            'required' => $step[1],
            'done' => $step[2] === [],
            'skipped' => $step[2] !== [] && ! $step[1] && in_array($key, $skipped, true),
            'missing' => $step[2],
        ])->all();
    }

    /** @param  array<string, array{required: bool, done: bool}>  $steps */
    public function isReady(array $steps): bool
    {
        return collect($steps)->every(fn (array $step) => ! $step['required'] || $step['done']);
    }

    /** Primeiro passo ainda aberto (nem feito nem adiado), obrigatórios primeiro por já virem na frente. */
    public function firstPending(array $steps): ?string
    {
        return collect($steps)->first(fn (array $step) => ! $step['done'] && ! $step['skipped'])['key'] ?? null;
    }

    public function skip(Company $company, string $key): void
    {
        $state = (array) $company->setup_state;
        $state['skipped'] = array_values(array_unique([...(array) ($state['skipped'] ?? []), $key]));
        $company->forceFill(['setup_state' => $state])->save();
        $this->forgetNotice($company);
    }

    /**
     * Resumo de prontidão por filial ativa (usado na barra de filiais do guia e no checklist).
     *
     * @return list<array{
     *     id: int,
     *     name: string,
     *     ready: bool,
     *     requiredDone: int,
     *     requiredTotal: int,
     *     pendingCount: int,
     *     firstPendingStep: ?string,
     *     missing: list<string>,
     * }>
     */
    public function branchSummaries(Company $company): array
    {
        $summaries = [];

        foreach ($this->branches($company) as $branch) {
            $required = collect($this->steps($company, $branch))->where('required', true);
            $pending = $required->where('done', false);
            $requiredTotal = $required->count();
            $pendingCount = $pending->count();

            $summaries[] = [
                'id' => $branch->id,
                'name' => $branch->name,
                'ready' => $pendingCount === 0,
                'requiredDone' => $requiredTotal - $pendingCount,
                'requiredTotal' => $requiredTotal,
                'pendingCount' => $pendingCount,
                'firstPendingStep' => $pending->first()['key'] ?? null,
                'missing' => $pending->flatMap(fn (array $step) => $step['missing'])->values()->all(),
            ];
        }

        return $summaries;
    }

    /**
     * Filiais ativas que ainda têm passos obrigatórios pendentes.
     *
     * @return list<array{
     *     id: int,
     *     name: string,
     *     ready: bool,
     *     requiredDone: int,
     *     requiredTotal: int,
     *     pendingCount: int,
     *     firstPendingStep: ?string,
     *     missing: list<string>,
     * }>
     */
    public function incompleteBranches(Company $company): array
    {
        return array_values(array_filter(
            $this->branchSummaries($company),
            fn (array $summary) => ! $summary['ready'],
        ));
    }

    public function hasIncompleteBranches(Company $company): bool
    {
        return Cache::remember(
            $this->incompleteBranchesKey($company),
            60,
            fn () => $this->incompleteBranches($company) !== [],
        );
    }

    /**
     * Passos de módulos adquiridos ainda pendentes (nem concluídos nem adiados).
     * Usado para manter/reabrir os Primeiros Passos quando o lojista contrata módulos novos.
     *
     * @return array<string, array{key: string, title: string, required: bool, done: bool, skipped: bool, missing: array<int, string>}>
     */
    public function pendingModuleSteps(Company $company, ?Branch $branch = null): array
    {
        return collect($this->steps($company, $branch))
            ->only(self::ACQUIRED_MODULE_STEPS)
            ->filter(fn (array $step) => ! $step['done'] && ! $step['skipped'])
            ->all();
    }

    public function hasPendingModuleSteps(Company $company): bool
    {
        return Cache::remember(
            $this->pendingModulesKey($company),
            60,
            fn () => $this->pendingModuleSteps($company) !== [],
        );
    }

    /**
     * Reabre passos de módulos recém-adquiridos (remove de `skipped`, inicializa `setup_state`
     * quando necessário e limpa o cache de avisos).
     *
     * @param  list<string>  $modules  chaves de `AddonModulePricing::MODULES`
     */
    public function unskipForModules(Company $company, array $modules): void
    {
        $stepKeys = [];

        foreach ($modules as $module) {
            foreach (self::MODULE_TO_STEP_KEYS[$module] ?? [] as $stepKey) {
                $stepKeys[] = $stepKey;
            }
        }

        if ($stepKeys === []) {
            return;
        }

        $state = is_array($company->setup_state) ? $company->setup_state : [];
        $skipped = (array) ($state['skipped'] ?? []);
        $remaining = array_values(array_diff($skipped, $stepKeys));

        if ($remaining !== $skipped || ! is_array($company->setup_state)) {
            $state['skipped'] = $remaining;
            $company->forceFill(['setup_state' => $state])->save();
        }

        $this->forgetNotice($company);
    }

    /** @return list<string> chaves de passos cujas aulas foram marcadas como concluídas */
    public function completedLessons(Company $company): array
    {
        return array_values(array_unique(array_filter(
            (array) ($company->setup_state['learned'] ?? []),
            'is_string',
        )));
    }

    /** Alterna o estado "aprendido" da aula de um passo; retorna true quando marcada como concluída. */
    public function toggleLesson(Company $company, string $key): bool
    {
        $state = is_array($company->setup_state) ? $company->setup_state : [];
        $learned = $this->completedLessons($company);

        if (in_array($key, $learned, true)) {
            $learned = array_values(array_diff($learned, [$key]));
            $completed = false;
        } else {
            $learned[] = $key;
            $completed = true;
        }

        $state['learned'] = $learned;
        $company->forceFill(['setup_state' => $state])->save();

        return $completed;
    }

    /** Grava a primeira vez em que os obrigatórios ficaram completos. */
    public function markCompletion(Company $company, array $steps): void
    {
        if (! $this->isReady($steps) || isset($company->setup_state['completed_at'])) {
            return;
        }

        $company->forceFill(['setup_state' => [...(array) $company->setup_state, 'completed_at' => now()->toDateTimeString()]])->save();
        $this->forgetNotice($company);
    }

    /**
     * Aviso fixo do painel: só para empresas que entraram pelo guia (setup_state preenchido) e
     * ainda não ficaram prontas. Empresas antigas veem apenas o cartão do Dashboard.
     */
    public function shouldWarn(Company $company): bool
    {
        if ($company->setup_state === null || isset($company->setup_state['completed_at'])) {
            return false;
        }

        return Cache::remember($this->noticeKey($company), 60, fn () => ! $this->isReady($this->steps($company)));
    }

    public function forgetNotice(Company $company): void
    {
        Cache::forget($this->noticeKey($company));
        Cache::forget($this->pendingModulesKey($company));
        Cache::forget($this->incompleteBranchesKey($company));
    }

    private function noticeKey(Company $company): string
    {
        return "setup:notice:{$company->id}";
    }

    private function pendingModulesKey(Company $company): string
    {
        return "setup:pending-modules:{$company->id}";
    }

    private function incompleteBranchesKey(Company $company): string
    {
        return "setup:incomplete-branches:{$company->id}";
    }

    /** @return array<int, string> */
    private function companyMissing(Company $company): array
    {
        return array_values(array_filter([
            blank($company->name) ? 'Nome da empresa' : null,
            blank($company->order_prefix) ? 'Prefixo dos pedidos' : null,
        ]));
    }

    /** @return array<int, string> */
    private function deliveryMissing(Branch $branch): array
    {
        if (! $branch->offers_delivery) {
            return [];
        }

        $settings = $branch->deliverySetting()->withoutGlobalScope(CompanyScope::class)->first();

        return match (true) {
            ! $settings => ['Configurar o frete ou marcar que a filial não faz entrega'],
            ! $settings->active => ['Ativar a configuração de frete'],
            $settings->fee_type === 'neighborhood' && ! $settings->neighborhoods()->withoutGlobalScopes()->exists() => ['Cadastrar ao menos um bairro'],
            $settings->fee_type === 'distance' && ! $settings->distanceTiers()->withoutGlobalScopes()->exists() => ['Cadastrar ao menos uma faixa de distância'],
            $settings->fee_type === 'distance' && ($settings->branch_latitude === null || $settings->branch_longitude === null) => ['Marcar a filial no mapa'],
            $settings->fee_type === 'zone' && empty($settings->zones) => ['Desenhar ao menos uma área de entrega'],
            default => [],
        };
    }

    private function hasSellableProduct(Company $company, Branch $branch): bool
    {
        return $this->scoped(Product::class, $company)
            ->where('active', true)
            ->where('available_in_delivery', true)
            ->whereHas('category', fn (Builder $query) => $query->withoutGlobalScope(CompanyScope::class)->where('active', true))
            ->whereHas('branches', fn (Builder $query) => $query->withoutGlobalScope(CompanyScope::class)->where('branches.id', $branch->id))
            ->exists();
    }

    private function hasOperationSettings(Company $company, ?Branch $branch): bool
    {
        // Agendamento não conta: vem ligado por padrão, então não prova que alguém configurou.
        if ($company->chat_acceptance_timeout_minutes > 0) {
            return true;
        }

        return $branch !== null && (
            $this->scoped(RestaurantTable::class, $company)->where('branch_id', $branch->id)->exists()
            || $this->scoped(BranchServiceCharge::class, $company)->where('branch_id', $branch->id)
                ->where(fn (Builder $query) => $query->where('service_fee_enabled', true)->orWhere('couvert_enabled', true))
                ->exists()
        );
    }

    /** @return array<int, string> */
    private function fiscalMissing(Company $company, ?Branch $branch): array
    {
        $config = $branch
            ? $this->scoped(CompanyFiscalConfig::class, $company)->where('branch_id', $branch->id)->first()
            : null;

        $missing = collect([
            'legal_name' => 'Razão social',
            'issuer_cnpj' => 'CNPJ da filial',
            'inscricao_estadual' => 'Inscrição Estadual',
            'certificate_path' => 'Certificado digital A1',
            'csc_nfce_producao' => 'CSC de produção',
            'id_token_nfce_producao' => 'ID do token CSC',
            'emission_environment' => 'Ambiente fiscal',
        ])->filter(fn (string $label, string $column) => blank($config?->getRawOriginal($column)))->values();

        $withoutNcm = $this->scoped(Product::class, $company)->where('active', true)->get(['id', 'fiscal_data'])
            ->filter(fn (Product $product) => blank($product->fiscal_data['ncm'] ?? null))
            ->count();

        return $missing->when($withoutNcm > 0, fn ($list) => $list->push("NCM em {$withoutNcm} produto(s)"))->all();
    }

    /** Módulos contratados: cada um reaproveita a própria tela. */
    private function moduleSteps(Company $company, ?Branch $branch = null): array
    {
        $steps = [];

        if ($company->pdv_module_enabled) {
            // Produto cadastrado antes de o PDV ser ativado nasce fora dele: sem isso o terminal abre vazio.
            $steps['pdv'] = ['Caixa de teste no PDV', false, array_values(array_filter([
                $this->scoped(Product::class, $company)->where('active', true)->where('available_in_pdv', true)->exists()
                    ? null : 'Marcar "Disponível no PDV" nos produtos (o terminal está sem nenhum)',
                $this->scoped(Order::class, $company)->whereNotNull('pdv_cash_session_id')->exists()
                    ? null : 'Fazer uma venda de teste no caixa',
                $this->scoped(PdvCashSession::class, $company)->whereNotNull('closed_at')->exists()
                    ? null : 'Abrir e fechar um caixa de teste',
            ]))];
            $hasActiveTerminal = $this->scoped(PaymentTerminal::class, $company)
                ->where('status', PaymentTerminal::STATUS_ACTIVE)
                ->exists();
            $hasPendingTerminal = ! $hasActiveTerminal && $this->scoped(PaymentTerminal::class, $company)
                ->where('status', PaymentTerminal::STATUS_PENDING)
                ->exists();

            $steps['maquininha'] = ['Maquininha integrada', false, match (true) {
                $hasActiveTerminal => [],
                $hasPendingTerminal => ['Gerar o QR e vincular a maquininha contratada no aparelho'],
                default => ['Vincular uma maquininha, se você usa a integrada'],
            }];

            if ($company->waiter_module_enabled) {
                $steps['garcom'] = ['Garçom', false, $this->hasWaiter($company)
                    ? [] : ['Cadastrar um usuário do tipo Garçom']];
            }
        }

        if ($company->canUseKiosk()) {
            $steps['totem'] = ['Totem de autoatendimento', false, $this->kioskMissing($company)];
        }

        if ($company->canUseSupplyStock() && $company->stock_module_enabled) {
            $steps['estoque'] = ['Estoque geral (insumos)', false, array_values(array_filter([
                $this->scoped(\App\Models\StockItem::class, $company)->where('active', true)->exists()
                    ? null : 'Cadastrar seus primeiros insumos (ou importar pela Lista pronta)',
                ($this->scoped(\App\Models\StockEntry::class, $company)->where('status', 'posted')->exists()
                    || $this->scoped(\App\Models\StockCount::class, $company)->where('status', 'closed')->exists())
                    ? null : 'Lançar uma entrada de compra ou fechar a contagem inicial',
                $this->scoped(\App\Models\RecipeLine::class, $company)->exists()
                    ? null : 'Montar a ficha técnica de ao menos um produto',
            ]))];
        }

        if (CompanyFeature::enabled('delivery', $company->id) && $company->delivery_module_enabled) {
            $hasDriver = $this->scoped(DeliveryDriver::class, $company)
                ->where('active', true)
                ->when($branch !== null, fn (Builder $query) => $query->where('branch_id', $branch->id))
                ->exists();

            $steps['entregas'] = ['Entregas próprias', false, $hasDriver
                ? [] : ['Cadastrar ao menos um entregador ativo']];
        }

        if ($company->hasFinanceModule()) {
            $steps['financeiro'] = ['Financeiro', false, $this->financeMissing($company)];
        }

        if ($company->canUseMarketplaceIntegrations()) {
            $connected = collect([IfoodIntegration::class, Food99Integration::class, KeetaIntegration::class])
                ->contains(fn (string $model) => $this->scoped($model, $company)->get()->contains(fn ($integration) => $integration->isOperational(true)));

            $steps['integracoes'] = [Marketplaces::label($company), false, $connected ? [] : ['Conectar a plataforma em que você vende']];
        }

        return $steps;
    }

    /** @return array<int, string> */
    private function financeMissing(Company $company): array
    {
        $hasManualAccount = $this->scoped(FinanceAccount::class, $company)
            ->whereNull('system_key')
            ->where('active', true)
            ->exists();

        $hasFeeRule = $this->scoped(AcquirerFeeRule::class, $company)->exists();
        $hasMarketplaceTerms = collect((array) $company->financeSetting('marketplaces', []))
            ->contains(fn (mixed $terms) => is_array($terms) && $terms !== []);

        if ($hasManualAccount || $hasFeeRule || $hasMarketplaceTerms) {
            return [];
        }

        return ['Cadastrar sua conta bancária principal ou configurar taxas de maquininha/marketplaces'];
    }

    private function hasWaiter(Company $company): bool
    {
        // Tipos criados pela empresa também contam, desde que operem como garçom.
        $slugs = Role::query()
            ->whereHas('permissions', fn (Builder $query) => $query->where('name', 'pdv.waiter_operate'))
            ->where(fn (Builder $query) => $query->whereNull('company_id')->orWhere('company_id', $company->id))
            ->pluck('slug')
            ->diff(['company_admin', 'branch_manager'])
            ->all();

        return $company->users()->wherePivotIn('role', $slugs)->exists();
    }

    /** @return array<int, string> */
    private function kioskMissing(Company $company): array
    {
        $kiosks = $this->scoped(Kiosk::class, $company)->pluck('id');

        return array_values(array_filter([
            $kiosks->isEmpty() ? 'Cadastrar um totem' : null,
            $this->scoped(Product::class, $company)->where('active', true)->where('available_in_totem', true)->exists()
                ? null : 'Liberar produtos em "Disponível no totem"',
            KioskDeviceToken::withoutGlobalScopes()->whereIn('kiosk_id', $kiosks)->exists()
                ? null : 'Parear o aparelho',
        ]));
    }

    private function hasAcceptedChatOrder(Company $company): bool
    {
        // PDV também grava channel=chat: o que separa o pedido do chat é o order_type.
        return $this->scoped(Order::class, $company)
            ->where('channel', 'chat')
            ->whereIn('order_type', ['delivery', 'pickup'])
            ->where(fn (Builder $query) => $query
                ->whereIn('status', self::ACCEPTED_STATUSES)
                ->orWhereHas('statusHistories', fn (Builder $history) => $history->withoutGlobalScope(CompanyScope::class)->where('to_status', 'preparing')))
            ->exists();
    }

    /**
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    private function scoped(string $model, Company $company): Builder
    {
        return $model::query()->withoutGlobalScope(CompanyScope::class)->where((new $model)->getTable().'.company_id', $company->id);
    }
}
