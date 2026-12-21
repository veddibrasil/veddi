# Veddi | Plano de melhoria de interface e fluxos

21/12/2026 · Revisão da cópia de trabalho sobre `9735b7f`. Complementa o [padrão de interface](../plano-padronizacao-ui.md). A auditoria original e as capturas anteriores estão preservadas abaixo.

## Implementação e reteste local

Em 21/12/2026, o reteste no Chrome cobriu 37 cenários nas larguras de 390, 820 e 1440 px. A [matriz de reteste](reteste.csv) reúne o resultado mais recente de cada combinação. Nenhuma das 111 verificações finais apontou problemas nas regras automatizadas de layout, navegação e nomes acessíveis. O reteste concentrou-se nas telas alteradas. Os dados são fictícios.

| Tela | Antes | Depois | Mudança principal |
|---|---|---|---|
| Pedidos | [Anterior](orders.jpg) | [Atual](depois-orders.jpg) | Busca e status acima do resumo e do PDF. |
| Reservas | [Anterior](reservations.jpg) | [Atual](depois-reservations.jpg) | Abas com contadores no celular. Configuração recolhida e aviso ao trocar de filial com edição pendente. |
| Produtos | [Anterior](products.jpg) | [Atual](depois-products.jpg) | Ações secundárias agrupadas. Filtros de ativação, ordenação e página preservados na edição. |
| Notas fiscais | [Anterior](fiscal-notas.jpg) | [Atual](depois-fiscal-notas.jpg) | Número do pedido e status juntos. Exportação mensal sob demanda. |
| Clientes | [Anterior](crm-clientes.jpg) | [Atual](depois-crm-clientes.jpg) | Busca antes dos indicadores e segmentos recolhidos. |
| Usuários | [Anterior](users.jpg) | [Atual](depois-users.jpg) | Filtros por perfil e filial. O diálogo informa se a ação remove o vínculo ou exclui a conta. |

**Testes de regressão**

A suíte selecionada do painel passou em 154 testes com 701 asserções. Os testes de PDV, pedidos e cozinha passaram em 167 casos com 659 asserções. O build de produção foi gerado localmente. O piloto de Entregas foi testado com empresas incluídas e excluídas, sem alterar a configuração comercial do sistema.

**Decisões operacionais**

- A saída antecipada exige confirmação. A ação normal de entrega fica em destaque quando o pedido está pronto. As restrições de marketplace continuam valendo.
- A marcação de itens da cozinha é individual por aba. O teste conferiu recarga, abertura de outra aba e divergência de quantidade no armazenamento. A marcação não atualiza a produção de outra estação.
- O PDV aplica alterações relativas por item. O teste de latência foi simulado. O endereço de entrega passa a quebrar em várias linhas.
- O selo de ativação de empresa é informativo. Ativar e inativar usam estado explícito. A situação contratual continua separada.
- Estoque, financeiro, integrações, cabeçalhos e alarme receberam ajustes. No atendimento ao público, mudaram instruções do totem, senha, foco dos termos e acesso ao pedido no fim de cardápios longos.

**Validação ainda necessária**

Medir tempo, erros e conclusão com operadores. Conferir som, teclado virtual, impressão, NFC e pagamentos em dispositivos físicos. Validar exportações fiscais e de relatórios com uma competência de referência. Este reteste não mede conversão, não cobre todas as combinações de perfil e não certifica acessibilidade integral.

## Auditoria original

**Prioridade de produto** — Proteger as alterações de empresas e usuários e verificar a sequência de despacho. Depois, trazer o pedido, a reserva ou o produto para a primeira tela do celular. A estrutura atual já oferece componentes reutilizáveis. O principal custo observado é a distância entre abrir a página e conseguir agir.

[Resultados por rota, perfil e largura](cobertura.csv) · As capturas abaixo usam dados fictícios. Abra cada imagem para ampliar.

| [Pedidos](orders.jpg) | [Reservas](reservations.jpg) | [Notas fiscais](fiscal-notas.jpg) |
|---|---|---|
| <img src="orders.jpg" width="220"> | <img src="reservations.jpg" width="220"> | <img src="fiscal-notas.jpg" width="220"> |
| PDF e três totais precedem a fila. | Configurações ocupam a primeira tela. | Exportação mensal precede a consulta. |

Compare Pedidos em [1440 px](pedidos-desktop.jpg), [820 px](pedidos-tablet.jpg) e [390 px](orders.jpg). No desktop, os totais dividem uma linha e a busca fica junto dos filtros. Em 390 px, cada total ocupa uma linha inteira. Recolher o resumo apenas quando faltar espaço.

## 1. Corrigir e proteger operações

Os caminhos de telas abaixo partem de `resources/views/livewire/`. As linhas correspondem à cópia revisada. P0 bloqueia uma tarefa. P1 cobre risco operacional ou fricção frequente. P2 simplifica tarefas secundárias. A frequência é uma hipótese que precisa de validação com operadores.

| Prioridade e evidência | Mudança proposta | Critério de aceite |
|---|---|---|
| P0 resolvido durante a revisão · HTTP 500 nas três larguras em `/admin/branches/1/maquininhas`. O log aponta `unexpected token "endforeach"`. Em `admin/settings/card-terminal-settings.blade.php:182–196`, dois condicionais têm um fechamento antes de `$kioskName`. | O arquivo mudou durante a coleta e o fechamento foi incluído por outra alteração. O reteste voltou a HTTP 200 nas três larguras. Manter as ações seguintes independentes do NFC. | Abrir a filial com zero, uma e várias máquinas. Testar NFC ligado e desligado, terminal pendente e ativo. Exigir HTTP 200 e ações permitidas em cada caso. |
| P1 · Código. O selo “Ativa” em `super-admin/companies/index.blade.php:96–110` grava a inversão no clique em `app/Livewire/SuperAdmin/Companies/Index.php:57`. | Selo informativo. Deixar “Detalhes” visível. Mover Editar, Ativar/Inativar e Excluir para “Mais ações”. Confirmar inativação com o nome da empresa e o efeito. Preservar bloqueios de exclusão. | Tocar no selo não grava. Cancelar preserva o estado. Duplo toque na confirmação produz uma única alteração. |
| P1 · Código. Entregador vê “Saiu para entrega” em pago, preparando e pronto. O quadro segue outra sequência. `admin/orders/index.blade.php:138–148,430–436`. | Definir a regra com expedição. Destacar saída em Pronto. Se saída antecipada for permitida, expor como exceção com confirmação. Respeitar regras do marketplace. | Comparar o mesmo pedido nos dois perfis e validar a transição também no servidor. |
| P1 · Hipótese. O PDV envia quantidade absoluta baseada no último valor exibido. `admin/pdv/terminal.blade.php:827–839`. | Reproduzir antes de mudar. Se perder toques, serializar alterações por item e mostrar quantidade pendente. | Com 500 ms de latência, iniciar com 1 e tocar três vezes em +. Conferir 4 unidades, subtotal e total após resposta e recarga. |
| P1 · Código. A marca de prato pronto usa estado local em `admin/orders/kds.blade.php:82`. | Se for lembrete individual, identificar “Marcado nesta tela” e preservar na recarga. Se coordenar a equipe, sincronizar por empresa, filial, estação e item. | Testar recarga, segunda tela e alteração de quantidade. Uma unidade nova jamais herda conclusão. |
| P1 · Código. Endereço truncado em `admin/delivery/dispatch.blade.php:166–176`. | Permitir quebra do endereço e destacar complemento antes da ação de abrir rota. | Em 360 px, distinguir dois apartamentos no mesmo prédio sem sair da lista. |

## 2. Reorganizar a primeira tela

| [Produtos](products.jpg) | [Clientes](crm-clientes.jpg) | [Usuários](users.jpg) |
|---|---|---|
| <img src="products.jpg" width="220"> | <img src="crm-clientes.jpg" width="220"> | <img src="users.jpg" width="220"> |
| Seis ações em quatro linhas. | Cinco indicadores antes da busca. | Referência de lista compacta com busca e ações por registro. |

**Meta para 390 × 844** — Com dados, exibir a busca ou o seletor principal e a identificação do primeiro registro sem rolar. Com lista vazia, mostrar o próximo passo. Manter mensagens urgentes prioritárias. Em 820 e 1440 px, expandir controles conforme o espaço real do conteúdo.

1. **P1 · Pedidos** — Em `admin/orders/index.blade.php:166–278`, começar por pendências, busca por número ou cliente e alternância Lista/Quadro. Manter status em acesso direto. Colocar Canal em “Filtros” com contagem ativa. Recolher totais em “Resumo de hoje” e colocar o PDF dentro dele. Manter Impressão secundária. Cada pedido destaca só a próxima ação permitida. Testar localizar pedido pendente, avançar e baixar fechamento sem perder a seleção.
2. **P1 · Reservas** — Em `admin/reservations/index.blade.php:33–113`, manter filial no topo. Exibir “Reservas” e “Fila” com contadores. Mover limites e horários para “Configurar filial”. Manter estado aberta/fechada visível. Para pendentes, destacar Confirmar. Para confirmadas, destacar Sentar. Agrupar Faltou e Cancelar com as confirmações atuais. Testar troca de filial com edição pendente e impedir gravação na filial errada.
3. **P1 · Produtos** — Em `admin/products/index.blade.php:4–41,115–137,206–216`, alinhar “Novo produto” e “Pausar produtos” no topo. Agrupar reordenação, edição em massa, preços por canal e importação em “Mais ações”. Durante reordenação, destacar Concluir. Na primeira visita vazia, promover Importar. Manter busca, recolher ordenação e categoria no celular e adicionar situação Ativo/Inativo. Distinguir pausa temporária de inatividade. Testar retorno da edição com filtros e página preservados.
4. **P1 · Fiscal** — Em `admin/fiscal/notes.blade.php:1–72`, manter busca, nº de pedido e status no início. Agrupar documento, cliente e modelo em “Mais filtros”. Abrir “Lote mensal” sob demanda com competência, filial e ambiente visíveis juntos. Mover Inutilizar numeração para “Ações fiscais”. Testar consulta por pedido e exportação de competência anterior sem trocar a filial por engano.
5. **P2 · CRM** — Em `admin/crm/customers.blade.php:20–70`, subir busca, segmento e consentimento. Resumir o aviso preservando a exclusão dos marketplaces e a quantidade elegível. Recolher os cartões em “Ver segmentos”. Preservar o clique que já filtra. Tornar Atualizar segmentos secundário. Verificar que selecionar um cartão, voltar e limpar mantém o total coerente.
6. **P2 · Usuários e empresas** — Em `admin/users/index.blade.php:119–121`, acrescentar tipo e filial quando houver várias opções. Preservar Novo usuário e Vincular existente. Preservar a dica e o nome acessível do escudo. Testar descoberta por toque. Em `super-admin/companies/index.blade.php:23–37`, acrescentar Ativa/Inativa junto de Plano. Diferenciar ativação de situação contratual. Verificar que nenhum filtro amplia o escopo autorizado.

### Dois riscos adicionais para a primeira entrega

- **Regressão a monitorar · KDS com a funcionalidade habilitada** — No Chrome em 390, 820 e 1440 px, a página abriu, mas o console mostrou `Invalid or unexpected token`, `muted is not defined` e `isFullscreen is not defined`. Os dois botões em `admin/orders/kds.blade.php:58–59` ficaram sem nome detectável. No reteste do administrador nas três larguras, os nomes apareceram e o clique em “Ativar e testar som” mudou o botão para “Silenciar”. Não foi verificada a saída sonora física. Se o erro retornar, inspecionar a inicialização de Alpine no HTML renderizado. Colocar texto inicial dentro dos botões e manter estado e texto sincronizados. Exigir som testável após gesto do operador, opção de silenciar e entrada e saída de tela cheia. Repetir após atualização da fila.
- **P1 · Remover acesso** — Em `admin/users/index.blade.php:176,194–214`, “Remover” abre “Excluir usuário?” e avisa que todas as empresas perderão o acesso. O método em `app/Livewire/Admin/Users/Index.php:266–282` distingue exclusão global e remoção da empresa. Mostrar o nome da pessoa, o escopo e o efeito real antes de confirmar. Usar “Remover acesso” quando a conta permanece e “Excluir conta” se for definitiva. Testar vínculo único, múltiplos vínculos e super admin sem revelar nomes de outras empresas ao lojista.

## 3. Compra e cadastro

Achados por leitura dos templates. Validar em ambiente de teste, sem cobrança ou pedido real.

| Fluxo | Proposta | Teste |
|---|---|---|
| P1 · Totem, `kiosk/kiosk-app.blade.php:215–276` | Para mínimo 2 e máximo 4, trocar “Até 4 · obrigatório” por “Escolha de 2 a 4”. Mostrar “Falta 1” junto do grupo. Ao bloquear Adicionar, identificar o primeiro grupo incompleto. | Selecionar 0, 1, 2, 4 e remover até 1. Conferir mensagem, preço e disponibilidade do botão. |
| P1 · Termos, `onboarding/register-form.blade.php:416–438` | Usar diálogo com título associado. Rotular o × como “Fechar termos”. Conter foco e devolvê-lo ao link ao fechar. | Tab, Shift+Tab e Escape funcionam. Fechar jamais marca aceite. |
| P2 · Senha, mesmo arquivo, linhas 177–209 | Priorizar requisitos pendentes sobre a classificação de força. Mostrar “Faltam 5 caracteres” para `a1!`. | Testar 3, 7 e 8 caracteres contra as regras do servidor. |
| P2 · Loja, `resources/views/store/show.blade.php:33–91` | Repetir “Fazer pedido” no fim de catálogos longos. Evitar barra fixa cobrindo o último produto. | Com 50 produtos, verificar mesmo destino e contexto pelos dois links. Ocultar a repetição se o pedido não estiver disponível. |

## 4. Padrões compartilhados

**Cabeçalhos e ajuda** — `resources/views/components/admin/page-header.blade.php:1,25` lê `description`. Sete chamadas usam `subtitle`. Migrar Reservas, Escalas, Novidades do lojista, repasses de serviço, lista e formulário de comunicados do super admin e Saúde. Confirmar que a descrição aparece uma vez no texto visível. Na captura de Reservas ela está ausente. Manter instruções críticas visíveis. Reservar dicas curtas para ícones e fórmulas. Disponibilizar por foco e toque, com fechamento por Escape. Exibir instrução de correção junto do campo.

**Alarme** — “Ativar som” aparece fixo acima do conteúdo nas seis capturas, inclusive em administração de usuários. O botão em `admin/order-acceptance-alarm.blade.php:15` usa texto pequeno e pouco espaço vertical. Integrar ao cabeçalho perto das notificações. Usar alvo de 44 × 44 px como meta de projeto. Manter alerta de pedido pendente destacado e independente. Confirmar que nenhum controle cobre título, foco ou primeiro campo com zoom de 200%.

**Busca e filtros** — O cartão compartilhado já anuncia a contagem. Adicionar uma área opcional para limpar critérios ativos. Exibir “Filtros (2)” e resumo dos valores recolhidos. Preservar filial autorizada, período padrão e contexto de retorno. Reiniciar paginação ao filtrar. Em Produtos, a busca de teste sem correspondência atualizou a URL e exibiu “Limpar filtros”. Levar essa saída também para listas filtradas com resultados.

- Em Movimentações de estoque, manter Item e período visíveis. Recolher Tipo e Pedido no celular. Evitar dois comandos idênticos quando a lista estiver vazia, mantendo um visível junto da mensagem. Ver `admin/stock/movements.blade.php:23–65`.
- Em Contas a pagar e receber, preservar Situação, busca e vencimento. Testar atalhos “Hoje” e “Em atraso” se reduzirem passos sem duplicar Situação. Exibir filial e período junto do total. Ver `admin/finance/entries.blade.php:20–40`.
- Em relatórios, explicar período, origem e cálculo de cada indicador antes de adicionar filtros. Usar a dica existente de relatórios. Verificar que exportação e tela usam os mesmos critérios.

**Ações e formulários** — Reusar `row-action`, `row-menu`, `form-actions`, `unsaved-guard` e `confirm-modal`. No painel, manter ação principal antes de Cancelar na barra do formulário. Em confirmação destrutiva, Cancelar recebe foco inicial. Em formulários longos de filial, produto e integrações, testar rodapé fixo com teclado aberto. Mostrar alterações pendentes ao sair. Distinguir “Salvar”, “Testar conexão” e “Desconectar” por texto e posição. Em modo somente leitura, mostrar motivo e caminho para obter acesso.

## 5. Entrega e validação

1. **Engenharia e QA** — Proteger Maquininhas com teste de renderização. Cobrir inicialização e nomes no KDS. Validar os efeitos dos diálogos de empresa e usuário. Reproduzir riscos do PDV e da expedição antes de alterar comportamento.
2. **Produto, design e operação** — Prototipar Pedidos e Reservas primeiro. Pedir a operadores que localizem um pedido, confirmem uma reserva e encontrem o fechamento. Medir tempo, rolagens, toques errados e conclusão sem ajuda na versão atual e na proposta. Aceitar se reduzir a mediana de passos nas tarefas frequentes sem perder acesso às secundárias.
3. **Equipe do painel** — Aplicar o padrão aprovado em Produtos, Fiscal, CRM, estoque e financeiro. Verificar busca com resultados, busca vazia, limpeza, voltar, página 2 e troca de filial. Repetir em loja vazia e populada.
4. **Equipe de compra** — Testar cadastro, termos, cardápio longo e complementos no totem. Medir abandono por etapa e bloqueios por grupo obrigatório sem registrar dados pessoais.
5. **QA transversal** — Ampliar `tests/Browser/layout/audit.cjs` com as rotas adicionais da matriz, validação da URL final, texto visível de descrição e nome dos controles após Alpine. Cobrir tema escuro, 320/360 px, zoom, foco, leitor de tela e dispositivo físico. Incluir cenários de erro, conexão lenta, permissão negada e recuperação. Comparar imagens de estados equivalentes antes de publicar.

## 6. Cobertura e limites

Foram 128 rotas solicitadas, 126 destinos distintos e 154 combinações de rota com perfil ou cenário. Cada combinação passou por 390 × 844, 820 × 1180 e 1440 × 900. A [matriz](cobertura.csv) contém 462 verificações finais e preserva o histórico das repetições. As 462 terminaram em HTTP 200, sem excesso horizontal do documento nem alertas finais nas regras automáticas aplicadas. Em 15 delas houve mudança de destino.

- **Redirecionamentos** — No administrativo, Comandas abriu Impressão, Carteira abriu Recebíveis, a configuração geral de maquininhas abriu Filiais e dois fatores pediu confirmação de senha. Marketing do super admin abriu Campanhas. Validar o destino pretendido dos links conforme perfil. Comandas abriu diretamente para garçom. A configuração após confirmar senha ficou fora do teste.
- **Ambiente** — Cadastro e login foram conferidos também em localhost:8000 nas três larguras. Para os painéis, usei o roteiro isolado de [tests/Browser/layout](../../tests/Browser/layout/README.md) com Chrome, SQLite descartável e dados fictícios. Adaptei uma cópia temporária da suíte para bloquear recursos externos, aguardar 200 ms após carregamento, ampliar rotas e registrar resultados. Habilitei Financeiro, Entregas, KDS, Avaliações e API na base de teste durante a coleta. Os primeiros bloqueios de KDS, Avaliações e API foram retestados. A cópia de trabalho mudou durante a execução. A matriz combina as últimas observações de cada cenário.
- **Escopo** — Painel com dados, loja vazia, super admin, páginas públicas e amostras de gerente, caixa, cozinha, bar, entrega e garçom. Dois agentes revisaram templates de compra e operação. A inspeção visual manual se concentrou nas tarefas destacadas. As verificações automáticas avaliam carregamento, console, dimensões, tabelas, títulos no painel e controles na área principal. A regra de toque sinaliza altura inferior a 32 px, mais permissiva que a meta proposta de 44 px.
- **Ponto cego** — A regra de título ignora páginas públicas. Em 390 px não foi detectado H1 visível em login, recuperação, cadastro, chat, reservas públicas e pedido por mesa. Verificar a árvore de acessibilidade e dar título principal a cada etapa, sem mudar a escala visual por obrigação.
- **Limites** — Não houve auditoria completa de acessibilidade, entrevistas, transações reais, validação física de impressão e som ou execução de todas as combinações de permissões, modais e estados. Um carregamento sem alertas não garante conclusão da tarefa. Os critérios das seções anteriores são testes de aceite propostos.
