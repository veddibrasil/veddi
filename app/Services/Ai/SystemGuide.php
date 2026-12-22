<?php

namespace App\Services\Ai;

/** Instruções públicas do painel. Nenhuma consulta a dados da loja ou ao modelo. */
final class SystemGuide
{
    private const INDEX = <<<'TEXT'
    Por onde começar
    1. Em Loja › Filiais, confira horários, entrega e pagamentos.
    2. Em Cardápio, crie categorias e produtos.
    3. Acompanhe a operação em Vendas › Pedidos e confira o resultado em Relatórios › Relatório de pedidos.

    Para ver um passo a passo, digite “ajuda” e o assunto.
    • Cardápio, produto, categoria, pausa ou cupom
    • Caixa, PDV, mesa, pedido, despacho ou reserva
    • Filial, horário, feriado, entrega, pagamento ou impressora
    • Equipe, clientes, avaliações, WhatsApp ou nota fiscal
    • Estoque, perdas, financeiro, DRE, itens vendidos ou vendas

    • iFood, Keeta, 99Food, API, totens e maquininhas
    • Contas, conciliação, repasses, impostos, contador e assinatura
    • Campanhas, ficha técnica, escala, permissões e dados da empresa

    Para consultar números, pergunte “Quanto vendi ontem?” ou “Qual foi o ticket médio nos últimos 7 dias?”.
    TEXT;

    public const ITEMS = [
        'orders.cancel' => ['Vendas › Cancelar ou recusar pedido', 'cancelar (?:um |o )?pedido|recusar (?:um |o )?pedido|reembolso|estorno (?:do|de) pedido',
            'Em Pedidos, localize o pedido e confira o status. Use Recusar pedido ou Cancelar pedido, conforme a etapa. Informe o motivo e revise antes de confirmar. Confira o pagamento e o reembolso separadamente.',
            'Confira a etapa, a permissão para alterar pedidos e o canal de origem. Em qual etapa está? Se houve cobrança, confira o estado do reembolso antes de repetir a operação.'],
        'pdv.split' => ['PDV › Dividir a conta', 'dividir (?:a |o |uma )?(?:conta|comanda|pagamento|mesa)|divisao por consumo|pagar separado|pagamento parcial|receber por consumo|mesa inteira',
            'Abra a comanda e use Receber e fechar. Em Escolher produtos, marque itens, quantidades e pessoas. Para cobrar parte do saldo, use Receber e manter aberta. Para reunir comandas, escolha Mesa inteira.',
            'Confira o saldo e os pagamentos já registrados. Para informar apenas uma parte do total, use Informar valor. Falta um item ou o saldo está diferente?'],
        'products.options' => ['Cardápio › Adicionais e complementos', 'adicionais|adicional|complementos?|grupo de opcoes|sabores?',
            'Abra o produto, revise os grupos de opções e cadastre as escolhas e os preços. Confira os limites de seleção antes de salvar. Teste a escolha pelo cardápio.',
            'Confira se o grupo está no produto correto e se há opções disponíveis suficientes para o mínimo exigido. O grupo não aparece ou não permite concluir?'],
    ] + BackOfficeGuide::ITEMS + StoreGuide::ITEMS + OperationsGuide::ITEMS + [
        'profile.edit' => ['Meu perfil', 'meu perfil|meu email|minha conta|foto de perfil', 'Abra o menu do usuário e edite o perfil. Confira os dados e salve.', 'Confira a confirmação do e-mail. Qual campo não conseguiu atualizar?'],
        'appearance.edit' => ['Aparência', 'tema escuro|modo escuro|aparencia|tema claro', 'No menu do usuário, abra Aparência e escolha o tema.', 'Confira se a opção acompanha o tema do sistema. Em qual dispositivo ocorreu?'],
        'user-password.edit' => ['Senha', 'senha|login|entrar no sistema', 'Para trocar a senha, abra as configurações pessoais. Se perdeu o acesso, use a recuperação na tela de login. Nunca envie sua senha aqui.', 'Use a recuperação na tela de login e confira a caixa de spam. Não envie senhas ou códigos aqui.'],
        'two-factor.show' => ['Autenticação em dois fatores', 'dois fatores|duas etapas|2fa|autenticador|codigos de recuperacao', 'Nas configurações pessoais, abra a autenticação em dois fatores. Configure o aplicativo e guarde os códigos de recuperação em local seguro.', 'Confira o relógio do aparelho. Se perdeu o acesso, use um código de recuperação. Nunca informe códigos no chat.'],
        'driver.home' => ['App do entregador', 'app do entregador|aplicativo do entregador', 'Entre com o perfil de entrega, confira a rota atribuída e abra a próxima parada. Confirme a entrega somente após a conclusão.', 'Confira se a rota foi atribuída ao entregador correto e se a parada segue pendente.'],
        'public.store' => ['Cardápio público', 'chat da loja|cardapio publico|loja online|pedido online|acompanhar pedido', 'Abra o link público da loja, escolha a filial, adicione os itens e confira a forma de recebimento. Após confirmar, acompanhe o estado do pedido no chat.', 'Confira o horário, a filial, o endereço e o pagamento. Em qual etapa o cliente parou?'],
        'search' => ['Busca do painel', 'ctrl ?k|atalhos?|busca do painel|pesquisar no sistema', 'Use Ctrl+K para buscar telas, produtos ou pedidos. Digite o nome da tela ou o número do pedido e escolha um resultado.', 'Confira o perfil, a filial e o termo da busca. O que está procurando?'],
    ];

    public const SEARCH_TERMS = [
        'branches.payments' => 'pix cartão dinheiro crédito débito',
        'branches.delivery' => 'frete bairro mapa taxa',
        'branches.card-terminals' => 'maquininha terminal cartão',
        'pdv.checkout' => 'abrir fechar caixa sangria troco',
        'pdv.tabs' => 'garçom salão',
        'orders.cancel' => 'estorno devolução reembolso',
        'settings.api' => 'webhook credenciais',
        'stock.counts' => 'inventário',
        'fiscal.notes' => 'NFC-e NF-e XML DANFE',
        'fiscal.config' => 'certificado',
        'finance.reconciliation' => 'extrato OFX',
        'stock.cost-reports' => 'CMV',
        'orders.kds' => 'cozinha bar KDS',
        'delivery.dispatch' => 'motoboy entregador rota',
        'billing' => 'plano mensalidade',
        'users.index' => 'permissões funcionário',
        'branches.printer' => 'QZ Tray USB bobina',
    ];

    public static function home(string $text): ?string
    {
        return preg_match('/^(ajuda|guia|tutorial|manual|como (usar |funciona |mexer n)(o )?(sistema|veddi)|preciso de ajuda|me ajude|quais (os )?modulos|o que voce faz)$/', $text)
            ? self::INDEX : null;
    }

    public static function instruction(string $text): bool
    {
        return (bool) preg_match('/\b(ajuda|ajude|guia|tutorial|passo a passo|onde|como (?!foi|foram|esta|vao|vai|andam|ficou|vendi)|cadastr\w*|configur\w*|editar|alterar|criar|abrir|fechar|pausar|imprimir|importar|exportar|baixar|adicionar|ativar|desativar|usar|registrar|cancelar|acessar|emitir|lancar|ajustar|corrigir|excluir|integrar|vincular|estornar|dividir|gerar|conectar|habilitar|desbloquear|reabrir|conciliar|salvar|instalar|o que e|para que serve)\b/', $text);
    }

    /** O nome de uma função específica tem precedência sobre um módulo genérico. */
    public static function screen(string $text): ?string
    {
        $special = [
            'branches.payments' => 'pix|formas? de pagamento|meios? de pagamento|pagamentos?|cartao',
            'branches.delivery' => 'entrega|delivery|endereco',
            'orders.report' => 'vendas?|relatorios?|ticket',
            'users.index' => 'permissoes|permissao|sem acesso|acesso negado',
            'fiscal.notes' => 'fiscal|nota rejeitada',
            'kiosks.index' => 'totem|totens',
            'pdv.checkout' => 'abrir (o )?caixa|fechar (o )?caixa',
            'branches.printer' => 'impressora|impressao',
        ];
        $best = null;
        $score = 0;
        foreach (self::ITEMS as $screen => [$path, $pattern]) {
            $title = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii($path));
            if ($text === $title || $text === 'ajuda '.$title) {
                return $screen;
            }
            if (preg_match('~\b(?:'.$pattern.')\b~', $text, $match)) {
                $weight = strlen($match[0]);
                if (in_array($screen, ['users.index', 'orders.index', 'branches.index', 'products.index', 'crm.customers', 'stock.index', 'finance.dashboard', 'pdv', 'dashboard', 'settings', 'integrations.index'], true)) {
                    $weight = 1;
                }
                if ($weight > $score) {
                    $best = $screen;
                    $score = $weight;
                }
            }
        }
        // A plataforma identifica o canal, exceto quando a pergunta é sobre repasses.
        if ($best !== 'finance.marketplace-settlements' && preg_match('/\b(i ?food|99 ?food|keeta|whats\w*|zap|webhooks?|api)\b/', $text, $channel)) {
            return match (str_replace(' ', '', $channel[1])) {
                'ifood' => 'settings.ifood',
                '99food' => 'settings.99food',
                'keeta' => 'settings.keeta',
                'webhook', 'webhooks', 'api' => 'settings.api',
                default => 'settings.whatsapp',
            };
        }
        foreach ($special as $screen => $pattern) {
            if (preg_match('~\b(?:'.$pattern.')\b~', $text) && $score < 2) {
                return $screen;
            }
        }

        return $best;
    }
}
