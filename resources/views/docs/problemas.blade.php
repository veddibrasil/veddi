@php
    $faq = [
        'Loja e cardápio' => [
            'O PDV abre sem nenhum produto' => 'Produtos cadastrados antes de ativar o módulo PDV ficam fora dele. Edite cada um e marque "Disponível no PDV". Confira também se a filial está marcada no produto.',
            'Não aparece a opção de entrega no chat' => 'A filial está marcada como sem entrega ou ainda não tem frete configurado e ativo. Revise em Filiais › Configurar › Entrega e salve.',
            'A loja aparece fechada para o cliente' => 'Confira se a filial está ativa, se hoje está marcado como dia de funcionamento, se o horário atual está dentro do informado e se não há pausa ou feriado cadastrado.',
            'Um produto não aparece no chat ou pausou sozinho' => 'Verifique: produto ativo, "Disponível no Delivery" marcado, categoria ativa, filial marcada no produto, produto não pausado na filial e saldo disponível (no Estoque Geral, insumos com auto-pausa pausam o produto quando zeram).',
            'A entrega está saindo sem frete' => 'O pedido passou do valor de frete grátis, a taxa está em R$ 0,00 ou é uma filial antiga sem frete configurado (a tela de Entrega mostra um aviso). Revise em Filiais › Configurar › Entrega.',
            'Uma forma de pagamento não aparece' => 'Cada filial define as formas por modalidade em Filiais › Configurar › Pagamentos.',
            'O cupom não é aceito' => 'Confira se está ativo, dentro das datas, abaixo do limite de usos, com o valor mínimo atingido, se a forma de pagamento é a exigida e se o escopo inclui os itens do carrinho. Muitas tentativas inválidas seguidas bloqueiam temporariamente o campo.',
        ],
        'Pedidos, PDV, totem e operação' => [
            'O alarme não toca' => 'Mantenha o painel aberto, com som ligado, e clique na página uma vez depois de abrir. As telas do PDV e o usuário de caixa não tocam alarme.',
            'Não consigo mudar o status de um pedido' => 'Pedido cancelado ou reembolsado não reabre. Cozinha, bar e entregador só avançam as próprias etapas. Em marketplaces, a plataforma precisa aceitar a mudança.',
            'A maquininha diz que está ocupada ou ficou sem retorno' => 'Cada maquininha processa uma cobrança por vez (mesmo quando compartilhada entre PDV e totem). Se ficou sem confirmação, ou se o valor aprovado divergiu do cobrado, confira na máquina e resolva em Financeiro › Conciliar maquininha.',
            'A impressora não imprime ou corta o texto' => 'Veja se o QZ Tray está aberto no computador, se a impressora está ativa, se a largura do papel (58 mm ou 80 mm) está correta e se o IP, a porta ou o nome USB estão certos. Use o teste de conexão.',
            'O QZ Tray pede permissão a cada impressão' => 'Instale uma vez o certificado na estação: baixe em /admin/pdv/qz-certificate, copie o arquivo override.crt para a pasta de instalação do QZ Tray e abra o programa de novo.',
            'Como instalar o Totem ou o Painel de senhas como app na TV ou tablet?' => 'Abra /totem/app no aparelho do totem ou /painel-senhas/{token} na TV pelo navegador e escolha "Instalar app" ou "Adicionar à tela inicial". Os dois apps são independentes.',
        ],
        'Estoque, financeiro e fiscal' => [
            'O pagamento online não caiu para mim' => 'Confira o e-mail da conta Vindi em Loja › Empresa. Depois veja os prazos de liberação em Carteira ou, com o módulo Financeiro, em Recebíveis.',
            'O cliente diz que pagou o PIX e o pedido não mudou' => 'Aguarde alguns instantes e atualize a tela. O PIX vale por 30 minutos. Não entregue sem a confirmação no painel; persistindo, abra um chamado com o número do pedido.',
            'A nota foi rejeitada' => 'Abra o motivo em Fiscal › Controle de notas, corrija o cadastro (empresa, filial ou produto) e emita de novo. Com várias rejeições seguidas, a emissão automática pausa até você retomar.',
            'Nota de fornecedor (MD-e) não apareceu em Estoque › Entradas' => 'Verifique se o recebimento automático via Focus NFe está ativado para a filial em Estoque › Ajustes. Se preferir, importe o arquivo XML manualmente na aba Entradas.',
        ],
        'Acesso e navegação' => [
            'Onde foi parar o item "Primeiros passos" do menu?' => 'Ele some automaticamente do menu e do Dashboard quando todos os passos obrigatórios da loja são concluídos. Se precisar rever, abra /admin/primeiros-passos.',
            'Um funcionário não vê um menu ou abriu outra tela ao entrar' => 'Ao fazer login, cada papel vai direto para a própria tela (caixa para o PDV, cozinha/bar/entrega para Pedidos, garçom para Mesas/Comandas). O menu mostra só o que o papel, as permissões e a filial liberam. Ajuste em Equipe.',
            'Esqueci a senha' => 'Na tela de entrada, use a opção de recuperar senha.',
            'A empresa está bloqueada ou com pagamento pendente' => 'Acesse Assinatura (continua disponível) para atualizar o pagamento. Se a ativação inicial não foi concluída, fale com a equipe Veddi.',
        ],
    ];
@endphp

<x-docs.section id="problemas" title="Dúvidas e problemas comuns" icon="question-mark-circle" subtitle="Clique na pergunta para ver o que conferir">
    @foreach ($faq as $group => $questions)
        <div class="info-box">
            <p class="sub-title">{{ $group }}</p>
            <div class="divide-y divide-zinc-200">
                @foreach ($questions as $question => $answer)
                    <details class="group">
                        <summary class="docs-faq-summary">
                            <span>{{ $question }}</span>
                            <svg class="docs-faq-chevron size-4 shrink-0 text-zinc-500 transition-transform duration-150" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5"/>
                            </svg>
                        </summary>
                        <p class="text-sm text-zinc-600 pb-3 pr-6 leading-relaxed">{{ $answer }}</p>
                    </details>
                @endforeach
            </div>
        </div>
    @endforeach
    <p class="text-sm text-zinc-600">Não resolveu? Use <strong>Suporte via WhatsApp</strong> no rodapé do menu do painel e informe o número do pedido, a filial e o horário do ocorrido.</p>
    <x-docs.demo name="problemas" alt="Dúvida sobre produtos no PDV com orientação aberta" guide="Consultar respostas para problemas comuns" />
</x-docs.section>
