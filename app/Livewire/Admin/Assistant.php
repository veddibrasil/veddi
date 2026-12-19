<?php

namespace App\Livewire\Admin;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Branch;
use App\Services\Ai\Assistant as Reports;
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
        'vendas' => 'Quanto vendi hoje?',
        'operacao' => 'Como foi o preparo ontem?',
        'produtos' => 'Quais produtos pararam de vender este mês?',
        'custos' => 'Como está o CMV este mês?',
        'financeiro' => 'Qual canal deu mais lucro esta semana?',
        'retencao' => 'Quantos clientes voltaram este mês?',
    ];

    public function mount(): void
    {
        $this->branch = (int) ($this->branches()->first()?->id ?? 0);
    }

    public function ask(Reports $reports): void
    {
        $this->validate(['question' => 'required|string|max:500'], ['question.required' => 'Digite uma pergunta.']);

        $branch = $this->branches()->firstWhere('id', $this->branch);
        abort_unless($branch, 403);

        $reports->ask($this->company(), auth()->user(), $branch, $this->question);
        $this->reset('question');
    }

    public function usePrompt(string $topic): void
    {
        $this->question = self::PROMPTS[$topic] ?? '';
    }

    public function render(Reports $reports)
    {
        $company = $this->company();
        $user = auth()->user();
        $branches = $this->branches();
        $branch = $branches->firstWhere('id', $this->branch);
        $allowed = $reports->allowedTopics($user, $company, $branch);

        // Só as conversas do próprio usuário, desta filial, dos assuntos que ele ainda pode ver.
        $messages = $branch
            ? AiMessage::where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereIn('tool', $allowed)
                ->whereIn('ai_conversation_id', AiConversation::where('company_id', $company->id)->where('user_id', $user->id)->select('id'))
                ->where('created_at', '>=', now()->subDays(90))
                ->latest('id')
                ->limit(20)
                ->get()
                ->reverse()
            : collect();

        return view('livewire.admin.assistant', [
            'branches' => $branches,
            'messages' => $messages,
            'allowed' => $allowed,
            'usage' => $reports->usage($company->id),
            'quota' => $reports->quota(),
        ]);
    }

    private function company()
    {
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

        return $company->branches()
            ->where('active', true)
            ->when(auth()->user()->lockedBranchId($company), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('name')
            ->get();
    }
}
