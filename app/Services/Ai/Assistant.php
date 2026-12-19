<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiUsageLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Services\Crm\CrmAccess;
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
        'financeiro' => Tools\FinanceSnapshotTool::class,
        'custos' => Tools\CmvAndLossesTool::class,
        'produtos' => Tools\TopProductsTool::class,
        'operacao' => Tools\OperationalHealthTool::class,
        'retencao' => Tools\CustomerRetentionTool::class,
        'vendas' => Tools\SalesSummaryTool::class,
    ];

    /** Palavras (sem acento, minúsculas) que levam a cada assunto; a ordem decide o empate. */
    private const TERMS = [
        'financeiro' => '/\b(dre|caixa|lucro|financeiro|rentavel|margem de contribuicao)/',
        'custos' => '/\b(cmv|perda|estoque|custo)/',
        'produtos' => '/\b(produto|cardapio|pararam|item|itens|margem)/',
        'operacao' => '/\b(preparo|atraso|cancelamento|rejei|operacao|cozinha)/',
        'retencao' => '/\b(cliente|recompra|rfm|retencao|voltaram)/',
        'vendas' => '/\b(venda|vendi|vendemos|pedido|faturamento|faturei|ticket|canal)/',
    ];

    public const LABELS = [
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

        $allowed = ['vendas', 'operacao'];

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
        $text = Str::lower(Str::ascii($question));

        $topic = collect(self::TERMS)->search(fn ($pattern) => preg_match($pattern, $text) === 1);
        if (! $topic) {
            throw ValidationException::withMessages(['question' => 'Pergunte sobre vendas, produtos, custos, operação, clientes ou finanças.']);
        }
        if (! in_array($topic, $this->allowedTopics($user, $company, $branch), true)) {
            throw ValidationException::withMessages(['question' => 'Seu acesso não inclui '.Str::lower(self::LABELS[$topic]).'. Fale com o administrador.']);
        }
        if ($this->usage($company->id) >= $this->quota()) {
            throw ValidationException::withMessages(['question' => 'A franquia de perguntas deste mês acabou. Ela renova no dia 1º.']);
        }

        [$from, $until] = $this->period($text);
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

        $answer .= "\n\nFonte dos dados\n".$branch->name.' · '.$from->format('d/m/Y').' até '
            .$until->copy()->subSecond()->format('d/m/Y H:i').' · todos os canais · '.self::LABELS[$topic];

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

    /** "ontem", "semana", "mês"; padrão: hoje até agora. */
    private function period(string $text): array
    {
        if (preg_match('/\bontem\b/', $text)) {
            return [today()->subDay(), today()];
        }
        if (preg_match('/\bsemana\b/', $text)) {
            return [today()->startOfWeek(), now()];
        }
        if (preg_match('/\bmes\b/', $text)) {
            return [today()->startOfMonth(), now()];
        }

        return [today(), now()];
    }

    /**
     * Resumo opcional pelo modelo (API compatível com OpenAI, só https). Recebe só os números da
     * ferramenta; produtos ficam de fora porque levam nomes do cardápio. Falha vira resposta local.
     */
    private function summarize(string $topic, string $tool, array $data, AiUsageLog $log): ?string
    {
        if ($topic === 'produtos' || ! $data || ! config('ai.key') || ! config('ai.model')
            || ! str_starts_with((string) config('ai.endpoint'), 'https://')) {
            return null;
        }

        $response = rescue(fn () => Http::timeout(12)
            ->withoutRedirecting()
            ->withToken(config('ai.key'))
            ->post(config('ai.endpoint'), [
                'model' => config('ai.model'),
                'max_tokens' => 250,
                'messages' => [
                    ['role' => 'system', 'content' => 'Resuma em português os indicadores da ferramenta em até três frases. Não invente causas ou dados. Valores em centavos devem ser divididos por 100.'],
                    ['role' => 'user', 'content' => 'Analise '.self::LABELS[$topic]],
                    ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'report', 'type' => 'function', 'function' => ['name' => class_basename($tool), 'arguments' => '{}']]]],
                    ['role' => 'tool', 'tool_call_id' => 'report', 'content' => json_encode($data)],
                ],
            ])->throw()->json(), null, false);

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
