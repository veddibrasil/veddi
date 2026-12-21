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
        $printer = preg_match('/\b(impress\w*|impresora\w*|inpress\w*|imprim\w*|imprensora\w*|qz|bobina|reimprim\w*)\b/', $text)
            || preg_match('/\b(via|papel|cupom|comanda)\b.*\b(nao (esta )?sai\w*|saiu duas vezes|sai em branco)\b/', $text)
            || preg_match('/\bnao (esta )?sai\w* (o |a )?(papel|cupom|comanda|via)\b/', $text);
        if ($printer) {
            if (! self::canInspect($user, $company, $branch)) {
                return ['ajuda', 'Não tenho acesso ao monitor de impressão com seu perfil. Confira papel, energia e conexão. Abra o QZ Tray no computador da impressora e mantenha o PDV ou a fila da estação aberta. Peça ao responsável pela filial para conferir a fila e usar “Imprimir teste”.'];
            }

            if (! $problem && preg_match('/\b(cadastrar|configurar|instalar|adicionar|editar)\b/', $text)) {
                return ['impressao', "Loja › Filiais › Impressoras\nAbra a filial {$branch->name}, escolha a estação e o tipo de conexão. Para USB, copie o nome exato da impressora instalada. Para rede, informe o IP e a porta. Confira a largura da bobina e a impressão automática. Salve, abra o QZ Tray e use “Imprimir teste”."];
            }

            return ['impressao', app(PrinterDiagnosis::class)->answer($branch, $text)];
        }

        $store = preg_match('/\b(loja|filial|estabelecimento|restaurante|delivery|cardapio)\b/', $text);
        if (($store && preg_match('/\b(abert\w*|fechad\w*|funcionando|online|offline|aceitando pedidos|pausad\w*|nao abre|nao abriu)\b/', $text))
            || preg_match('/\b(nao (estou |estao |esta )?(receb\w*|cheg\w*|entr\w*) (mais |os |nenhum )?pedidos?|pedidos? nao (estao |esta )?(cheg\w*|entr\w*))\b/', $text)) {
            if (! self::canInspect($user, $company, $branch)) {
                return ['ajuda', 'Peça ao administrador para conferir os horários e as pausas da filial. Em Vendas › Pedidos, limpe os filtros e confira o canal de origem.'];
            }

            $state = match (true) {
                $branch->isPaused() => 'Há uma pausa ativa. Confira a data e a hora de retorno em Pausas e feriados.',
                ! $branch->isOpenNow() => 'A filial está fora do horário de atendimento. Confira os dias habilitados e os horários em Dados e horários.',
                default => 'O horário permite pedidos agora e não há pausa ativa. Se os pedidos não aparecem, limpe os filtros em Vendas › Pedidos e confira se o problema ocorre no chat da loja ou em um canal integrado.',
            };

            return ['funcionamento', "Loja › Filiais\n{$branch->name} · ".now()->format('d/m H:i')."\n".$state];
        }

        $metric = preg_match('/\b(quant[oa]s?|quais|total|percentual|taxa de|mais vendid\w*|sem (vendas|pedidos|movimento|estoque)|(nao|nunca) (vend\w*|tiveram vendas|compr\w*|voltar\w*))\b/', $text);
        if ($problem && ! $metric) {
            foreach (self::ISSUES as $pattern => $reply) {
                if (preg_match('/\b('.$pattern.')/', $text)) {
                    return ['ajuda', $reply];
                }
            }

            if (! preg_match('/\b(vend\w*|fatur\w*|lucro|dre|margem|custos?|perdas?)\b/', $text)) {
                return ['triagem', 'Em qual tela isso aconteceu e o que você tentou fazer? Se apareceu um erro, copie a mensagem sem senhas nem dados do cliente.'];
            }
        }

        return null;
    }

    private const ISSUES = [
        'senha|login|entrar no sistema' => 'Se esqueceu a senha, use a recuperação na tela de login. Se já entrou e falta uma tela, peça ao administrador para conferir sua filial e suas permissões em Equipe › Usuários. Não envie senhas ou códigos aqui.',
        'permiss|acesso negado|sem acesso' => "Equipe › Usuários\nPeça ao administrador para conferir sua filial, seu tipo de usuário e a permissão da tela. Qual opção você tentou abrir?",
        'pix|pagamento|cartao|maquininha|cobranca' => "Vendas › Pedidos\nAbra o pedido e confira o status do pagamento. Se o cliente já pagou, confira o registro da transação antes de cobrar novamente. O problema é na geração da cobrança, na confirmação ou na forma de pagamento disponível?",
        'cupom|desconto' => "Cardápio › Cupons\nConfira o código, a validade, o limite de usos e as condições do pedido. O cupom não aparece ou aparece uma mensagem ao aplicar?",
        'produto|item|cardapio|categoria|preco' => "Cardápio › Produtos\nConfira se o produto e a categoria estão ativos e se o item está disponível na filial correta. Verifique também Cardápio › Pausar produtos. O item sumiu do PDV, da loja online ou dos dois?",
        'whats|notificacao' => 'Confira se o problema ocorre em todos os pedidos ou apenas em uma etapa. Verifique a conexão do WhatsApp e o envio de notificações com o administrador. Qual mensagem deixou de chegar?',
        'frete|entrega|bairro|endereco' => "Loja › Filiais › Entrega\nConfira a filial, a área atendida e as taxas. O endereço está fora da área, a taxa está incorreta ou a entrega não aparece?",
        'caixa|pdv|terminal' => "PDV\nConfira a filial, o terminal e se há um caixa aberto. Em qual etapa ocorre o erro, na abertura, na venda ou no fechamento?",
        'nota fiscal|nfce|nfe|fiscal' => "Fiscal › Notas Fiscais\nConfira o status e o motivo da rejeição antes de tentar emitir novamente. Qual código aparece na tela? Não envie dados do cliente.",
        'pedido' => "Vendas › Pedidos\nConfira a filial, o canal e os filtros de status. O pedido não aparece, está aguardando aceite ou não muda de etapa?",
    ];
}
