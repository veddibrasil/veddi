@php
    $faq = [
        'Loja e cardápio' => [
            'O PDV abre sem nenhum produto' => 'Produtos cadastrados antes de ativar o módulo PDV ficam fora dele. Edite cada um e marque "Disponível no PDV". Confira também se a filial está marcada no produto.',
            'Não aparece a opção de entrega no chat' => 'A filial está marcada como sem entrega ou ainda não tem frete configurado e ativo. Revise em Filiais › Configurar › Entrega e salve.',
            'A loja aparece fechada para o cliente' => 'Confira se a filial está ativa, se hoje está marcado como dia de funcionamento, se o horário atual está dentro do informado e se não há pausa ou feriado cadastrado.',
            'Um produto não aparece no chat' => 'Verifique: produto ativo, "Disponível no Delivery" marcado, categoria ativa, filial marcada no produto, produto não pausado na filial e, se há controle de estoque, quantidade disponível.',
            'A entrega está saindo sem frete' => 'O pedido passou do valor de frete grátis, a taxa está em R$ 0,00 ou é uma filial antiga sem frete configurado (a tela de Entrega mostra um aviso). Revise em Filiais › Configurar › Entrega.',
            'Uma forma de pagamento não aparece' => 'Cada filial define as formas por modalidade em Filiais › Configurar › Pagamentos.',
            'O cupom não é aceito' => 'Confira se está ativo, dentro das datas, abaixo do limite de usos, com o valor mínimo atingido, se a forma de pagamento é a exigida e se o escopo inclui os itens do carrinho.',
        ],
        'Pedidos e operação' => [
            'O alarme não toca' => 'Mantenha o painel aberto, com som ligado, e clique na página uma vez depois de abrir. As telas do PDV não tocam alarme.',
            'Não consigo mudar o status de um pedido' => 'Pedido cancelado ou reembolsado não reabre. Cozinha, bar e entregador só avançam as próprias etapas. Em marketplaces, a plataforma precisa aceitar a mudança.',
            'A impressora não imprime' => 'Veja se o QZ Tray está aberto no computador, se a impressora está ativa e se o IP, a porta ou o nome USB estão certos. Use o teste de conexão.',
            'O QZ Tray pede permissão a cada impressão' => 'Instale uma vez o certificado na estação: baixe em /admin/pdv/qz-certificate, copie o arquivo override.crt para a pasta de instalação do QZ Tray e abra o programa de novo.',
        ],
        'Financeiro e fiscal' => [
            'O pagamento online não caiu para mim' => 'Confira o e-mail da conta Vindi em Configurações › Empresa. Depois veja os prazos de liberação em Carteira.',
            'O cliente diz que pagou o PIX e o pedido não mudou' => 'Aguarde alguns instantes e atualize a tela. O PIX vale por 30 minutos. Não entregue sem a confirmação no painel; persistindo, abra um chamado com o número do pedido.',
            'A nota foi rejeitada' => 'Abra o motivo em Fiscal › Controle de notas, corrija o cadastro (empresa, filial ou produto) e emita de novo. Com várias rejeições seguidas, a emissão automática pausa até você retomar.',
        ],
        'Acesso' => [
            'Um funcionário não vê um menu' => 'O menu segue o tipo de usuário, as permissões e a filial. Ajuste em Equipe.',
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
                    <details class="py-2">
                        <summary class="cursor-pointer text-sm font-medium text-zinc-700">{{ $question }}</summary>
                        <p class="text-sm text-zinc-600 mt-1">{{ $answer }}</p>
                    </details>
                @endforeach
            </div>
        </div>
    @endforeach
    <p class="text-sm text-zinc-500">Não resolveu? Use o botão de suporte no painel e informe o número do pedido, a filial e o horário do ocorrido.</p>
</x-docs.section>
