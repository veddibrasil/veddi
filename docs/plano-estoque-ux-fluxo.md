# Plano: Validação e Evolução UI/UX, Fluxo Cruzado e Leitor do Controle de Estoque

> Versão 1 — 07/12/2026
> Baseado em auditoria UI/UX (`UI/UX Design Review`: Heurísticas de Nielsen + WCAG 2.1 AA), validação de padrões web de leitura de código de barras (USB/Bluetooth HID Keyboard Wedge + Câmera sob demanda) e análise direta do código do módulo Estoque Geral (`veddi/sistema`).

---

## 1. Diagnóstico e Decisões de Arquitetura UX

### 1.1 Leitor de Código de Barras (padrão web validado)
- **Leitor físico (USB / Bluetooth HID — *keyboard wedge*):** **escuta automaticamente** em segundo plano ao abrir a tela. Não requer driver nem cadastro de aparelho no Veddi (USB é plug-and-play; Bluetooth pareia 1× nas configurações do celular/PC no modo HID/Teclado).
- **Leitor pela Câmera (celular/tablet/webcam):** **não deve abrir automaticamente** ao carregar a tela (evita recusa de permissão `getUserMedia`, bloqueio de quem usa leitor USB no PC, consumo de bateria e LED de câmera aceso sem intenção). Abre apenas por clique explícito no botão **Câmera**, oferecendo alternância entre **Bip único** e **Contínuo**.
- **O que é cadastrado no sistema:** o **código de barras de cada item/produto** (cadastro de item, códigos adicionais de caixa/fardo, vínculo em 1 passo ao bipar código desconhecido, backfill automático via `<cEAN>` de NF-e, ou importação CSV).

### 1.2 Bloqueios encontrados na auditoria
1. **Top-layer bug (Crítico):** `camera-scanner-modal.blade.php` usa `div.fixed.z-50`, ficando **atrás** do `<flux:modal>` (`<dialog>` nativo) quando aberto de dentro de `Novo item`.
2. **Leitor inativo em Entradas antes de abrir rascunho (Crítico):** `Entries::handleBarcodeScan()` suporta abrir nova entrada automaticamente, mas `<x-admin.barcode-bar>` só é montada dentro de `@if ($showForm)`.
3. **Sem ajuda explicando como o leitor funciona (Alto):** o badge `Leitor pronto` some no mobile e não esclarece que leitor USB/Bluetooth não exige cadastro de hardware.
4. **Sem criação cruzada de Fornecedor e Insumo (Crítico):** selecionar fornecedor em `Entradas`/`Itens` ou selecionar insumo em `Entradas` (manual/XML), `Perdas`, `Ficha técnica`, `Ajustes` e `Cobertura` trava o usuário se o registro ainda não existe.
5. **Sem linkamento reverso e empty states vazios (Alto):** `Fornecedores` não linka para itens nem para abrir entrada; `Extrato` aponta para `Entradas`/`Contagem` sem filtro/destaque do ID; empty states sem CTA.
6. **Ordem de abas e campos (Alto):** `Fornecedores` fica na 8ª aba (escondido no scroll) apesar de ser pré-requisito de `Itens` e `Entradas`; campo `Código de barras` + busca GTIN fica no fim do modal de item em vez do topo; rótulos `Produtos` e `Cobertura` são ambíguos.
7. **Layout, hierarquia de botões e WCAG 2.1 AA (Alto/Médio):** competição de 3 `variant="primary"` em `Comprar`; excesso de botões no topo de `Itens`; rótulo opaco `Filiais` escondendo mínimo/local; `<h1>` invertido com `sales-suggestions`; botão de câmera/WhatsApp/ajustar com alvos pequenos ou tooltip só em hover; `focus:outline-none` sem `focus-visible:ring`; `<label>` sem `for`; `Products\Form` sem campo `barcode`.

---

## 2. Plano de Execução por Fases

### Fase U1 — Leitor de Código de Barras, Top-Layer e Guia do Usuário
- **`resources/views/components/admin/camera-scanner-modal.blade.php` + `resources/js/admin/camera-scanner.js`:** migrar overlay para `<dialog>` nativo (`showModal()` / `close()`), garantindo que sempre abra acima de qualquer `<flux:modal>` (como `item-form`), fechando corretamente no `Escape` e clique no backdrop.
- **`resources/views/components/admin/barcode-bar.blade.php`:** tornar o indicador `Leitor pronto` visível em mobile e desktop como botão clicável com popover explicativo claro ("USB/Bluetooth: plugue/pareie no modo teclado e bipe direto — sem cadastro no sistema; Celular: toque em Câmera").
- **`resources/views/livewire/admin/stock/entries.blade.php`:** exibir barra do leitor também fora de `@if ($showForm)` (quando `$canReceive`), garantindo que bipar direto na tela de Entradas abra uma nova entrada automaticamente.
- **`resources/views/livewire/admin/stock/settings.blade.php`:** adicionar card educativo **"Leitor de código de barras"** explicando USB, Bluetooth HID, Câmera e onde cadastrar códigos, com campo de teste rápido local (detecta rajada HID na hora sem gravar nada).
- **`app/Livewire/Admin/Products/Form.php` + `resources/views/livewire/admin/products/form.blade.php` + `resources/views/livewire/admin/stock/index.blade.php`:** adicionar campo `Código de barras` no cadastro de produto (com validação de formato/tamanho e unicidade na empresa quando preenchido) e botão `Editar produto` na aba `Revenda`.

### Fase U2 — Linkamento Cruzado e Criação Rápida (Fornecedor ↔ Insumo ↔ Telas)
- **Criação rápida de Fornecedor:**
  - `Entries` (`Entries.php` + `entries.blade.php`): botão `+ Novo fornecedor` ao lado do select `Fornecedor` (quando `canManageSuppliers`), abrindo micro-modal (CNPJ com busca automática + Nome * + WhatsApp) que cria e seleciona na entrada sem perder o rascunho.
  - `Items` (`Items.php` + `items.blade.php`): botão `+ Novo` ao lado de `Fornecedor padrão` dentro do modal `item-form`, expandindo bloco inline rápido (Nome + CNPJ opcional com busca + WhatsApp) sem fechar o modal do item.
  - `ShoppingList` (`ShoppingList.php` + `shopping-list.blade.php`): botão `Adicionar WhatsApp` quando o fornecedor não possui telefone cadastrado (micro-modal atualiza o telefone do fornecedor e libera envio imediato) + link `Definir fornecedor nos itens` no card `Sem fornecedor`.
- **Criação rápida de Insumo:**
  - `Entries` (`Entries.php` + `entries.blade.php`):
    - No dropdown manual `Adicionar item`: botão `+ Criar novo insumo` (com nome pré-preenchido pela busca) abrindo micro-modal rápido que cria e adiciona na entrada.
    - Nas linhas de NF-e/XML `Sem vínculo`: botão `+ Criar insumo` pré-preenchido com `supplier_name` + `supplier_ean`, criando o item e já vinculando a linha automaticamente.
  - `Losses` (`Losses.php` + `losses.blade.php`): botão `+ Novo insumo` ao lado do select `Item *` e no banner de código desconhecido (quando `canManage`).
  - `Recipe` (`Recipe.php` + `recipe.blade.php`): botão `+ Novo insumo` na barra de adição rápida e no modal `Nova linha`, criando o insumo e pré-selecionando automaticamente.
  - `Settings` (`Settings.php` + `settings.blade.php`): bloco inline `+ Novo insumo` dentro do modal `Nova regra de embalagem`.
  - `Coverage` (`Coverage.php` + `coverage.blade.php`): bloco inline `+ Novo insumo` dentro do modal `Vincular item avulso`.
- **Linkamento reverso e Empty States:**
  - `Suppliers`: ações `Ver itens` (`admin.stock.index?supplier=ID`) e `Nova entrada` (`admin.stock.entries?supplier=ID&new=1`) em cada linha + CTA `Novo fornecedor` no empty state.
  - `Items`: suporte a filtro `#[Url(as: 'supplier')] public ?int $supplierFilter = null;` na UI e query.
  - `Entries`: suporte a `?supplier=ID&new=1` (abre `Nova entrada` com fornecedor pré-selecionado) e `?entry=ID` (filtra/destaca entrada clicada no `Extrato`); CTAs no empty state.
  - `Count`: suporte a `?open=ID` (abre contagem clicada no `Extrato` quando aberta ou filtra/destaca na lista); CTA no empty state.
  - `Losses`: CTA `Lançar perda` no empty state.
  - `Movements`: passar `?entry=` e `?open=` nos links de `Entrada #ID` e `Contagem #ID`.

### Fase U3 — Ordem Lógica de Navegação e Formulários
- **`app/Support/Stock/StockNavigation.php`:** reordenar abas seguindo o fluxo de cadastro → operação → auditoria → ajustes (mantendo as 10 abas e todas as regras de permissão):
  1. `Itens`
  2. `Revenda` (`admin.stock.products`)
  3. `Fornecedores` (`admin.stock.suppliers`)
  4. `Entradas` (`admin.stock.entries`)
  5. `Comprar` (`admin.stock.shopping`)
  6. `Contagem` (`admin.stock.counts`)
  7. `Perdas` (`admin.stock.losses`)
  8. `Extrato` (`admin.stock.movements`)
  9. `Fichas pendentes` (`admin.stock.coverage`)
  10. `Ajustes` (`admin.stock.settings`)
- **`items.blade.php`:** mover `Código de barras` + Câmera + `Buscar` (GTIN) para o **1º campo do modal** (acima de `Nome *`), pois preenche nome e unidade automaticamente.
- **`suppliers.blade.php`:** deixar explícito `CNPJ / CPF (opcional — busca dados automáticos)`.
- **`cost-reports.blade.php`:** adicionar `<x-admin.stock-nav current="cost-reports" />` no topo para navegação fluida de volta às abas do estoque.

### Fase U4 — Layout, Hierarquia de Botões e Acessibilidade (WCAG 2.1 AA)
- **`items.blade.php`:** mover `<h1>` para antes de `<x-admin.sales-suggestions>`; agrupar `Importar CSV` e `Exportar CSV` em dropdown `Mais ações`; renomear ação de linha `Filiais` para `Mínimo e local`; ajustar placeholder da busca textual para não duplicar a barra do leitor; associar `<label for>`.
- **`shopping-list.blade.php`:** manter `Gerar entrada` como ação primária do card, rebaixar `Lançar entrada` (topo) para `ghost` e `Copiar lista` para `outline`/secundário; converter link `WhatsApp` em botão acessível (`min-h-10`, ícone e texto).
- **`index.blade.php`:** adicionar `focus-visible:ring-2` no switch (WCAG 2.4.7); substituir ícone solto de ajustar com tooltip hover-only por botão explícito `Ajustar` + botão `Editar produto`; usar `variant="primary"` no modal; associar `<label for>`.
- **`entries.blade.php`:** trocar `Cancelar` duplicado do topo do card por ícone `X` acessível; adicionar `aria-expanded`, `aria-haspopup="listbox"` e `Escape` no dropdown `Adicionar item`.
- **`count.blade.php`:** ajustar coluna de ações da contagem para evitar ruído entre *"Salva automaticamente"* e botão `Salvar` (destacar `✓ Igual` com rótulo legível e estado `Salvo ✓`).
- **`suppliers.blade.php`:** associar `<label for>` ao campo CNPJ.

---

## 3. Critérios de Aceite e Testes
- Todos os 88 testes existentes de `tests/Feature/Supply/` e 15 testes JS em `tests/JavaScript/` devem continuar passando.
- Criar suíte dedicada `tests/Feature/Supply/StockUxFlowAndLinkingTest.php` cobrindo:
  - Criação rápida de fornecedor em `Entries` e `Items` (incluindo respeito a permissão `suppliers.manage` e isolamento multi-tenant).
  - Criação rápida de insumo em `Entries` (manual e linha XML sem vínculo), `Losses`, `Recipe`, `Settings` e `Coverage`.
  - Atualização rápida de WhatsApp de fornecedor em `ShoppingList`.
  - Links cruzados `Suppliers → Items (?supplier=)` e `Suppliers → Entries (?supplier=&new=1)` e `Movements → Entries (?entry=)` / `Count (?open=)`.
  - Cadastro de `barcode` em `Products\Form`.
  - Ordem e rótulos das abas em `StockNavigation::tabs()`.
  - Renderização do `<dialog>` no `camera-scanner-modal`, popover de ajuda em `barcode-bar`, e barra do leitor montada fora do formulário em `entries.blade.php`.
- Compilar assets front-end (`npm run build`) sem erros e rodar toda a suíte PHP + JS.
