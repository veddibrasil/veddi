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

    Para consultar números, pergunte “Quanto vendi ontem?” ou “Qual foi o ticket médio nos últimos 7 dias?”.
    TEXT;

    /** Padrões específicos vêm antes das telas gerais. */
    private const GUIDES = [
        'itens vendidos|produtos mais vendidos' => ['Relatórios › Itens vendidos', 'Escolha a filial e o período. Confira as quantidades por item e compare com o valor vendido.'],
        'relatorio (do |de )?pdv|fechamentos' => ['Relatórios › Relatório PDV', 'Escolha o período. Confira as vendas pela data da venda e os fechamentos pela abertura do caixa.'],
        'relatorio|venda|fatur|ticket' => ['Relatórios › Relatório de pedidos', 'Selecione a filial e o período. Confira os filtros antes de comparar os totais. Para detalhar por produto, abra Itens vendidos. Para consultar aqui, digite “Quanto vendi este mês?”.'],
        'paus.*(produto|item)|indisponivel|esgotado' => ['Cardápio › Pausar produtos', 'Localize o produto na filial correta. Confira a disponibilidade antes de pausar ou reativar o item.'],
        'import.*cardapio' => ['Cardápio › Produtos', 'Abra Importar cardápio, se disponível. Envie uma foto, PDF ou link e revise nomes, categorias e preços antes de confirmar.'],
        'categoria' => ['Cardápio › Categorias', 'Crie a categoria e salve o nome. Em Produtos, abra cada item e escolha essa categoria. Também dá para criar uma categoria pelo botão + no cadastro do produto.'],
        'cupom|cupons|desconto' => ['Cardápio › Cupons', 'Crie um cupom, defina o código e o desconto. Confira os limites de uso e a validade antes de divulgar.'],
        'produto|cardapio|preco|item|adicional' => ['Cardápio › Produtos', 'Para cadastrar, escolha Novo produto. Informe nome, categoria e preço. Se faltar a categoria, use o botão +. Confira a disponibilidade e salve. Para editar, abra o produto existente.'],
        'fluxo de caixa|dre|financeir|contas|recebiveis|lucro' => ['Financeiro', 'Abra Contas a pagar para despesas ou Contas a receber para entradas previstas. Confira entradas e saídas em Fluxo de caixa. Para analisar o resultado, abra DRE e selecione o período.'],
        'fech.*caixa|encerr.*caixa' => ['PDV', 'Abra o fechamento do caixa em uso. Confira os valores por forma de pagamento e o dinheiro contado antes de confirmar. Consulte o fechamento em Relatórios › Relatório PDV.'],
        'caixa|pdv|terminal' => ['PDV › Abrir caixa', 'Identifique o terminal e informe o valor de abertura. Sem troco inicial, deixe o valor em branco. Selecione “Abrir caixa e começar”.'],
        'mesa|comanda' => ['Loja › Filiais › Mesas e comandas', 'Abra a filial com PDV e configure as mesas. No atendimento, abra Mesas / Comandas e escolha a mesa antes de lançar os itens.'],
        'despacho|entregador|rota' => ['Vendas › Despacho', 'Confira os pedidos prontos para entrega, os endereços e o entregador antes de iniciar a rota.'],
        'reserva|fila' => ['Vendas › Reservas e fila', 'Confira a filial, a data e o número de pessoas. Localize a reserva ou consulte a fila antes de acomodar o grupo.'],
        'pedido|cozinha|preparo' => ['Vendas › Pedidos', 'Confira a filial e filtre pelo status. Abra o pedido e revise itens, observações e pagamento. Atualize a etapa conforme o preparo e a entrega.'],
        'perda|estoque|insumo|cmv|fornecedor' => ['Estoque', 'Confira o cadastro em Itens ou Produtos. Use Entradas para compras, Perdas para descartes e Contagem para conferir o saldo físico. Consulte o histórico em Extrato e o CMV em Relatórios de custo.'],
        'usuario|equipe|funcionario|permiss|acesso' => ['Equipe › Usuários', 'Abra ou cadastre o usuário. Confira a filial e o tipo de usuário antes de salvar. Para revisar permissões de um perfil, abra Equipe › Tipos de Usuário.'],
        'cliente|crm' => ['Vendas › Clientes', 'Localize o cliente e abra seu cadastro para conferir o histórico. Para consultar recorrência aqui, pergunte “Quantos clientes voltaram este mês?”.'],
        'avaliac' => ['Vendas › Avaliações', 'Localize a avaliação e confira a nota e o comentário junto com os dados do pedido.'],
        'nota fiscal|notas fiscais|nfe|nfce|fiscal' => ['Fiscal', 'Confira o cadastro em Dados fiscais e consulte os documentos em Notas Fiscais. Verifique o status antes de repetir uma emissão.'],
        'whats' => ['Loja › WhatsApp', 'Confira o número e o estado da conexão. Siga as instruções da tela para conectar e verifique o status ao terminar.'],
        'impress|imprimir' => ['Loja › Filiais › Impressoras', 'Escolha a filial que recebe os pedidos. Confira a impressora configurada e a conexão no computador que executa a impressão.'],
        'entrega|frete|bairro|delivery' => ['Loja › Filiais › Entrega', 'Escolha a filial, revise a área atendida e as taxas. Salve e confira o frete usando um endereço da região.'],
        'pagamento|pix|cartao' => ['Loja › Filiais › Pagamentos', 'Escolha a filial, confira os meios de pagamento disponíveis e salve. Para terminais do PDV, confira também Maquininhas.'],
        'feriado|pausa|fechar a loja' => ['Loja › Filiais › Pausas e feriados', 'Escolha a filial e registre o intervalo de pausa. Confira a data e a hora de retorno antes de salvar.'],
        'horario|filial|filiais|loja' => ['Loja › Filiais › Dados e horários', 'Abra a filial, confira os dados e os períodos de atendimento de cada dia. Salve as alterações. Para exceções, use Pausas e feriados.'],
    ];

    /** Recebe o mesmo texto normalizado dos relatórios. */
    public static function answer(string $text): ?string
    {
        if (! preg_match('/\b(ajuda|ajude|guia|tutorial|passo a passo|onde|como (?!foi|foram|esta|vao|vai|andam|ficou|vendi)|cadastr\w*|configur\w*|edit\w*|alterar|criar|abrir|fechar|pausar|imprimir|importar|adicionar|ativar|desativar|usar|registrar|cancelar|acessar|nao consigo)\b/', $text)) {
            return null;
        }

        if ($guide = self::lookup($text)) {
            return $guide;
        }

        return preg_match('/^(ajuda|guia|tutorial|como (usar |funciona |mexer n)(o )?(sistema|veddi)|preciso de ajuda|me ajude)$/', $text)
            ? self::INDEX
            : 'Qual tarefa você quer realizar e em qual tela está? Se já tentou algum passo, diga onde parou.';
    }

    public static function lookup(string $text): ?string
    {
        foreach (self::GUIDES as $pattern => [$path, $steps]) {
            if (preg_match('/\b('.$pattern.')/', $text)) {
                return $path."\n".$steps."\n\nAs opções dependem do seu acesso e dos módulos da filial.";
            }
        }

        return null;
    }
}
