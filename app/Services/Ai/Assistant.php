<?php

namespace App\Services\Ai;

use App\Livewire\Admin\BranchComparison;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiUsageLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\Crm\CrmAccess;
use App\Support\CompanyFeature;
use App\Support\Money;
use App\Support\Stock\StockNavigation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Veddi IA, frente 1 (N4): pergunta → assunto → ferramenta só de leitura → resposta com a fonte.
 * O texto digitado e nomes de produto nunca vão ao modelo de linguagem; ele só resume números.
 */
class Assistant
{
    public const TOOLS = [
        'rede' => Tools\NetworkSalesTool::class,
        'prioridades' => Tools\BriefingTool::class,
        'financeiro' => Tools\FinanceSnapshotTool::class,
        'custos' => Tools\CmvAndLossesTool::class,
        'produtos' => Tools\TopProductsTool::class,
        'operacao' => Tools\OperationalHealthTool::class,
        'retencao' => Tools\CustomerRetentionTool::class,
        'vendas' => Tools\SalesSummaryTool::class,
    ];

    /** Palavras (sem acento, minúsculas) que levam a cada assunto; a ordem decide o empate. */
    private const TERMS = [
        'rede' => '/\b(rede|filiais|por filial|cada filial|todas as lojas|por loja|comparar lojas|consolidado)\b/',
        'prioridades' => '/\b(prioridade|pendencia|pendente|aguardando aceite|o que (devo |preciso )?fazer|resumo (do dia|de hoje)|situacao da loja|meu dia|precisa de atencao)/',
        'financeiro' => '/\b(dre|caixa|lucro|financeir|financa|rentavel|margem de contribuicao)/',
        'custos' => '/\b(cmv|perda|estoque|custo)/',
        'produtos' => '/\b(produto|cardapio|pararam|item|itens|margem)/',
        'operacao' => '/\b(preparo|atraso|atrasad|cancelamento|cancelad|rejei|operacao|cozinha)/',
        'retencao' => '/\b(cliente|recompra|rfm|retencao|voltaram)/',
        'vendas' => '/\b(venda|vendi|vendeu|vendemos|pedido|fatur|ticket|canal|relatorio|resumo)/',
    ];

    public const LABELS = [
        'ajuda' => 'Ajuda',
        'triagem' => 'Suporte',
        'impressao' => 'Impressoras',
        'funcionamento' => 'Funcionamento da filial',
        'rede' => 'Vendas por filial',
        'prioridades' => 'Prioridades de hoje',
        'vendas' => 'Vendas',
        'produtos' => 'Produtos',
        'operacao' => 'Operação',
        'financeiro' => 'Financeiro',
        'custos' => 'Custos e perdas',
        'retencao' => 'Clientes',
    ];

    public function usage(int $companyId): int
    {
        return AiUsageLog::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('feature', 'assistant')
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();
    }

    public function quota(): int
    {
        return (int) config('ai.included_questions_per_month');
    }

    /** Assuntos que o usuário pode perguntar nesta filial (mesmas regras das telas de origem). */
    public function allowedTopics(User $user, Company $company, ?Branch $branch): array
    {
        if (! $branch) {
            return [];
        }

        $allowed = ['ajuda', 'triagem', 'vendas', 'operacao', 'prioridades'];

        if (ContextualHelp::canInspect($user, $company, $branch)) {
            array_push($allowed, 'impressao', 'funcionamento');
        }

        if (BranchComparison::canView($user, $company)) {
            $allowed[] = 'rede';
        }

        if ($user->hasPermission('orders.report', $company)) {
            $allowed[] = 'produtos';
        }
        if ($company->hasFinanceModule() && $user->hasPermission('finance.reports', $company) && $branch->hasModule('finance')) {
            $allowed[] = 'financeiro';
        }
        if (StockNavigation::canViewCostReports($user, $company)) {
            $allowed[] = 'custos';
        }
        if (CrmAccess::enabledFor($company) && $user->hasPermission('crm.view', $company)) {
            $allowed[] = 'retencao';
        }

        return $allowed;
    }

    /** Linhas "rótulo · valor"; chaves "(centavos)" viram reais. */
    public function format(array $data): string
    {
        $lines = [];
        foreach ($data as $key => $value) {
            if (str_ends_with($key, ' (centavos)') && is_numeric($value)) {
                $key = Str::beforeLast($key, ' (centavos)');
                $value = Money::format((int) $value);
            }
            $lines[] = $key.' · '.$value;
        }

        return $lines ? implode("\n", $lines) : 'Sem registros no período.';
    }

    public function ask(Company $company, User $user, Branch $branch, string $question): void
    {
        $start = hrtime(true);
        abort_unless(
            CompanyFeature::enabled('ai', $company->id)
                && $user->canAccessDashboard($company)
                && $user->hasPermission('orders.view', $company)
                && (int) $branch->company_id === (int) $company->id
                && $user->canAccessBranch($company, $branch->id),
            403,
        );
        $text = Str::of($question)->ascii()->lower()->squish()->trim(" \t\n\r\0\x0B\\?!.")->toString();
        $followUp = $this->followUp($company, $user, $branch, $text);
        if ($followUp === 'impressao') {
            $text = 'impressora '.$text.' '.$this->previousStation($company, $user, $branch, $text);
        } elseif ($followUp === 'triagem') {
            $text = 'problema em '.$text;
        } elseif ($followUp === 'funcionamento') {
            $text = 'loja aberta agora';
        }

        $help = app(ContextualHelp::class);
        $support = isset(SystemGuide::ITEMS[$followUp])
            ? $help->guide($followUp, $user, $company, $branch, $text, true)
            : $help->answer($text, $user, $company, $branch);
        if ($support) {
            $this->record($company, $user, $branch, $support[0], $question, $support[1]);

            return;
        }

        $topic = preg_match('/\b(produto|cardapio|item|itens)\b/', $text) === 1
            && preg_match('/\b(lucro|margem|rentavel)\b/', $text) === 1
            ? 'produtos'
            : collect(self::TERMS)->search(fn ($pattern) => preg_match($pattern, $text) === 1);
        if ($followUp && isset(self::TOOLS[$followUp])) {
            $topic = $followUp;
        }
        if (! $topic) {
            if ($screen = SystemGuide::screen($text)) {
                [$topic, $guide] = app(ContextualHelp::class)->guide($screen, $user, $company, $branch, $text, false);
                $this->record($company, $user, $branch, $topic, $question, $guide);

                return;
            }

            throw ValidationException::withMessages(['question' => 'Não identifiquei o assunto no painel. Em qual tela você está e o que aconteceu? Se houver um erro, informe a mensagem sem dados pessoais.']);
        }
        if (! in_array($topic, $this->allowedTopics($user, $company, $branch), true)) {
            throw ValidationException::withMessages(['question' => 'Seu acesso não inclui '.Str::lower(self::LABELS[$topic]).'. Fale com o administrador.']);
        }
        if ($this->usage($company->id) >= $this->quota()) {
            throw ValidationException::withMessages(['question' => 'A franquia de perguntas deste mês acabou. Ela renova no dia 1º.']);
        }

        [$from, $until] = ReportPeriod::resolve($topic === 'prioridades' ? 'hoje' : $text);
        $tool = self::TOOLS[$topic];

        try {
            $data = app($tool)->run($user, $company, $branch->id, $from, $until);
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 403) {
                throw $e;
            }
            throw ValidationException::withMessages(['question' => 'Seu acesso não inclui esse assunto nesta filial.']);
        }

        // Trava a empresa: duas perguntas simultâneas não passam da franquia.
        $log = DB::transaction(function () use ($company, $user, $tool) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();

            if ($this->usage($company->id) >= $this->quota()) {
                throw ValidationException::withMessages(['question' => 'A franquia de perguntas deste mês acabou. Ela renova no dia 1º.']);
            }

            return AiUsageLog::create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'feature' => 'assistant',
                'model' => 'local',
                'input_tokens' => 0,
                'output_tokens' => 0,
                'cost_usd_micros' => 0,
                'tools_called' => [class_basename($tool)],
                'latency_ms' => 0,
            ]);
        });

        $answer = $this->format($data);

        if ($summary = $this->summarize($topic, $tool, $data, $log)) {
            $answer = $summary."\n\n".$answer;
        }

        $log->latency_ms = intdiv(hrtime(true) - $start, 1_000_000);
        $log->save();

        $scope = $topic === 'rede' ? 'Todas as filiais' : $branch->name;
        $answer .= "\n\nFonte dos dados\n".$scope.' · '.$from->format('d/m/Y').' até '
            .$until->copy()->subSecond()->format('d/m/Y H:i').' · todos os canais · '.self::LABELS[$topic];

        $this->record($company, $user, $branch, $topic, $question, $answer);
    }

    /** Só retoma a última resposta deste usuário e filial, sem enviar o histórico ao modelo. */
    private function followUp(Company $company, User $user, Branch $branch, string $text): ?string
    {
        $period = preg_match('/^(e )?(hoje|ontem|anteontem|(n?esta |n?esse |n?este |na |no )?(semana|mes)( passad[oa]| anterior)?|(nos )?(ultimos )?\d+ dias)$/', $text);
        $retry = preg_match('/^(e agora|ainda nao|continua igual|continua (sem funcionar|com erro)|nao funcionou|nao resolveu|tentei e nao deu certo|mesmo erro|verifique de novo|tente novamente)$/', $text);
        $printer = preg_match('/^(e |eh )?(a |na |no |da |de |a da |na do )?(usb|rede|cozinha|bar|geral|entrega|pdv|pedido online|online|(o )?teste (nao )?(saiu|funcionou)|nao saiu( nada| papel)?|saiu em branco|saiu sim)$/', $text);
        $shortReply = str_word_count($text) <= 5 && ! SystemGuide::instruction($text)
            && ! preg_match('/\b(quant\w*|quais|hoje|ontem|dias|mes|semana|fatur\w*|vendi\w*)\b/', $text);
        if (! $period && ! $retry && ! $printer && ! $shortReply) {
            return null;
        }

        $last = AiMessage::where('company_id', $company->id)->where('branch_id', $branch->id)
            ->whereIn('ai_conversation_id', AiConversation::where('company_id', $company->id)->where('user_id', $user->id)->select('id'))
            ->where('role', 'assistant')->where('created_at', '>=', now()->subMinutes(15))
            ->latest('id')->value('tool');

        if ($period) {
            return $last && isset(self::TOOLS[$last]) && $last !== 'prioridades' ? $last : null;
        }

        if ($retry && $last) {
            $screen = $last === 'finance.settlements' ? 'finance.marketplace-settlements' : $last;
            if (isset(SystemGuide::ITEMS[$screen], GuideAccess::links($user, $company, $branch)[$last])) {
                return $screen;
            }
        }

        return match ($last) {
            'impressao' => $printer || $retry ? $last : null,
            'funcionamento' => $retry ? $last : null,
            'triagem' => $shortReply && SystemGuide::screen($text) ? $last : null,
            default => null,
        };
    }

    private function previousStation(Company $company, User $user, Branch $branch, string $text): string
    {
        if (! ContextualHelp::canInspect($user, $company, $branch) || preg_match('/\b(geral|cozinha|bar|entrega)\b/', $text)) {
            return '';
        }

        $recent = AiMessage::where('company_id', $company->id)->where('branch_id', $branch->id)
            ->whereIn('ai_conversation_id', AiConversation::where('company_id', $company->id)->where('user_id', $user->id)->select('id'))
            ->where('role', 'user')->where('created_at', '>=', now()->subMinutes(15))
            ->latest('id')->limit(5)->get(['tool', 'content']);
        foreach ($recent as $message) {
            if ($message->tool !== 'impressao') {
                break;
            }
            $question = Str::lower(Str::ascii($message->content));
            if (preg_match('/\b(geral|cozinha|bar|entrega)\b/', $question, $match)) {
                return $match[1];
            }
            if (preg_match('/\b(impress|imprim|qz)/', $question)) {
                break;
            }
        }

        return '';
    }

    private function record(Company $company, User $user, Branch $branch, string $topic, string $question, string $answer): void
    {
        $conversation = AiConversation::firstOrCreate(['company_id' => $company->id, 'user_id' => $user->id]);
        $conversation->touch();

        foreach (['user' => $question, 'assistant' => $answer] as $role => $content) {
            AiMessage::create([
                'company_id' => $company->id,
                'ai_conversation_id' => $conversation->id,
                'branch_id' => $branch->id,
                'tool' => $topic,
                'role' => $role,
                'content' => $content,
            ]);
        }
    }

    /**
     * Resumo opcional pelo modelo (API compatível com OpenAI, só https). Recebe só os números da
     * ferramenta; produtos ficam de fora porque levam nomes do cardápio. Falha vira resposta local.
     */
    private function summarize(string $topic, string $tool, array $data, AiUsageLog $log): ?string
    {
        if (in_array($topic, ['produtos', 'rede', 'prioridades'], true) || ! $data || ! config('ai.key') || ! config('ai.model')
            || ! str_starts_with((string) config('ai.endpoint'), 'https://')) {
            return null;
        }

        try {
            $response = Http::timeout(12)
                ->withoutRedirecting()
                ->withToken(config('ai.key'))
                ->post(config('ai.endpoint'), [
                    'model' => config('ai.model'),
                    'max_tokens' => 250,
                    'messages' => [
                        ['role' => 'system', 'content' => 'Resuma em português os indicadores fornecidos em até três frases. Não invente causas ou dados. Valores em centavos devem ser divididos por 100.'],
                        ['role' => 'user', 'content' => 'Analise '.self::LABELS[$topic].' (ferramenta '.class_basename($tool)."):\n".json_encode($data, JSON_UNESCAPED_UNICODE)],
                    ],
                ])->throw()->json();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ai.summarize_failed', [
                'company_id' => $log->company_id,
                'topic' => $topic,
                'error' => class_basename($e),
            ]);

            return null;
        }

        $summary = data_get($response, 'choices.0.message.content');
        if (! is_string($summary) || trim($summary) === '') {
            return null;
        }

        $in = (int) data_get($response, 'usage.prompt_tokens');
        $out = (int) data_get($response, 'usage.completion_tokens');
        $log->fill([
            'model' => config('ai.model'),
            'input_tokens' => $in,
            'output_tokens' => $out,
            'cost_usd_micros' => (int) round($in * (float) config('ai.input_micros') + $out * (float) config('ai.output_micros')),
        ]);

        return trim($summary);
    }
}
