# Auditoria Ponta a Ponta e Plano de Melhorias — Módulo de Estoque

> Data: 22/12/2026
> Metodologia multiagente com skills aplicadas:
> - **Backend, Fluxo, Importações/Exportações e Ajustes** (`investigate-first`, `surgical-patch`)
> - **Integrações Sistêmicas** (Pedidos, PDV, Comandas, Totem, iFood, 99Food, Keeta, API externa, Financeiro/DRE, Fiscal/MD-e, Cardápio/Fichas, Alertas) (`investigate-first`, `surgical-patch`)
> - **Design, UI/UX e Acessibilidade WCAG 2.1 AA** (`ui-ux-design-review`, `web-design-guidelines`)
> - **Front-end, Responsividade, Micro-interações e Leitor JS** (`responsive-design`, `micro-interactions`)
> - **Validação Independente** (`verify-and-stop`)

---

## 1. Status Geral da Validação do Fluxo

### O que foi validado ponta a ponta e confirmado íntegro
- **Fluxo completo do módulo:** Cadastros (`Itens`, `Revenda`, `Fornecedores`) → Compras (`Entradas` manual/XML/Focus MD-e, `Lista de compras`, `Cotações` com link público `/cotacao/{token}`) → Controle (`Contagem`, `Perdas`, `Extrato`, `Fichas pendentes`) → Custos (`Relatórios de custo`) → `Ajustes`.
- **Consumo automático em todos os canais de venda:** Chat, PDV, Comandas abertas, QR de Mesa, Totem, API Externa/WhatsApp e Marketplaces (iFood, 99Food, Keeta) executam criação de pedido e contexto (`OrderSupplyContext`) na mesma transação antes do `SyncOrderSuppliesJob::dispatch()->afterCommit()`, com resolução uniforme de complementos (`CartOptionPricing::resolve()`).
- **Cancelamentos automáticos e expiração:** Totem (`ExpireKioskOrdersJob`), Chat (`ExpireUnacceptedChatOrders`), PIX/Vindi (`ResolveExpiredVindiPaymentsJob`, `ProcessVindiWebhook`) e `ProcessOrder::failed` devolvem estoque sob lock transacional.
- **Rotinas agendadas e permissões:** `stock:reconcile-orders`, `stock:sync-focus-nfes`, `stock:check-expiring-lots`, `sales:notify` e `manager:alerts` registradas em `routes/console.php`; matriz de acesso coberta em `RouteAccessMatrixTest`.
- **Gate final de qualidade pós-correções:**
  - **496 testes Pest** (Supply, StockService, WaveFour, Integration, Audit Flows, Billing, Finance, RouteAccessMatrix, StockUnit): **100% aprovados** (2.571 assertions).
  - **310 testes Pest** de sanidade de marketplaces e importação de receitas (Food99, Keeta, MenuImportRecipeStep): **100% aprovados** (1.488 assertions).
  - **84 testes unitários JS** (`tests/JavaScript/*.test.mjs`): **100% aprovados**.
  - **Laravel Pint:** 46/46 arquivos PHP modificados/criados sem erros.
  - **Vite (`npm run build`):** 100 módulos compilados em 1,37s sem erros.

---

## 2. Bugs Encontrados e Corrigidos nesta Rodada

### 2.1 Backend, Cálculo de Custos, Importações, Exportações e FEFO
1. **Diluição de Custo Médio Ponderado (CMM) quando `avg_cost === null` (`StockEntryService`)** — Quando havia saldo vindo de contagem inicial (`avg_cost = null`), a primeira compra tratava o custo anterior como `R$ 0,00`, derrubando o CMM e distorcendo receitas e CMV. Corrigido para adotar o custo da compra quando `avg_cost` anterior é desconhecido.
2. **Parser de XML NF-e sem namespace (`NfeXmlParser`)** — `DOMXPath::query()` retorna `DOMNodeList` truthy mesmo vazio (`length === 0`), impedindo o fallback sem namespace (`//infNFe`, `//det`). Corrigido para checar `! $nodes || $nodes->length === 0`.
3. **Validações e preservação de metadados em `StockEntryService`** — `post()` agora bloqueia linhas sem vínculo (`stock_item_id === null && product_id === null`), `quantity <= 0` ou `purchase_unit_factor <= 0`; `correct()` preserva `supplier_code`, `supplier_name` e `supplier_ean`; `importFromXml()` rejeita NF-e sem itens, evita criar `StockItemSupplier` com `supplier_code` vazio, normaliza CNPJ (com/sem pontuação) para evitar fornecedores duplicados e registra `auth()->user()` nos movimentos de revenda.
4. **Restauração e ciclo de lotes FEFO (`StockLotService` + `StockTransferService` + `Losses`)**:
   - `restoreFefo()` agora desconta estornos anteriores (`TYPE_SALE_RESTORE`) por `(order_id, stock_item_lot_id)` e evita inflar lote acima de `initial_quantity`.
   - Lotes que vencem **hoje** permanecem `open` (`expires_at->lt(today())` em vez de `isPast()`).
   - `discardLot()` garante criação do pivot e dispara `PauseProductsBySupplyJob`.
   - `StockTransferService` ordena linhas por `stock_item_id` (evitando deadlock) e propaga lotes FEFO entre filiais via `StockLotService::transferFefo()`.
   - `Losses::reverseLoss()` reabre e restaura o `StockItemLot` vinculado ao estornar perda de lote.
5. **Cotações de compra (`PurchaseQuoteService` + `PurchaseQuoteForm`)**:
   - `convertToDraftEntries()` agora usa `lockForUpdate()` dentro da transação (bloqueando dupla conversão por clique duplo), soma `freight_cents` ao total da entrada e rateia proporcionalmente nas linhas.
   - `submitResponse()` valida status e expiração sob lock transacional.
   - `PurchaseQuoteForm::submit()` normaliza decimais PT-BR (`25,00`, `1.250,50`) antes da validação.
6. **Importação e Exportação CSV (`Items`, `Movements`, `Losses`)**:
   - `Items::exportCsv()` ganhou UTF-8 BOM, delimitador `;`, proteção completa contra formula injection (`^[=+\-@\t\r]`) e respeito aos filtros ativos da tela.
   - `Items::importCsv()` passou a aceitar `kind` em PT e EN (round-trip intacto), converter ISO-8859-1/Windows-1252 para UTF-8, bloquear `fator_compra <= 0`, ajustar `kg`/`l` para fator `1000`, rodar em `DB::transaction()` e reportar linhas ignoradas.
   - Proteção de fórmula reforçada (`\t`, `\r`) em `Movements` e `Losses`.
7. **Estoque de revenda (`StockService`)** — `adjust()` registra o delta real aplicado (`$newQty - $currentQty`) ao zerar o saldo, e `adjust()`/`setQuantity()` rejeitam pivot inexistente em vez de criar movimento fantasma.
8. **Sincronização Focus NFe MD-e (`FocusReceivedNfeService`)** — Erros permanentes de XML/CNPJ inválido não travam mais o cursor `received_nfe_last_version` em loop infinito (poison-pill), enquanto erros transitórios de API/banco continuam bloqueando o avanço com segurança.
9. **CMV sem refeição de equipe (`StockCostReport`)** — `consumptionAndLosses()` agora exclui pedidos internos (`whereNull('sale_order.staff_user_id')`), alinhando-se a `margins()` e `compareCosts()`.
10. **Unicidade cruzada de código de barras (`BarcodeResolver` + `Entries`)** — Verificação de unicidade agora cruza `stock_items`, `stock_item_barcodes` e `products` considerando equivalência EAN-13/UPC-A (zero à esquerda), e `Entries` valida duplicidade com erro de formulário em vez de exceção SQL.

### 2.2 Integrações Sistêmicas
11. **Fusão de comandas (`OrderService::mergeOpenTabs`)** — Agora transfere `stock_movements.order_id` da comanda origem para a destino, evitando perda de estorno de produtos de revenda se a comanda mesclada for cancelada depois.
12. **Estorno manual ConnectTEF (`Admin/Orders/Show`)** — Persiste a escolha "Já foi produzido?" (`orders.supply_kept_on_cancel`) mesmo quando aguarda retorno da maquininha (`$awaitsTerminal === true`).
13. **Desbloqueio de produtos por filial (`BranchModuleService` + `StockService::unblockAllBySupplyForBranch`)** — Ao remover o módulo `stock` de uma filial específica (mantendo ativo em outra), desbloqueia imediatamente produtos com `supply_blocked_at` daquela filial.
14. **Multi-filial parcial no Financeiro/DRE (`FinanceReportService`, `StockEntryFinanceService`, `ChannelProfitabilityService`)** — Verificação passou a ser por filial (`ModuleAccess::has($branchId, 'stock')`), evitando CMV `R$ 0,00` em filiais sem o módulo de estoque; DRE agora sinaliza `cmv_incomplete = true` (e soma custos conhecidos) quando algum item de revenda está sem custo de entrada; evitada dupla contagem de `cogs.packaging` no modo consumo.
15. **Política de cancelamento em webhooks/marketplaces (`ProcessVindiWebhook`, `Food99OrderStatusSync`, `KeetaOrderStatusSync`)** — Passam `$order` completo para `SupplyStockService::shouldKeepOnCancel()`, respeitando `production_sent_at` e `kiosk_released_at`.
16. **Auto-pausa por falta de insumo (`PauseProductsBySupplyJob`, `Recipe`, `Items`, `MenuRecipeImportApplierService`)** — Job agora valida módulo ativo por filial, ignora insumos inativos/arquivados e produtos soft-deleted; disparo adicionado em `Recipe::saveLine`, `Recipe::quickAddLine`, `Items::persistItem` (ao desativar insumo) e `MenuRecipeImportApplierService::apply`.
17. **Roteamento, permissões e webhook MD-e (`StockEntrypointController`, `PostLoginDestination`, `FocusReceivedNfeWebhookController`, `StockInitialize`, `SalesNotifier`, `ManagerAlerts`, `StockLotService`)**:
    - Alinhamento entre `StockEntrypointController`, `StockNavigation` e `Items` para usuários `stock.view`; `/admin/stock` preservado como `url.intended` pós-login.
    - Webhook Focus MD-e filtra por `issuer_cnpj` e prioriza `received_nfe_enabled DESC`.
    - `stock:initialize` corrige quantidades negativas para `0`.
    - Alertas de estoque baixo e lotes vencendo filtram estritamente empresas/filiais com módulo `stock` ativo.

### 2.3 Livewire, Contagem, Lista de Compras, Ajustes e Telas Blade/JS
18. **Guardas de módulo, filial e atomicidade nas telas Livewire** — `mount()`/`hydrate()` adicionados em `Losses`, `Movements`, `ShoppingList`, `Quotes`, `Suppliers`; `Quotes`, `ShoppingList`, `Settings` (MD-e) e `Entries` (`syncFocusNfes`) escopados por `lockedBranchId` e `Branch::withModule('stock')`; transações adicionadas em `Entries::persistDraft`/`duplicate`, `Count::createCount`, `ShoppingList::createDraftEntry`, `Recipe::applyBatchCopy`/`copyFromProduct`.
19. **Bugs críticos de operação em `ShoppingList`, `Count`, `Entries`, `Recipe`, `Coverage`, `Index`**:
    - `ShoppingList`: corrigida multiplicação indevida de 1000x quando `purchase_unit_name` estava vazio e ignorados itens com necessidade `<= 0`.
    - `Count`: bloqueada criação de contagem concorrente para mesma filial/escopo, corrigido `confirmExpected()` em saldo negativo, bloqueada abertura de contagem fechada em modo edição e permitido limpar valor digitado.
    - `Entries`: `loadLastFromSupplier()` agora popula `base_unit`; modal de detalhes corrigido (`total_cost` → `quantity * unit_cost` e `supplier_item_name` → `supplier_name`); dropdown Alpine "Adicionar item" ganhou `wire:key` reativo (não congela mais após criar item ou trocar filial/fornecedor); `x-enter-next` agora faz `blur` antes de `saveDraft()`; substituído `<flux:callout color="red">` por `<x-admin.alert variant="danger">`.
    - `Recipe`: `applyBatchCopy()` preserva linhas de complementos (`product_option_id IS NOT NULL`) dos produtos destino.
    - `Coverage`: `$withRecipe` exige receita base (`whereNull('product_option_id')`) e normaliza `external_name` com `mb_strtolower(trim(...))`.
    - `Index`: corrigido seletor de destaque do leitor para `#stock-product-row-{productId}-{branchId}` e validado `adjustMode`.
20. **Bugs de UI, Leitor JS, Mobile e Acessibilidade**:
    - `stock-scanner.js`: snapshot de `prevValue` movido para `focusin` + digitação lenta (não corrompe mais campos `type="number"` ao bipar código de barras); atalhos `/` e `Alt+N` respeitam `<dialog[open]>` e escolhem botão visível.
    - `barcode-wedge.js`: ignora `event.repeat` e exige gap recente antes de aceitar `Enter`/`Tab`.
    - `camera-scanner.js` + `camera-scanner-modal.blade.php`: bloqueia `open()` concorrente (sem vazamento de `MediaStream`/LED), pausa detecção quando outro `<dialog>` abre acima no modo contínuo, suporta `max-h-[90dvh] overflow-y-auto` em paisagem e adiciona `aria-pressed`/`aria-hidden`.
    - `settings.blade.php`: seções 2–4 ocultadas quando `$stockEnabled === false` (eliminando erros 403 ao clicar).
    - Erros de validação invisíveis corrigidos (`@error` com `role="alert"`) em `recipe`, `losses`, `coverage` e `settings`; erros duplicados removidos em 13 campos; `<x-admin.flash-error />` adicionado em `index` e `shopping-list`.
    - `count.blade.php`: eliminada corrida de duplo salvamento / perda na última linha ao pressionar `Enter`.
    - `wire:key` adicionado em todos os loops com estado; `wire:loading.attr="disabled"` + `wire:target` completos nas ações críticas e uploads; `confirm` adicionado em `convertBestToEntries`; `for="items-show-archived"` corrigido; popover do `barcode-bar` e `.table-stack tfoot` corrigidos para mobile 360px; `tab-nav` corrigido para centralizar abas agrupadas (`[aria-current=true]`); WhatsApp na lista de compras protegido contra bloqueador de pop-up no Safari/mobile; `scope="col"` aplicado nas tabelas e textos obsoletos ("Cobertura", "postar", "regra de alerta") corrigidos.

### Novos Testes de Regressão Criados
- `tests/Feature/Supply/StockBackendAuditFixesTest.php` (17 testes)
- `tests/Feature/Supply/StockIntegrationsAuditFixesTest.php` (13 testes)
- `tests/Feature/Supply/StockLivewireAuditFixesTest.php` (15 testes)
- `tests/Feature/Supply/StockFrontendUiAuditFixesTest.php` (testes Blade/UI/Settings/Entries/Flash)
- `tests/JavaScript/barcode-wedge.test.mjs` (+3 testes de `event.repeat`, timeout e `reset()`)

---

## 3. Plano de Melhorias Priorizado (Próximas Evoluções)

As correções acima fecharam todos os bugs P0/P1 e falhas críticas de integridade. O plano abaixo organiza as **evoluções de produto, arquitetura, UX, responsividade e integrações** identificadas pelos agentes.

### Fase M1 — Fluxos Operacionais Sem Fricção e Fechamento de Integrações (Prioridade Alta)

| # | Tema | Onde atuar | Melhoria proposta | Critério de aceite |
|---|---|---|---|---|
| M1.1 | **Ponte Previsão → Entrada / Cotação** | `ShoppingList.php`, `shopping-list.blade.php`, `Quotes.php` | No modo "Por previsão de consumo" da Lista de Compras, adicionar botões **"Gerar rascunho de entrada"**, **"Criar cotação"** e **"Copiar / WhatsApp"** (hoje o modo é apenas leitura). Adicionar também botão **"Cotar itens"** na Lista de Compras (por mínimo/par) pré-populando `Quotes`. | Usuário gera entrada ou cotação a partir da previsão em 1 clique, sem redigitar itens. |
| M1.2 | **Prompt "Já foi produzido?" nos Marketplaces** | `Admin/Orders/Index.php`, `Show.php`, `HandlesFood99Orders.php`, `HandlesKeetaOrders.php` | Integrar `OrderSupplyCancelPolicy::requiresProductionPrompt()` nos modais de cancelamento pela loja para iFood, 99Food e Keeta, gravando `orders.supply_kept_on_cancel` (hoje pedidos aceitos sempre viram perda sem perguntar). | Cancelar pedido aceito de marketplace exibe opção de devolver ou manter insumos como perda. |
| M1.3 | **Cancelamento parcial 99Food no estoque** | `Food99OrderActionService.php`, `Food99OrderEventProcessor.php` | Ao cancelar parcialmente itens na 99Food, atualizar quantidades efetivas e estornar estoque de revenda e insumos proporcionais. | Cancelamento parcial de 1 item na 99Food devolve o estoque correspondente sem duplicar estorno. |
| M1.4 | **CMV de revenda na Rentabilidade por Canal** | `ChannelProfitabilityService.php` | Somar o CMV de produtos de revenda (`StockCostReport` / `stock_movements`) além dos insumos, alinhando a margem por canal ao DRE. | Canal com venda apenas de bebidas/revenda exibe CMV real em vez de `R$ 0,00`. |
| M1.5 | **Ciclo FEFO completo em Contagem e Perdas manuais** | `StockLotService.php`, `Count.php`, `Losses.php` | Reconciliar lotes abertos ao fechar contagem com divergência negativa/positiva e permitir selecionar lote específico (ou consumir FEFO automaticamente) ao lançar perda manual em item com controle de validade. | Soma de `remaining_quantity` dos lotes abertos permanece coerente com `branch_stock_item.quantity` após contagens e perdas. |
| M1.6 | **Aviso de títulos financeiros mantidos ao estornar entrada** | `StockEntryService.php`, `Entries.php` | Expor o retorno `$kept` de `StockEntryFinanceService::cancelForReversedEntry()` no `reverse()` e exibir alerta claro quando houver parcelas já pagas ou em mês fechado que não foram canceladas automaticamente. | Ao estornar entrada com parcela paga, UI informa quantos títulos permanecem no Financeiro. |
| M1.7 | **Módulo por filial na navegação e política de cancelamento** | `EnsureSupplyStockEnabled.php`, `OrderSupplyCancelPolicy.php`, `StockNavigation.php` | Validar `ModuleAccess::has($branchId, 'stock')` para usuários presos a filial única sem o módulo, evitando exibir abas ou prompt de insumos em pedidos que nunca deram baixa. | Gerente de filial sem Estoque Geral não vê abas nem pergunta de insumos no cancelamento. |

---

### Fase M2 — Padronização de Arquitetura, Importação/Exportação e Manutenibilidade (Prioridade Média-Alta)

| # | Tema | Onde atuar | Melhoria proposta | Critério de aceite |
|---|---|---|---|---|
| M2.1 | **Centralizar CSV de Estoque (`StockCsvBuilder` / `StockCsvImporter`)** | `app/Support/Stock/` + `Items`, `Movements`, `Losses`, `CostReports` | Extrair builder único (padrão `Finance\Accountant\CsvBuilder`): BOM UTF-8, `;`, formatação decimal PT-BR consistente, escape contra formula injection, streaming via `cursor()`/`lazyById()` (removendo o corte silencioso de 5.000 linhas em `Movements` e `Losses`), e resumo linha a linha na importação com download de modelo CSV pronto em `Items`. | Todos os CSVs abrem no Excel PT-BR com decimais corretos, sem limite oculto de 5.000 linhas. |
| M2.2 | **Novas exportações faltantes** | `ShoppingList`, `Quotes`, `Suppliers`, `Index` (Revenda), `Entries` | Adicionar exportação CSV (respeitando filtros ativos) para histórico de entradas, matriz comparativa de cotações, fornecedores, lista de compras e saldos de revenda. | Todas as telas analíticas/listagens do estoque possuem exportação padronizada. |
| M2.3 | **Trait `EnsuresSupplyStockModule` + Services de domínio** | `app/Livewire/Admin/Stock/Concerns/` + `StockCountService`, `StockLossService` | Unificar guarda `mount()`/`hydrate()` e escopo de filiais (`lockedBranchId` + `withModule('stock')`) em uma única Concern; mover fechamento de contagem e lançamento/estorno de perda para Services dedicados (desacoplando regra de negócio dos componentes Livewire). | Nenhuma tela de estoque duplica regra de permissão/filial; fechamento de contagem e perdas testáveis via Service. |
| M2.4 | **Observabilidade de notas MD-e com erro + validação de webhook Focus** | `FocusReceivedNfeService.php`, `Admin/Stock/Settings` | Persistir log de chaves de acesso rejeitadas no sync MD-e para exibição em `Ajustes > Focus NFe` (permitindo reprocessar após corrigir CNPJ/config), e validar URL/token ao reutilizar webhook `nfe_recebida` existente na Focus NFe. | Admin enxerga notas recebidas que falharam na importação automática e consegue reprocessá-las. |
| M2.5 | **Ciclo completo de Fornecedores e Cotações** | `Suppliers.php`, `Quotes.php`, `PurchaseQuoteForm.php` | Adicionar filtro "Mostrar arquivados" + `restore()` em `Fornecedores`; adicionar ações de cancelar/encerrar/reabrir e paginação em `Cotações`, além de botão "Adicionar WhatsApp" inline no convite da cotação; exibir página amigável de status (em vez de 404 genérico) quando fornecedor abre link de cotação expirada ou já convertida. | Nenhum dead-end em fornecedores arquivados ou links expirados de cotação. |
| M2.6 | **Normalização definitiva de CNPJ/CPF + resiliência MIME XML** | Migration + `Supplier`, `Entries::importXml` | Normalizar `suppliers.document` (somente dígitos) via mutator/backfill e aceitar `extensions:xml` na validação de upload de NF-e (alguns XMLs sem prólogo `<?xml` são detectados como `text/plain` pelo `finfo`). | Upload de XML válido sem prólogo nunca é barrado pelo MIME; CNPJ nunca duplica por formatação. |

---

### Fase M3 — Jornada UX, Navegação e Design System (Prioridade Média)

| # | Tema | Onde atuar | Melhoria proposta | Critério de aceite |
|---|---|---|---|---|
| M3.1 | **Proteção contra perda de dados (`<x-admin.unsaved-guard>`)** | `entries.blade.php`, `quotes.blade.php`, `losses.blade.php`, `shopping-list.blade.php`, `count.blade.php` | Integrar o componente existente `<x-admin.unsaved-guard>` nos formulários multi-linha do estoque, protegendo contra cliques acidentais nas abas (`wire:navigate`). | Trocar de aba com rascunho/perda/cotação não salvo exibe confirmação antes de descartar. |
| M3.2 | **Fluxo contínuo em Fichas Técnicas e Onboarding acionável** | `coverage.blade.php`, `products/recipe.blade.php`, `items.blade.php` | Em `Recipe`, respeitar origem `?from=coverage` no botão voltar e adicionar CTA **"Salvar e ir para o próximo sem ficha"**; nos 4 cards de onboarding de `Itens`, transformar cada passo em link/CTA direto para a tela/ação correspondente. | Cadastrar 10 fichas pendentes exige metade dos cliques sem voltar à listagem a cada item. |
| M3.3 | **Persistência de filtros na URL (`#[Url]`) e preservação no `list-memory.js`** | `CostReports.php`, `Coverage.php`, `Index.php`, `Items.php`, `list-memory.js` | Adicionar `#[Url]` nos filtros principais de `CostReports`, `Coverage`, `Index` e `Items` (alinhado ao `docs/plano-padronizacao-ui.md`) e incluir transições `/admin/stock/* ↔ /admin/products/*` no `list-memory.js` para preservar filtros e posição de scroll. | Recarregar página ou voltar de `Editar produto`/`Ficha técnica` mantém filtros e scroll intactos. |
| M3.4 | **Padronização visual de componentes (`plano-padronizacao-ui.md`)** | Todas as 12 views de `livewire/admin/stock/` | Adotar `<x-admin.filter-card>`, `<x-admin.empty-state>` e `<x-admin.alert>` de forma consistente; padronizar capitalização (sentence case) e vocabulário ("Insumo" vs "Item", remover prefixo `+` dos botões); elevar `Gerar entrada` na Lista de Compras para destaque primário e rebaixar toggle de modo para segundário/segmented control; adicionar `wire:confirm` consistente em `saveAndPost` de `Entries`. | Todas as telas do estoque seguem a mesma hierarquia visual e padrões do restante do painel. |
| M3.5 | **Melhorias em `Itens` e `Cotações`** | `items.blade.php`, `quotes.blade.php`, `StockNavigation.php` | Exibir saldo da filial formatado via `StockUnit::format()` no modal `Mínimo e local` (hoje mostra float cru); permitir transferir múltiplos itens na mesma operação; considerar sub-aba explícita `Cotações` dentro do grupo `Compras` (ou destacar `aria-current="true"`). | Saldos formatados consistentemente e descoberta imediata de `Cotações`. |

---

### Fase M4 — Responsividade Mobile/Tablet, Micro-interações e Acessibilidade Avançada (Prioridade Média/Polimento)

| # | Tema | Onde atuar | Melhoria proposta | Critério de aceite |
|---|---|---|---|---|
| M4.1 | **Alvos de toque ≥ 44×44px em telas operacionais mobile** | `count.blade.php`, `entries.blade.php`, `shopping-list.blade.php`, `items.blade.php`, `quotes.blade.php`, `losses.blade.php`, `coverage.blade.php`, `tab-nav-grouped.blade.php` | Garantir `max-sm:min-h-11` nos botões de contagem (`+1 caixa`, `✓ Igual`, `Gravar`, filtros), ações de linha mobile, sub-abas e controles do popover do leitor; empilhar grids apertados de 360px em `shopping-list` (`grid-cols-[1fr_auto_auto]`) e códigos extras em `items` (`grid-cols-12`). | Operação em celular 360px (cozinha/depósito) sem toques errados nem campos comprimidos. |
| M4.2 | **Feedback em tempo real na Câmera Contínua e na Contagem** | `camera-scanner-modal.blade.php`, `camera-scanner.js`, `count.blade.php` | Espelhar o evento `stock-scan-feedback` **dentro** do modal da câmera (nome do item + badge verde/âmbar/vermelho + flash de 200ms na mira), pois o banner da página fica atrás do backdrop; na `Contagem`, mostrar estado por linha (`Salvando...` → `Salvo ✓` com fade suave) e feedback visível para valor inválido; adicionar controle opcional de zoom na câmera para rótulos pequenos. | Operador bipando 30 itens no celular sabe imediatamente se cada item foi reconhecido sem fechar a câmera. |
| M4.3 | **Performance percebida e feedback em ações longas** | `shopping-list`, `coverage`, `movements`, `items`, `entries`, `index`, `cost-reports`, `quotes`, `losses`, `recipe` | Aplicar `wire:loading.class="opacity-60 transition-opacity"` nos resultados durante trocas de filtro/modo; adicionar texto/spinner de carregamento nos botões de exportação CSV e submit de modais; aplicar `max-h-[60dvh] overflow-y-auto` no corpo dos modais longos (`item-form`, detalhes de entrada); adicionar indicadores de rolagem horizontal (fade lateral) nas tabelas largas em tablet (768–1024px). | Toda ação assíncrona dá feedback visual imediato; rodapé de modais nunca sai da tela. |
| M4.4 | **Acabamento WCAG 2.1 AA e `prefers-reduced-motion`** | `resources/css/app.css`, `purchase-quote-form.blade.php`, views de estoque | Adicionar regra global `@media (prefers-reduced-motion: reduce)` em `app.css`; ajustar contrastes restantes (`text-green-600` / `text-emerald-600` → `-700` no modo claro); adicionar `focus-visible:ring-2` nos botões customizados de `count`, `items`, `losses`, `quotes` e `shopping-list`; adicionar listener para `item-saved-another` (refocar primeiro campo + feedback inline no modal) e restaurar foco ao botão disparador ao fechar a câmera. | Navegação por teclado 100% visível, contraste ≥ 4.5:1 e respeito a preferência de movimento reduzido. |
| M4.5 | **Alertas de revenda e reconciliação sob demanda** | `SalesNotifier.php`, `ManagerAlerts.php`, `Coverage.php`, `StockCostReport.php` | Incluir produtos de revenda (`branch_product.track_stock = true`) abaixo do mínimo nos alertas diários; oferecer botão "Reconciliar pedidos recentes (48h)" após vincular item avulso em `Fichas pendentes`; alinhar precisão de `stock_item_lots.unit_cost` para 6 casas decimais (`decimal(12,6)`); revisar alertas e precisão multi-filial em `Coverage` quando visualização é consolidada. | Alertas cobrem revenda + insumos; vínculo em `Fichas pendentes` pode recalcular consumo imediatamente. |
