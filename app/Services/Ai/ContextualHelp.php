<?php

namespace App\Services\Ai;

use App\Http\Middleware\CheckCompanyRole;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;

final class ContextualHelp
{
    public const TOPICS = ['ajuda', 'triagem', 'impressao', 'funcionamento'];

    public static function canInspect(User $user, Company $company, Branch $branch): bool
    {
        return (int) $branch->company_id === (int) $company->id
            && $user->canAccessBranch($company, $branch->id)
            && CheckCompanyRole::allows($user, $company, ['company_admin', 'branch_manager'])
            && ($user->hasPermission('branches.view', $company) || $user->hasPermission('branches.update', $company));
    }

    /** @return array{string, string}|null Assunto e resposta local. */
    public function answer(string $text, User $user, Company $company, Branch $branch): ?array
    {
        $problem = preg_match('/\b(nao|nunca|sem|erro|problema|falh\w*|trav\w*|parou|sumiu|desconect\w*|offline|indisponivel|duplic\w*|demora\w*|com defeito|por ?que|rejeitad\w*|corrigir|resolver|deu ruim|bug\w*)\b/', $text);
        if ($home = SystemGuide::home($text)) {
            return ['ajuda', $home];
        }
        if (! $problem && str_starts_with($text, 'ajuda ') && ($screen = SystemGuide::screen($text))) {
            return $this->guide($screen, $user, $company, $branch, $text, false);
        }
        $instruction = SystemGuide::instruction($text);
        $printer = preg_match('/\b(impress\w*|impresora\w*|inpress\w*|imprim\w*|imprensora\w*|qz|bobina|reimprim\w*)\b/', $text)
            || preg_match('/\b(via|papel|cupom|comanda)\b.*\b(nao (esta )?sai\w*|saiu duas vezes|sai em branco)\b/', $text)
            || preg_match('/\bnao (esta )?sai\w* (o |a )?(papel|cupom|comanda|via)\b/', $text);
        if ($printer && ! preg_match('/\b(imprimir|reimprimir)\b.*\b(qr|mesas?|fechamento|cupom|comprovante|nota fiscal)\b/', $text)) {
            if (! self::canInspect($user, $company, $branch)) {
                return ['ajuda', 'Não tenho acesso ao monitor de impressão com seu perfil. Confira papel, energia e conexão. Abra o QZ Tray no computador da impressora e mantenha o PDV ou a fila da estação aberta. Peça ao responsável pela filial para conferir a fila e usar “Imprimir teste”.'];
            }

            if (! $problem && preg_match('/\b(cadastrar|configurar|instalar|adicionar|editar)\b/', $text)) {
                return ['impressao', "Loja › Filiais › Impressoras\nAbra a filial {$branch->name}, escolha a estação e o tipo de conexão. Para USB, copie o nome exato da impressora instalada. Para rede, informe o IP e a porta. Confira a largura da bobina e a impressão automática. Salve, abra o QZ Tray e use “Imprimir teste”."];
            }

            return ['impressao', app(PrinterDiagnosis::class)->answer($branch, $text)];
        }

        $channel = preg_match('/\b(i ?food|99 ?food|keeta|zap|whatsapp|api|webhook|totem)\b/', $text);
        $store = preg_match('/\b(loja|filial|estabelecimento|restaurante|delivery|cardapio)\b/', $text);
        if (! $channel && (($store && preg_match('/\b(abert\w*|fechad\w*|funcionando|online|offline|aceitando pedidos|pausad\w*|nao abre|nao abriu)\b/', $text))
            || preg_match('/\b(nao (estou |estao |esta )?(receb\w*|cheg\w*|entr\w*) (mais |os |nenhum )?pedidos?|pedidos? nao (estao |esta )?(cheg\w*|entr\w*))\b/', $text))) {
            if (! self::canInspect($user, $company, $branch)) {
                return ['ajuda', 'Peça ao administrador para conferir os horários e as pausas da filial. Em Vendas › Pedidos, limpe os filtros e confira o canal de origem.'];
            }

            $state = match (true) {
                $branch->isPaused() => 'Há uma pausa ativa. Confira a data e a hora de retorno em Pausas e feriados.',
                ! $branch->isOpenNow() => 'A filial está fora do horário de atendimento. Confira os dias habilitados e os horários em Dados e horários.',
                ! $branch->canReceiveChatOrders($company) => 'O cadastro da filial impede pedidos no chat. Confira: '.implode(', ', $branch->missingStoreData()).'.',
                default => 'O horário permite pedidos agora e não há pausa ativa. Se os pedidos não aparecem, limpe os filtros em Vendas › Pedidos e confira se o problema ocorre no chat da loja ou em um canal integrado.',
            };

            return ['funcionamento', "Loja › Filiais\n{$branch->name} · ".now()->format('d/m H:i')."\n".$state];
        }

        $metric = preg_match('/\b(quant[oa]s?|quais|total|percentual|mais vendid\w*|sem (vendas|pedidos|movimento|estoque)|(nao|nunca) (vend\w*|tiveram vendas|compr\w*|voltar\w*))\b/', $text);
        $problem = $problem && ! $metric;
        $screen = SystemGuide::screen($text);
        $report = $metric || preg_match('/\b(hoje|ontem|mes|semana|dias|lucro|fatur\w*|vendi\w*|resumo|penden\w*|atras\w*|prioridad\w*)\b/', $text)
            || in_array($screen, ['orders.index', 'products.index', 'finance.dashboard', 'finance.dre', 'finance.cash-flow', 'crm.customers', 'stock.index', 'stock.losses', 'stock.cost-reports', 'orders.report', 'pdv.checkout', 'branches.index', 'reports.sold-items'], true);
        if ($screen && ($problem || $instruction || ! $report)) {
            return $this->guide($screen, $user, $company, $branch, $text, $problem);
        }
        if ($problem && ! preg_match('/\b(vend\w*|fatur\w*|lucro|dre|margem|custos?|perdas?)\b/', $text)) {
            return ['triagem', 'Em qual tela isso aconteceu e o que você tentou fazer? Se apareceu um erro, copie a mensagem sem senhas nem dados do cliente.'];
        }
        if (! $screen && ($instruction || preg_match('/\b(sistema|veddi|modulo|funcionalidade|tela|botao|opcao|painel|aplicativo)\b/', $text))) {
            return ['triagem', 'Qual tarefa você quer realizar e em qual tela está? Se já tentou algum passo, diga onde parou.'];
        }

        return null;
    }

    public function guide(string $screen, User $user, Company $company, Branch $branch, string $text, bool $problem): array
    {
        [$path, , $steps, $checks] = SystemGuide::ITEMS[$screen];
        $links = GuideAccess::links($user, $company, $branch);
        $topic = GuideAccess::topic($screen);
        if (! isset($links[$topic])) {
            $topic = 'ajuda';
        }
        $status = $topic !== 'ajuda' ? app(ModuleDiagnosis::class)->check($screen, $branch, $company, $text) : null;
        if ($screen === 'branches.payments' && $problem) {
            $checks = 'Abra o pedido e confira o status do pagamento. Se o cliente já pagou, confira a transação antes de cobrar novamente. '.$checks;
        }
        $lines = [$path, $status, $problem ? $checks : $steps];
        if ($topic === 'ajuda') {
            $lines[] = 'As opções dependem do seu acesso e dos módulos da filial.';
        }

        return [$topic, implode("\n\n", array_filter($lines))];
    }
}
