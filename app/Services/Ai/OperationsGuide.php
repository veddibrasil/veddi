<?php

namespace App\Services\Ai;

final class OperationsGuide
{
    /** @var array<string, array{string, string, string, string}> Rota, com título, padrão, instruções e diagnóstico. */
    public const ITEMS = [
        'kiosks.counter' => [
            'Loja › Totens › Fila do caixa',
            'fila do caixa|(?:senha|pagamento|receber|pagar|pedido|fila).*totem|totem.*(?:senha|pagamento|caixa|fila)',
            'Procure a senha na Fila do caixa ou em PDV › Mesas / Comandas. Abra o pedido, confira o valor e use “Confirmar pagamento” após receber.',
            'O caixa precisa estar aberto e o pedido só segue para a cozinha após o pagamento. A senha aparece na fila ou já saiu dela?',
        ],
        'kiosks.index' => [
            'Loja › Totens',
            'totem|totens|autoatendimento|pareamento',
            'Escolha “Novo totem” e cadastre o aparelho. Abra o endereço do totem no dispositivo, instale o app e abra-o. No painel, use “Gerar código de pareamento” e digite o código no app.',
            'Confira se o módulo Totem está ativo na filial e se abriu o endereço do totem no aparelho. A dificuldade é gerar o código ou concluir o pareamento?',
        ],
        'pdv.card-reconcile' => [
            'Financeiro › Conciliar maquininha',
            'concili\w*.*(?:maquininha|cartao)|nsu|cobranca sem retorno|(?:maquininha|cartao).*(?:sem retorno|divergencia|cobrou|concili\w*)',
            'Localize a cobrança e compare o valor com o comprovante. Se a máquina aprovou, informe o NSU para conciliar. Descarte apenas se tiver certeza de que não houve cobrança.',
            'Evite cobrar novamente enquanto houver dúvida. A máquina aprovou o valor exato, aprovou outro valor ou não registrou a transação?',
        ],
        'branches.card-terminals' => [
            'Loja › Filiais › Maquininhas',
            'maquininhas?|maquinas? de cartao|terminais? de pagamento|terminal de cartao',
            'Em “Configurar”, abra “Maquininhas”. Confira o PDV da filial, prepare a máquina e salve o CPF ou CNPJ se solicitado. Leia o QR de vínculo na máquina e aguarde a confirmação.',
            'Confira se o PDV está ativo e se o documento cadastrado corresponde à filial. A tela não gera o QR ou fica aguardando após a leitura?',
        ],
        'pdv.service-charges' => [
            'PDV › Taxa de serviço e gorjetas',
            'rateio|gorjetas?|(?:repartir|distribuir|dividir|repassar|repasse).*taxa de servico|taxa de servico e gorjetas',
            'Escolha a filial e, em “Cobrança no PDV”, ative a taxa de serviço ou o couvert, escolha percentual ou valor fixo e salve. Abaixo, ajuste a regra de rateio e a retenção da casa, informe o período, confira a prévia e gere o rascunho antes de fechar o acerto.',
            'Confira se a cobrança está ativa na filial e compare o arrecadado com a retenção e os pesos por função. A cobrança não aparece no pedido do PDV ou o total a distribuir está diferente?',
        ],
        'branches.service-charges' => [
            'Loja › Filiais › Taxa de serviço e couvert',
            'taxas? de servico(?! e gorjetas)|couvert',
            'Em “Configurar”, abra “Taxa de serviço e gorjetas” (ou acesse direto em PDV › Taxa de serviço e gorjetas). Ative a cobrança desejada, escolha percentual ou valor fixo, informe o valor e salve.',
            'A cobrança vale para balcão e mesas do PDV, e apenas a taxa de serviço entra no rateio. Você está conferindo um pedido do PDV ou do cardápio público?',
        ],
        'branches.tables' => [
            'Loja › Filiais › Mesas e comandas',
            '(?:cadastr\w*|configur\w*|gerar|criar|adicionar|imprimir) (?:as |uma |novas? |\d+ )*mesas?|qr(?: code)?.*mesas?|mesas?.*qr|aprovacao do garcom|filiais.*mesas e comandas',
            'Em “Configurar”, escolha “Mesas e comandas”. Informe a quantidade e gere as mesas. Para pedidos por QR, ative a opção, escolha quando exigir aprovação do garçom e salve. Imprima um QR por mesa ou use “Imprimir todos”.',
            'Confirme a filial, o número da mesa e a regra de aprovação. O cliente não consegue abrir o QR ou o envio está aguardando o garçom?',
        ],
        'pdv.report' => [
            'Relatórios › Relatório PDV',
            'relatorio (?:do |de )?(?:pdv|caixa)|fechamentos|(?:consultar|ver|imprimir|reimprimir).*fechamento (?:do |de )?caixa|sessoes de caixa|consumo de funcionarios?',
            'Selecione filial e datas. Confira as vendas por meio de pagamento. Em “Sessões de caixa”, compare esperado, contado e diferença. Use “Imprimir fechamento” na sessão encerrada.',
            'A venda entra pela data da venda e a sessão pela abertura do caixa. O caixa abriu antes do início do período selecionado?',
        ],
        'orders.report' => [
            'Relatórios › Relatório de pedidos',
            'relatorios? (?:dos? |de )?(?:pedidos|vendas|faturamento)|exportar (?:os )?(?:pedidos|vendas)|ticket medio|faturamento',
            'Defina as datas, a filial, o status, o pagamento e o tipo de pedido. Confira receita total e ticket médio. Use “Exportar CSV” para a planilha ou “Exportar PDF” para o documento.',
            'O período considera a data do pedido. Limpe os filtros de status, pagamento e tipo. O pedido que faltava foi criado dentro das datas selecionadas?',
        ],
        'orders.kds' => [
            'Pedidos › Modo TV',
            'kds|modo (?:de )?tv|tela (?:da |de )?(?:cozinha|bar|producao)|painel (?:da |de )?(?:cozinha|bar)|estacao de preparo',
            'Com o perfil da estação, abra o modo TV, use “Ativar e testar som” e escolha “Tela cheia”. Aceite ou inicie o preparo conforme o cartão e use “Marcar pronto” ao concluir.',
            'Confira se os itens pertencem à estação aberta. Faltam cartões na cozinha ou no bar, ou o problema é apenas o som?',
        ],
        'delivery.dispatch' => [
            'Vendas › Despacho',
            'despach\w*|entregador(?:es)?|motoboys?|rotas?|paradas?',
            'Escolha a filial e selecione pedidos de entrega prontos. Confira os endereços ou use “Agrupar pedidos próximos”. Selecione o entregador e clique em “Despachar rota”. Registre cada entrega ou falha e o retorno.',
            'Confira o módulo Entregas da filial e se o pedido está pronto para entrega. Falta o pedido na fila ou o entregador na seleção?',
        ],
        'reservations.index' => [
            'Vendas › Reservas e fila',
            'reservas?|reservar|fila de espera|lista de espera',
            'Selecione a filial e abra “Configurar filial”. Ative reservas ou fila de espera, ajuste os lugares e intervalos e salve. Confirme a reserva ou chame o grupo da fila. Escolha a mesa e use “Sentar”.',
            'Confira a abertura das reservas, a capacidade por faixa e o máximo de pessoas. Falta um horário na página pública ou uma mesa para acomodar o grupo?',
        ],
        'reviews.index' => [
            'Vendas › Avaliações',
            'avaliacoes|avaliacao|tratativas?|nps|estrelas?',
            'Filtre por período, filial e nota. Para acompanhar notas baixas, marque “Só sem tratativa”. Abra “Registrar tratativa”, revise o texto e confirme. O registro é interno e definitivo.',
            'Limpe os filtros e confira o período da avaliação. Ela aparece quando você desmarca “Só sem tratativa”?',
        ],
        'branches.printer' => [
            'Loja › Filiais › Impressoras',
            'impressor\w*|impressao|qz(?: tray)?|bobina|imprimir teste',
            'Em “Configurar”, abra “Impressoras”. Escolha a estação e a conexão. Informe o nome da impressora instalada ou IP e porta de rede. Confira a bobina, salve, abra o QZ Tray e use “Imprimir teste”.',
            'Confira “Este computador” e “Últimas impressões automáticas”. O QZ Tray está conectado e o teste imprime na estação esperada?',
        ],
        'branches.pauses' => [
            'Loja › Filiais › Pausas e feriados',
            'feriados?|^pausas?$|pausas? (?:da |de )?(?:loja|filial)|pausas e feriados|nova pausa|pausar (?:a )?(?:loja|filial)|fechar (?:a )?(?:loja|filial) temporariamente',
            'Em “Configurar”, abra “Pausas e feriados”. Em “Nova pausa”, informe início e término, escolha se repete todo ano e use “Adicionar pausa”. Sem horários, a pausa cobre o dia inteiro.',
            'Uma pausa vale mesmo dentro do horário normal. Há uma pausa anual ou de dia inteiro cobrindo a data em questão?',
        ],
        'branches.delivery' => [
            'Loja › Filiais › Entrega',
            'fretes?|taxa de entrega|raio de atuacao|bairros?|areas? de entrega|pedido minimo|delivery|filiais.*entrega|(?:configurar|ativar|desativar|cadastrar|habilitar) (?:a )?entrega|^entrega$',
            'Em “Configurar”, abra “Entrega” e habilite a oferta no chat. Escolha taxa fixa, bairro, distância ou área no mapa. Cadastre valores e limites, confira o pedido mínimo e salve.',
            'Confira a cobertura do endereço, o mínimo e o limite de frete grátis. O chat não oferece entrega ou calcula uma taxa diferente?',
        ],
        'branches.payments' => [
            'Loja › Filiais › Pagamentos',
            'formas? de pagamento|meios? de pagamento|pagamentos|(?:configurar|habilitar|ativar|aceitar|desativar|cadastrar) (?:o )?(?:pix|pagamento|cartao|dinheiro)',
            'Em “Configurar”, escolha “Pagamentos”. Revise separadamente Chat / cardápio público e PDV. Mantenha ao menos uma forma em cada modalidade e clique em “Salvar pagamentos”.',
            'Confira a modalidade alterada e teste em um pedido novo. A opção falta no chat, no PDV ou ao fechar uma comanda?',
        ],
        'branches.create' => [
            'Loja › Filiais › Nova filial',
            '(?:nov[ao]|criar|cadastrar|adicionar|incluir) (?:uma )?(?:filial|unidade|loja)',
            'Escolha “Nova filial”. Informe o nome, endereço, contato e tempos de preparo e trajeto. Revise os dias e horários de atendimento e use “Criar filial”.',
            'Confira se o plano atingiu o limite de filiais. O botão está indisponível ou aparece uma mensagem ao salvar o cadastro?',
        ],
        'branches.edit' => [
            'Loja › Filiais › Editar filial',
            'horarios?|funcionamento|agendamentos?|preparo padrao|(?:editar|alterar|mudar|atualizar) (?:a |o )?(?:filial|loja|endereco da filial|endereco da loja)',
            'Localize a filial e escolha “Editar”. Confira nome, endereço e prazos. Ajuste os intervalos de funcionamento por dia e, se necessário, os horários de agendamento. Clique em “Salvar alterações”.',
            'Confira se há uma pausa ativa e se o agendamento está habilitado na empresa. O problema ocorre com pedidos imediatos ou agendados?',
        ],
        'pdv.tabs' => [
            'PDV › Mesas / Comandas',
            'mesas?|comandas?|garcom|fechar (?:a )?conta',
            'Toque na mesa e escolha uma comanda ou abra uma nova. Lance os itens e use “Enviar à produção”. Para receber, confira o consumo e escolha “Fechar conta” ou “Fechar mesa”.',
            'Se não houver mesas, confira o cadastro em Filiais › Mesas e comandas. Se o pedido não chegou à cozinha, ainda há itens novos para enviar à produção?',
        ],
        'pdv.checkout' => [
            'PDV › Venda Direta',
            'caixas?|troco|sangrias?|suprimentos?|venda direta|balcao|terminal do pdv',
            'Identifique o terminal e informe o valor de abertura. Sem troco inicial, deixe o valor em branco. Use “Abrir caixa e começar”. Selecione os produtos e confira o pagamento. Para encerrar, use “Fechar caixa”, confira os valores contados e só então “Confirmar fechamento”.',
            'Confira o terminal e a sessão atual. Em caso de diferença, revise sangrias e suprimentos. A dificuldade é abrir o caixa, registrar a venda ou fechar a sessão?',
        ],
        'orders.index' => [
            'Vendas › Pedidos',
            'pedidos?|preparo|cozinha|kanban|fechamento do dia|cupom (?:de |do )?(?:pedido|cozinha|bar|entrega)',
            'Use a lista ou o Kanban e filtre pelo status. Abra o pedido, confira itens e pagamento e avance conforme o preparo. Nos detalhes, use “Imprimir cupom” ou consulte a Nota Fiscal, quando disponível. Para o resumo, volte a Pedidos e escolha “Fechamento do dia (PDF)”.',
            'Limpe os filtros e confira se o pedido aguarda aceite ou pagamento. Ele não aparece na lista ou está parado em uma etapa?',
        ],
        'pdv' => [
            'PDV',
            'pdv|ponto de venda',
            'Escolha “Venda Direta” para balcão, entrega ou pagamento imediato. Para acompanhar o consumo no salão, escolha “Mesas / Comandas” e selecione a mesa.',
            'Confira se o PDV está ativo na filial e se o perfil tem acesso ao tipo de atendimento. Qual opção não aparece?',
        ],
        'branches.index' => [
            'Loja › Filiais',
            'filial|filiais|unidades?|loja',
            'Localize a filial pelo nome e endereço. Use “Editar” para dados e horários ou “Configurar” para entrega, pagamentos, pausas, impressoras e recursos do PDV.',
            'Se aparecer “Minha filial”, confira o vínculo do seu usuário. Falta uma filial na lista ou uma opção de configuração?',
        ],
    ];
}
