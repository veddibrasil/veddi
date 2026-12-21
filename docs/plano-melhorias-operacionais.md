# Plano de melhorias operacionais

As ondas 0 e 1 cobrem a emissão fiscal, as cores da interface e a operação diária. A validação de 19/12/2026 foi limitada ao ambiente local.

## Onda 0

- Os testes montam os dados de IBS/CBS para CRT 1 e CRT 4 com a integração fiscal simulada. A autorização de uma nota em homologação continua sem validação externa.
- A identidade visual usa a escala de cores da marca. Os estados de sucesso, aviso e erro usam cores próprias nos temas claro e escuro.

## Onda 1

- O painel Hoje compara o turno com o mesmo dia da semana anterior. Os indicadores e alertas respeitam a filial selecionada. A busca por Ctrl+K ou Cmd+K usa os links do menu e as permissões para pedidos e produtos.
- O Kanban guarda a preferência do operador. A filial define o percentual de aviso de atraso, inicialmente 75%. O relatório usa os horários do pedido para estimar o preparo por produto e estação.
- O chat permite repetir o último pedido elegível dos últimos 90 dias. A loja recalcula preços e disponibilidade. O funil registra visitas, carrinhos, checkout, pedidos e pagamentos. O abandono considera mais de 30 minutos sem pedido.
- O aviso Pix exige consentimento, configuração da empresa e uma cobrança válida. A variável `WHATSAPP_CHAT_OPT_IN_ENABLED` controla a oferta no chat. O modelo `pedido_aguardando_pagamento` ficou apenas no código. Nenhuma conta da Meta foi alterada.
- A edição em massa inclui nome e filtros por canal. O relatório por canal compara períodos e permite alternar entre caixa e competência. O painel fiscal agrupa rejeições e oferece ações de correção conforme a causa e as permissões.

## Critérios de aceite

| Área | Comportamento esperado | Verificação |
| --- | --- | --- |
| Painel e menu | Testar filtro de filial, atalhos de teclado e isolamento dos resultados por empresa. | MenuTitleConsistencyTest, WaveOneTest e Playwright |
| Chat | Verificar preço atualizado, estoque, etapas do funil e envio único de Pix com fila simulada. | WaveOneTest, ChatWhatsAppOptInTest |
| Pedidos | A filial define o preparo padrão e o tempo de trajeto. O produto pode definir seu próprio prazo. O Kanban sinaliza atraso e encerra o cronômetro de preparo quando o pedido fica pronto. | OperationalImprovementsTest, KitchenQueueTest |
| Acompanhamento | A saída para entrega atualiza a previsão. A retirada pronta e os pedidos encerrados deixam de exibir a faixa de horário. | OperationalImprovementsTest |
| Catálogo | A edição em massa exige permissão de alteração. O servidor verifica empresa e vínculo com a filial antes de atualizar produtos. | OperationalImprovementsTest, RouteAccessMatrixTest |
| Financeiro | O relatório por canal respeita o filtro de filial e permite exportar CSV. O ajuste da comissão já refletido no recebível entra uma única vez no cálculo. | FinanceF7MarketplaceSettlementTest, FinanceNavigationTest, OperationalImprovementsTest |
| Fiscal | O painel agrupa rejeições da filial. A simulação do preenchimento de IBS/CBS preserva os dados existentes. | IbscbsSimplesTest, ProductFiscalProfileTest, OperationalImprovementsTest |
| Interface | Verificar pedidos, edição em massa, novo produto, edição de filial, resultado por canal e controle de notas em 390, 820 e 1440 px. | LayoutStandardTest e auditoria Playwright |

## Resultado local em 19/12/2026

A suíte PHP passou com 5.152 testes e 22.089 verificações. A rodada específica de chat, painel e layout passou com 310 testes, incluídos no escopo da suíte. Os 70 testes JavaScript e o build passaram.

A auditoria automatizada de layout e acessibilidade não detectou violações em 60 combinações. Foram dez telas ou modos, três larguras (390, 820 e 1440 px) e dois temas. A busca foi testada com Ctrl+K, setas, Esc e Enter. As três migrações foram aplicadas, revertidas e reaplicadas em SQLite descartável.

## Validação das ondas 3 e 4 em 21/12/2026

Três rodadas de navegador (Playwright, Chrome) em banco SQLite descartável, em 390, 820 e 1440 px, nos temas claro e escuro, mais revisão de UX (hierarquia, alvos de toque, estados vazios e de erro, texto, teclado). Resultado da suíte PHP: 5.264 testes passaram e 2 falharam. Os dois ficam em telas que outra sessão estava alterando na mesma hora (ver "Pendências"). Os 81 testes JavaScript, o build e o `composer lint:check` passaram.

### Onda 3 (entregas, avaliações, gestor, IA, tributação)

- O app do entregador não executava "Entreguei" nem "Avisar a loja": o layout `operations` não tem modal de confirmação e a confirmação global resolvia como falsa. Agora cai no `confirm` nativo (`confirm-modal.js`). O mesmo vale para `/gestor`. O app também passou a avisar o resultado de cada ação.
- Link de avaliação inválido ou vencido respondia 403 com "Fazer login". Agora mostra "Este link de avaliação não está disponível". A assinatura continua validada em `Review::order()`.
- A sugestão de tributação só marca de saída itens de confiança média ou alta.
- O KDS repete o bip a cada 8 s enquanto houver pedido aguardando aceite, e o erro de uma ação rola até ficar visível no celular.
- O Despacho abre na última filial usada ou na que tem rotas abertas, mostra o endereço de cada parada e destaca "Encerrar parada". Os balões da Veddi IA perderam as linhas em branco do topo.
- Erro de acerto de entregador no segundo clique corrigido: `DriverSettlementService::settle` devolvia `null->fresh()`.

### Onda 4 (salão, canais, estoque, financeiro, plataforma)

- Segurança: descrição de produto com `</script>` quebrava o JSON-LD da loja pública. O job de importação do cardápio seguia redirects sem validar o destino (SSRF). O webhook do Open Finance ficava aberto em produção sem segredo e um evento sem `itemId` sincronizava todas as conexões. O provedor de entrega parceira simulava entregador em produção e agora recusa.
- Salão: o "mapa" agora é um mapa (arrastar, setas, grade de 8 px, salvar layout; no PDV, desenho em tela `sm+` e agrupamento por zona no celular). Reservas ganharam confirmar, cancelar, faltou, fila com mesa e throttle. O rateio de gorjeta recusa período que se sobrepõe a rateio fechado.
- Despacho: faltava o botão "Cotar entregador parceiro" (e o cancelamento).
- Estoque: não havia como ligar validade/lote nem campos de lote na entrada manual; o `<rastro>` do XML se perdia ao salvar rascunho. Cotação elegia como "menor total" quem não cobria todos os itens e podia ser convertida por usuário de outra filial. A previsão usava a primeira filial com o filtro em "Todas".
- Importar cardápio: clique duplo aplicava a importação duas vezes. Falha do provedor aparecia como mensagem crua.
- Open Finance: falha de autenticação virava "0 lançamentos novos" com status ativo. Agora a conexão vai para `login_error` e a tela avisa.
- Teste grátis de módulo: a tela mostra dias restantes e que não há cobrança. Cancelar o teste pede confirmação, porque a empresa só tem um.
- `x-admin.alert` aceita `type` como apelido de `variant` (várias telas usavam `type="success"` e o valor era ignorado).

### Backlog resolvido e testado em 21/12/2026

Cada item tem teste em `tests/Feature/WaveFourBacklogTest.php` e foi conferido no navegador (Chrome, 390 e 1440 px, banco SQLite descartável).

Suíte PHP completa: 5.279 testes passaram e 3 falharam. Dois são os da sessão paralela (ver "Pendências"); `AiGuideTest` falhou só na rodada paralela, enquanto outra sessão editava `app/Services/Ai`, e passa sozinho.

- Rateio de gorjetas: o ajuste manual de uma pessoa ganhou tela (botão "Ajustar" no rascunho). Exige motivo, aceita valor negativo, nunca deixa o valor final abaixo de zero e só vale em rascunho da filial do usuário. A coluna "Distribuído" mostra o total ajustado e o calculado.
- Fila de espera: remover ou sentar alguém renumera a fila (1, 2, 3...) e refaz a estimativa de espera; quem entra depois não pula número.
- Escalas: o check-in de um turno só vale no dia do turno (o serviço recusa outra data e o botão só aparece para turnos de hoje). Antes, marcar o turno de outro dia distorcia o rateio.
- Loja pública: editar produto, categoria, filial, bairro atendido, avaliação ou empresa descarta o cache de 300 s na hora. Efeito colateral corrigido: produto excluído (soft delete) aparecia na vitrine porque a consulta tirava todos os escopos.
- JSON-LD da loja: o horário agora traz `dayOfWeek`, agrupa dias com o mesmo horário e omite os dias em que a filial não abre.
- Reservas: `hold_minutes` passou a ter uso. A lista mostra "Passou da tolerância de N min" na reserva pendente ou confirmada que não sentou.
- PDV (`/admin/pdv/impressao`): botões de quantidade do cardápio e das opções passaram de 24 a 28 px para 36 px.
- Importar cardápio: o limite diário só conta importação que chegou à IA (migração `2027_03_02_000001_add_ai_called_at_to_menu_import_jobs`, aplicar antes do código). Falha por link recusado, página fora do ar ou arquivo ilegível não gasta a cota; falha do provedor de IA gasta, porque o custo já ocorreu.
- Estado vazio do KDS ("Fila em dia") conferido em 390 e 1440 px, claro e escuro, sem rolagem horizontal.

### Pendências (decisão ou dado externo)

- Open Finance não tem fluxo de conexão: nada cria `BankOpenFinanceConnection` nem chama `createConnectToken`, então o card nunca aparece para um cliente real. Falta o widget Pluggy Connect e o callback com o `itemId`.
- Teste grátis sem "Contratar agora" durante o trial: `SubscriptionBillingService::activateModule` recusa módulo já ativo e alterá-lo mexe na cobrança do Asaas.
- Não testados em navegador real: código de 4 dígitos na tela de rastreio do cliente (exige sessão do chat) e push do `/gestor` (sem chaves VAPID).
- Dois testes falham por mudanças em andamento de outra sessão (`docs/ux-2026-12/`), reavaliados em 21/12 e ainda vermelhos: `OrderStatusBadgeTest` (Pedidos mostra "Aguardando aceite" num selo âmbar próprio em vez de `x-admin.order-status` vermelho) e `LayoutStandardTest` (botão âmbar em `order-acceptance-alarm.blade.php`). Reavalie quando essa sessão terminar.

## Como validar

1. Execute `composer lint:check`, `npm run build` e `npm run test:js`.
2. Execute `php -d memory_limit=1G vendor/bin/pest --parallel --processes=6 --compact`.
3. Use o ambiente SQLite descartável descrito em [auditoria de layout](../tests/Browser/layout/README.md). Habilite o financeiro no ambiente e na empresa de teste para acessar a página de resultado por canal.
4. No banco descartável, teste as três migrações nos dois sentidos. A reversão apaga os dados do funil, prazos e horários gravados.

## Preparação para publicação

- Aplique as migrações `2026_12_30_000001_add_prep_time_and_eta_columns`, `2026_12_30_100000_create_chat_funnel_sessions` e `2026_12_30_100001_add_branch_sla_warning` antes de carregar o novo código de pedidos nos processos web e de fila.
- Os valores iniciais são 20 minutos de preparo e 25 minutos de trajeto. Revise os tempos na edição da filial e configure exceções no cadastro do produto.
- A alteração de preço de um produto compartilhado vale para todas as filiais vinculadas. Confira a seleção antes de salvar.
- Valide as sugestões de IBS/CBS com a contabilidade e em homologação antes do uso real. A opção `FISCAL_IBSCBS_FALLBACK_BY_NCM` controla a aplicação automática na emissão. Para simular o preenchimento de uma empresa, use `php artisan fiscal:backfill-ibscbs ID_DA_EMPRESA --dry-run`.
- O relatório calcula margem de contribuição. Quando o CMV está desativado, o cálculo considera apenas o faturamento e as taxas.
