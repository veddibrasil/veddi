# Plano: estoque geral (insumos, embalagens, limpeza e tudo que entra num pedido)

> Versão 4, 07/12/2026 (contradições factuais corrigidas contra `dev` commit `5bd93026`; chargeback Vindi documentado; status `refunded`; nomes de método; data de migration).
> Versão 3, 02/12/2026 (decisões de balcão, cancelamento e cobrança incorporadas). Revisão do plano v1 contra o código da branch `feat/totem-autoatendimento` (commit `94a94a9c`).
> Feito para executar fase por fase: cada fase tem escopo, arquivos, testes e critério de aceite.
> `[A CONFIRMAR]` depende de fornecedor ou de teste. `[A DECIDIR]` é escolha de produto (lista na §16).
> O protótipo citado na v1 não está no repositório; nada dele foi revalidado. Este plano não depende dele.

---

## 0. Resumo

**Problema.** O estoque atual só conhece produto do cardápio, em número inteiro, por filial (`branch_product.quantity`). Não cobre pão, carne, queijo, sacola, guardanapo ou detergente.

**Proposta.** Cadastro próprio de **itens de estoque**, com saldo por filial e quatro saídas:

| Saída | Para quê | Como |
|---|---|---|
| Ficha técnica | Ingredientes de produto e de adicional | Automática, a partir do pedido |
| Regra por pedido | Sacola, guardanapo, sachê, talher | Automática, uma vez por pedido |
| Contagem | Limpeza, descartáveis | A diferença contada vira consumo |
| Perda / uso interno | Vencido, queimado, refeição | Lançamento com motivo |

Entradas: compra manual (MVP), XML de NF-e (fase 4), notas recebidas pela Focus NFe (fase 6).

**Decisões que sustentam o plano:**

1. **Insumo nunca bloqueia venda.** Pausa por falta de insumo é opcional, item a item.
2. **O estoque de produto atual não muda.** `branch_product` e o `StockService` continuam como estão.
3. **A baixa de insumo é uma reconciliação assíncrona e idempotente por pedido** (§5), e não um incremento dentro da transação do pedido. Esta é a principal mudança em relação à v1.
4. Razão imutável (`stock_item_movements`) mais saldo por filial (`branch_stock_item`).
5. Custo médio móvel, recalculado só na entrada.
6. Empresa com o estoque desligado não grava nada nem enfileira job.
7. **Módulo pago avulso (R$ 49,00/mês) ou grátis com PDV + Nota Fiscal** (§12).

---

## 1. O que o código mostrou (correções à v1)

| # | A v1 assumia | O que o código faz | Consequência | Correção |
|---|---|---|---|---|
| 1 | Cada rodada da comanda chama `deductForItems` | `deductForItems` só é chamado por `deductForOrder`. Rodadas usam `addOrIncrementItem` → `deductQuantity` | Só o primeiro item da comanda baixaria insumo | §5 |
| 2 | `deductQuantity` receberia o `OrderItem` | `addOrIncrementItem` chama a baixa **antes** de criar o item | Assinatura nova não resolve item novo | §5 |
| 3 | Editar pedido só muda produto e quantidade | `Orders/Show::syncStockWithEditedItems` agrupa por `product_id` | Troca de adicional com a mesma quantidade não ajustaria insumo | §5.3 |
| 4 | O totem informa "levar" na baixa | `KioskOrderService` grava `consumption` **depois** do `createOrder`, com `order_type=pickup` | Pedido "comer aqui" gastaria embalagem | §5.4 |
| 5 | PDV é "salão" | O PDV cria com `order_type=pdv`; entrega/retirada (`delivery_type`) é gravada **depois** | Entrega pelo PDV não gastaria embalagem | §5.4 |
| 6 | Comanda é reconhecível na criação | `is_open_tab`, `table_label` e `restaurant_table_id` vêm depois, fora de transação (`HasOpenTabs`) | Mesa indistinguível de balcão | §5.4 |
| 7 | Ficha em produto e adicional cobre marketplace | Item sem vínculo entra avulso (`product_id` nulo) no iFood, 99Food e Keeta | Quem monta o cardápio direto na plataforma não baixa nada | §6.5 |
| 8 | Linha de ficha por adicional é suficiente | Grupos de opção são compartilhados entre produtos (`option_group_product`) | "Tamanho G" precisa gastar quantidades diferentes por produto | §6.3 |
| 9 | Pausa por insumo muda só `StockService::sellable()` | `setPaused` calcula `available` por conta própria e `Products/Form` faz `sync` do pivot | Retomar uma pausa manual reativaria item sem insumo | §6.9 |
| 10 | Cancelar devolve tudo | Cancelamento acontece também depois do preparo | Devolveria ingrediente já usado | §6.6 |
| 11 | Entrada só para insumo | O refrigerante de revenda é produto com `track_stock` | O lojista lançaria a mesma nota em duas telas | §7 |
| 12 | Resumo diário no fuso da filial | Não há fuso por filial; tudo usa `config('app.timezone')` | — | Usar o fuso da aplicação |
| 13 | Branch a partir da `main` | A branch do totem tem 39 commits fora da `main`, e a `main` tem 16 fora dela | Base precisa ser reconciliada antes | §13, E0 |

Confirmado como a v1 dizia: `restoreForOrder` retorna cedo sem movimento de produto; item avulso é pulado na baixa; marketplace nunca é recusado por estoque.

**Achados adicionais (revisão v4, 07/12/2026):**

| # | O plano assumia | O que o código faz | Consequência | Correção |
|---|---|---|---|---|
| 14 | `Orders/Show::saveEditedItems` dispara o job | Método real: `saveItems()` ([Show.php:1379](app/Livewire/Admin/Orders/Show.php)) | Nome errado no gancho | §5.3 corrigido |
| 15 | Todos os cancelamentos chamam `restoreForOrder` | `ProcessVindiWebhook::handleChargeback` cancela sem chamar `restoreForOrder` nem gravar `OrderStatusHistory` | Chargeback não devolve insumo | §5.3 e §6.6 corrigidos |
| 16 | Motor trata só pedido `cancelled` | `RefundService::markSucceeded` fecha o pedido como `'refunded'` (estorno TEF), chamando `restoreForOrder` | Sem o status `refunded`, pedido estornado fica "ativo" no motor | §5.2 corrigido |
| 17 | Dispatch na 1ª linha de `restoreForOrder` garante histórico | Em 4 fluxos sem `DB::transaction` (`cancelOrder`, `cancelOrderAsAdmin`, `cancelPdvOrder`, `confirmManualRefund`) o job é despachado **antes** de `recordStatusHistory` ser gravado | Em `QUEUE_CONNECTION=sync` o job não acha `from_status` no histórico | §5.3: dispatch deve ser `afterCommit` nesses 4 fluxos; wrappá-los em `DB::transaction` |
| 18 | Passagens de pagamento gravam `order_status_histories` | `pending→paid`, `pending→awaiting_payment` e 10+ transições de pagamento **não** gravam `OrderStatusHistory` | Motor não consegue inferir status anterior para decidir sobre o insumo | §6.6: status anterior vem de `order->getRawOriginal('status')` antes de cancelar, não do histórico; E0 deve verificar |
| 19 | `HasOpenTabs`: `createOrder` e update da mesa atômicos | `createOrder` commita antes do `update(['is_open_tab' => true, 'table_label' => ...])` | `afterCommit()` dispara com `is_open_tab = false` → comanda classifica como balcão | §5.4: envolver em `DB::transaction` externa (confirmado na v3) |
| 20 | `StockService::adjust` valida `track_stock` | `adjust()` não verifica se o produto tem `track_stock` na filial; pivot ausente → `StockMovement` órfão | Entrada de produto sem tracking grava movimento sem atualizar saldo | §7: validar antes de chamar `adjust` |
| 21 | `StockService::sellable()` acessível de fora | Método é `private` | E4 (pausa por insumo) não pode chamá-lo sem mudar visibilidade | §6.9: tornar `protected` ou extrair lógica |
| 22 | `delivery_address` como campo | Campo real é `delivery_address_id !== null` (relação `deliveryAddressRecord`) | Comparação direta com "endereço" falha | §5.4: usar `$order->delivery_address_id !== null` |

---

## 2. Escopo

### MVP (E0 a E3)

1. Cadastrar itens (nome, tipo, unidade, unidade de compra) e importar CSV.
2. Montar ficha técnica de produto e de adicional, vendo custo e margem.
3. Definir embalagem por pedido.
4. Ver a **cobertura**: o que foi vendido sem ficha.
5. Dar entrada em compra, para insumo e para produto de revenda.
6. Contar pelo celular, por local, com contagem cega opcional.
7. Lançar perda e uso interno.
8. Ver o que comprar, por fornecedor, e copiar ou mandar por WhatsApp (`wa.me`).
9. Ver extrato e valor em estoque.

### Depois do MVP

XML de NF-e e pausa por insumo (E4), relatórios de custo (E5), notas recebidas automáticas (E6), vínculo de item avulso de marketplace a ficha (E4), transferência entre filiais, sub-receita/produção, validade e lote.

---

## 3. Modelo de dados

Tabelas novas com `company_id` e trait `BelongsToCompany`. Migrations datadas depois de `2026_12_04_000001` (última migration existente em 07/12/2026).

### 3.1 Unidade base

Só três: `un`, `g`, `ml`. `kg` e `l` são apenas formato de entrada e exibição. Evita conversão ambígua e perda de precisão (0,5 g de tempero não cabe em `kg` com 3 casas). Quantidade `decimal(14,3)`; custo por unidade base `decimal(15,6)`.

### 3.2 Tabelas

**`stock_items`**: `name`, `kind` (`ingredient`, `packaging`, `cleaning`, `disposable`, `other`), `unit`, `purchase_unit_name`, `purchase_unit_factor`, `barcode`, `default_supplier_id`, `active`, soft delete.

**`branch_stock_item`** (única por `branch_id` + `stock_item_id`): `quantity` (pode ser negativo), `min_quantity`, `par_quantity`, `avg_cost` (nulo até a primeira entrada), `location`, `pause_products_when_empty`, `last_counted_at`.

**`stock_item_movements`** (só insert): `branch_id`, `stock_item_id`, `type` (`sale`, `sale_restore`, `purchase`, `purchase_reversal`, `count`, `loss`, `loss_reversal`, `adjust`, `transfer_in`, `transfer_out`), `quantity` com sinal, `quantity_after` (nulo em venda), `unit_cost`, `order_id`, `stock_entry_id`, `stock_count_id`, `user_id`, `reason`, `notes`. Índices: (`company_id`, `branch_id`, `stock_item_id`, `created_at`) e (`order_id`, `type`).

**`recipe_lines`**: `product_id` e/ou `product_option_id`, `stock_item_id`, `quantity` por 1 unidade vendida, `context` (`always`, `to_go`, `dine_in`). Três formas válidas:
- só `product_id`: ficha do produto;
- só `product_option_id`: adicional, em qualquer produto que use o grupo;
- os dois: adicional **naquele produto**, substitui a linha geral.

**`order_supply_rules`**: `branch_id` (nulo = todas), `stock_item_id`, `quantity`, `context`.

**`order_supply_lines`** (foto do consumo do pedido): `order_id`, `order_item_id` (nulo = regra por pedido; sem cascade, para a reconciliação enxergar item removido), `stock_item_id`, `quantity_per_unit`, `units`.

**`suppliers`**: `name`, `document`, `phone`, `email`, `notes`.

**`stock_entries`** e **`stock_entry_lines`**: filial, fornecedor, número, `access_key` (única por empresa), data, total, `status` (`draft`, `posted`, `reversed`), `source` (`manual`, `xml`, `focus`). Cada linha aponta para `stock_item_id` **ou** `product_id` (§7), com quantidade na unidade de compra, fator e custo.

**`stock_counts`** e **`stock_count_lines`**: filial, escopo, `blind`, `status`; linha com `expected`, `counted`, `counted_at`.

### 3.3 Colunas em tabelas existentes

| Tabela | Coluna | Uso |
|---|---|---|
| `companies` | `stock_module_enabled` | Estoque geral ligado pela própria empresa |
| `companies` | `stock_module_enabled_at` | Pedido anterior à ativação nunca baixa |
| `branches` | `counter_supply_context` (padrão `to_go`, ajustável) | O que o balcão do PDV é naquela loja |
| `orders` | `supply_rules_applied_at` | Embalagem por pedido sai uma vez |
| `orders` | `supply_kept_on_cancel` (nulo) | Decisão tomada no cancelamento (§6.6) |
| `orders` | `production_sent_at` (nulo) | Comanda ou pedido já mandado para a produção |
| `order_items` | `supply_signature` | Hash de produto + opções já fotografado |
| `branch_product` | `supply_blocked_at` (E4) | Pausa por insumo |

---

## 4. Unidades

Helper único `App\Support\StockUnit`: converter (`kg`→`g`, `l`→`ml`), formatar no padrão brasileiro e validar compatibilidade. Compra usa o fator ("2 pacotes = 24 un"). Cálculos arredondam em 3 casas. Teste unitário próprio.

---

## 5. Motor de consumo

### 5.1 Princípio

Um único método, `SupplyStockService::sync(Order $order)`, compara **o que o pedido deveria ter consumido** com **o que já foi lançado** e grava só a diferença. Rodar duas vezes não muda nada. Criação, rodada de comanda, edição, remoção e cancelamento são o mesmo caso.

### 5.2 Algoritmo

Dentro de uma transação, com `lockForUpdate` no pedido:

1. Sair se a empresa está com o estoque desligado ou se o pedido é anterior a `stock_module_enabled_at`.
2. Atualizar a foto (`order_supply_lines`):
   - item com `supply_signature` igual ao atual: só atualiza `units`;
   - item novo ou com produto/opções trocados: lê a ficha de hoje e refaz as linhas;
   - item que sumiu do pedido: apaga as linhas;
   - regras por pedido: aplica uma vez e marca `supply_rules_applied_at`.
3. `desejado` por insumo = Σ `quantity_per_unit × units`; zero se o pedido está `cancelled` ou `refunded` e não é para manter o consumo (§6.6).
4. `lançado` = −Σ dos movimentos `sale` e `sale_restore` do pedido.
5. Gravar a diferença (`sale` ou `sale_restore`) com o `avg_cost` vigente e atualizar o saldo com `quantity = quantity ± ?`, em ordem de `stock_item_id`.

A foto garante que mudar a ficha não altera pedido já vendido.

### 5.3 Quem dispara

`SyncOrderSuppliesJob::dispatch($orderId)->afterCommit()`, fila `default`, nos pontos:

| Ponto | Cobre |
|---|---|
| `StockService::deductForOrder` | Criação em todos os canais |
| `StockService::deductQuantity` e `restoreQuantity`, **antes** dos retornos antecipados | Comanda: somar, remover, mudar quantidade |
| `StockService::restoreForOrder`, na **primeira linha** | Todos os caminhos de cancelamento |
| `Orders/Show::saveItems` (v3 chamava erroneamente `saveEditedItems`) | Troca de opção sem mudar quantidade |
| `ProcessVindiWebhook::handleChargeback` (**gap existente**) | Chargeback cancela pedido sem chamar `restoreForOrder`; E0 deve adicionar o gancho aqui |

Nenhuma assinatura existente muda. Como o job roda depois do commit, o item novo já existe.

**Atenção (dispatch ordering):** Em 4 fluxos sem `DB::transaction` externa — `OrderService::cancelOrder`, `cancelOrderAsAdmin`, `HasOrderCancellation::cancelPdvOrder`, `Orders/Show::confirmManualRefund` — `restoreForOrder` é chamado **antes** de `recordStatusHistory`. Se `QUEUE_CONNECTION=sync`, o job executa antes do registro de histórico existir. Solução: envolver cada um desses métodos em `DB::transaction` ou mover o dispatch para depois de `recordStatusHistory`. Já coberto pela reconciliação horária.

Rede de segurança: comando `stock:reconcile-orders` (a cada hora, pedidos alterados nas últimas 48 h) refaz o `sync`. Cobre job perdido e ponto de gancho esquecido.

Por que assíncrono: o saldo de insumo não decide nada na hora da venda. Assim o checkout não ganha consultas nem travas em linhas disputadas (a mesma sacola), uma falha no estoque não derruba pedido, e o job tem retentativa. O custo é o saldo atrasar alguns segundos.

### 5.4 Viagem ou salão

`OrderSupplyContext::for(Order $order)`, na ordem:

1. `consumption = to_go` → viagem; `here` → salão (totem).
2. `is_open_tab`, `table_label` ou `restaurant_table_id` → salão.
3. `order_type` `delivery` ou `pickup` → viagem (chat e marketplaces).
4. PDV com `delivery_type = retirar` ou com `delivery_address_id !== null` → viagem.
5. PDV balcão → `branches.counter_supply_context`.

Ajuste obrigatório: em `HasOpenTabs`, envolver `createOrder` e o `update` da mesa numa única transação, para o job nunca ler a comanda pela metade. Totem e PDV balcão já gravam esses campos dentro de uma transação externa.

---

## 6. Regras de negócio

### 6.1 Produto: por unidade ou por ficha
Produto com ficha não pode ter `track_stock` em nenhuma filial, e vice-versa. Validar no service e nos três lugares que ligam o controle: `Products/Form`, `Stock/Index` (`toggleTracking`) e a tela de ficha.

### 6.2 Quando baixa
Na criação do pedido, como o produto hoje, inclusive agendado e Pix aguardando. Se o pagamento expirar, o cancelamento devolve. Consumo de funcionário e brinde de cupom também baixam.

### 6.3 Adicionais, grupos compartilhados e variações
- Consumo = linha × quantidade da opção × quantidade do item.
- Linha (produto + opção) substitui a linha geral da opção.
- Produto com variação (`is_variant`): a ficha do tamanho vai na opção; a do produto leva só o que não muda.
- Ingrediente de grupo fixo vai na ficha do **produto**, porque nem todo canal envia as seleções fixas.
- "Sem cebola" não devolve insumo no MVP.
- Salgado feito em lote: cadastrar o salgado pronto/congelado como item `un` e pôr a ficha no sabor. Resolve combos sem sub-receita.

### 6.4 Opção que é produto de revenda
Refrigerante dentro de um combo, como opção, não baixa o `branch_product` no MVP. Se precisar, E5 adiciona componente do tipo produto na ficha `[A DECIDIR]`.

### 6.5 Itens avulsos de marketplace
Não baixam no MVP. Em compensação:
- tela **Cobertura**: itens vendidos no período sem ficha, separando "produto sem ficha" e "avulso de marketplace", com a quantidade;
- E4: vínculo "canal + nome do item externo → ficha", usado só pelo estoque, sem alterar o pedido.

Sem a cobertura, o lojista vê saldo alto e acha que o sistema errou.

### 6.6 Cancelamento: depende do status

O que decide é o status **anterior** ao cancelamento:

| Status anterior | Insumo | Tela pergunta? |
|---|---|---|
| `pending`, `awaiting_payment`, `scheduled` | Devolve | Não |
| `paid` | Devolve | Só no PDV e em comanda já mandada para a produção; padrão "já foi produzido" |
| `preparing` | Mantém | Sim, padrão "já foi produzido" |
| `ready`, `out_for_delivery`, `delivered` | Mantém | Não |

- "Mantém" grava `supply_kept_on_cancel = true`; o consumo aparece no relatório como perda por cancelamento.
- O PDV precisa da pergunta em `paid` porque a venda de balcão nasce paga e a cozinha começa na hora, sem o status mudar.
- Comanda fica `pending` mesmo com a comida pronta. `HasOpenTabs::finalizeOrder` passa a gravar `production_sent_at`; com ele preenchido, vale a linha de `paid` (pergunta). As colunas `order_items.kitchen_sent_quantity` e `bar_sent_quantity` existem, mas nada as grava hoje, então não servem de base.
- Remover item ou reduzir quantidade na comanda devolve, como correção de lançamento. Comida feita e retirada da conta se lança em Perdas.
- Cancelamento sem pessoa (sistema, marketplace): segue a tabela sem perguntar; em `preparing`, mantém. O status anterior vem do histórico do pedido. Em E0, conferir se toda passagem de status grava `order_status_histories`; se não gravar, usar um carimbo próprio.
- Vale só para insumo. Produto por unidade continua devolvendo como hoje.
- **Nota de implementação (v4):** Passagens de pagamento (`pending→paid`, `pending→awaiting_payment`, etc.) **não** gravam `OrderStatusHistory`. O motor deve obter o status anterior diretamente de `$order->getRawOriginal('status')` antes de qualquer `update`, não do histórico. Isso já é o que `OrderService::cancelOrder` faz (`$previousStatus = $order->status` antes do `update`). Garantir que `ProcessVindiWebhook::handleChargeback` também chame `restoreForOrder` e grave `OrderStatusHistory`.

### 6.7 Custo
`novo = (saldo⁺ × médio + entrada × custo) / (saldo⁺ + entrada)`, com `saldo⁺ = max(saldo, 0)`. Sem entrada ainda, a tela mostra "sem custo", nunca zero. Custo da ficha = Σ linha × médio da filial. Alerta quando o custo passa do preço (pega 150 kg digitado no lugar de 150 g).

### 6.8 Contagem
O `expected` de cada linha é o saldo **no momento em que o item é contado**, e não na abertura. Ao fechar, lança `counted − expected` por item, somando ao saldo atual. Vendas feitas durante a contagem deixam de virar diferença falsa.

### 6.9 Pausa por insumo (E4, opcional por item)
Job pós-sync marca `branch_product.supply_blocked_at` quando o item cruza zero, e libera na entrada ou contagem. Centralizar o cálculo de `available` num método único do `StockService`, usado por `sellable`, `setPaused` e `toggleTracking`; conferir o `sync` do pivot em `Products/Form` e o `BranchMenuCopier`. Os leitores (chat, PDV, totem, marketplaces) não mudam. **Atenção (v4):** `sellable()` é `private` e `toggleTracking()` não atualiza `available`; E4 deve tornar `sellable` `protected` (ou extrair para método público) e fazer `toggleTracking` recalcular `available`. Disparar `syncMarketplaceAvailability` e `MenuCache`. Pausa manual nunca é desfeita pelo estoque.

### 6.10 Concorrência
Venda usa incremento atômico sem `lockForUpdate`. Entrada, contagem, perda e ajuste usam `lockForUpdate` e gravam `quantity_after`.

---

## 7. Produtos de revenda nas entradas e na lista de compras

- Linha de entrada com `product_id` (produto com `track_stock`) chama `StockService::adjust`, que já cuida de disponibilidade, cache e marketplaces. Quantidade precisa ser inteira após o fator. **Atenção (v4):** `adjust()` não verifica se o produto tem `track_stock` na filial antes de gravar; E2 deve adicionar guard antes da chamada para evitar `StockMovement` órfão.
- A lista de compras junta insumos abaixo do mínimo e `StockService::getLowStockProducts`.
- Custo de revenda fica registrado na linha da entrada. CMV de revenda entra em E5.

---

## 8. Telas

Em `app/Livewire/Admin/Stock/*`. `Stock/Index` atual vira a aba **Produtos**.

| Aba | Conteúdo | Fase |
|---|---|---|
| Itens | Saldo, mínimo, valor, local, filtros, negativo em destaque, modal, CSV | E1 |
| Produtos | Tela atual | E1 |
| Fichas | Cobertura e produtos sem ficha | E1 |
| Entradas | Fornecedor, nota, linhas, total conferido | E2 |
| Contagem | Celular, por local, salva a cada item, cega opcional | E2 |
| Perdas | Item, quantidade, motivo | E2 |
| Fornecedores | CRUD; CNPJ via `CnpjLookupInterface` | E1 |
| Extrato | Filtros por item, tipo, período, pedido, usuário | E2 |
| Comprar | Por fornecedor, quantidade editável, WhatsApp e copiar | E3 |

Fora do menu:
- **Ficha técnica** em componente e rota próprios (`/admin/products/{product}/recipe`), não dentro de `Products/Form` (já passa de 1.100 linhas, e a opção só tem id depois de salva). Inclui "copiar ficha de outro produto".
- Configurações de estoque (só `company_admin`): ligar o estoque geral, embalagem por pedido e, por filial, se o balcão é viagem (padrão) ou salão.

Componentes novos: ids em `#[Locked]`, permissão checada no `mount` **e** em cada ação, filial travada via `lockedBranchId`. Listas usam o padrão `table-stack` no celular.

---

### 8.1 Organização do menu

Três grupos, para o dono entender a ordem: **Cadastrar** (Itens, Fornecedores, Receitas, Embalagem e ajustes), **Dia a dia** (Comprar, Entradas, Perdas, Contagem, Extrato) e **Como funciona**, uma tela inicial com os passos e o andamento de cada um. Na interface, "ficha técnica" aparece como "Receitas (ficha técnica)". A aba Produtos (revenda) continua existindo.

### 8.2 Criar, editar e remover

| Cadastro | Criar | Editar | Remover |
|---|---|---|---|
| Item | Nasce com saldo zero | Tudo, menos a unidade depois do primeiro movimento; saldo nunca | Sem movimento nem linha de entrada: exclui. Com histórico: arquiva, com restauração. Nos dois casos sai das receitas e regras, avisando quais |
| Fornecedor | Sim | Sim | Itens ficam sem fornecedor; entradas antigas mantêm o nome (foto) |
| Linha de receita | Sim, e copiar de outro produto | Sim | Linha ou receita inteira; pedido já vendido não muda |
| Regra de embalagem | Sim | Sim | Sim |
| Entrada | Rascunho, manual ou a partir da lista de compras | Só rascunho | Rascunho apaga. Lançada: estornar, ou corrigir (estorna e abre rascunho igual) |
| Perda | Sim | Desfaz e lança de novo | Desfazer (movimento contrário) |
| Contagem | Sim, salvando para continuar depois | Só em andamento | Em andamento descarta; fechada não muda |
| Lista de compras | Automática | Quantidade e retirada de item | Voltar à sugestão |
| Extrato | Automático | Não | Não |

Regras que saem desta tabela:
- Nada com movimento é apagado do banco; correção sempre gera movimento novo (`purchase_reversal`, `loss_reversal` entram em `type`).
- `stock_entries.status` ganha `reversed`.
- Estorno de compra recalcula o custo médio: `(saldo × médio − valor da compra) / (saldo − quantidade)` quando os dois resultados são positivos; senão mantém o médio.
- Nome de item único por empresa; ideal nunca menor que o mínimo; mesma linha (item + contexto) não repete na receita; uma regra de embalagem por item e filial.
- Toda remoção pede confirmação dizendo o efeito.
- Fornecedores saem de E2 e entram em E1, porque o cadastro do item depende deles.

## 9. Permissões e rotas

Novas: `supplies.view`, `supplies.manage` (cadastro, ficha, regras), `supplies.receive`, `supplies.count`, `supplies.loss`, `suppliers.manage`.

| Papel | Permissões |
|---|---|
| `company_admin`, `branch_manager` | Todas |
| `cozinha`, `bar` | `view`, `count`, `loss` |
| `caixa` | `view` |

- Custo e valor em estoque só aparecem para quem tem `manage` ou `receive`.
- Migration insere em `permissions` e `role_permissions` (molde: `2026_11_24_000001`); atualizar `PermissionSeeder`.
- `Gate::define` no `AppServiceProvider`, menu em `sidebar.blade.php`, candidato em `User::customRoleHomeRoute`.
- Toda rota nova entra em `tests/Feature/Auth/RouteAccessMatrixTest.php`.
- Com o estoque desligado, as rotas respondem 403 e o menu some, menos a tela de configurações, onde se liga.

---

## 10. Isolamento e segurança

- Job e comando usam `withoutGlobalScopes()` com `company_id` explícito.
- A leitura de ficha filtra pelo `company_id` do pedido; salvar ficha confere que produto, opção (via grupo) e item são da empresa. `ProductOption` não tem `company_id`.
- CSV: limite de linhas e de tamanho; células iniciadas por `=`, `+`, `-`, `@` neutralizadas na exportação.
- XML: limite de 2 MB, `LIBXML_NONET`, sem `LIBXML_NOENT`, recusar `DOCTYPE`.
- Canal de log novo `stock`, só com ids.

---

## 11. Alertas e relatórios

- Item cruzou o mínimo: `CompanyNotification`, uma vez por item e filial por dia.
- Resumo "o que comprar": estender o `SalesNotifier`/`sales:notify` (já avisa estoque acabando às 08:30), sem agendador novo.
- Saldo negativo há mais de 3 dias: "conte este item".
- Resumo por WhatsApp automático fica fora: exigiria template novo e destinatário configurado. O MVP usa link `wa.me`.

| Relatório | Fase |
|---|---|
| Posição, valor, extrato, cobertura | E1/E2 |
| Consumo por período, perdas por motivo, margem por produto | E5 |
| CMV real × teórico | E5 (precisa de duas contagens no período) |

---

## 12. Ativação e precificação

Módulo pago em `AddonModulePricing::MODULES['stock']` (`STOCK_ADDON_MONTHLY_PRICE=49.00`):

- **Avulso:** R$ 49,00/mês, cobrado na mesma fatura da assinatura do plano via Assinatura (`BillingSettings`) / `SubscriptionBillingService`.
- **Combo PDV + Nota Fiscal:** quem tem Módulo PDV e Módulo Fiscal ativos ganha o Módulo Estoque Geral gratuitamente (R$ 0,00 adicional); ao ativar o 2º módulo do combo o estoque geral é liberado automaticamente. Ao cancelar PDV ou Fiscal quando o estoque estava incluso pelo combo, o bônus é desativado junto (histórico mantido) para não gerar cobrança avulsa sem consentimento.
- Liberação gradual por `STOCK_ENABLED` e `STOCK_COMPANY_IDS` opcional (mesmo molde de `Company::canUseFood99Integration()`), em `config/stock.php`. Depois do piloto, lista vazia libera todas.
- `Company::canUseSupplyStock()` valida o rollout global; `Company::hasSupplyStockModule()` / `stock_module_enabled` controla o módulo por empresa.
- Ao divulgar: `docs.blade.php`, guia de primeiros passos (`SetupProgress`) e site.

## 13. Fases

Cada fase: branch própria, PR pequeno, `composer lint` e `pest` verdes, `npm run build` se houver front, seção no `CLAUDE.md`. Estimativas para 1 pessoa; são estimativas, não medições.

### E0. Motor (4 a 5 dias)
- **Pré-requisito atualizado (v4):** `feat/totem-autoatendimento` já é ancestor de `dev` (confirmado em 07/12/2026). Basta garantir que `dev` → `main` foi mesclado antes do deploy do E0.
- Migrations do núcleo, models, `StockUnit`, `config/stock.php`, flag e gate.
- `SupplyStockService::sync`, `OrderSupplyContext`, job, ganchos, `stock:reconcile-orders`, transação na abertura da comanda.
- **Testes:** idempotência; um por canal passando pelo fluxo real (chat, PDV balcão, PDV entrega, comanda com várias rodadas, remover e mudar quantidade, edição trocando só a opção, totem "aqui" e "levar", Pix vencido, iFood, 99Food, Keeta); cancelamento em cada linha da tabela do §6.6, incluindo comanda enviada à produção; ficha alterada depois da venda; isolamento entre empresas; empresa com o estoque desligado não enfileira nada.
- **Aceite:** suíte com o mesmo resultado de antes mais os testes novos.

### E1. Itens, fornecedores, ficha, embalagem, cobertura (7 a 8 dias)
- Telas Itens, Ficha técnica, Fichas e Configurações (ativação, embalagem, balcão); CSV; permissões; matriz de rotas; pergunta "Já foi produzido?" nas telas de cancelamento.
- **Aceite:** 20 itens por CSV, 5 fichas, uma venda no PDV baixa o esperado e a cobertura lista o que faltou.

### E2. Entrada, contagem, perdas, extrato (1 semana)
- Inclui linhas de produto de revenda, rascunho, estorno e correção (§8.2).
- **Aceite:** cada operação do §8.2 tem teste; entrada recalcula o custo médio e o estorno desfaz; contagem feita com venda no meio não gera diferença falsa; extrato fecha com o saldo.

### E3. Lista de compras e alertas (3 a 4 dias)
- Aba Comprar, notificação de mínimo, resumo no `sales:notify`.
- Atualizar `docs.blade.php` com o guia para o restaurante.

**MVP (E0 a E3): 4 a 5 semanas.** Rodar o piloto em uma filial por duas semanas antes de seguir.

### E4. XML de NF-e, pausa por insumo, vínculo de avulso (2 semanas)
- Parser com `DOMDocument`. Fornecedor pelo CNPJ. Vínculo "código do fornecedor → item ou produto" lembrado (`stock_item_supplier`).
- Custo da linha = `vProd − vDesc + vFrete + vSeg + vOutro + vIPI + vICMSST`, e não só `vUnCom`.
- Conferir se o CNPJ do destinatário é o da filial. Chave de acesso única por empresa.
- **Aceite:** 3 XMLs reais de fornecedores diferentes; a segunda nota do mesmo fornecedor já vem vinculada; pausa avisa os três marketplaces.

### E5. Relatórios de custo (1 semana)

### E6. Notas recebidas pela Focus NFe (1 a 1,5 semana) `[A CONFIRMAR]`
Custo, ativação por CNPJ e formato do webhook. Nota entra como rascunho para conferência.

---

## 14. Deploy e operação

- Rodar a migration antes do código novo atender pedidos. Com o estoque desligado, os ganchos saem sem consultar tabelas novas.
- Fila `default` já tem worker no `cloud.yaml`; nada novo.
- Ao ligar o estoque numa empresa: gravar `stock_module_enabled_at`, depois orientar a **contagem inicial** como primeiro passo.
- Desligar a flag interrompe a baixa sem apagar histórico.
- Antes do piloto: teste de carga simples em MySQL (20 pedidos por minuto na mesma filial). Os testes em SQLite não mostram disputa de trava.

---

## 15. Riscos

| Risco | Mitigação |
|---|---|
| Cadastro inicial dá trabalho e o lojista desiste | CSV, copiar ficha, começar pelos 10 itens mais caros, cobertura mostrando o que falta |
| Ficha errada gera saldo absurdo | Negativo em destaque, alerta de custo acima do preço |
| Cardápio montado direto no marketplace | Cobertura no MVP, vínculo em E4 |
| Fila parada atrasa o saldo | Reconciliação horária; venda não é afetada |
| Gancho esquecido num fluxo futuro | Mesma reconciliação, que lê o estado do pedido |
| Contexto viagem/salão errado no balcão | Configuração por filial |
| XML malicioso | §10 |

---

## 16. Decisões e pendências

**Decidido (02/12/2026):**

| Tema | Decisão |
|---|---|
| Balcão do PDV | Viagem por padrão, ajustável por filial |
| Cancelamento | Depende do status do pedido |
| Cobrança | Módulo R$ 49,00/mês avulso; grátis ao contratar PDV + Nota Fiscal |

**Aberto** (segue a sugestão se ninguém disser o contrário):

| Item | Sugestão |
|---|---|
| `[A DECIDIR]` Detalhe da tabela de cancelamento (§6.6) | Como está |
| `[A DECIDIR]` Mesma regra de cancelamento para produto por unidade | Não mudar agora |
| `[A DECIDIR]` Cozinha e bar veem o menu Estoque | Sim, sem custos |
| `[A DECIDIR]` Opção de combo baixa produto de revenda | Só em E5, se o piloto pedir |
| `[A CONFIRMAR]` Focus MD-e: custo e webhook | Antes de E6 |
| `[A CONFIRMAR]` Quanto das vendas do piloto vem de item avulso | Medir antes de E0; se for alto, antecipar o vínculo |
