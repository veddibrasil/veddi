@php
    // Ordem por dependência: cada passo usa o que foi cadastrado antes.
    $steps = [
        [
            'title' => 'Dados da empresa',
            'where' => 'Loja › Empresa',
            'link' => 'configuracoes',
            'required' => ['Nome da empresa', 'Prefixo dos pedidos'],
            'optional' => ['E-mail da empresa (necessário para receber pagamentos online pela Vindi)', 'Logo', 'Cores e destaques do chat (planos pagos)', 'Slogan e texto do rodapé', 'Pixels de rastreamento', 'Prazo para aceite e agendamento de pedidos'],
            'warning' => 'Sem o e-mail da conta Vindi, o repasse dos pagamentos online fica retido. O endereço do link da loja é o escolhido no cadastro.',
        ],
        [
            'title' => 'Completar a filial',
            'where' => 'Loja › Filiais › Editar',
            'link' => 'filiais',
            'required' => ['Nome da filial', 'CEP, rua, cidade e UF', 'Dias de funcionamento com horário de abertura e fechamento'],
            'optional' => ['Telefone (obrigatório para Pix no totem)', 'Número, bairro e complemento', 'Iniciais dos pedidos da filial'],
            'warning' => 'O cadastro inicial cria a filial só com nome e telefone. Endereço, cidade, UF e CEP precisam ser preenchidos aqui; sem CEP o cliente não consegue pagar retirada com PIX ou cartão. Em loja nova, a filial só recebe pedidos pelo chat depois que o endereço e os horários forem salvos.',
        ],
        [
            'title' => 'Entrega',
            'where' => 'Filiais › Configurar › Entrega',
            'link' => 'filiais',
            'required' => ['Tipo de taxa: fixa, por bairro, por distância ou por área no mapa', 'Valores de frete do tipo escolhido', 'Local da filial no mapa (distância e área)'],
            'optional' => ['Pedido mínimo', 'Frete grátis acima de um valor', 'Raio de atendimento'],
            'warning' => 'A entrega só aparece no chat depois de salvar um frete ativo. Não faz entrega? Desligue "Sim, oferecer entrega no chat". Entrega grátis: taxa fixa R$ 0,00.',
        ],
        [
            'title' => 'Formas de pagamento',
            'where' => 'Filiais › Configurar › Pagamentos',
            'link' => 'funcionamento',
            'required' => ['Ao menos uma forma para cada modalidade: entrega e retirada no chat; entrega, retirada, balcão e mesa no PDV'],
            'optional' => ['Consumo de funcionário (só no balcão, vem desligado)'],
            'warning' => 'Enquanto você não salvar essa tela, todas as formas ficam ligadas, inclusive pagar ao receber.',
        ],
        [
            'title' => 'Categorias',
            'where' => 'Cardápio › Categorias',
            'link' => 'cardapio',
            'required' => ['Nome da categoria'],
            'optional' => ['Estação (cozinha ou bar)', 'Ordem de exibição'],
            'warning' => null,
        ],
        [
            'title' => 'Produtos',
            'where' => 'Cardápio › Produtos',
            'link' => 'cardapio',
            'required' => ['Categoria', 'Nome', 'Preço (maior que zero)', 'Filiais onde é vendido', 'Produto ativo e "Disponível no Delivery" para aparecer no chat'],
            'optional' => ['Foto e descrição', 'Grupos de opções', 'Preço promocional', 'Canais: PDV, totem, iFood, 99Food, Keeta', 'Dados fiscais'],
            'warning' => 'Produto sem filial marcada não aparece para o cliente.',
        ],
        [
            'title' => 'Estoque (se você controla)',
            'where' => 'Estoque › Estoque',
            'link' => 'estoque',
            'required' => ['Ligar o controle por produto e filial (revenda) ou ativar o Estoque Geral para insumos'],
            'optional' => ['Quantidade mínima para alerta', 'Fichas técnicas, leitor de código de barras (GTIN), XML/MD-e de NF-e, lista de compras e CMV (Estoque Geral)'],
            'warning' => null,
        ],
        [
            'title' => 'Impressora',
            'where' => 'Filiais › Configurar › Impressoras',
            'link' => 'impressora',
            'required' => ['Estação (geral, cozinha, bar ou entrega)', 'Conexão: rede (IP e porta) ou USB (nome da impressora)', 'Largura do papel (58 ou 80 mm)', 'QZ Tray instalado no computador que imprime'],
            'optional' => ['Impressão automática', 'Imprimir nota fiscal nesta impressora'],
            'warning' => null,
        ],
        [
            'title' => 'Equipe',
            'where' => 'Equipe › Usuários',
            'link' => 'usuarios',
            'required' => ['Nome, e-mail, senha (mínimo 8) e tipo de usuário', 'Filial, para quem trabalha em uma só'],
            'optional' => ['Tipos de usuário personalizados', 'Permissões individuais'],
            'warning' => 'Cada pessoa deve ter o próprio login: o histórico dos pedidos registra quem fez cada ação.',
        ],
        [
            'title' => 'Nota fiscal (se você emite)',
            'where' => 'Fiscal › Dados fiscais',
            'link' => 'fiscal',
            'required' => ['Módulo Fiscal ativo', 'Razão social e CNPJ da filial', 'Inscrição Estadual e regime tributário', 'Certificado digital A1 (.pfx ou .p12) e senha', 'CSC e ID do token CSC (NFC-e)', 'Série e ambiente', 'NCM, CFOP, situação de ICMS e origem nos produtos'],
            'optional' => ['Emissão automática de NFC-e', 'Inscrição Municipal'],
            'warning' => 'A filial também precisa estar credenciada na SEFAZ do seu estado para emitir NFC-e. Confirme com o seu contador.',
        ],
        [
            'title' => 'Pedido de teste e abertura',
            'where' => 'Link público /{slug}',
            'link' => 'chat-pedidos',
            'required' => ['Fazer um pedido de entrega e um de retirada', 'Conferir frete, formas de pagamento e total', 'Aceitar o pedido no painel e levar até "Entregue"', 'Imprimir o comprovante'],
            'optional' => ['Pedido de teste no PDV com abertura e fechamento de caixa'],
            'warning' => 'Depois do teste, divulgue o link da loja.',
        ],
    ];
@endphp

<x-docs.section id="primeiros-passos" title="Primeiros passos" icon="rocket-launch"
    subtitle="O que cadastrar, em que ordem, para deixar a loja pronta para vender">
    <div class="info-box-blue">
        <p class="text-sm text-blue-800">O painel tem um guia passo a passo com estes itens em <strong>/admin/primeiros-passos</strong> (só para o administrador). Ele abre no primeiro acesso, mostra o que falta e aparece no menu (<strong>Primeiros passos</strong>) e no cartão <strong>Configure sua conta</strong> do Dashboard enquanto houver passos obrigatórios pendentes — depois que tudo obrigatório é concluído, o atalho some sozinho para deixar o painel limpo. No computador o menu lateral fica recolhido no guia (botão <strong>Mostrar menu</strong>). Os itens que não impedem de vender ficam juntos em <strong>Ajustes opcionais</strong>. O item <strong>Módulos extras</strong> explica PDV, Garçom, Nota fiscal, Totem e Estoque Geral, com preço e exemplo; nada é cobrado sem confirmar em Assinatura. Com os obrigatórios prontos, o guia termina na tela <strong>Sua loja está pronta</strong>, com o link da loja e o que dá para acrescentar.</p>
    </div>

    <ol class="space-y-3">
        @foreach ($steps as $step)
            <li class="info-box">
                <div class="flex gap-3 items-start">
                    <span class="step-num">{{ $loop->iteration }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold text-sm text-zinc-800">
                            <a href="#{{ $step['link'] }}" class="hover:text-purple-700 underline decoration-purple-200">{{ $step['title'] }}</a>
                        </p>
                        <p class="text-xs text-zinc-500 mt-0.5">{{ $step['where'] }}</p>
                        <div class="grid sm:grid-cols-2 gap-3 mt-2">
                            <div>
                                <p class="text-xs font-bold text-zinc-700 uppercase tracking-wide mb-1">Preencha</p>
                                <ul class="list">
                                    @foreach ($step['required'] as $field)
                                        <li>{{ $field }}</li>
                                    @endforeach
                                </ul>
                            </div>
                            @if ($step['optional'])
                                <div>
                                    <p class="text-xs font-bold text-zinc-500 uppercase tracking-wide mb-1">Opcional</p>
                                    <ul class="list">
                                        @foreach ($step['optional'] as $field)
                                            <li>{{ $field }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>
                        @if ($step['warning'])
                            <p class="text-xs text-amber-700 mt-2"><strong>Atenção:</strong> {{ $step['warning'] }}</p>
                        @endif
                    </div>
                </div>
            </li>
        @endforeach
    </ol>
    <x-docs.media file="primeiros-passos.mp4" alt="Vídeo do guia de primeiros passos" />
</x-docs.section>

<x-docs.section id="mapa-do-menu" title="Onde fica cada coisa" icon="map" subtitle="Menu lateral do painel e para que serve cada item">
    <p class="text-sm text-zinc-600">Use <strong>Ctrl+K</strong> no painel para procurar uma tela. Os itens variam conforme o perfil, a filial e os módulos ativos. Se aparecer <strong>Primeiros passos</strong> abaixo do Dashboard, abra o guia para acompanhar o que falta configurar.</p>
    <p class="text-sm text-zinc-600">Consulte <strong>Novidades</strong> para acompanhar mudanças no painel. Se a <strong>Veddi IA</strong> estiver disponível, escolha uma filial ativa e use a busca de guias ou escreva sua pergunta.</p>
    <div class="overflow-x-auto">
        <table class="w-full text-sm border-collapse">
            <thead>
                <tr class="text-left border-b border-zinc-200">
                    <th class="pb-2 pr-4 font-semibold text-zinc-700">Menu</th>
                    <th class="pb-2 pr-4 font-semibold text-zinc-700">Item</th>
                    <th class="pb-2 font-semibold text-zinc-700">Use quando quiser</th>
                </tr>
            </thead>
            <tbody class="text-zinc-600 divide-y divide-zinc-100">
                @foreach ([
                    ['Início', 'Dashboard', 'ver o resumo do dia', 'painel-admin'],
                    ['Vendas', 'Pedidos', 'aceitar, acompanhar e cancelar pedidos', 'painel-admin'],
                    ['Vendas', 'Despacho', 'atribuir entregas e acompanhar saídas', 'despacho'],
                    ['Vendas', 'Avaliações e Clientes', 'consultar avaliações e o histórico de compras', 'clientes'],
                    ['Vendas', 'Reservas e fila', 'organizar o salão', 'salao'],
                    ['Relatórios', 'Relatório de pedidos', 'filtrar vendas e exportar CSV ou PDF', 'relatorios'],
                    ['Relatórios', 'Itens vendidos', 'saber o que mais e o que menos vende', 'relatorios'],
                    ['Relatórios', 'Relatório PDV', 'conferir o caixa', 'pdv'],
                    ['Relatórios', 'Funil do chat e Engenharia de cardápio', 'analisar conversão, popularidade e margem', 'relatorios'],
                    ['PDV', 'PDV', 'vender no balcão, mesa ou comanda', 'pdv'],
                    ['Loja', 'Filiais (ou Minha filial para gerente)', 'endereço, horário, entrega, pagamentos, impressoras, maquininhas, mesas e pausas', 'filiais'],
                    ['Cardápio', 'Categorias, Produtos', 'montar o cardápio e fichas técnicas', 'cardapio'],
                    ['Cardápio', 'Importar cardápio', 'revisar produtos antes de cadastrar em lote', 'importacao'],
                    ['Cardápio', 'Pausar produtos', 'tirar um item de venda na filial sem excluir', 'pausar-produtos'],
                    ['Cardápio', 'Cupons', 'criar promoções', 'cupons'],
                    ['Estoque', 'Estoque', 'controlar produtos de revenda ou gerir insumos, fornecedores, entradas, NF-e, compras, contagem, perdas e extrato (Estoque Geral)', 'estoque-insumos'],
                    ['Estoque', 'Relatórios de custo', 'acompanhar consumo, perdas, margem por produto e CMV (Estoque Geral)', 'relatorios'],
                    ['Fiscal', 'Controle de notas, Notas Fiscais, Tributação em lote, Dados fiscais', 'emitir, consultar, exportar e configurar notas', 'fiscal'],
                    ['Equipe', 'Usuários, Tipos de Usuário', 'dar e retirar acesso', 'usuarios'],
                    ['Equipe', 'Escalas da equipe', 'organizar turnos', 'escalas'],
                    ['Financeiro', 'Visão geral, Dia a dia, Bancos, Resultados, Impostos e contador, Configuração', 'acompanhar contas, conciliar extratos e fechar o mês', 'financeiro'],
                    ['Financeiro', 'Assinatura', 'trocar de plano e ligar módulos', 'faturamento'],
                    ['Financeiro', 'Carteira', 'conferir o que você tem a receber', 'carteira'],
                    ['Financeiro', 'Conciliar maquininha', 'resolver cobranças sem retorno, divergentes ou incompletas (mostra contador de pendências)', 'maquininha'],
                    ['Loja', 'Empresa', 'identidade, e-mail de repasse, aceite e agendamento', 'configuracoes'],
                    ['Loja', 'Integrações', 'conectar marketplaces e consultar a API de pedidos', 'integracoes'],
                    ['Loja', 'WhatsApp', 'conectar o número da loja', 'whatsapp'],
                    ['Loja', 'Totens', 'cadastrar autoatendimento', 'totem'],
                ] as [$menu, $item, $use, $anchor])
                    <tr>
                        <td class="py-2 pr-4 font-medium text-zinc-700">{{ $menu }}</td>
                        <td class="py-2 pr-4"><a href="#{{ $anchor }}" class="max-sm:inline-block max-sm:py-3 text-purple-700 underline">{{ $item }}</a></td>
                        <td class="py-2">{{ $use }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="info-box-amber">
        <p class="text-xs text-amber-700"><strong>Não achou um item?</strong> O menu mostra só o que o seu usuário pode acessar e o que a empresa tem ativo. PDV, Fiscal e Totens aparecem com o módulo contratado; Integrações aparece em planos pagos ou com algum módulo. Veja <a href="#usuarios" class="underline">Usuários &amp; Papéis</a> e <a href="#faturamento" class="underline">Assinatura e módulos</a>.</p>
    </div>
    <div class="info-box">
        <p class="sub-title">No topo e no rodapé do menu</p>
        <ul class="list">
            <li><strong>Seletor de empresa:</strong> aparece no topo do menu quando seu usuário tem acesso a mais de uma empresa, permitindo trocar sem sair da conta</li>
            <li><strong>Sino:</strong> avisos de pedidos novos, estoque baixo ou negativo, sugestões de venda e problemas de integração</li>
            <li><strong>Suporte via WhatsApp:</strong> atalho no rodapé do menu lateral para administradores e gerentes falarem com a equipe Veddi</li>
            <li><strong>Tema:</strong> claro, escuro ou o do aparelho</li>
            <li><strong>Seu nome:</strong> Minha conta (dados, senha e verificação em duas etapas) e Sair</li>
        </ul>
    </div>
    <x-docs.demo name="mapa-do-menu" alt="Busca do painel aberta com atalhos para as telas da loja" guide="Encontrar Clientes pela busca do painel" />
</x-docs.section>
