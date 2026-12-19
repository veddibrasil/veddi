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
