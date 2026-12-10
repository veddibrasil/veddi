# Recebimento por consumo e comandas da mesma mesa

## Objetivo

Permitir que o caixa selecione os produtos consumidos por uma pessoa, compartilhe um produto entre pessoas e receba sem encerrar a comanda. Quando uma mesa tiver várias comandas, o caixa pode selecionar produtos de várias delas para um único recebimento, mantendo identificação, saldo e histórico de cada uma.

## Referências pesquisadas

- [Consumer — divisão da conta entre clientes](https://ajuda.programaconsumer.com.br/como-fazer-a-divisao-da-conta-entre-varios-clientes-na-mesa/): seleção de produtos, compartilhamento e recebimentos parciais sucessivos.
- [TOTVS — divisão do pedido entre integrantes](https://centraldeatendimento.totvs.com/hc/pt-br/articles/57810047537939-TC-PDV-Tela-Mesa-e-Mesa-Touch-Como-dividir-o-pedido-entre-os-integrantes-da-mesa): quantidade por integrante e divisão de itens compartilhados.
- [Goomer — fechamento da mesa](https://ajuda.goomer.com.br/goomergo/painel/pedidos/gestor-de-mesas/fechar-mesa): recebimento parcial por valor e acompanhamento do saldo.

A adaptação reúne seleção de consumo, recebimento e fechamento no mesmo checkout. O caixa escolhe quitar a comanda, selecionar produtos ou informar um valor. Os dados fiscais permanecem nessa tela; concluir não exige abrir outro modal.

## Fluxo implementado

1. Abra a comanda e clique em **Receber e fechar** (F2; Alt+E também abre o checkout).
2. Escolha **Quitar comanda**, **Escolher produtos** ou **Informar valor**. A primeira opção mantém o pagamento integral e a divisão por formas de pagamento já existentes.
3. Para receber por consumo, marque os produtos da pessoa. Informe a quantidade; para compartilhar, informe o número de pessoas. O servidor calcula o valor selecionado, destacado junto às ações.
4. Opcionalmente identifique quem paga. Escolha a forma de pagamento e confira dinheiro recebido, troco ou maquininha.
5. Use **Receber e manter aberta** para receber uma parte e continuar nessa tela. O sistema limpa a seleção, atualiza o saldo e mantém o histórico com pessoa, produtos e valores.
6. Use **Receber e fechar comanda** para quitar e concluir na mesma ação. Se a seleção não cobrir todo o saldo, o sistema explica o ajuste antes de cobrar. Dados fiscais são validados antes do recebimento.
7. Se o saldo já estiver quitado, **Concluir comanda** encerra sem outro pagamento ou modal.
8. Para outra comanda da mesa, use os botões no topo. **Mesa inteira** leva ao pagamento conjunto no mesmo checkout. Nesse contexto, **Escolher produtos** permite marcar itens de várias comandas em uma única cobrança. Cada comanda também oferece **Escolher produtos desta comanda** para voltar ao consumo individual.

Trocar de comanda limpa a seleção ainda não recebida e os dados do cliente anterior; pagamentos confirmados permanecem. Descontos e taxas já recebidos são preservados ao reabrir. Uma cobrança pendente impede trocar de comanda. No recebimento com fechamento, o sistema aguarda a aprovação da maquininha; recusa mantém a comanda aberta.

### Exemplo

Ana paga uma coxinha de R$ 8,00 e um terço de uma porção de R$ 19,99. O recebimento selecionado é R$ 14,66. A parte restante da porção continua disponível. Para três partes de R$ 10,00, os recebimentos são R$ 3,33, R$ 3,33 e R$ 3,34, preservando o último centavo.

## Regras de cálculo e integridade

- Os preços e saldos são calculados no servidor. Valor enviado pelo navegador não substitui o total dos produtos selecionados.
- O saldo é distribuído proporcionalmente entre as partes dos produtos ainda disponíveis. Taxas, descontos e pagamentos anteriores apenas por valor participam dessa distribuição. A interface informa esse comportamento.
- A seleção usa a quantidade original da linha e o número de pessoas; a parcela é limitada ao consumo ainda disponível. Partes menores que um centavo não são cobradas.
- Cada recebimento guarda uma fotografia do consumo, em centavos, e o nome opcional de quem pagou. Alterações posteriores no catálogo não reescrevem esse histórico.
- Pagamentos pagos, pendentes ou em revisão reservam o consumo. Falha, cancelamento ou estorno liberam a reserva conforme o estado do pagamento.
- Não é permitido excluir um produto reservado nem reduzir seu subtotal abaixo da parte reservada. A proteção também vale quando adicionar consumo recalcularia uma linha após mudança de preço.
- O recebimento usa transação, bloqueio da comanda e identificador de tentativa para evitar duplicação da mesma cobrança.
- Produtos devem pertencer à comanda. A troca exige a mesma mesa, empresa e filial autorizadas. As validações existentes do caixa permanecem obrigatórias.

## Interface e acessibilidade

A revisão utilizou as skills **UI/UX Design Review**, **lean-build** e **playwright**. A tela mantém os componentes e a identidade visual existentes, mantém seleção e pagamento na área principal, com resumo e ações fixas ao lado no desktop. No celular, os campos ficam empilhados; o resumo dos produtos é ocultado para liberar espaço, mantendo valor selecionado e ações visíveis.

Os controles principais têm área mínima de 44 px, com foco visível. A seleção usa campos com rótulos e agrupamento por produto; as comandas expõem o estado selecionado. Confirmações usam `role="status"` e erros usam anúncio de alerta. Referências: [WCAG — tamanho dos alvos](https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum.html) e [mensagens de estado](https://www.w3.org/WAI/WCAG22/Understanding/status-messages.html).

## Teclado no recebimento

F1 abre a lista de atalhos do contexto atual. Tab e Shift+Tab percorrem os controles; Enter e Espaço acionam o controle em foco.

- **Alt+Q**, **Alt+I** e **Alt+G**: quitar comanda, escolher produtos e informar valor.
- **Alt+Seta esquerda/direita**: alternar comandas da mesa. **Alt+0**: mesa inteira.
- **Alt+W**: editar o valor atual. **Alt+H**: editar dinheiro recebido, quando disponível.
- **Alt+E**: receber e fechar, no recebimento parcial da comanda.
- **F8**, **F9** e **F4**: Pix, crédito e débito. **F10**: confirmar a ação principal.
- Durante a espera da maquininha, **Alt+K** inicia o cancelamento, **Alt+B** confirma que não houve pagamento, **Alt+J** volta a aguardar e **Alt+D** deixa para revisão, conforme os botões disponíveis.

Atalhos respeitam controles desabilitados ou ocultos. Durante uma cobrança pendente, apenas os atalhos próprios da espera e a ajuda ficam disponíveis. A ação tardia de cancelamento só pode ser acionada depois de aparecer na tela.

## Orientação de foco e avanço entre campos

A revisão do recebimento identificou duas dificuldades: os atalhos de Pix e cartão devolviam o foco ao contêiner do modal, e o controle ativo podia ficar fora da área visível em telas pequenas. A tela também exigia conhecer os atalhos para perceber como continuar.

O cabeçalho agora informa **Em foco** e oferece **Próximo campo**. Campos e botões ativos recebem contorno de 3 px, com cores próprias para os temas claro e escuro. A rolagem acompanha o controle ativo, inclusive após redimensionar a janela. O botão avança pelos controles disponíveis, ignorando campos somente de leitura, desabilitados ou ocultos. No fim, leva ao botão principal sem acioná-lo.

Enter nos inputs avança o foco; não envia o pagamento. A busca e o cadastro de cliente conservam suas ações específicas de Enter. Nas observações, Enter continua inserindo uma nova linha. Na divisão por formas, permanece a navegação já existente para o próximo pagamento. Pix e cartão deixam o foco na opção escolhida; dinheiro leva ao valor recebido ou, no pagamento conjunto da mesa, ao valor desta pessoa.

A escolha com o mouse não provoca saltos automáticos entre opções. O caixa pode usar o botão de avanço quando desejar continuar. Essa decisão mantém a navegação previsível, conforme a orientação de [WCAG sobre mudanças ao preencher controles](https://www.w3.org/WAI/WCAG22/Understanding/on-input.html). A rolagem e o contorno seguem a orientação de [manter o foco visível](https://www.w3.org/WAI/WCAG22/Understanding/focus-not-obscured-minimum.html).

Na abertura e no fechamento do caixa, o valor recebe o foco inicial em computadores com ponteiro preciso. Enter no nome do terminal leva ao valor de abertura. Enter no valor leva ao botão; abrir ou fechar exige acioná-lo. Em dispositivos de toque, a entrada nessas telas não abre o teclado virtual automaticamente.

Foi corrigida também a leitura do snapshot no controle global de foco: o Livewire pode fornecê-lo como objeto ou texto JSON. A conversão duplicada interrompia a atualização do carrinho. O teste JavaScript cobre os dois formatos.

A revisão utilizou Chromium visível com banco isolado: venda direta, seleção de produtos, comanda e mesa, avanço por Enter e pelo botão, retorno dos atalhos, busca de cliente, observações e abertura/fechamento do caixa. O recebimento foi conferido em 1440, 1024 e 390 px, incluindo os limites visíveis do campo ativo. A navegação não criou pagamentos. Capturas: `/tmp/veddi-pos-integration-review/foco-*.png`.

## Validação

- Suíte completa do PDV: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Pdv --compact` — 467 testes passaram, com 2.525 verificações.
- JavaScript: `npm run test:js` — 37 testes passaram, incluindo atalhos, modificadores protegidos e disponibilidade durante a espera.
- Build de produção: `npm run build` concluído. Laravel Pint aplicado aos arquivos PHP envolvidos e diferenças verificadas sem erros de espaços.
- Testes de domínio e Livewire cobrem seleção, compartilhamento, centavos, taxas, descontos, pagamentos por valor, isolamento, duplicação, proteção do consumo e troca de comanda.
- Fluxo unificado coberto por onze testes: entrada única, bloqueio de fechamento parcial, recebimentos sucessivos, saldo zerado, escopo de mesa/comanda, desconto preservado, aprovação/recusa e validação fiscal antes da cobrança.
- Cobrança integrada testada com HTTP simulado e processamento do evento de recusa: a tentativa repetida não envia outra cobrança e a recusa libera o consumo.
- Navegador Chromium visível com banco SQLite isolado: seleção de dois produtos, rateio, dinheiro insuficiente, recebimento com troco, permanência e troca de comanda, pagamento da próxima pessoa, entrada F2, confirmação F10, navegação de teclado contida no checkout e conclusão sem segundo modal.
- Layout conferido em larguras de 1440, 1024 e 390 px, sem transbordamento horizontal do modal. Nenhum erro JavaScript no cenário executado.
- Integração no navegador com API local simulada e processamento real dos callbacks: comanda com Pix de R$ 8,00 e crédito de R$ 27,99; mesa com débito de R$ 10,00 e Pix de R$ 22,00; venda direta com crédito de R$ 3,00 e Pix de R$ 5,00. Os valores enviados, saldos e fechamento foram conferidos.
- Venda direta preservou o primeiro pagamento após a recusa do segundo, permitiu nova tentativa e concluiu após aprovação. Na comanda, os testes repetem o callback para verificar idempotência, reabrem o checkout e quitam o saldo restante.
- A ajuda de atalhos foi reposicionada no celular e conferida em 1440, 1024 e 390 px, incluindo os limites visuais do painel.
- Atalhos e foco foram exercitados no Chromium, incluindo seleção de escopo, modos de recebimento, valores, formas de pagamento, espera, cancelamento e retorno à espera.
- Capturas desta validação de integração: `/tmp/veddi-pos-integration-review/`.
- Capturas locais de revisão: `/tmp/veddi-unified-checkout-review/`.

## Ativação e limites

A migration `2026_12_10_000003_add_item_selection_to_tab_payments.php` adiciona campos opcionais de identificação e seleção em `payments`. Execute as migrations no ambiente de destino. O recurso depende da opção existente `PDV_TAB_PAYMENTS_ENABLED=true`.

A validação de navegador utilizou um banco temporário; não executou essa migration no banco principal do ambiente. Nenhum pagamento real foi enviado. A integração física com a maquininha ainda exige homologação no estabelecimento.

A mesa inteira permite receber por valor ou por produtos de várias comandas. A cobrança integrada é única; após aprovação, o sistema registra a parte de cada comanda. O fechamento fiscal continua no checkout unificado, com as validações existentes.

## Produtos de várias comandas em uma cobrança

1. Abra o checkout da mesa com **F2**, selecione **Mesa inteira** (**Alt+0**) e **Escolher produtos** (**Alt+I**).
2. Marque os produtos nos grupos identificados por comanda. Ajuste quantidade e divisão entre pessoas. O servidor calcula o valor; o campo de total selecionado não permite alteração manual.
3. Identifique a pessoa, se necessário, e escolha dinheiro, Pix, crédito ou débito. Pix e cartão permitem maquininha integrada ou registro manual.
4. Confirme o valor destacado no botão **Receber R$ …** (**F10**). Na integração, uma única chamada envia a soma à maquininha.
5. A aprovação distribui os pagamentos e o consumo por comanda. O sistema fecha apenas as comandas quitadas, limpa a seleção e mantém as demais disponíveis no checkout.
6. Em caso de recusa, a seleção permanece para tentar novamente. Uma cobrança pendente bloqueia nova cobrança e saída pelo botão de voltar. Reabrir a mesa recupera a cobrança pendente.

As reservas são registradas por produto em `pdv_table_charge_allocations.tab_item_allocations`. Enquanto a cobrança está pendente ou em revisão, esse consumo fica reservado em todas as comandas selecionadas. Após aprovação, as parcelas `pdv_tab` carregam os produtos e a identificação da pessoa; a reserva do pagamento pai deixa de contar. Recusa ou estorno liberam o consumo correspondente. O estorno integrado continua sendo feito pela cobrança pai.

Taxas da mesa são aplicadas uma vez; descontos individuais são preservados no recebimento por produtos. O compartilhamento conserva os centavos: duas parcelas de R$ 10,00 divididas entre três pessoas resultam em recebimentos de R$ 6,66, R$ 6,66 e R$ 6,68. Uma chave de tentativa impede duplicação e também bloqueia reaproveitar a mesma tentativa em outro canal de pagamento.

### Validação desta extensão

- Suíte específica final: **27 testes aprovados, 185 asserções**; log `/tmp/veddi-table-items-feature.log`.
- Regressão ampliada: **1.364 testes aprovados, 6.113 asserções**; log `/tmp/veddi-table-items-regression.log`. As duas proteções adicionais de troca de canal foram verificadas depois na suíte específica final.
- JavaScript: **39 testes aprovados**; `npm run build` aprovado. Logs `/tmp/veddi-table-items-js.log` e `/tmp/veddi-table-items-build.log`. Pint e verificação de espaços aprovados nos arquivos envolvidos.
- Testes versionados em `tests/Feature/Pdv/TableItemPaymentsTest.php`: dinheiro, Pix/cartão manual, crédito/débito/Pix integrados, reserva, aprovação repetida, recusa, nova tentativa, estorno, centavos, taxas, descontos, seleção inválida, total forjado, caixa fechado, retomada, saída pendente e idempotência entre canais.
- A seleção pode ignorar a primeira comanda da mesa. A cobrança fica vinculada a uma comanda selecionada; as demais permanecem com seus saldos intactos.
- Chromium visível, banco SQLite e API ConnectTEF locais: dinheiro de R$ 16,00, débito de R$ 16,00, crédito recusado de R$ 16,00 e nova tentativa Pix de R$ 16,00. Cada recebimento selecionou uma unidade de duas comandas. As duas foram quitadas e fechadas; a terceira manteve R$ 24,00 em aberto. Conferidos os três payloads integrados e os saldos após os callbacks.
- Layout e foco conferidos em 1440, 1024 e 390 px, sem transbordamento horizontal ou erros JavaScript. Capturas locais em `/tmp/veddi-table-items-browser/selection-*.png`; script em `/tmp/playwright-test-veddi-table-items.js`.

A migration adicional `2026_12_10_000004_add_items_to_table_charge_allocations.php` adiciona o snapshot opcional dos produtos à distribuição da cobrança. Foi aplicada apenas no banco temporário de validação. O ambiente de destino precisa executar as migrations e manter `PDV_TAB_PAYMENTS_ENABLED=true`. A maquininha física continua pendente de homologação.
