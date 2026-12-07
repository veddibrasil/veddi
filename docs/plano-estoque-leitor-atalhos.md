# Plano: Validação do Estoque Geral, Leitor de Código de Barras e Atalhos de Pré-preenchimento

> Versão 1 — 07/12/2026.
> Baseado na auditoria direta do código atual da branch `dev` (módulo Estoque Geral E0–E6, commit `d1de78d9`), em benchmark de players do mercado (food service e ERPs) e nas diretrizes de `lean-build`, `UI/UX Design Review` (WCAG 2.1 AA + Heurísticas de Nielsen) e `micro-interactions`.
> Complementa `docs/plano-estoque-geral.md`. Feito para execução fase a fase, cada fase com escopo fechado, arquivos impactados, testes e critério de aceite.

---

## 0. Resumo Executivo

O núcleo do **Estoque Geral** (E0–E6) já está estruturalmente sólido no backend (`SupplyStockService`, `StockEntryService`, `NfeXmlParser`, `FocusReceivedNfeService`, `StockCostReport`). Porém, a validação ponta a ponta das telas e fluxos revelou **dois problemas claros**:

1. **Lacunas funcionais no fluxo atual** que impedem recursos já modelados no banco de funcionarem na prática (ex.: não existe UI para definir `min_quantity`, `par_quantity`, `location` ou `pause_products_when_empty`; a tela de produtos de revenda `Stock\Index` ficou sem rota; entradas manuais não permitem incluir produto de revenda; `NfeXmlParser` ignora `<cEAN>`; `Suppliers` ainda não usa `CnpjLookupInterface`).
2. **Fricção alta na operação diária**: falta suporte a leitor de código de barras (USB/Bluetooth e câmera do celular) nas telas de estoque e falta pré-preenchimento inteligente/atalhos para tarefas repetitivas (cadastro inicial, entradas recorrentes, perdas, contagem e ficha técnica).

**Objetivo deste plano:**
- Corrigir os gargalos e lacunas do fluxo atual do Estoque Geral (Fase **B0**).
- Integrar um **motor unificado de leitura de código de barras** (leitor USB/Bluetooth HID + câmera do celular compatível com Android e iOS Safari) em Itens, Entradas, Contagem, Perdas e Produtos de revenda (Fases **B1–B2**).
- Implementar **6 mecanismos de pré-preenchimento e corta-caminhos** (memória de contexto, último custo, chips de presets, catálogo inicial por segmento, ponte Comprar → Entrada, consulta GTIN opcional e cadastro contínuo) para reduzir drasticamente a digitação repetitiva (Fases **B3–B4**).

---

## 1. Validação do Fluxo Atual de Estoque Geral (Auditoria de Código)

Auditoria realizada sobre `app/Livewire/Admin/Stock/*`, `app/Livewire/Admin/Products/Recipe.php`, `app/Services/Supply/*`, `app/Support/Stock/StockNavigation.php`, `routes/web.php` e `database/migrations/2026_12_*`.

### 1.1 Lacunas críticas e bugs encontrados

| # | Severidade | Onde está no código | O que ocorre hoje | Impacto no cliente | Correção planejada |
|---|---|---|---|---|---|
| 1 | **Crítica** | `app/Livewire/Admin/Stock/Items.php` e `items.blade.php` | Não há nenhum campo na UI para editar `min_quantity`, `par_quantity`, `location` e `pause_products_when_empty` da tabela `branch_stock_item`. | A aba **Comprar** só mostra itens quando o saldo já ficou negativo; a **Contagem por local** não encontra nada; a **pausa automática (E4)** nunca pode ser ativada pelo cliente. | Fase **B0**: adicionar drawer/modal ou seção por filial em `Items` para configurar mínimo, ideal, local e pausa automática. |
| 2 | **Crítica** | `routes/web.php:239`, `StockNavigation.php`, `Stock/Index.php` | `/admin/stock` foi redirecionado para `Stock\Items::class`, deixando `Stock\Index` (estoque por unidade / produtos de revenda) sem rota e sem aba no menu. Além disso, `Items::mount()` não verifica `stock_module_enabled`. | Clientes que controlam bebidas/revenda por unidade perderam acesso à tela de estoque de produtos; empresas sem o módulo Estoque Geral ativo caem na tela de insumos. | Fase **B0**: restaurar aba **Produtos (revenda)** (`/admin/stock/products` → `Stock\Index`), ajustar fallback de `/admin/stock` conforme `stock_module_enabled` e incluir na matriz de rotas (`RouteAccessMatrixTest`). |
| 3 | **Alta** | `app/Livewire/Admin/Stock/Entries.php:185-205` e `entries.blade.php:72-127` | `addLine(int $stockItemId)` e o vínculo de linhas de XML só oferecem `StockItem`. Não há como adicionar ou vincular **produto de revenda (`product_id`)** na tela, embora `StockEntryService` já suporte `product_id` (plano §7). | O lojista precisa lançar bebidas/revenda fora das Entradas, duplicando trabalho ao receber NF-e mista (insumo + refrigerante). | Fase **B0**: permitir selecionar `StockItem` ou `Product` (`track_stock = true`) tanto na adição manual quanto no vínculo de XML. |
| 4 | **Alta** | `app/Livewire/Admin/Stock/Items.php:408-416` | A busca em Itens filtra só `name` (ignora `barcode`). Além disso, ao escolher uma filial em `branchFilter`, `whereHas('branchPivots', ...)` **esconde** itens ativos que ainda não tiveram movimento naquela filial. | Bipar/buscar por código de barras não retorna nada; filtrar por filial faz itens recém-cadastrados "sumirem". | Fase **B0/B1**: buscar por `name` OU `barcode` e usar `leftJoin`/eager load sem ocultar itens zerados da filial. |
| 5 | **Alta** | `database/migrations/2026_12_05_000001_create_supply_stock_tables.php:33` | `stock_items.barcode` não possui índice (`['company_id', 'barcode']`) e `Items::save()` não alerta nem impede duplicidade de código na mesma empresa. | Busca por bipagem faz table scan; dois itens com mesmo EAN causam ambiguidade na entrada e contagem. | Fase **B1**: migration adicionando índice composto `['company_id', 'barcode']` e validação de unicidade por empresa (itens não deletados). |
| 6 | **Média** | `app/Services/Supply/NfeXmlParser.php:131-168` | O parser lê `cProd`, `xProd`, `uCom`, `qCom`, mas ignora `<cEAN>` e `<cEANTrib>` presentes na NF-e. | Perde a chance de vincular itens automaticamente pelo código de barras logo na **1ª nota** de um fornecedor novo, e de preencher o `barcode` do cadastro sem digitação. | Fase **B1**: extrair `cEAN` / `cEANTrib` (ignorando `"SEM GTIN"` e vazios) e usar como fallback automático de vínculo + backfill opcional. |
| 7 | **Média** | `app/Livewire/Admin/Stock/Suppliers.php` | Cadastro de fornecedor não utiliza `CnpjLookupInterface` (`BrasilApiCnpjLookup`), apesar de já existir no projeto e estar previsto no plano §8. | Cliente precisa digitar manualmente razão social, telefone e e-mail de todo fornecedor. | Fase **B3**: botão "Buscar CNPJ" usando `CnpjLookupInterface`. |
| 8 | **Média** | `app/Livewire/Admin/Stock/Entries.php:410-417` | `openXmlImport()` inicializa `$xmlBranchId = ''` mesmo quando a empresa tem apenas 1 filial ativa. E `saveDraft()` exige voltar à tabela e clicar "Lançar" + confirmar em outro passo. | Cliques extras desnecessários em toda entrada. | Fase **B0/B3**: auto-selecionar filial única/última usada e adicionar ação "Salvar e lançar" em 1 clique. |
| 9 | **Média** | `app/Livewire/Admin/Stock/Items.php:232-365` | Importação/exportação CSV não inclui colunas `codigo_barras`, `estoque_minimo`, `estoque_ideal` e `local`. | Quem migra planilha perde códigos de barras e parâmetros de compra. | Fase **B1/B3**: adicionar colunas opcionais mantendo retrocompatibilidade total com o CSV atual. |
| 10 | **Baixa** | `app/Livewire/Admin/Products/Recipe.php:248-253` | Cálculo de custo da ficha técnica pega sempre a primeira filial ativa sem seletor de filial para empresas multi-filial. | Em redes com preços de compra diferentes por loja, o custo exibido pode não ser o da filial desejada. | Fase **B3**: seletor discreto de filial quando houver mais de uma filial ativa. |

### 1.2 Pontos de fricção de UX (avaliação com `UI/UX Design Review` e Heurísticas de Nielsen)

| Tela | Fricção observada hoje | Heurística / Critério WCAG afetado | Oportunidade de melhoria |
|---|---|---|---|
| **Itens** (`Items`) | Modal exige preencher nome, tipo, unidade, unidade de compra, fator, código e fornecedor do zero; fecha ao salvar cada item. | Nielsen #6 (*Reconhecimento > Memorização*), #7 (*Eficiência*) | Chips de fator de compra (`1 kg`, `Caixa 24`, etc.), "Salvar e criar outro" mantendo categoria/fornecedor, e Kit Inicial por segmento. |
| **Entradas** (`Entries`) | `unit_cost` nasce vazio em toda linha; dropdown simples sem busca por código; sem ponte da aba Comprar; sem "Repetir última compra". | Nielsen #6, #7 | Bipagem direta (`+1` ou adiciona linha), último custo pré-preenchido com badge de referência, "Repetir última compra do fornecedor", "Gerar entrada da lista de compras". |
| **Contagem** (`Count`) | Lista plana sem busca nem barra de progresso; precisa clicar "Salvar" linha por linha; exige digitar em unidade base (`g`/`ml`) em vez da unidade de compra (`caixa`/`pacote`); campo `Local` é texto livre sem sugestões. | Nielsen #1 (*Visibilidade de status*), #5 (*Prevenção de erros*), #7; WCAG 2.5.8 (alvos de toque mobile ≥ 44×44px) | Modo bipagem contínua (`+1`), autosave no `blur`/`Enter`, barra de progresso (`14/62`), filtro "Só pendentes", entrada opcional em unidade de compra (`2 cx + 3 un`) e sugestões de local. |
| **Perdas** (`Losses`) | `<flux:select>` plano para escolher item; campo `Motivo` em branco toda vez; 1 item por vez (fecha o formulário ao salvar). | Nielsen #6, #7 | Bipagem para selecionar item, chips rápidos de motivo (`Vencido`, `Queimado`, `Quebrado`, `Uso interno`, `Cortesia`), "Lançar e adicionar outra" preservando filial e motivo. |
| **Ficha técnica** (`Recipe`) | Modal fecha após cada ingrediente (um lanche com 10 ingredientes = 10 ciclos de abrir modal); `<flux:select>` sem busca. | Nielsen #7 | Barra de adição rápida inline no topo da tabela (seleciona/busca insumo → digita qtd → `Enter` adiciona e volta foco para próximo insumo). |

---

## 2. Benchmark de Mercado (Players de Food Service e ERPs)

Pesquisa realizada sobre os principais players que atendem restaurantes, bares, lanchonetes e varejo/estoque no Brasil e exterior:

| Player | Segmento | Como faz Leitor de Código de Barras | Como faz Pré-preenchimento e Atalhos | O que adotar no Veddi | O que NÃO adotar (`lean-build`) |
|---|---|---|---|---|---|
| **Saipos** | Food service BR | Bipagem focada em PDV/bebidas industrializadas e busca de cadastro via EAN; baixa automática por ficha técnica. | Robô de NF-e (SEFAZ) pré-preenchendo entradas e vínculo de itens recorrentes; alertas de estoque mínimo. | Reforçar ponte NF-e (`<cEAN>` + `StockItemSupplier`) + baixa de revenda e insumos unificada na entrada. | Fluxo complexo de KDS por código de barras (fora de escopo do estoque). |
| **Yooga** | Food service PME BR | Leitura de EAN em cadastro e frente de caixa; operação simplificada para equipes pequenas. | Foco em "gestão suave": menos telas, sugestões prontas e entrada simplificada via nota fiscal. | Simplicidade extrema: 1 clique "Salvar e lançar", chips de motivo/unidade e kits prontos por segmento. | — |
| **Bling** | ERP BR | **Check-in de Recebimentos** (bipa itens físicos contra a NF-e importada) e **Conferência de Estoque** pelo celular (câmera ou leitor Bluetooth) com modo `+1` ou multiplicador (`qtd + bip`). | Vínculo automático por GTIN/EAN na importação de XML; busca de cadastro por código de barras. | **Conferência por bipagem** nas Entradas (manual e XML) e na Contagem pelo celular; suporte a quantidade + bipagem. | Expedição/picking multi-depósito para e-commerce. |
| **Tiny ERP / Omie** | ERP BR | Bipagem na conferência de compras separando divergências e no balanço/inventário via pistola USB/Bluetooth. | Auto-preenchimento de cadastro fiscal/produto via CNPJ e bases de GTIN/EAN; duplicação de pedidos/entradas anteriores. | Lookup de CNPJ em fornecedores (já temos `CnpjLookupInterface`), duplicar/repetir compra e consulta opcional de GTIN. | Emissão de etiquetas próprias complexas com layout customizável no MVP. |
| **MarketMan** | Food service global | App mobile usa câmera do celular na contagem; **ao bipar código desconhecido, abre vínculo em 1 passo** para associar a item existente ou criar novo. | **Shelf-to-sheet** (organização por local físico: freezer, seco, bar), contagem com **unidade flexível** (ex.: `1 caixa + 2 un`), pré-preenchimento opcional do esperado (com modo cego para itens caros). | **Vínculo em 1 passo** para código não cadastrado, contagem por local com sugestões, input na unidade de compra (`cx`/`pct`) e pré-preenchimento controlado. | OCR pago por foto de nota fiscal em papel (no Brasil já temos XML/Focus NFe, muito mais preciso). |
| **Toast (xtraCHEF)** | Food service global | Leitura por código de barras na contagem para evitar rolagem longa; foco pesado em automatização de faturas. | Último preço pago pré-preenchido e alerta de variação abrupta de custo; modelos de receitas copiáveis. | Pré-preenchimento do **último custo** na entrada + alerta visual se o custo variar muito (ex.: erro de digitação de fator/preço). | Integração contábil ERP enterprise. |
| **Odoo Inventory** | WMS / Estoque global | Feedback sensorial imediato: **beep agudo + flash verde** no acerto, **bipe grave + vermelho** no erro; cada bip soma `+1` em tempo real sem tocar na tela. | Padrões por tipo de operação, botões grandes `+` / `-` para mão ocupada na cozinha/estoque. | **Micro-interações sensoriais** (Web Audio API + vibração + flash visual 150ms) e alvos de toque grandes no celular. | Folha impressa de códigos de comando (VALIDATE/PACK) e GS1-128 de lotes/paletes. |

### Conclusão do Benchmark para Catálogo GTIN no Brasil
- **Open Food Facts BR** (`br.openfoodfacts.org/api/v2/product/{ean}.json`): gratuito, sem token obrigatório, ótima cobertura para alimentos e bebidas industrializadas (retorna nome, marca e peso/volume líquido como `350 ml` ou `1 kg`). Não cobre bem limpeza/embalagens.
- **Bluesoft Cosmos** (`cosmos.bluesoft.com.br/api/gtins/{ean}`): melhor cobertura nacional geral (alimentos, limpeza, embalagens, NCM), porém requer token pago/plano (`X-Cosmos-Token`).
- **Estratégia ideal (cascata atrás de Contract `GtinLookupInterface`):**
  1. Primeiro busca na própria empresa (`stock_items`, `products` e histórico de `stock_entry_lines` via `cEAN`).
  2. Se for cadastro novo e o usuário clicar em "Preencher pelo código" (ou bipar no campo de código do modal), consulta **cache compartilhado local** (`gtin_cache` 30 dias) → **Cosmos** (se `COSMOS_API_TOKEN` configurado) → **Open Food Facts BR** (fallback gratuito).
  3. Timeout curto (`2s`), falha silenciosa sem travar o formulário.

---

## 3. Arquitetura da Integração com Leitor de Código de Barras

### 3.1 Princípio (`lean-build`)
Não criar duas implementações isoladas. O projeto já tem um detector de leitor USB HID maduro em `resources/js/admin/pdv-app.js` (linhas 26–67, com guard para `wire:navigate` e `looksLikeBarcode` em `pdv-shortcuts.js`). Vamos **extrair e generalizar** esse núcleo para um módulo reutilizável que combina:

1. **Canal 1 — Leitor físico USB / Bluetooth (modo teclado HID / keyboard-wedge):**
   - Funciona plug-and-play no desktop, tablet ou celular pareado via Bluetooth sem driver nem QZ Tray.
   - Detecta rajada rápida de teclas (`gap < 50ms`, mínimo 4 caracteres, finalizado por `Enter` ou `Tab`).
   - **Proteção contra foco em campos numéricos** (reutilizando `looksLikeBarcode()`): se o operador bipar acidentalmente com o cursor no campo "Quantidade" ou "Custo", intercepta, limpa o valor numérico sujo e redireciona o código para o handler de bipagem da tela!
   - Guard de ciclo de vida SPA (`wire:navigate`), evitando listeners duplicados em `window`.

2. **Canal 2 — Leitor por Câmera do Celular / Tablet (Web):**
   - **Biblioteca recomendada:** `barcode-detector` (`barcode-detector/ponyfill`), que usa a API nativa `BarcodeDetector` no Android/Chrome (aceleração por hardware, zero overhead) e faz fallback transparente para **`zxing-wasm`** no **iOS Safari** e Firefox — evitando `html5-qrcode`, cujo repositório original está sem manutenção e sofre com foco em iPhones.
   - **Importação sob demanda (`dynamic import()`):** o bundle WASM só é carregado quando o usuário clica no ícone de câmera, mantendo zero impacto no bundle inicial do painel administrativo.
   - **Formatos suportados:** `ean_13`, `ean_8`, `upc_a`, `upc_e`, `itf` (ITF-14 para caixas/fardos fechados!), `code_128`, `code_39`, `qr_code`.
   - **Requisitos mobile críticos:**
     - `facingMode: { ideal: 'environment' }`, resolução `1280×720` ideal.
     - Loop throttled a cada `180ms` (evita aquecimento e drenagem de bateria).
     - **Botão de Lanterna (`torch`)** usando `track.applyConstraints({ advanced: [{ torch }] })` — essencial para câmara fria e depósito com pouca luz.
     - **Cooldown de 1,5s** para o mesmo código consecutivo (evita ler o mesmo item 3× em 0,5s), com opção de alternar modo **Bip Único** (fecha câmera após ler, ex.: cadastro/perda) vs **Bip Contínuo** (mantém câmera aberta somando `+1`, ex.: contagem e conferência de entrada).
     - Exige HTTPS (já atendido em produção; em `localhost` funciona nativamente). Se permissão de câmera for negada ou HTTP inseguro, exibe instrução clara e mantém digitação/leitor USB operantes.

3. **Micro-interações e Acessibilidade (`micro-interactions` + `UI/UX Design Review`):**
   - **Áudio sintético leve via Web Audio API** (sem arquivos MP3 extras):
     - Sucesso: tom curto `880 Hz` (80ms) — unmistakably positivo.
     - Novo item / aviso (código não cadastrado): dois tons curtos `520 Hz → 440 Hz`.
     - Erro: tom grave `220 Hz` (160ms).
     - Toggle "Som ligado/desligado" salvo em `localStorage`.
   - **Háptico (mobile):** `navigator.vibrate(40)` no acerto; `navigator.vibrate([60, 40, 60])` no erro.
   - **Visual (150ms ease-out, respeitando `prefers-reduced-motion`):**
     - Linha recém-bipada recebe highlight verde breve (`bg-emerald-100/70 transition-colors duration-200`) e faz `scrollIntoView({ block: 'nearest' })`.
     - Badge de status do leitor no topo da tela (`Leitor pronto` / ícone câmera) + região `aria-live="polite"` anunciando `"Coca-Cola 350ml: quantidade atualizada para 12"` para leitores de tela.
   - **Alvos de toque mobile:** botões de câmera, lanterna e `+` / `-` com mínimo de `44×44px` (`min-h-11 min-w-11`).

### 3.2 Modelo de Dados e Serviço de Resolução de Código

**Regra de ouro (multi-tenancy):** toda resolução filtra estritamente por `company_id` (e `branch_id` quando aplicável).

**Migration leve (Fase B1):**
1. Em `stock_items`:
   - Adicionar índice `['company_id', 'barcode']` (permitindo múltiplos `NULL`).
2. Nova tabela `stock_item_barcodes` (opcional/enxuta — resolve um caso real de food service sem complicar o cadastro):
   - *Por quê?* Um restaurante compra **Caixa de Leite (ITF-14, fator 12)** e também bipa a **Unidade de Leite (EAN-13, fator 1)** na contagem/perda.
   - Colunas: `id`, `company_id`, `stock_item_id`, `barcode` (string 60), `unit_label` (ex.: `'Caixa 12un'`, nullable), `factor_override` (decimal 14,3 nullable — se preenchido, bipar essa caixa já soma `12` em vez de `1`!), `timestamps`.
   - Índice único: `['company_id', 'barcode']`.
   - **Simplicidade na UI:** o campo principal `stock_items.barcode` continua sendo o código primário (fator padrão do item); códigos adicionais (como código da caixa fechada) ficam num bloco recolhido "Códigos adicionais (caixa/fardo)" dentro do modal do item, sem poluir quem usa só 1 código!

**Serviço único `App\Services\Supply\BarcodeResolver`:**
Dado `(Company $company, string $rawCode, ?Branch $branch = null)`, normaliza espaços/zeros à esquerda quando apropriado e resolve na ordem:
1. `stock_items` ativos da empresa (`barcode = $code`).
2. `stock_item_barcodes` da empresa (`barcode = $code`) → retorna o `StockItem` + `factor_override` + `unit_label`.
3. `products` ativos da empresa (`barcode = $code`, indicando se tem `track_stock = true` na filial).
4. Caso não encontre → retorna DTO `BarcodeResolution(found: false, normalizedCode: $code)` para a tela oferecer o **fluxo de vínculo em 1 passo** (estilo MarketMan).

> **Sobre códigos de balança (EAN-13 começando com `20`–`29`):** comum em açougues/padarias (embute código interno + peso ou preço). Como exige configuração do layout da etiqueta da balança (Toledo/Filizola), fica **fora do escopo inicial** (`[A DECIDIR]`), mas o `BarcodeResolver` já nasce preparado como ponto único de extensão caso algum cliente precise.

### 3.3 Comportamento do Leitor em Cada Tela do Estoque

| Tela | Modo padrão ao bipar | Se o código existir | Se o código NÃO existir |
|---|---|---|---|
| **Itens** (`/admin/stock`) | Busca rápida / filtro (e dentro do modal de cadastro, preenche `form_barcode` + oferece auto-preenchimento GTIN). | Filtra e destaca o item encontrado (com botão rápido "Editar" / "Extrato"). | Banner inline: *"Código `789...` não encontrado."* + botão **"Cadastrar com este código"** (abre modal já com `form_barcode` preenchido). |
| **Entradas — Manual** (`/admin/stock/entries`) | Adição / incremento contínuo (`+1` na unidade de compra ou `factor_override`). | Se já está nas linhas do rascunho → incrementa `qty` (`+1`) com beep + flash verde. Se não está → adiciona linha (insumo OU produto de revenda) com unidade de compra, fator e **último custo** pré-preenchidos. | Micro-modal **Vínculo em 1 passo**: (a) buscar e vincular o código a um item/produto já cadastrado (grava o `barcode` nele e já adiciona na entrada), ou (b) criar item rápido ali mesmo sem perder o rascunho! |
| **Entradas — Conferência de XML/Focus** (`/admin/stock/entries`) | Conferência física (estilo Bling Check-in). | Destaca a linha correspondente da NF-e e incrementa contador "Conferido" (`checked_qty` na UI / rascunho), sinalizando verde quando bate com a nota e âmbar se divergir. | Avisa *"Item bipado não consta nesta NF-e"* ou permite vincular à linha sem vínculo da nota. |
| **Contagem** (`/admin/stock/counts`) | Dois modos alternáveis por pill no topo: **Somar (+1 por bip)** (padrão com câmera/leitor) ou **Localizar e digitar**. | Em **+1**: incrementa a linha (respeitando `factor_override` se bipou caixa fechada!), salva automaticamente no banco (`saveLine`) e mostra toast com total atual. Em **Localizar**: rola até a linha e foca o input de quantidade. | Micro-modal "Vincular código a um item desta contagem" (salva o `barcode` no item e já contabiliza). |
| **Perdas** (`/admin/stock/losses`) | Seleção rápida no formulário de perda. | Seleciona o item automaticamente, exibe saldo atual/unidade e move foco para Quantidade (ou soma `+1` se já selecionado). | Oferece vincular o código a um item existente ou abrir cadastro. |
| **Produtos (revenda)** (`/admin/stock/products`) | Busca rápida / ajuste rápido. | Filtra o produto pelo `products.barcode` e permite abrir direto o modal de ajuste. | Informa código não encontrado nos produtos de revenda. |

---

## 4. Sistema de Pré-preenchimento e Atalhos ("Corta-caminhos")

Desenhado sob a heurística **Reconhecimento em vez de Memorização** (Nielsen #6) e **Flexibilidade e Eficiência de Uso** (Nielsen #7), evitando que o cliente redigite informações repetitivas.

### 4.1 Camada 1 — Padrões Inteligentes e Memória de Contexto (zero esforço)

1. **Filial automática sempre preenchida:**
   - Se a empresa tem **1 filial ativa**: todos os selects de filial (`Entries`, `XML Import`, `Count`, `Losses`, `Items`) já vêm pré-selecionados e podem ser exibidos de forma compacta/discreta.
   - Se tem **2+ filiais**: persiste a última filial utilizada por usuário+empresa (`stock_last_branch_id` em `session` / `localStorage`, sempre respeitando `lockedBranchId`), pré-preenchendo novos formulários e filtros iniciais.
2. **Último custo automático nas Entradas:**
   - Ao adicionar um `StockItem` ou `Product` em `Entries::addLine()`, o backend consulta o `unit_cost` da última `stock_entry_line` de entrada `posted` para aquele item naquela filial (e, se não houver, calcula `avg_cost × purchase_unit_factor`).
   - O campo já vem preenchido, acompanhado de dica discreta (*"Último: R$ 42,90"*). Se o preço mudou mais de 30% em relação ao último, mostra um alerta suave âmbar (prevenção de erro de digitação, ex.: digitou valor total da caixa no lugar do unitário — Nielsen #5!).
3. **Fornecedor padrão + CNPJ automático:**
   - Em `Suppliers`, ao digitar um CNPJ (14 dígitos), botão "Buscar dados" chama `CnpjLookupInterface` (`BrasilApiCnpjLookup`) e pré-preenche Nome/Razão Social, telefone e e-mail.
   - Em `Entries`, se o usuário escolher um fornecedor primeiro, o dropdown de itens prioriza no topo os itens cujo `default_supplier_id` é aquele fornecedor.

### 4.2 Camada 2 — Chips de Presets Rápidos (1 clique em vez de digitar)

| Tela / Campo | Presets clicáveis (chips) | Comportamento |
|---|---|---|
| **Items — Unidade de compra e Fator** | Para `g`: `1 kg (1000g)`, `500 g`, `2 kg`, `5 kg`, `25 kg`.<br>Para `ml`: `1 L (1000ml)`, `2 L`, `5 L`, `350 ml`.<br>Para `un`: `Pacote 10`, `Fardo 12`, `Caixa 24`, `Pacote 50`, `Cento 100`. | 1 clique preenche simultaneamente `form_purchase_unit_name` e `form_purchase_unit_factor`. |
| **Items — Local de armazenamento** | Sugestões dos locais já usados pela empresa + padrões (`Freezer`, `Geladeira`, `Estoque seco`, `Bar`, `Cozinha`, `Embalagens`, `Limpeza`). | Datalist / chips clicáveis; garante nomes padronizados para a Contagem por local funcionar perfeitamente. |
| **Losses — Motivo da perda** | `Vencido`, `Queimado / erro preparo`, `Quebrado / derramado`, `Uso interno / equipe`, `Cortesia / amostra`, `Avaria entrega` + últimos 3 motivos customizados da empresa. | 1 clique preenche `form_reason` (ainda editável se quiser detalhar). |
| **Count — Contagem em unidade de compra** | Toggle/atalho por linha quando o item tem `purchase_unit_name`: ex.: `[ 2 ] cx + [ 4 ] un = 28 un` ou botões rápidos `+1`, `+1 cx`, `Zerar`. | Elimina conta de cabeça (`3 caixas × 24 = 72`) na hora do inventário. |
| **Count — Preencher restantes / Autosave** | Salvar automaticamente ao sair do campo (`wire:model.blur` / `Enter`), sem precisar clicar em "Salvar" linha por linha. Em contagem **não-cega**, atalho opcional *"Confirmar igual ao esperado"* por linha (`✓`). | Reduz 50% dos cliques numa contagem de 60 itens. *(Na contagem cega, esse botão não aparece para evitar viés de ancoragem.)* |

### 4.3 Camada 3 — Fluxos Contínuos ("Sem fechar o modal toda hora")

1. **Cadastro de Itens (`Items`):** botão secundário **"Salvar e criar outro"** que salva o item, exibe toast de sucesso e reabre o formulário limpo **preservando `Tipo`, `Unidade base`, `Local` e `Fornecedor padrão`** — ideal para cadastrar uma prateleira inteira de uma vez.
2. **Perdas (`Losses`):** botão **"Lançar e adicionar outra"** preservando `Filial` e `Motivo` (ex.: descarte de 6 itens vencidos na segunda-feira).
3. **Ficha técnica (`Recipe`):** substituir o fluxo obrigatório de abrir modal por linha por uma **linha de adição rápida inline** no topo da tabela (combobox pesquisável de insumo → quantidade → contexto padrão `Sempre` → botão/Enter `Adicionar`), mantendo o modal apenas para edição completa/adicional. Além disso, adicionar botão **"Aplicar cópia em lote"** (copiar a ficha atual para múltiplos produtos selecionados de uma vez, ex.: todos os sabores de um mesmo tamanho).

### 4.4 Camada 4 — Reaproveitamento de Operações Recorrentes

1. **Ponte Comprar → Nova Entrada (1 clique):**
   - Na tela **Comprar (`ShoppingList`)**, cada bloco de fornecedor ganha o botão **"Gerar rascunho de entrada"** (e um botão global no topo para itens sem fornecedor).
   - Ao clicar, cria um `StockEntry` (`status = draft`, `source = manual`) já populado com filial, fornecedor, itens (insumos e/ou produtos de revenda), quantidades sugeridas/editadas pelo usuário e último custo unitário, redirecionando direto para `/admin/stock/entries?edit={id}`.
2. **Repetir última compra / Duplicar entrada:**
   - Em **Entradas (`Entries`)**, cada entrada `posted` ganha ação **"Duplicar"** (cria novo rascunho com data de hoje, mesmo fornecedor, mesmos itens e últimos custos — útil para compras semanais recorrentes do mesmo atacadista sem XML).
   - Dentro de "Nova entrada", ao selecionar um fornecedor que já possui entradas anteriores, exibir banner discreto: *"Carregar itens da última compra deste fornecedor (dd/mm)"*.

### 4.5 Camada 5 — Catálogo Inicial Pronto por Segmento (Starter Kits)

Para vencer o principal risco de abandono do módulo (cadastro inicial trabalhoso — `plano-estoque-geral.md` §15):

- Criar `app/Support/Stock/DefaultStockTemplates.php` (seguindo exatamente o padrão já consolidado de `app/Services/Marketing/DefaultEmailTemplates.php`: catálogo versionado em código, instalação idempotente por nome sem sobrescrever itens já criados).
- **Kits disponíveis (selecionáveis via modal "Usar lista pronta" em `Items` e sugerido no estado vazio da tela):**
  1. **Embalagens e Descartáveis (Delivery)** — Sacola kraft/plástica, Guardanapo, Caixa delivery, Copo descartável, Canudo, Sachê ketchup/maionese/mostarda, Lacre de segurança, Papel acoplado. *(Opção marcada por padrão: já sugerir regras de embalagem por pedido!)*
  2. **Limpeza e Higiene** — Detergente neutro, Água sanitária, Desengordurante, Álcool 70%, Papel toalha, Saco de lixo 100L, Esponja, Luva descartável.
  3. **Hamburgueria / Lanchonete** — Pão brioche/hambúrguer, Carne bovina moída/blend, Queijo cheddar/muçarela, Bacon, Alface, Tomate, Cebola, Batata palito congelada, Óleo de fritura, Maionese base.
  4. **Pizzaria / Esfiharia** — Farinha de trigo, Fermento biológico, Molho de tomate, Muçarela, Calabresa, Presunto, Catupiry/requeijão, Orégano, Azeite, Caixa de pizza (P/M/G).
  5. **Salgaderia / Cafeteria / Açaí** — Massa pronta/farinha, Frango desfiado, Óleo, Café em grão/pó, Leite integral, Leite condensado, Açaí base, Granola, Copos (300/500ml).
  6. **Bebidas de Revenda (comuns)** — Sugestão rápida de marcar bebidas já cadastradas no cardápio (`products`) com `track_stock = true` em vez de duplicar como insumo!
- Cada item do kit já traz: `name`, `kind`, `unit`, `purchase_unit_name`, `purchase_unit_factor` e `location` sugerido. O cliente pode desmarcar o que não usa antes de confirmar.

### 4.6 Camada 6 — Auto-preenchimento por GTIN/EAN (Opcional e Desacoplado)

- Interface `App\Contracts\GtinLookupInterface` + `App\Services\Supply\CompositeGtinLookup` (mesmo padrão de `CnpjLookupInterface`):
  - **Fonte 1 (local):** tabela `gtin_lookups` (cache de 30 dias, sem dados sensíveis de tenant — apenas catálogo público: `gtin`, `name`, `brand`, `unit`, `quantity_value`, `purchase_unit_name`, `source`, `fetched_at`).
  - **Fonte 2 (opcional via `.env`):** `CosmosGtinLookup` quando `COSMOS_API_TOKEN` estiver definido.
  - **Fonte 3 (gratuita):** `OpenFoodFactsGtinLookup` (`https://br.openfoodfacts.org/api/v2/product/{gtin}.json?fields=product_name,product_name_pt,brands,quantity`), parseando strings como `"350 ml"`, `"1 kg"`, `"500 g"` para sugerir automaticamente unidade base e fator de compra!
- **Feature flag:** `STOCK_GTIN_LOOKUP_ENABLED=true` em `config/stock.php`, timeout de `2s`, rate-limit por empresa (`30 req/min`), nunca bloqueia o salvamento manual.

---

## 5. Plano de Execução por Fases

Cada fase deve ser entregue em branch/PR dedicado, com `composer lint`, `./vendor/bin/pest`, `npm run test:js` e `npm run build` verdes.

### Fase B0 — Correção das Lacunas Críticas do Fluxo Atual (2 a 3 dias)
**Objetivo:** Fechar todos os gaps funcionais encontrados na validação antes de empilhar novos recursos.

- **Escopo:**
  1. **Configuração por filial em `Items`:** modal/drawer "Configurar por filial" (ou seção no modal de edição quando filtrado por filial / tabela compacta por filial) para editar `min_quantity`, `par_quantity`, `location` e `pause_products_when_empty` em `branch_stock_item`, validando `par_quantity >= min_quantity` e respeitando `lockedBranchId`.
  2. **Aba Produtos (revenda) restaurada:** registrar rota `/admin/stock/products` (`admin.stock.products` → `Stock\Index::class`), adicionar `<x-admin.stock-nav current="products" />` na view `index.blade.php`, incluir aba em `StockNavigation::tabs()` e atualizar `tests/Feature/Auth/RouteAccessMatrixTest.php`. Garantir que empresas com `stock_module_enabled = false` continuem acessando o estoque de produtos normalmente.
  3. **Filtro por filial em `Items`:** corrigir `Items::render()` para não ocultar itens ativos sem `branch_stock_item` quando `branchFilter` estiver selecionado (exibir saldo `0`).
  4. **Produto de revenda nas Entradas (`Entries`):** permitir escolher `StockItem` ou `Product` (com `track_stock = true` na filial) tanto em `addLine()` quanto no vínculo de linhas importadas de XML/Focus.
  5. **Defaults imediatos:** `xmlBranchId` pré-preenchido com filial única/última usada; botão **"Salvar e lançar"** em `Entries` (salva rascunho + valida vínculos + chama `StockEntryService::post()` numa única ação).
- **Arquivos principais:**
  - `app/Livewire/Admin/Stock/Items.php`, `resources/views/livewire/admin/stock/items.blade.php`
  - `app/Livewire/Admin/Stock/Index.php`, `resources/views/livewire/admin/stock/index.blade.php`
  - `app/Livewire/Admin/Stock/Entries.php`, `resources/views/livewire/admin/stock/entries.blade.php`
  - `app/Support/Stock/StockNavigation.php`, `routes/web.php`
  - `tests/Feature/Auth/RouteAccessMatrixTest.php`, `tests/Feature/Stock/*`
- **Critério de aceite:**
  - Cliente define mínimo/ideal/local/pausa de um insumo na UI → item aparece na aba Comprar, filtra na Contagem por local e pausa produto ao zerar.
  - Empresa sem Estoque Geral acessa estoque de produtos normalmente; empresa com Estoque Geral vê abas Itens + Produtos.
  - Entrada manual e entrada via XML aceitam linha vinculada a produto de revenda (`track_stock = true`) e "Salvar e lançar" posta em 1 clique.

---

### Fase B1 — Base de Código de Barras (Banco, Resolver, NF-e `<cEAN>` e Leitor USB/Bluetooth) (3 a 4 dias)
**Objetivo:** Infraestrutura limpa, rápida e 100% funcional com qualquer leitor físico USB ou Bluetooth HID, além de extração automática de EAN das notas fiscais.

- **Escopo:**
  1. **Migration:**
     - Índice `['company_id', 'barcode']` em `stock_items`.
     - Tabela `stock_item_barcodes` (`company_id`, `stock_item_id`, `barcode`, `unit_label`, `factor_override`, unique `['company_id', 'barcode']`).
  2. **Backend:**
     - `App\Models\StockItemBarcode` (com `BelongsToCompany`) + relação `barcodes()` em `StockItem`.
     - `App\Services\Supply\BarcodeResolver` (resolve `StockItem`, `StockItemBarcode` com fator próprio, ou `Product` por `company_id`).
     - Validação de duplicidade de `barcode` em `Items::save()` (cruzando `stock_items` e `stock_item_barcodes` da mesma empresa).
     - Busca por `barcode` em `Items::render()` e `Stock\Index::render()`, e suporte à coluna `codigo_barras` no CSV import/export.
     - `NfeXmlParser`: extrair `cEAN` / `cEANTrib` (ignorando `SEM GTIN` e códigos inválidos).
     - `StockEntryService::importFromXml`: cascata de vínculo automático (`StockItemSupplier` → `BarcodeResolver::resolve($cEAN)`) e backfill opcional do `barcode` quando o usuário vincula uma linha com `cEAN` válido a um item sem código.
  3. **Frontend JS (reuso com PDV):**
     - Extrair o engine de detecção USB HID de `resources/js/admin/pdv-app.js` para `resources/js/admin/barcode-wedge.js` (módulo puro + testes em `tests/JavaScript/barcode-wedge.test.mjs`).
     - Criar componente Alpine `stockScanner` (`resources/js/admin/stock-scanner.js`) com:
       - Listener USB/Bluetooth HID com guard `wire:navigate` e proteção `looksLikeBarcode` em inputs numéricos.
       - Feedback sonoro (Web Audio API com toggle mudo) + vibração + highlight 150ms + anúncio `aria-live`.
     - Integrar nas telas: `Items` (busca + campo no modal), `Entries` (bipar adiciona/incrementa `+1` + micro-modal "Vincular em 1 passo" para código desconhecido), `Count` (bipar soma `+1` ou localiza + autosave), `Losses` (bipar seleciona item), `Stock\Index` (bipar busca/abre ajuste).
- **Arquivos principais:**
  - `database/migrations/2026_12_XX_000001_add_stock_barcodes_support.php`
  - `app/Models/StockItemBarcode.php`, `app/Services/Supply/BarcodeResolver.php`
  - `app/Services/Supply/NfeXmlParser.php`, `app/Services/Supply/StockEntryService.php`
  - `resources/js/admin/barcode-wedge.js`, `resources/js/admin/stock-scanner.js`, `resources/js/admin/pdv-app.js`, `resources/js/app.js`
  - `resources/views/components/admin/barcode-bar.blade.php` (barra/botão reutilizável nas telas de estoque)
  - `tests/JavaScript/barcode-wedge.test.mjs`, `tests/Feature/Stock/BarcodeResolverTest.php`, `tests/Feature/Stock/BarcodeWorkflowTest.php`
- **Critério de aceite:**
  - Leitor USB/Bluetooth (ou digitação no campo de código + Enter) funciona em Itens, Entradas, Contagem, Perdas e Produtos sem quebrar o PDV.
  - Bipar código de caixa fechada (`stock_item_barcodes` com `factor_override = 12`) incrementa corretamente `12` unidades base (ou `1` caixa na entrada).
  - Código desconhecido em Entrada/Contagem permite vincular a item existente ou criar novo em 1 passo sem perder o rascunho.
  - XML de NF-e com `<cEAN>` vincula item automaticamente na 1ª importação mesmo sem `StockItemSupplier` prévio.
  - Isolamento multi-tenant garantido em teste: bipar código cadastrado na Empresa A nunca resolve item na Empresa B.

---

### Fase B2 — Leitor por Câmera do Celular (Web: Android + iOS Safari) (2 a 3 dias)
**Objetivo:** Permitir usar o próprio celular no estoque, câmara fria e recebimento sem comprar coletor dedicado.

- **Escopo:**
  1. Instalar dependência `barcode-detector` (`npm install barcode-detector`) e carregar via `import('barcode-detector/ponyfill')` apenas ao abrir o modal de câmera (code-splitting via Vite).
  2. Componente Blade/Alpine `<x-admin.camera-scanner-modal />` (`resources/js/admin/camera-scanner.js`):
     - Stream `getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } } })`.
     - Moldura visual de mira, throttling de `180ms`, cooldown de `1,5s` para o mesmo código, botão **Lanterna** (quando `capabilities.torch` disponível), seletor **Bip único** vs **Bip contínuo** (padrão contínuo em Contagem e Entrada; único em Cadastro e Perda).
     - Limpeza garantida de todas as tracks (`track.stop()`) ao fechar modal, pressionar `Esc` ou navegar via `wire:navigate` (evita câmera presa ligada!).
     - Fallback amigável para erro de permissão / ausência de câmera / contexto não-HTTPS.
  3. Ligar o botão de câmera (`icon="qr-code"` ou `viewfinder-circle`, `min-h-11 min-w-11`) no `<x-admin.barcode-bar />` e no input `form_barcode` do modal de Itens (e opcionalmente no campo `barcode` do cadastro de Produtos).
- **Critério de aceite:**
  - Testado em Chrome Android e Safari iOS (via `barcode-detector/ponyfill` + `zxing-wasm`): lê EAN-13, EAN-8, ITF-14 e Code 128.
  - Modo contínuo permite bipar 5 itens seguidos numa contagem sem fechar a câmera, tocando beep/vibração e mostrando contador na tela.
  - Fechar modal ou trocar de aba desliga imediatamente o LED/stream da câmera.
  - `npm run build` gera chunk assíncrono separado sem inflar o bundle inicial do painel.

---

### Fase B3 — Atalhos de Pré-preenchimento e Produtividade no Dia a Dia (4 a 5 dias)
**Objetivo:** Eliminar redigitação repetitiva em todas as telas do Estoque Geral.

- **Escopo:**
  1. **Memória de filial + Último custo em Entradas:**
     - `StockUserPreferences` (helper leve de sessão/`localStorage` por `user_id + company_id` respeitando `lockedBranchId`).
     - `Entries::addLine()` pré-preenche `unit_cost` com última compra `posted` da filial (ou `avg_cost × factor`), com badge de referência e alerta visual se variação > 30%.
     - Ação **"Duplicar entrada"** em entradas lançadas + atalho **"Carregar itens da última compra"** ao selecionar fornecedor em Nova entrada.
     - Conferência rápida de NF-e: coluna/estado visual "Conferido" na edição de rascunho XML/Focus (atualizado ao bipar).
  2. **Ponte Comprar → Entrada:**
     - Em `ShoppingList`, ação `createDraftEntry(?int $supplierId)` cria `StockEntry` `draft` pré-preenchido com filial, fornecedor, linhas (insumos + produtos de revenda), quantidades ajustadas e último custo, redirecionando para `/admin/stock/entries?edit={id}`.
  3. **Chips e fluxos contínuos:**
     - **Items:** chips de unidade de compra/fator contextuais à unidade base (`g`/`ml`/`un`), sugestões de `location`, botão **"Salvar e criar outro"** preservando `kind`, `unit`, `location` e `default_supplier_id`.
     - **Losses:** chips de motivos frequentes + 3 últimos motivos customizados da empresa, combobox pesquisável de itens exibindo saldo atual, botão **"Lançar e adicionar outra"** preservando filial e motivo.
     - **Count:** autosave no `blur`/`Enter` (com indicador sutil "Salvo ✓"), barra de progresso (`X/Y contados`), filtros `Todos | Pendentes | Com divergência`, busca rápida na contagem ativa, entrada na unidade de compra (`cx`/`pct` convertendo para base), sugestões de local ao criar contagem, botões `+1`/`-1` mobile-friendly (`44×44px`).
     - **Recipe:** barra de adição rápida inline (combobox pesquisável + qtd + Enter), seletor de filial para preview de custo (multi-filial) e atalho "Copiar ficha para múltiplos produtos".
     - **Suppliers:** botão **"Buscar CNPJ"** usando `CnpjLookupInterface` (`BrasilApiCnpjLookup`).
  4. **Atalhos de teclado na retaguarda:** `/` foca busca/scanner, `Alt+N` abre novo registro, `Esc` fecha modal (padrão `pdv-shortcuts.js`).
- **Critério de aceite:**
  - Criar uma entrada de 5 itens a partir da aba Comprar exige ≤ 3 cliques até lançar.
  - Lançar 3 perdas de itens vencidos não requer digitar o motivo nenhuma vez nem reabrir o formulário.
  - Contar 10 itens no celular salva cada item sem clicar em botão "Salvar" individual e mostra progresso em tempo real.
  - Digitar CNPJ válido em Fornecedores preenche nome/contato via `CnpjLookupInterface` (coberto por teste com mock do contract).

---

### Fase B4 — Catálogo Inicial (Starter Kits) e Consulta GTIN/EAN Automática (2 a 3 dias)
**Objetivo:** Zerar a barreira de entrada de novos clientes e agilizar o cadastro de itens industrializados por código de barras.

- **Escopo:**
  1. **Starter Kits por segmento (`app/Support/Stock/DefaultStockTemplates.php`):**
     - Kits: Embalagens & Delivery, Limpeza & Higiene, Hamburgueria, Pizzaria, Salgaderia/Cafeteria/Açaí.
     - Modal "Começar com lista pronta" em `Items` (destacado no empty state e acessível no menu de ações): checkboxes pré-marcados, visualização da unidade/fator, criação idempotente por nome e opção de criar regras iniciais de embalagem (`Sacola`, `Guardanapo` em `to_go`).
  2. **Consulta GTIN/EAN opcional (`GtinLookupInterface`):**
     - Migration `gtin_lookups` (cache compartilhado de catálogo público, 30 dias).
     - `OpenFoodFactsGtinLookup` (gratuito) + `CosmosGtinLookup` (opcional quando `COSMOS_API_TOKEN` configurado) orquestrados por `CompositeGtinLookup`.
     - Botão "Preencher pelo código" (ou disparo automático opcional ao bipar código novo no modal de `Items` / micro-modal de cadastro rápido): sugere `form_name`, `form_unit` e `form_purchase_unit_factor` (ex.: `"500 g"` → `g`, fator `500`), sempre editável pelo usuário antes de salvar.
     - `config/stock.php`: `gtin_lookup_enabled`, `cosmos_token`, `gtin_timeout_seconds` (`2`).
- **Critério de aceite:**
  - Loja nova importa um kit de 15 itens + 2 regras de embalagem em < 15 segundos; rodar de novo não duplica nenhum item.
  - Bipar um EAN-13 no cadastro novo preenche nome/unidade via `GtinLookupInterface` (testado com fake HTTP/mock) e degrada graciosamente em timeout ou 404 sem bloquear o cadastro manual.

---

## 6. Não-Objetivos Explícitos (`lean-build`)

Para manter o escopo enxuto e coerente com o perfil PME de food service do Veddi, **ficam fora deste plano**:

- Geração/impressão de etiquetas térmicas próprias de código de barras (pode ser avaliado depois se houver demanda de produção interna/porcionamento).
- Etiquetas de balança peso/preço (EAN-13 prefixo `20–29`) na v1 — `BarcodeResolver` já fica preparado como ponto único de extensão.
- App nativo iOS/Android dedicado (o PWA/Web com `barcode-detector/ponyfill` + `zxing-wasm` resolve sem fricção de loja de apps).
- Controle de lote, número de série e data de validade via GS1-128 (pertence a uma fase futura de validade/lote citada no §2 do `plano-estoque-geral.md`).
- Modo offline completo com sincronização de conflitos em IndexedDB (a contagem já salva item a item no servidor a cada bip/blur, reduzindo risco de perda de dados).

---

## 7. Checklist de Segurança, Multi-tenancy e Qualidade

- **Multi-tenancy:** `BarcodeResolver`, `StockItemBarcode`, `ShoppingList::createDraftEntry` e busca em `Items`/`Entries`/`Count`/`Losses` sempre filtram por `company_id` explícito e respeitam `lockedBranchId`.
- **Autorização:** novas ações Livewire verificam permissões (`supplies.manage`, `supplies.receive`, `supplies.count`, `supplies.loss`, `stock.adjust`) no `mount()` **e** em cada método público; ids sensíveis em `#[Locked]`.
- **Privacidade e Logs:** consultas externas de GTIN (`OpenFoodFacts` / `Cosmos`) enviam apenas o número do GTIN (zero dado de empresa/usuário); canal de log `stock` registra apenas IDs e contagens.
- **Acessibilidade (WCAG 2.1 AA):** alvos de toque ≥ 44×44px no mobile, labels semânticos em todos os botões de ícone (câmera, lanterna, remover, som), `aria-live="polite"` para feedback de bipagem, contraste ≥ 4.5:1 nos badges e highlights, respeito a `prefers-reduced-motion`.
- **Verificação obrigatória por fase:** `composer lint:check`, `php -d memory_limit=1G ./vendor/bin/pest`, `npm run test:js` e `npm run build`.

---

## 8. Decisões em Aberto (`[A DECIDIR]`)

| Item | Sugestão padrão (seguida se não houver objeção) |
|---|---|
| `[A DECIDIR]` Ativar `CosmosGtinLookup` além do `OpenFoodFacts` gratuito? | Começar com **Open Food Facts** (custo zero) + contrato pronto para plugar `COSMOS_API_TOKEN` via `.env` quando desejar cobertura para limpeza/embalagens. |
| `[A DECIDIR]` Etiquetas de balança (EAN-13 prefixo `20–29`) entram agora ou depois? | Deixar para fase futura, após medir quantos clientes usam balança etiquetadora. |
| `[A DECIDIR]` Na aba **Contagem**, bipar um item soma `+1` direto ou abre input de quantidade? | Deixar **Somar (+1)** como padrão quando o leitor/câmera está ativo, com toggle visível de 1 clique para **Localizar e digitar** (ideal para itens a granel em `kg`/`L`). |
| `[A DECIDIR]` Ao importar NF-e com `<cEAN>` e vincular manualmente a um item sem código, preencher `stock_items.barcode` automaticamente? | Sim, preencher automaticamente apenas se `stock_items.barcode` estiver vazio e não conflitar com outro item da mesma empresa (evita sobrescrever código existente). |
| `[A DECIDIR]` Qual a ordem de execução preferida? | **B0 → B1 → B2 → B3 → B4** (ou **B0 → B3 → B1 → B2 → B4** se quiser liberar os atalhos de pré-preenchimento antes do leitor de câmera). |
