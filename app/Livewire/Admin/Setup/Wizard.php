<?php

namespace App\Livewire\Admin\Setup;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Order;
use App\Models\Product;
use App\Models\Scopes\CompanyScope;
use App\Services\Company\SetupProgress;
use App\Services\Company\SubscriptionBillingService;
use App\Services\Order\OrderAcceptance;
use App\Support\BranchPaymentMethods;
use App\Support\Setup\SetupLessons;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Guia de configuração inicial: um passo por vez, reaproveitando as telas do painel.
 * A troca de passo é um link com carga completa (os mapas das telas dependem disso).
 */
class Wizard extends Component
{
    /** Tela que reúne os passos opcionais, para a lista do guia ficar curta. */
    public const OPTIONAL_HUB = 'opcionais';

    /** Tela final, fora da lista numerada: loja pronta e o que dá para acrescentar. */
    public const DONE = 'pronto';

    /** Cadastro guiado de uma nova filial (uma de cada vez), fora da lista numerada. */
    public const NEW_BRANCH = 'nova-filial';

    /** Passos de módulo contratado: têm o atalho de volta para a tela final. */
    private const MODULE_STEPS = ['fiscal', 'pdv', 'maquininha', 'garcom', 'totem', 'estoque', 'entregas', 'financeiro', 'integracoes'];

    /** Passos cujos dados são de uma filial. */
    private const BRANCH_STEPS = ['filial', 'entrega', 'pagamentos', 'produtos', 'operacao', 'impressora', 'fiscal', 'maquininha', 'entregas', 'integracoes'];

    #[Locked]
    public string $step = 'empresa';

    #[Locked]
    public ?int $branchId = null;

    #[Locked]
    public ?string $subTab = null;

    public function mount(SetupProgress $progress): void
    {
        $company = $this->company();

        // Voltou ao guia: limpa a memória de retorno de telas externas.
        session()->forget('setup_return_context');

        // Filial vinda da URL só vale se for ativa e desta empresa.
        $branches = $progress->branches($company);
        $this->branchId = $branches->firstWhere('id', (int) request()->query('filial'))?->id
            ?? $progress->referenceBranch($company)?->id;

        $steps = $progress->steps($company, $branches->firstWhere('id', $this->branchId));
        $requested = (string) request()->query('passo');
        $done = $requested === self::DONE && $progress->isReady($progress->steps($company));
        $newBranch = $requested === self::NEW_BRANCH && $this->canAddBranchNow($company);
        if (isset($steps[$requested]) || $requested === self::OPTIONAL_HUB || $done || $newBranch) {
            $this->step = $requested;
        } else {
            // Pendência opcional abre a tela que reúne os opcionais, não o item solto.
            $pending = $progress->firstPending($steps) ?? 'teste';
            $this->step = in_array($pending, $this->optionalKeys($steps), true) ? self::OPTIONAL_HUB : $pending;
        }

        $requestedSub = request()->query('sub');
        $this->subTab = is_string($requestedSub) && preg_match('/^[a-z0-9_-]+$/', $requestedSub)
            ? $requestedSub
            : null;

        // A conclusão considera a filial mais completa, não a que está sendo editada.
        $progress->markCompletion($company, $progress->steps($company));
        $progress->forgetNotice($company);
    }

    /** "Fazer depois": só para opcionais. */
    public function skip(SetupProgress $progress): void
    {
        $company = $this->company();
        $steps = $progress->steps($company, $this->branch($progress));

        abort_unless(isset($steps[$this->step]) && ! $steps[$this->step]['required'], 403);

        $progress->skip($company, $this->step);

        if ($this->step === 'teste') {
            $allSteps = $progress->steps($company);
            $this->redirect($progress->isReady($allSteps)
                ? $this->stepUrl(self::DONE)
                : $this->stepUrl($progress->firstPending($allSteps) ?? 'empresa'));

            return;
        }

        $this->redirect($this->stepUrl(self::OPTIONAL_HUB));
    }

    /** Marca ou desmarca a aula de ensino do passo atual como concluída. */
    public function toggleLesson(string $stepKey, SetupProgress $progress): void
    {
        abort_unless(SetupLessons::for($stepKey) !== null, 404);

        $company = $this->company();
        $completed = $progress->toggleLesson($company, $stepKey);

        session()->flash('status', $completed ? 'Aula marcada como concluída.' : 'Aula desmarcada.');
    }

    /** Desliga Pix e cartão online no chat para quem só recebe na entrega/retirada (destrava passo Empresa sem pular tela). */
    public function disableOnlinePayments(SetupProgress $progress): void
    {
        $company = $this->company();
        abort_unless(auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('branches.update', $company), 403);
        $branches = $progress->branches($company);

        foreach ($branches as $branch) {
            $methods = is_array($branch->payment_methods) ? $branch->payment_methods : [];
            foreach (['delivery', 'pickup'] as $type) {
                $current = $branch->paymentMethodsFor('chat', $type);
                $offline = array_values(array_diff($current, ['pix_online', 'card_online']));
                $methods['chat'][$type] = $offline !== [] ? $offline : ['cash'];
            }
            if (! isset($methods['pdv'])) {
                foreach (array_keys(BranchPaymentMethods::ORDER_TYPES['pdv']) as $pdvType) {
                    $methods['pdv'][$pdvType] = $branch->paymentMethodsFor('pdv', $pdvType);
                }
            }
            $branch->forceFill(['payment_methods' => $methods])->save();
        }

        Cache::forget("branches:company:{$company->id}");
        $progress->forgetNotice($company);

        session()->flash('status', 'Pagamentos online desativados. Sua loja agora aceita pagamento ao receber sem precisar de conta Vindi.');
        $this->redirect($this->stepUrl('empresa'));
    }

    /** Aceita um pedido de teste do chat sem sair do guia. */
    public function acceptTestOrder(int $orderId, OrderAcceptance $acceptance, SetupProgress $progress): void
    {
        $company = $this->company();
        $user = auth()->user();

        $order = Order::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $company->id)
            ->where('channel', 'chat')
            ->whereIn('order_type', ['delivery', 'pickup'])
            ->findOrFail($orderId);

        $acceptance->accept($order, $user);
        $progress->forgetNotice($company);

        session()->flash('status', "Pedido #{$order->order_number} aceito! Passo concluído.");
        $this->redirect($this->stepUrl('teste'));
    }

    public function stepUrl(string $step, ?string $sub = null): string
    {
        return route('admin.setup', array_filter([
            'passo' => $step,
            'filial' => $this->branchId,
            'sub' => $sub,
        ]));
    }

    public function render(SetupProgress $progress): View
    {
        $company = $this->company();
        $branches = $progress->branches($company);
        $branch = $branches->firstWhere('id', $this->branchId);
        $steps = $progress->steps($company, $branch);

        // Lista curta: obrigatórios, um item para os opcionais e o pedido de teste.
        $optional = collect($steps)->only($this->optionalKeys($steps));
        $required = collect($steps)->where('required', true);
        $flow = $required->all() + [
            self::OPTIONAL_HUB => [
                'key' => self::OPTIONAL_HUB,
                'title' => 'Ajustes opcionais',
                'required' => false,
                'done' => $optional->every(fn (array $step) => $step['done'] || $step['skipped']),
                'skipped' => false,
                'missing' => [],
            ],
            'teste' => $steps['teste'],
        ];

        $flowDone = [
            'key' => self::DONE,
            'title' => 'Sua loja está pronta',
            'required' => false,
            'done' => true,
            'skipped' => false,
            'missing' => [],
        ];
        $flowNewBranch = [
            'key' => self::NEW_BRANCH,
            'title' => 'Cadastrar nova filial',
            'required' => false,
            'done' => false,
            'skipped' => false,
            'missing' => [],
        ];
        $insideHub = $optional->has($this->step);
        $navKey = $insideHub ? self::OPTIONAL_HUB : $this->step;
        $keys = array_keys($flow);
        $position = (int) array_search($navKey, $keys, true);

        $branchSummaries = $progress->branchSummaries($company);
        $otherIncompleteBranches = array_values(array_filter(
            $branchSummaries,
            fn (array $item) => ! $item['ready'] && $item['id'] !== $this->branchId,
        ));

        $user = auth()->user();
        $canAddBranchNow = $this->canAddBranchNow($company);
        $billsExtraBranch = $canAddBranchNow
            && ! $user->isSuperAdmin()
            && app(SubscriptionBillingService::class)->billsExtraBranch($company);
        $extraBranchPrice = $company->plan?->extraBranchPrice();

        $subTabs = $this->subTabsFor($company, $branch);
        $activeSub = $subTabs !== []
            ? (array_key_exists((string) $this->subTab, $subTabs) ? (string) $this->subTab : array_key_first($subTabs))
            : null;

        $branchProducts = $this->step === 'produtos' && $branch
            ? Product::query()
                ->withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $company->id)
                ->where('active', true)
                ->whereHas('branches', fn ($q) => $q->withoutGlobalScope(CompanyScope::class)->where('branches.id', $branch->id))
                ->orderByDesc('id')
                ->limit(8)
                ->get(['id', 'name', 'price', 'available_in_delivery'])
            : collect();

        $pendingTestOrders = $this->step === 'teste'
            ? app(OrderAcceptance::class)
                ->awaitingFor(auth()->user(), $company)
                ->filter(fn (Order $order) => $order->channel === 'chat' && in_array($order->order_type, ['delivery', 'pickup'], true))
                ->values()
            : collect();

        return view('livewire.admin.setup.wizard', [
            'company' => $company,
            'branches' => $branches,
            'branch' => $branch,
            'steps' => $steps,
            'flow' => $flow,
            'optional' => $optional,
            'insideHub' => $insideHub,
            'navKey' => $navKey,
            'current' => match ($this->step) {
                self::DONE => $flowDone,
                self::NEW_BRANCH => $flowNewBranch,
                default => $steps[$this->step] ?? $flow[$this->step],
            },
            'moduleStep' => in_array($this->step, self::MODULE_STEPS, true),
            'position' => $position + 1,
            'previousStep' => $keys[$position - 1] ?? null,
            'nextStep' => $keys[$position + 1] ?? null,
            // Quem pulou a ordem volta para o primeiro obrigatório em aberto, não para o vizinho já feito.
            'forwardStep' => $required->first(fn (array $step) => ! $step['done'] && $step['key'] !== $navKey)['key']
                ?? $keys[$position + 1] ?? null,
            'requiredDone' => $required->where('done', true)->count(),
            'requiredTotal' => $required->count(),
            'ready' => $progress->isReady($steps),
            // A loja vende se ao menos uma filial estiver completa, mesmo que a selecionada não esteja.
            'storeReady' => $progress->isReady($steps) || $progress->isReady($progress->steps($company)),
            'branchStep' => in_array($this->step, self::BRANCH_STEPS, true),
            'branchSummaries' => $branchSummaries,
            'otherIncompleteBranches' => $otherIncompleteBranches,
            'canAddBranchNow' => $canAddBranchNow,
            'billsExtraBranch' => $billsExtraBranch,
            'extraBranchPrice' => $extraBranchPrice,
            'subTabs' => $subTabs,
            'activeSub' => $activeSub,
            'branchProducts' => $branchProducts,
            'pendingTestOrders' => $pendingTestOrders,
            'lesson' => SetupLessons::for($this->step),
            'lessonMedia' => SetupLessons::mediaFiles($this->step),
            'completedLessons' => $progress->completedLessons($company),
            'acquiredModuleSteps' => collect($steps)->only(SetupProgress::ACQUIRED_MODULE_STEPS)->all(),
        ])->layout('layouts.app', ['title' => 'Primeiros passos']);
    }

    /** @return array<string, string> Sub-abas embutidas do passo atual, sem sair do guia. */
    private function subTabsFor(Company $company, ?Branch $branch): array
    {
        $user = auth()->user();

        return match ($this->step) {
            'operacao' => array_filter([
                'prazo' => 'Prazo e agendamento',
                'mesas' => $branch && $company->pdv_module_enabled && $branch->hasModule('pdv') ? 'Mesas e comandas' : null,
                'taxas' => $branch && $company->pdv_module_enabled && $branch->hasModule('pdv') ? 'Taxa de serviço e gorjetas' : null,
            ]),
            'equipe' => array_filter([
                'usuarios' => ($user->isSuperAdmin() || $user->hasPermission('users.view', $company) || $user->hasPermission('users.manage', $company)) ? 'Usuários' : null,
                'tipos' => ($user->isSuperAdmin() || $user->hasPermission('roles.manage', $company)) ? 'Tipos de usuário' : null,
            ]),
            'fiscal' => array_filter([
                'dados' => ($user->isSuperAdmin() || $user->hasPermission('fiscal.settings', $company)) ? 'Dados fiscais' : null,
                'lote' => \App\Support\Fiscal\FiscalCorrectionLinks::canEditProducts($user, $company) ? 'Tributação em lote' : null,
            ]),
            'totem' => array_filter([
                'totens' => 'Totens',
                'produtos' => ($user->isSuperAdmin() || $user->hasPermission('products.update', $company)) ? 'Liberar produtos' : null,
            ]),
            'estoque' => array_filter([
                'itens' => 'Itens de estoque',
                'entradas' => 'Entradas de compra',
                'contagem' => 'Contagem inicial',
                'fichas' => 'Fichas pendentes',
            ]),
            'financeiro' => array_filter([
                'contas' => ($user->isSuperAdmin() || $user->hasPermission('finance.view', $company)) ? 'Contas bancárias' : null,
                'taxas' => ($user->isSuperAdmin() || ($user->hasPermission('finance.manage', $company) && ! $user->lockedBranchId($company))) ? 'Taxas e marketplaces' : null,
            ]),
            'integracoes' => array_filter([
                'ifood' => $company->canUseIfoodIntegration() ? 'iFood' : null,
                'food99' => config('food99.enabled') && $company->canUseFood99Integration() ? '99Food' : null,
                'keeta' => config('keeta.enabled') && $company->canUseKeetaIntegration() ? 'Keeta' : null,
                'api' => $company->canUseExternalApi() ? 'API WhatsApp' : null,
            ]),
            default => [],
        };
    }

    /** @return array<int, string> Opcionais reunidos na tela única (o pedido de teste fica à parte). */
    private function optionalKeys(array $steps): array
    {
        return array_keys(array_filter($steps, fn (array $step) => ! $step['required'] && $step['key'] !== 'teste'));
    }

    private function branch(SetupProgress $progress): ?Branch
    {
        return $progress->branches($this->company())->firstWhere('id', $this->branchId);
    }

    private function canAddBranchNow(Company $company): bool
    {
        $user = auth()->user();

        return $user->isSuperAdmin()
            || ($user->hasPermission('branches.create', $company) && $company->canAddBranch());
    }

    private function company(): Company
    {
        $company = app()->bound('current.company') ? app('current.company') : null;

        abort_unless($company && auth()->user()?->hasPermission('company.settings', $company), 403);

        return $company;
    }
}
