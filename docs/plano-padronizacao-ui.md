# Plano: padronização do layout, das tabelas, dos formulários e da navegação

Revisão de 08/12/2026 sobre a `dev` (`5591b69a`). Telas capturadas em 1440, 820 e 390 px (painel, loja sem dados, super admin e páginas públicas) em ambiente isolado com SQLite, e causas conferidas no código. Linhas citadas são desse estado.

**Fora da revisão:** tema escuro, modais abertos, estados de erro de validação, PDV com caixa aberto, fluxo de pedido do chat, telas do totem após o pareamento, leitor de tela, navegação só por teclado e medição de contraste. A etapa 7 cobre o que falta.

## O que já está bom

- Nenhuma rolagem horizontal em tablet ou celular.
- Nenhum campo sem rótulo acessível e nenhum botão de ícone sem nome.
- A maioria das telas usa a mesma largura de conteúdo e título de 24 px.
- Já existem componentes de padrão (`x-admin.page-header`, `form-card`, `form-actions`, `section-tabs`, `branch-nav`, `confirm-modal`). O problema é adoção: 18 views usam `page-header` e 48 escrevem o próprio `<h1>`.

## Decisões antes de começar

| # | Decisão | Recomendação |
|---|---------|--------------|
| D1 | Botão flutuante de Suporte: manter ou ficar só o item do menu? | Remover o flutuante. Ele cobre linhas, campos e chaves, e o item "Suporte via WhatsApp" já está no menu. |
| D2 | `/admin/kiosks/caixa` não tem link de entrada. Ligar ou remover? | Link "Fila do caixa" no cabeçalho de `/admin/kiosks`. A tela continua útil para o gerente. |
| D3 | Remover item de comanda pede confirmação? | Sim, com o `confirm-modal`. A remoção grava na hora. Se atrasar o salão, trocar por "Desfazer". |
| D4 | Criar registro: formulário na própria lista, página separada ou modal? | Até 4 campos: na lista (categorias, mesas, pausas). Acima disso: página própria (produto, filial, empresa). Não criar modais novos de cadastro. |
| D5 | Linhas de sugestão de venda dentro de Pedidos, Produtos, Estoque e Cupons | Manter só quando houver sugestão. O contador "Faltam N pedidos" fica no Dashboard e em Itens vendidos. |

## Padrão a seguir

Vale para tela nova e para cada tela corrigida.

| Item | Regra |
|------|-------|
| Cabeçalho | `x-admin.page-header` com título igual ao nome no menu, descrição de uma linha dizendo para que serve a tela e ações à direita. |
| Voltar | Página filha: seta do `page-header` (`back-route`). Filial: `branch-nav`. Sem "← Voltar" solto nem breadcrumb próprio. |
| Abas | Sempre abaixo do título (`section-tabs`). |
| Largura | A padrão do `flux:main`. Formulário longo pode limitar o cartão, não o cabeçalho. |
| Tabela | `<table class="table-stack">` com `data-label`; `th` 12 px, negrito, caixa alta, mesmo espaçamento; texto à esquerda, número à direita, ações à direita, com `th` e `td` iguais. |
| Ações de linha | Até 2: botão de ícone com `aria-label` e dica. Mais que isso: menu "⋯". Exclusão sempre pede confirmação. |
| Filtros | Um cartão acima da lista, com rótulo visível, contagem de resultados e valores na URL (`#[Url]`). |
| Status | Texto e cor vindos de um único lugar (método do model e um componente de selo). |
| Botões | Primário roxo, um por área, altura igual à dos campos ao lado. Verbo e objeto: "Salvar alterações", "Criar filial", "Novo cupom" (só a primeira maiúscula, sem "+" no texto). |
| Formulário | `form-card` por assunto, `form-actions` no fim, `unsaved-guard` quando houver campos que se perdem. Todo campo que não é óbvio tem `description` do Flux dizendo o efeito, o formato e um exemplo. |
| Lista vazia | Ícone, o que é a tela, o próximo passo e o botão que faz esse passo. |
| Bloqueio | Dizer o motivo real (plano, módulo, permissão ou configuração) e como resolver. |

## Testes que já estão no repositório

| Arquivo | O que faz | Estado hoje |
|---------|-----------|-------------|
| `tests/Unit/Ui/LayoutStandardTest.php` | Leitura estática das views. Congela a dívida atual de título, tabela, cor de status e exclusão sem confirmação; falha se piorar e também quando uma tela é corrigida e continua na lista. | Passa (4 testes) |
| `tests/Browser/layout/audit.cjs` | Percorre as telas no navegador e aponta status HTTP, erro de console, rolagem, rótulos, alinhamento, alvo de toque e título. | Falha: 88 ocorrências (30 de título, 8 de alinhamento, 47 de alvo de toque, 3 de console) |

```bash
./vendor/bin/pest tests/Unit/Ui/LayoutStandardTest.php
# navegador: seguir tests/Browser/layout/README.md (nunca usar o .env real)
```

Cada etapa só termina quando a lista correspondente no teste estático encolhe, os testes dela passam e a auditoria não mostra mais as ocorrências do que foi corrigido.

## Etapa 1: defeitos (prioridade alta)

### 1.1 Nova filial no limite do plano mostra o motivo errado

`app/Livewire/Admin/Branches/Form.php:368-371` grava `session()->flash('error', …)`, mas `branches/form.blade.php:20` só inclui `x-admin.flash-status`. A mensagem do limite nunca aparece. O usuário vê o formulário desabilitado e "Somente leitura — você não tem permissão" (`components/admin/form-actions.blade.php:24`), mesmo sendo o administrador.

**Correção:** aviso fixo (`x-admin.alert`) com o limite e link para os planos; `form-actions` recebe `readonly-reason` para não falar em permissão.

**Teste** (`tests/Feature/Admin/Branches/BranchPlanLimitNoticeTest.php`): administrador com o limite atingido vê "Limite de filiais do plano atual atingido" e não vê "não tem permissão"; abaixo do limite não vê nenhum dos dois; quem só tem `branches.view` na edição continua vendo o aviso de somente leitura.

### 1.2 Exclusão sem confirmação

- `super-admin/marketing/campaigns/index.blade.php:120` apaga o rascunho no primeiro clique.
- `admin/pdv/tab-terminal.blade.php:861` remove item da comanda no primeiro clique (D3).

**Teste:** os dois saem da lista do teste "botão que apaga ou desconecta registro pede confirmação".

### 1.3 Botão de Suporte cobre conteúdo (D1)

`layouts/app/sidebar.blade.php:466`. Visto sobre Pedidos, Relatório, Tributação em lote, Controle de notas, Itens vendidos, Impressoras e WhatsApp.

**Teste:** feature em `/admin/orders` com o número de suporte configurado: o link do WhatsApp aparece uma vez no menu e o botão flutuante não é renderizado.

### 1.4 Menores

| Defeito | Onde | Teste |
|---------|------|-------|
| `/docs` quebra com "Alpine is not defined": o pacote chama `Alpine.data` no topo e `/docs` não carrega o Alpine. | `resources/js/chat/chat-app.js:5`, `resources/js/admin/pdv-app.js:125` e demais `Alpine.data` fora de `alpine:init` | auditoria, suíte `public`, sem erro de console |
| `/payment/complete` fica em branco quando o navegador não deixa fechar a aba. | `resources/views/payment/complete.blade.php` | feature: a página diz que o pagamento terminou e que a aba pode ser fechada |
| Texto "O Email … conta vindi." | `admin/settings/company-settings.blade.php:57` | revisão |

## Etapa 2: fluxo e navegação

1. **Fila do caixa do totem sem entrada** (D2): hoje só se chega digitando a URL ou por link salvo.
2. **Menu:** "Relatório" e "Itens vendidos" ficam soltos fora do grupo "Pedidos" (`sidebar.blade.php:170-189`). Colocar no grupo e renomear para "Relatório de pedidos".
3. **Nome no menu diferente do título.** Usar um só nos três lugares (menu, `h1`, título da aba):

   | Menu | Título hoje | Usar |
   |------|-------------|------|
   | Relatório | Relatório de Pedidos | Relatório de pedidos |
   | Estoque | Itens de Estoque | Estoque (aba "Itens") |
   | Empresa | Configurações da Empresa | Empresa |
   | WhatsApp | Notificações WhatsApp | WhatsApp |
   | Cupons | Cupons de Desconto | Cupons |
   | Terminal PDV | PDV | PDV |
   | aba Comprar | Comprar / Lista de Compras | Lista de compras |
   | aba Fichas pendentes | Cobertura de ficha técnica | Fichas pendentes |
   | aba Custos | Relatórios de custo | Relatórios de custo (aba igual) |

4. **Três jeitos de sub-navegação:** abas do Estoque acima do título; Filiais com título, breadcrumb e abas (as abas cortam em "Mesas e c…" no computador); Minha conta com menu lateral. Aplicar a regra de abas abaixo do título e deixar as de filial quebrarem linha.
5. **WhatsApp:** o item do menu só aparece fora de produção (`sidebar.blade.php:355`) e o hub de Integrações não lista o canal. Quando o app da Meta for publicado, liberar o item e acrescentar o cartão no hub.

**Testes:** `tests/Feature/Admin/MenuTitleConsistencyTest.php` com dataset rota → nome, conferindo o texto no menu, no `h1` e no `<title>`; `/admin/kiosks` mostra o link da fila; `RouteAccessMatrixTest` continua passando sem mudança.

## Etapa 3: cabeçalhos

Trocar o `<h1>` solto por `x-admin.page-header` em lotes, um commit por módulo. A lista completa está no primeiro teste de `LayoutStandardTest`.

| Lote | Telas | Ponto específico |
|------|-------|------------------|
| 3a | Usuários, Tipos de usuário, permissões (empresa e super admin) | Título 20 px e largura menor que o resto |
| 3b | Fiscal | `fiscal/templates.blade.php:4` não tem `h1` (usa `flux:heading` sem nível) |
| 3c | Estoque, junto com o item 2.4 | |
| 3d | Pedidos, Cardápio, Cupons, Filiais, Carteira, Assinatura, PDV (fora do terminal) | |
| 3e | Super admin e marketing | Padronizar `<title>` com o prefixo "Super Admin —" |
| 3f | Minha conta (`partials/settings-heading.blade.php`) | Peso 500 em vez de 700 |

Toda tela ganha a descrição de uma linha. Hoje só parte tem.

**Teste:** a lista do teste estático esvazia lote a lote; a regra `h1` da auditoria zera.

## Etapa 4: tabelas, listas e filtros

1. **Alinhamento** (visível): `stock/entries.blade.php:406` ("Ações" com cabeçalho à direita e conteúdo à esquerda), `reports/_ranking.blade.php:47` (centro e direita), `fiscal/issue-control.blade.php:127` (caixa de seleção).
2. **Controle de notas** (`fiscal/issue-control.blade.php:127`): único com fonte 16 px, cabeçalho sem caixa alta e sem `table-stack`; o selo "Sem nota" quebra em duas linhas.
3. **`table-stack`** nas 18 tabelas listadas no segundo teste estático. Matriz de permissões pode rolar na horizontal com a primeira coluna fixa; nesse caso sai da lista com comentário.
4. **Selo de status do pedido:** quatro mapas de cor diferentes (`dashboard.blade.php:193`, `orders/index.blade.php:82` e `:309`, `orders/report.blade.php:178`, `pdv/report.blade.php`). O mesmo pedido muda de cor conforme a tela. Criar `<x-admin.order-status :order="$order" />`.
5. **Ações de linha:** hoje há ícone (Produtos, Cupons, Usuários), link de texto (itens e fornecedores), botão preenchido (Entradas), botão com borda (Filiais) e link azul (Fiscal). Aplicar a regra do padrão.
6. **Filtros:** cartão com título e contagem em Estoque e Notas; cartão sem título em relatórios; campos soltos em Pedidos, Produtos, Cupons e Usuários. Criar `<x-admin.filter-card>` e levar à URL os filtros de Relatório de pedidos, Produtos, Cupons, Usuários, Relatório PDV e Empresas.

**Testes:** `tests/Feature/Admin/OrderStatusBadgeTest.php` (dataset com cada status de `Order::statusLabel` e o caso "aguardando aceite": mesmas classes no Dashboard, em Pedidos e nos dois relatórios); para cada tela com filtro novo na URL, abrir com o parâmetro e conferir o resultado filtrado, incluindo que ID de filial de outra empresa não vaza dados.

## Etapa 5: botões, formulários e explicações

1. **Componente de botão primário.** Alturas de 32, 36, 40 e 44 px e classes de cor repetidas em dezenas de lugares. Criar `<x-admin.button>` sobre o `flux:button`.
2. **Altura de campos na mesma linha:** 40 e 44 px nas telas com leitor de código; 32 e 40 px em Controle de notas, empresa (super admin) e marketing.
3. **Cores fora da paleta:** "Ver Saldo" verde (Carteira), "Excluir" vermelho cheio (Totens), links azuis (Fiscal, Impressoras), botões de várias cores no detalhe do pedido. Emojis em títulos de Assinatura, Dashboard e pedido: trocar por heroicons.
4. **Rótulos de salvar e voltar:** hoje "Salvar", "Salvar configurações", "Salvar configuração", "Salvar Permissões", "Cancelar", "Voltar à lista". Aplicar "verbo + objeto"; "Cancelar" descarta, "Voltar" só navega.
5. **Explicações.** Revisar campo a campo, nesta ordem (mais dinheiro e mais dúvida primeiro): pagamentos e entrega da filial, produto e variações, cupom, dados fiscais, filtros de relatório, formulários do super admin.
6. **Rótulo visível** onde hoje só há placeholder: Supressões (`suppressions/index.blade.php:23-39`) e filtros soltos das listas.
7. **`unsaved-guard`** só existe em 7 telas. Incluir em produto, empresa (super admin), template, automação e campanha.

**Testes:** para cada formulário revisado, teste de renderização conferindo o texto de ajuda dos campos de preço, taxa e frete; teste de navegador manual do aviso de alteração não salva.

## Etapa 6: listas vazias, celular e acessibilidade

1. **Listas vazias sem próximo passo:** Totens, fila do caixa, Impressoras, Pausas, regras de embalagem, Relatório PDV, Produtos. Criar `<x-admin.empty-state>`.
2. **Alvos de toque menores que 32 px no celular:** "Configurar →" no Dashboard, alternância de visão e impressão em Pedidos, ações de Controle de notas e Notas, links de Fichas pendentes, ações de Entradas, breadcrumb de filial, "+ Horário", "Cancelar módulo", ícones de Usuários, Tipos e Cupons. Meta: 44 px nas telas de operação (pedidos, PDV, estoque).
3. **Datas e horas** aparecem no formato do navegador; nenhuma ação.

**Testes:** regra `alvo-menor-que-32px` da auditoria zera; para cada `empty-state`, feature com empresa sem dados conferindo o texto e o link do próximo passo (respeitando a permissão: quem não pode criar não vê o botão).

## Etapa 7: o que a revisão não cobriu

1. Rodar a auditoria com tema escuro (`colorScheme: 'dark'` no contexto).
2. Acrescentar `axe-core` à auditoria para contraste e papéis ARIA.
3. Percorrer teclado nos fluxos de pedido, PDV e cadastro de produto.
4. Capturar estados de erro de validação e modais.
5. Repetir a auditoria logado como gerente, caixa, cozinha, bar, entrega e garçom.

Registrar os achados como novos itens neste plano antes de corrigir.

### 7.x Achados (08/12)

Auditoria como gerente, caixa, cozinha, bar, entrega e garçom (computador e celular) e `axe-core` (WCAG 2 A/AA) nas telas do administrador, claro e escuro. Rodar: `THEME=dark AXE=<axe.min.js> node tests/Browser/layout/audit.cjs admin` e `... audit.cjs papeis`.

- 7.1 Clicar no texto ao lado de caixa/chave do Flux ligada por `<label for>` não marca (produto, categoria, estoque, empresa no Super Admin); a caixa também fica sem nome para leitor de tela.
- 7.2 Iniciais do usuário no menu lateral invisíveis (branco sobre cinza claro).
- 7.3 Contraste no claro: `neutral-400` usado como texto (2,6:1), `neutral-500` sobre o fundo da página (4,47:1), `yellow-600`/`green-600` em texto pequeno.
- 7.4 Contraste no escuro: links roxos (2,6:1) e texto `neutral-500` (3,5:1).
- 7.5 Link no meio de texto diferenciado só pela cor (estoque/configurações, impressoras).
- 7.6 Barra de progresso do guia sem nome.
- 7.7 Cozinha e bar: botão "Imprimir cupom" da fila com 24 px no celular.
- 7.8 PDV de cozinha e garçom com `h1` de 16 px: sem ação, é o cabeçalho compacto da tela de venda.
- 7.9 Texto de erro e botão destrutivo em vermelho com 3,8:1.
- 7.10 Chave "Ativo" do modal de cupom sem nome.
- 7.11 Cadastro de empresa no Super Admin com erros em inglês ("O campo name").
- Teclado (pedidos, pedido, produto) e modais (foco preso, Esc fecha): sem defeito. No PDV só a tela de escolha foi percorrida; falta a venda com caixa aberto.
- Estado: 7.1 a 7.7 e 7.9 a 7.11 corrigidos em 08/12, sem commit.
- Esperado, sem ação: `user-scalable=no` no totem (aparelho de autoatendimento); selo de pedido atrasado medido no meio da animação; 404 de `/admin/orders/8` para papéis presos a outra filial; vermelho `#b3261e` na prévia é a cor escolhida pela empresa.

## Ordem e entrega

1 → 2 → 4.1 a 4.4 → 3 → resto de 4 → 5 → 6 → 7. Etapas 1 e 2 mudam o que o usuário entende; as demais são acabamento e podem ir em lotes pequenos.

Em cada entrega: `composer lint`, `php artisan test`, `npm run build` quando mexer em CSS ou JS, e comparação das capturas antes e depois nos três tamanhos.
