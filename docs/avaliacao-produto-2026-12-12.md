# Avaliação de produto e próximos passos — 12/12/2026

## Parecer

**Atualização após a execução das prioridades imediatas:** os achados abaixo registram a revisão inicial. O CI agora inclui `dev`, JavaScript, navegador e provas em MySQL; foi adicionado monitoramento opcional de scheduler/workers. Consulte o [registro da implementação e das validações](operacao-validacao-imediata.md). A homologação física, a restauração de backup da hospedagem e a ativação dos alertas no ambiente continuam pendentes.

O Veddi já tem uma base ampla para alimentação: pedidos próprios, PDV, mesas e comandas, pagamentos, produção, estoque, fiscal e marketplaces. O maior trabalho para uma oferta completa está em concluir a gestão financeira e comprovar a operação integrada em ambiente real. Novos módulos de relacionamento e logística podem ampliar a oferta depois dessa base.

“Completo” depende do público: uma lanchonete com delivery precisa de menos recursos que uma rede com salão, produção central e entrega própria. Esta análise adota como referência pequenos e médios negócios com balcão, salão e delivery. Não recomenda reproduzir todos os recursos dos concorrentes.

## Escopo e limites

- Revisão de arquitetura, rotas, documentação e amostras de código de três áreas: financeiro, operação de vendas/pagamentos e estoque/compras.
- Consulta às páginas oficiais de Sischef, Saipos e Consumer. Recursos anunciados pelos fornecedores não foram testados nos produtos.
- O Graphify foi consultado, mas retornou `Unknown tool`; a análise usou arquivos locais.
- Referência inicial do checkout: `42f5dcbae6d4b32bfbc9776ddef1de69b5b824ce`, com várias alterações locais, sobretudo no financeiro. O estado local mudou durante a leitura; esta avaliação não representa uma versão publicada ou um snapshot imutável.
- Sem acesso ao ambiente de produção, homologação de hardware, navegação completa da interface, ensaio de carga ou auditoria integral de segurança.
- “Não encontrado” significa ausência na amostra examinada, não prova de ausência no sistema inteiro.
- Durante a avaliação inicial, código de produto e alterações existentes foram preservados; apenas este relatório foi criado. A implementação posterior das prioridades está documentada no registro vinculado acima.

## O que já existe

| Área | Evidência atual | Leitura para o produto |
| --- | --- | --- |
| Plataforma SaaS | Cadastro, planos, cobrança, filiais, papéis e permissões em `CLAUDE.md`, rotas e serviços de empresa | Base comercial e multiempresa existente |
| Primeiros passos | Guia implementado, checklist e relatório de abandono em `docs/plano-cadastro-inicial.md` | Melhorar conversão com métricas; não criar outro onboarding |
| Canal próprio | Chat de pedidos, cupons, agendamento, entrega e retirada | Canal de venda existente |
| PDV e salão | Mesas, comandas, garçom, divisão por consumo, múltiplos pagamentos e fechamento de caixa | Não tratar esses recursos como pendências de desenvolvimento |
| Produção | Fila de cozinha, estações e impressão; testes `KitchenQueueTest` e `OrderStationTest` | Validar equipamentos e rotina de cada setor |
| Estoque | Ficha técnica, entradas XML/Focus, fornecedores, contagens, perdas, compras sugeridas e transferências | Base além de um estoque simples |
| Custos | CMV, margem e comparação entre consumo e contagem em `StockCostReport` | Conectar custos ao financeiro e às decisões do gestor |
| Pagamentos e fiscal | Pix, cartão, maquininha, estorno, carteira e documentos fiscais | Implementação não equivale a homologação em cada estabelecimento |
| Marketplaces | iFood, 99Food e Keeta, com guias e testes | Consolidar pendências por integração, sem refazer conectores |
| WhatsApp, API e totem | Notificações Meta, API externa/MCP e autoatendimento | Diferenciais existentes; validar adoção e confiabilidade |
| Financeiro local | Razão, contas, títulos, baixas, recorrências, compra gerando obrigação e código de recebíveis automáticos | Módulo em construção; ainda não equivale a uma gestão financeira completa |

## Comparação com outros sistemas

| Referência oficial | O que anuncia | Implicação para o Veddi |
| --- | --- | --- |
| [Sischef — funcionalidades](https://sischef.com/recursos-funcionalidades/) | PDV, KDS, estoque/CMV, financeiro com DRE/DFC e conciliação, fiscal, roteirização e app do entregador | A principal distância observada está em fechar financeiro e logística, não em começar PDV ou estoque |
| [Saipos — restaurante](https://saipos.com/sistema/restaurante) | DRE, fluxo de caixa e CMV integrados, relatórios por canal/unidade, garçom, QR Code, KDS e integrações | O gestor precisa enxergar resultado por canal e filial com dados consistentes |
| [Consumer — recursos](https://www.consumer.com.br/recursos) | PDV, comanda mobile, cardápio, estoque, fiscal, divisão de conta, entregador, fidelidade e cashback | Relacionamento com clientes e entrega própria são oportunidades posteriores |

As páginas acima foram consultadas em 12/12/2026. Esta comparação usa capacidades publicadas, sem comparar preço, qualidade, contrato ou limites de plano.

## Lista priorizada

P0: necessário para aceitar uma versão operacional. P1: completar a proposta de gestão. P2: ampliar competitividade conforme demanda. Esforços são relativos e não constituem prazo ou orçamento.

| Prioridade | Entrega | Situação observada | Critério de conclusão | Esforço |
| --- | --- | --- | --- | --- |
| P0 | CI da branch de trabalho | `.github/workflows/tests.yml` lista `develop`, mas não `dev`; não executa `npm run test:js` | Push/PR relevantes executam PHP, JavaScript e build; conferir também proteção de branch | Baixo |
| P0 | Regressão automática do checkout | Há scripts de navegador versionados para outras áreas; o documento do PDV registra regressões recentes fora da suíte contínua | Venda direta, mesa, comanda, divisão, recusa, estorno e retorno tardio executam no CI com evidências de falha | Médio |
| P0 | Concorrência no banco de operação | Testes consultados usam SQLite; documento do PDV aponta ausência de prova entre processos no MySQL | Dois caixas disputam estoque, terminal e recebimento em MySQL descartável sem duplicação ou saldo indevido | Médio |
| P0 | Homologação integrada | Documentos ainda distinguem testes de código de maquininha, impressão, fiscal e workers reais | Checklist aprovado no ambiente piloto, com comprovantes conciliados e retomada após falhas | Alto |
| P0 | Recuperação e alertas | Existem Horizon, `/health` e monitores; restauração e resposta operacional não foram comprovadas | Restaurar backup em ambiente isolado; definir perda máxima e tempo de recuperação; testar alertas de worker parado, fila atrasada e pagamento sem retorno | Médio |
| P1 | Concluir recebíveis e carteira | `PaymentReceivableService`, observer e job existem localmente; documentação ainda diz F0–F1 | Conciliar bruto, taxa, líquido, prazo, estorno e repasse entre pagamento, título e carteira; testar reprocessamento e filas | Alto |
| P1 | Conciliação bancária e de adquirentes | Models e plano existem; fluxo completo de importação e casamento não foi encontrado na amostra | OFX/CSV com deduplicação, correspondência sugerida, baixa, desfazer e pendências explicadas | Alto |
| P1 | DRE e fluxo de caixa | Dashboard financeiro atual lista contas e saldos; DRE e fluxo estão previstos em F4 | Resultado por competência, caixa previsto/realizado, vencidos e filtros por filial, com totais rastreáveis | Alto |
| P1 | Contador e fechamento | Plano prevê exportação, de-para e papel contador; `CLAUDE.md` registra acesso ainda pendente | Pacote mensal, permissões próprias, fechamento e reabertura auditados; validar demandas tributárias com contador | Médio/alto |
| P1 | Confiabilidade dos marketplaces | Guia 99Food registra conciliação não implementada; Keeta registra loja remota fechada sem atualização local | Revisar pendências no código atual; sincronizar disponibilidade remota e conferir repasses por canal sem duplicação | Médio/alto |
| P1 | Painel gerencial integrado | Já existem relatórios de vendas, itens, filiais e CMV | Reunir vendas, custos, taxas e despesas; explicar diferença entre faturamento, caixa e lucro por canal/filial | Médio |
| P1 | Piloto e experiência de uso | Há guia inicial e testes de navegação; operação completa por usuários não foi comprovada nesta revisão | Operadores concluem venda, erro, fechamento e consulta sem ajuda; medir abandono e chamados | Médio |
| P2 | CRM do restaurante | Cadastro e histórico existem; marketing documentado atende usuários das empresas, não consumidores dos restaurantes | Segmentação por recência/frequência/valor, campanhas com opt-in/opt-out, recompra e resultados mensuráveis | Médio/alto |
| P2 | Fidelidade ou cashback | Módulo dedicado não encontrado na amostra | Escolher um modelo; crédito e resgate com regras, estorno, proteção contra abuso e custo visível ao lojista | Médio/alto |
| P2 | Gestão de entregadores | Cálculo de frete e cobertura existem; despacho/rotas/app próprios não foram encontrados | Atribuição, acompanhamento, prova de entrega e acerto por turno; avaliar parceiro antes de construir app | Alto |
| P2 | Compras e perecíveis avançados | Lista sugerida e rascunho de entrada existem; lote/validade/FEFO e cotação formal não foram encontrados | Validar demanda; adicionar vencimento, rastreio e compra com aprovação sem duplicar o fluxo atual | Alto |
| P2 | Continuidade sem internet | Fluxo completo de venda offline não foi encontrado; detecção de totem offline não equivale a venda offline | Definir operação permitida durante queda e reconciliação posterior; testar estoque, pagamento e fiscal | Muito alto |

## Sequência recomendada

1. **Versão operacional:** CI, regressão de checkout, concorrência, homologação de equipamentos e teste de restauração. Executar um turno piloto e conciliar vendas, caixa, estoque e fiscal.
2. **Gestão financeira:** concluir recebíveis/carteira, conciliação, DRE/fluxo, exportação e fechamento. Reaproveitar `docs/plano-modulo-financeiro.md`.
3. **Gestão do negócio:** consolidar resultado por canal/filial, reforçar sincronização dos marketplaces e medir ativação/suporte.
4. **Expansão:** escolher CRM/fidelidade para aumentar recompra ou logística para entrega própria, conforme os primeiros clientes.
5. **Segmentos específicos:** lotes, produção central, compras avançadas e offline somente com necessidade validada.

Não iniciar todas as frentes juntas. Cada entrega deve ter responsável, dependências, cenários de aceite e versão de destino antes de receber prazo.

## Validação executada nesta revisão

Comando: `php -d memory_limit=1G vendor/bin/pest tests/Feature/Finance tests/Feature/CustomerMultiTenancyTest.php tests/Feature/Auth/RouteAccessMatrixTest.php --compact`.

Resultado: **54 testes aprovados, 297 asserções, 19,25 segundos**. A seleção cobre financeiro, isolamento de clientes e matriz de acesso. Não representa aprovação integral do projeto ou de arquivos adicionados após o início da execução.

As contagens de testes dos relatórios anteriores são históricas; não foram apresentadas como resultados desta revisão. Na avaliação inicial, build, navegador, suíte completa, dependências e ambiente de produção não foram revalidados. As verificações da implementação posterior estão registradas no documento de validação operacional; a suíte completa e o ambiente de produção permanecem fora dessa execução.

## Evidências locais para aprofundar

- Arquitetura e regras: `CLAUDE.md`, `routes/web.php`, `app/Providers/AppServiceProvider.php`.
- Financeiro: `app/Livewire/Admin/Finance/Dashboard.php`, `app/Services/Finance/PaymentReceivableService.php`, `app/Observers/PaymentFinanceObserver.php`, `docs/plano-modulo-financeiro.md`.
- Operação: `docs/pdv-pendencias-validacao-2026-12-10.md`, `docs/maquininha-producao.md`, `docs/totem-plano-producao.md`.
- Estoque: `app/Services/Supply/StockCostReport.php`, `app/Livewire/Admin/Stock/ShoppingList.php`, `app/Models/StockItem.php`.
- Integrações: `docs/99food-homologacao.md`, `docs/keeta-homologacao.md`, `docs/ifood-homologacao.md`.
- Ativação e manutenção: `docs/plano-cadastro-inicial.md`, `.github/workflows/tests.yml`, `.github/workflows/deploy.yml`, `app/Http/Controllers/HealthController.php`.

## Critério de produto completo para o público inicial

O lojista deve conseguir cadastrar a loja, vender pelos canais contratados, produzir, receber, emitir documento, controlar estoque, fechar caixa e entender o resultado. A equipe precisa recuperar falhas sem perder pedidos ou cobrar novamente por engano. A plataforma precisa demonstrar isolamento entre empresas, restauração e entrega de versões verificadas. CRM, logística própria e offline ampliam a oferta conforme o segmento; não são requisitos universais para o primeiro lançamento.
