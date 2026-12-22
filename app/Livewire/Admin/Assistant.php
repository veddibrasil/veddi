<?php

namespace App\Livewire\Admin;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Branch;
use App\Services\Ai\Assistant as Reports;
use App\Services\Ai\GuideAccess;
use App\Services\Ai\SystemGuide;
use App\Services\Ai\Tools\BriefingTool;
use App\Support\CompanyFeature;
use Illuminate\Support\Collection;
use Livewire\Component;

/** Gaveta da Veddi IA no dashboard: perguntas sobre a filial, com a fonte de cada resposta. */
class Assistant extends Component
{
    public bool $open = false;

    public int $branch = 0;

    public string $question = '';

    public const PROMPTS = [
        'prioridades' => 'O que preciso fazer agora?',
        'rede' => 'Quanto vendeu cada filial este mês?',
        'ajuda' => 'Como usar o sistema?',
        'impressao' => 'Por que minha impressora não funciona?',
        'funcionamento' => 'Minha loja está aberta agora?',
        'vendas' => 'Relatório de vendas dos últimos 7 dias',
        'operacao' => 'Como foi o preparo ontem?',
        'produtos' => 'Quais produtos pararam de vender este mês?',
        'custos' => 'Como está o CMV este mês?',
        'financeiro' => 'Qual canal deu mais lucro esta semana?',
        'retencao' => 'Quantos clientes voltaram este mês?',
    ];

    public function mount(?int $initialBranch = null): void
    {
        $this->branch = $initialBranch ?? 0;
    }

    public function ask(Reports $reports): void
    {
        $this->open = true;
        $this->validate(['question' => 'required|string|max:500'], ['question.required' => 'Digite uma pergunta.']);

        $branches = $this->branches();
        $branch = $branches->firstWhere('id', $this->branch);
        abort_unless($branch, 403);

        $reports->ask($this->company(), auth()->user(), $branch, $this->question);
        $this->reset('question');
        $this->dispatch('ai-message-added');
    }

    /** Sugestão é uma pergunta completa: um toque envia, sem exigir um segundo passo. */
    public function usePrompt(string $topic, Reports $reports): void
    {
        $this->question = self::PROMPTS[$topic] ?? '';

        if ($this->question === '') {
            return;
        }

        $this->ask($reports);
    }

    public function useGuide(string $screen, Reports $reports): void
    {
        abort_unless(isset(SystemGuide::ITEMS[$screen]), 404);
        $this->question = 'Ajuda '.SystemGuide::ITEMS[$screen][0];
        $this->ask($reports);
    }

    public function render(Reports $reports)
    {
        $company = $this->company();
        if (! $this->open) {
            return view('livewire.admin.assistant');
        }

        $user = auth()->user();
        $branches = $this->branches();
        $branch = $branches->firstWhere('id', $this->branch);
        $allowed = $reports->allowedTopics($user, $company, $branch);

        $moduleLinks = $branch ? GuideAccess::links($user, $company, $branch) : [];

        // Só as conversas do próprio usuário, desta filial, dos assuntos que ele ainda pode ver.
        $messages = $branch
            ? AiMessage::where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereIn('tool', array_merge($allowed, array_keys($moduleLinks)))
                ->whereIn('ai_conversation_id', AiConversation::where('company_id', $company->id)->where('user_id', $user->id)->select('id'))
                ->where('created_at', '>=', now()->subDays(90))
                ->latest('id')
                ->limit(20)
                ->get()
                ->reverse()
            : collect();

        $briefing = $branch ? app(BriefingTool::class)
            ->run($user, $company, $branch->id, today(), now()) : null;

        $links = ['Vendas › Pedidos' => 'admin.orders.index'];
        if ($user->hasPermission('orders.report', $company)) {
            $links['Relatórios › Relatório de pedidos'] = 'admin.orders.report';
        }
        if (! $user->isBranchScoped($company) || $user->isBranchManager($company)) {
            foreach (['products' => 'Produtos', 'categories' => 'Categorias', 'coupons' => 'Cupons'] as $module => $label) {
                if ($user->hasPermission($module.'.view', $company)) {
                    $links['Cardápio › '.$label] = 'admin.'.$module.'.index';
                }
            }
        }
        if (in_array('retencao', $allowed, true)) {
            $links['Vendas › Clientes'] = 'admin.crm.customers';
        }

        return view('livewire.admin.assistant', [
            'guideLinks' => $links,
            'moduleLinks' => $moduleLinks,
            'guides' => collect(SystemGuide::ITEMS)->map(fn ($guide) => $guide[0])->sort(SORT_NATURAL | SORT_FLAG_CASE),
            'briefing' => $briefing,
            'canReport' => $user->hasPermission('orders.report', $company),
            'canCompare' => $branches->count() > 1 && in_array('rede', $allowed, true),
            'branches' => $branches,
            'messages' => $messages,
            'allowed' => $allowed,
            'usage' => $reports->usage($company->id),
            'quota' => $reports->quota(),
        ]);
    }

    private function company()
    {
        abort_unless(app()->bound('current.company'), 403);

        $company = app('current.company');
        $user = auth()->user();

        abort_unless(
            CompanyFeature::enabled('ai', $company->id)
                && $user->canAccessDashboard($company)
                && $user->hasPermission('orders.view', $company),
            403,
        );

        return $company;
    }

    /** @return Collection<int, Branch> */
    private function branches(): Collection
    {
        $company = $this->company();

        $branches = $company->branches()
            ->where('active', true)
            ->when(auth()->user()->lockedBranchId($company), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('name')
            ->get();

        if ($this->branch === 0) {
            $this->branch = (int) ($branches->first()?->id ?? 0);
        }

        return $branches;
    }
}
