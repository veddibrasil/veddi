# Plano: módulo financeiro Veddi (gestão do lojista, recebíveis, carteira e impostos)

> Versão 1, 12/12/2026. Base: `main` de `veddibrasil/veddi` (commit `d6cfc33`, 11/12/2026), lida no clone; pesquisa de mercado, de tributação e de APIs feita em 12/12/2026 (fontes no fim).
> Plano de liberação (bloqueios verificados em 15/12/2026): `docs/financeiro-plano-liberacao.md`. Backlog posterior: `docs/financeiro-backlog-posterior.md`.
> Itens `[A CONFIRMAR]` dependem de fornecedor, de contador ou de teste. Itens `[A DECIDIR]` são escolhas de produto. Lista consolidada em §17.
> Feito para o Claude Code executar fase por fase: cada fase tem arquivos, regras, testes e critério de aceite.
> **Não é assessoria contábil.** O módulo estima impostos para provisão e conferência; quem apura e declara é o contador.

---

## 0. Resumo

### 0.1 Decisões de 12/12/2026

| # | Decisão |
|---|---|
| D1 | Escopo = **gestão financeira do lojista** (contas a pagar/receber, fluxo de caixa, DRE, CMV) + **recebíveis consolidados** (Pix Vindi, maquininha, marketplaces, dinheiro) + **refatoração da carteira/repasses**. Financeiro da plataforma (super admin) fica fora. |
| D2 | Tributação: **estimativa de imposto no DRE** (Simples, MEI, Presumido simplificado), **preparação para a reforma** (CBS/IBS 2027+, split payment) e **exportação para o contador**. |
| D3 | Extrato bancário entra por **importação OFX/CSV**. Open Finance fica para depois. |
| D4 | **Módulo pago** no padrão `AddonModulePricing`, com teste grátis. |

### 0.2 A proposta em uma tabela

| Peça | O que é |
|---|---|
| **Contas financeiras** | Onde o dinheiro está: banco, caixa físico da filial, conta Vindi, conta iFood, adquirente (Stone, Cielo…), cartão de crédito da empresa. |
| **Títulos** (`finance_entries`) | Tudo que vai entrar ou sair, com **competência**, **vencimento** e **categoria**. Nascem sozinhos (pedido, pagamento, compra de estoque, DAS) ou à mão. |
| **Baixas** (`finance_settlements`) | O dinheiro de fato entrando/saindo de uma conta. Aceita parcial, juros, desconto e taxa. |
| **Transferências** | Sangria → cofre → depósito; saque Vindi → banco; repasse iFood → banco. Não são receita nem despesa. |
| **Extrato importado** | OFX/CSV por conta; cada linha casa com uma baixa ou transferência (conciliação). |
| **Plano de contas** | Modelo pronto para restaurante, agrupado no formato do DRE. |
| **Perfil tributário por CNPJ** | Regime, anexo, opção IBS/CBS; gera a **provisão do DAS** todo mês. |
| **Pacote do contador** | ZIP mensal com XMLs, vendas, títulos, extrato conciliado e memória do imposto; papel "Contador" só leitura. |

### 0.3 Cinco decisões de arquitetura

1. **Um razão só para o lojista.** `finance_entries` + `finance_settlements` + `finance_transfers` viram a fonte da verdade do financeiro. `CompanyWalletEntry` deixa de receber lançamentos novos (§7).
2. **Três datas, sempre.** Competência (DRE), vencimento (contas a pagar/receber) e data da baixa (fluxo de caixa). O DRE pode ser visto por competência ou por caixa.
3. **Automático por padrão, editável sempre.** Pedido pago gera recebível com taxa e data previstas; a conciliação corrige com o valor real. Nada automático apaga ajuste manual.
4. **Imposto é provisão, não apuração.** Tabelas versionadas por vigência (2026; 2027–2028; 2029+), com memória de cálculo visível e comparação com o DAS de fato pago.
5. **Dinheiro em centavos inteiros nos services** (`App\Support\Money`), `decimal(15,2)` no banco. Sem `float` em conta nova.

### 0.4 Prazo estimado (1 dev)

- **MVP útil** (contas, títulos, recorrência, recebíveis automáticos, carteira refatorada, conciliação OFX, DRE e fluxo de caixa): **~9 semanas** (F0–F4).
- **Completo** (+ impostos, pacote do contador, API financeira iFood, extras da reforma): **~14 semanas** (F0–F8, §16).
- **Urgente, independente do resto:** a tabela do Simples muda em **01/01/2027** (§10.3). O motor de imposto (F5) já nasce com as duas vigências.

---

## 1. O que o mercado faz

| Quem | O que faz | O que aproveitar |
|---|---|---|
| **Saipos** | Contas a pagar recorrentes, contas a receber previstas por dia, banco e taxa; várias contas bancárias; DRE por competência; acerto de entregadores e garçons; fluxo de caixa que projeta saldo. | Recebível previsto **por banco e com taxa**; recorrência mensal como base do fluxo; DRE por competência. É a comparação que o lojista vai fazer. |
| **Conta Azul / Omie / Nibo** | Importa OFX, sugere casamento, baixa conta a pagar sozinha; **regras automáticas** por descrição (tarifa, IOF, fornecedor recorrente); exporta lançamentos no leiaute do Domínio e de outros sistemas contábeis. | Regras de conciliação por texto do extrato (§8.4); exportação "com separador" para o Domínio (§11). |
| **Alterdata ERP4ME** | Valida banco/agência/conta do OFX contra o cadastro antes de importar. | Mesma validação (§8.2). |
| **Restaurant365 / Toast** | **Resumo diário de vendas** (vendas, formas de pagamento, descontos, gorjetas, estornos, entradas/saídas de caixa) vira um lançamento por dia; conciliação contra o banco; aponta divergências. | Agregar o recebível **por dia × meio × conta** em vez de um título por pedido (§6.2). Evita milhões de linhas e casa melhor com o depósito do adquirente. |
| **iFood (API Financial)** | Módulos de vendas, repasses, eventos financeiros e **conciliação por competência mensal**, com totalizadores; homologação própria. | Fonte do recebível iFood e das comissões (§6.5). |
| **Rappi (Financial API)** | `GET /restaurants/finance/v1/stores/{id}/payments` com detalhes de cada pagamento. | Referência para 99Food/Keeta se tiverem algo parecido `[A CONFIRMAR]`. |

---

## 2. Estado atual no código (`main`, `d6cfc33`)

| Peça | Onde | O que faz hoje |
|---|---|---|
| Divisão do dinheiro | `Services/Payment/PaymentSplitCalculator` | Fonte única do split Vindi (Pix 0,85% e cartão). Grava `platform_fee` e `company_net_amount` no `Payment`. Todos os planos estão com `fee_percentage = 0` (`config/plans.php`). |
| Recebível do gateway | `CompanyTransaction` + `TransactionService::createForPayment` | Um por `Payment` Vindi/Asaas, idempotente, com `value`, `net_value`, `release_date` (Pix D+1, cartão = `anticipation_days` ou 15). |
| Saldo | `BalanceService` | Calcula na hora a partir de `CompanyTransaction` (a receber × liberado). Não usa snapshot. |
| Histórico da carteira | `CompanyWalletEntry` + `WalletService` | Ledger paralelo: crédito bruto + taxa gateway + taxa plataforma; estorno reverte. A própria classe diz que **não é fonte de verdade**. |
| Tela | `Livewire/Admin/Wallet/CompanyWallet` | Lista créditos/saques/estornos; "Ver saldo" abre o portal Vindi. Saque e antecipação saíram do Veddi (foram para o portal). |
| iFood | `IfoodFinancialReconciliationService` + `IfoodGatewayService::getSettlements` | Grava repasse **líquido** do iFood em `CompanyWalletEntry`. Endpoint `/financial/v1.0/.../settlements` marcado como **especulativo**. Job desligado. |
| Jobs desligados | `routes/console.php` | `ReleaseCompanyTransactionsJob`, `VindiReconciliationJob`, `ReconcileIfoodSettlementsJob`, `RecordPlatformYieldSnapshot`: todos comentados. |
| Caixa do PDV | `PdvCashSession`, `PdvAuditLog` (`cash_supply`/`cash_withdrawal`), `CashClosingReportService` | Abertura, sangria, suprimento, esperado × contado. Não vira lançamento financeiro. |
| Cartão na maquininha | `Payment` (`card_type`, `card_brand`, `acquirer_transaction_id`, `installments`, `integration_type`) | Tem NSU e bandeira. **Não** tem taxa (MDR) nem data prevista de crédito. Dinheiro cai direto no lojista. |
| Compras | `Supplier`, `StockEntry` (+ XML de NF-e e Focus MD-e), `NfeXmlParser` | Entrada com fornecedor, número, chave e total. **Não** lê duplicatas (`<cobr><dup>`) nem gera conta a pagar. |
| Custo | `Supply/StockCostReport`, `Admin/Stock/CostReports` | Consumo, perdas, margem por produto, custo real × teórico. Base do CMV. |
| Fiscal | `CompanyFiscalConfig` (por filial, `crt`, `issuer_cnpj`), `FiscalNote`, `FiscalMonthlyExportService`, `FiscalExport` | NFC-e por filial; exportação mensal de XML + CSV já existe. `products.fiscal_data` tem `ncm`, `cfop`, `icms_situation`. |
| Filiais | `Branch.cnpj` | Filial pode ter CNPJ próprio. O Simples soma por **CNPJ raiz** (§10.2). |
| Módulos pagos | `AddonModulePricing`, `BranchModule` | Preço **por filial**; Estoque Geral (R$ 49) incluso para quem tem PDV + Fiscal. |
| Tabela morta | `company_balances` (migration inicial) | Nenhum model ou serviço usa. |

**Armadilhas encontradas lendo o código (todas cobertas no plano):**
1. **Dois ledgers da carteira** (`CompanyTransaction` e `CompanyWalletEntry`) gravados em lugares diferentes; o reconciliador que comparava os dois está desligado. O módulo novo não pode virar o terceiro (§7).
2. **iFood dentro da "carteira"**: o Veddi não guarda dinheiro do iFood, mas o repasse aparece no mesmo histórico do Pix Vindi. Vai para uma conta "iFood" própria (§6.5).
3. **`TransactionService::resolvePaymentType` cai em `pix` por padrão** para qualquer método desconhecido. O recebível novo usa o método do `Payment`, não do pedido, e recusa desconhecido com log.
4. **Pagamentos do PDV não geram `CompanyTransaction`** (correto para a carteira). O financeiro precisa deles mesmo assim (dinheiro, Pix manual, maquininha) → gancho próprio (§14).
5. **Valores em `float`** nos services de pagamento (arredondamento a 3 casas). Não mexer neles; o financeiro converte para centavos na entrada.
6. **Comanda com várias rodadas e split de conta**: um pedido pode ter vários `Payment`. O recebível nasce **por `Payment` pago**, nunca por pedido.

---

## 3. Escopo

### 3.1 O que o lojista consegue fazer (MVP, F0–F4)

1. Cadastrar **contas financeiras** (banco, caixa da filial, Vindi, iFood, adquirentes, cartão de crédito da empresa) com saldo inicial.
2. Lançar **contas a pagar e a receber**, com fornecedor, categoria, filial, anexo, parcelas e **recorrência** (aluguel todo dia 5, salário, energia).
3. Ver **compras do estoque virarem contas a pagar** (com as parcelas da nota quando vier XML).
4. Ver **vendas virarem recebíveis previstos**, com taxa e data certas por meio: Pix Vindi D+1, cartão online, maquininha por adquirente/bandeira, iFood pelo ciclo de repasse, dinheiro no caixa da filial.
5. **Fechar o caixa do PDV** e o dinheiro aparecer no caixa físico da filial; sangria vira transferência para "cofre" ou "banco".
6. **Importar OFX/CSV** do banco e conciliar: casamento automático, sugestões, regras por texto ("TARIFA" → Tarifas bancárias), lançamento rápido do que sobrou.
7. Ver **fluxo de caixa** (realizado + previsto, por dia/semana/mês, por conta) e **DRE** gerencial (competência ou caixa), por filial ou consolidado.
8. Ver o **painel financeiro**: saldo por conta, a pagar/receber nos próximos 7/30 dias, vencidos, CMV %, margem de contribuição, *prime cost*.

### 3.2 Depois do MVP (F5–F8)

Estimativa de impostos e provisão do DAS (F5); pacote do contador, papel "Contador" e fechamento de mês (F6); API financeira do iFood real e 99Food/Keeta (F7); extras da reforma: IBS/CBS "por fora" do DAS e Presumido 2027 (F8).

### 3.3 Fora (não planejado agora)

Open Finance; pagamento de boletos/Pix de dentro do Veddi; folha de pagamento; contabilidade de partidas dobradas completa; acerto de entregadores e garçons (pode virar fase própria); financeiro da plataforma.

---

## 4. Conceitos e regras de negócio

### 4.1 Título, baixa, transferência

- **Título** (`finance_entries`): obrigação ou direito. Tem `direction` (`in`/`out`), valor, competência, vencimento, categoria, filial, conta prevista. Status: `open` → `partial` → `settled`; ou `cancelled`.
- **Baixa** (`finance_settlements`): movimento real numa conta. Um título pode ter várias (parcial). A baixa guarda `amount`, `fee`, `interest`, `fine`, `discount`, `tax_withheld` (para o split payment, §10.6) e, quando conciliada, `bank_transaction_id`.
- **Transferência** (`finance_transfers`): entre contas da mesma empresa. Não entra no DRE. Pode ter tarifa (vira despesa).
- **Saldo de uma conta** = saldo inicial + Σ baixas de entrada − Σ baixas de saída ± transferências. Calculado; cache opcional em `finance_accounts.cached_balance` atualizado após commit.

### 4.2 Competência × caixa

- DRE por **competência**: título pela `competence_date` (pedido: data do pagamento confirmado; compra: data de emissão da nota; aluguel: mês de referência).
- DRE por **caixa** e fluxo de caixa: baixas pela `settled_at`.
- Taxas de cartão/marketplace: competência da venda; caixa da liquidação.

### 4.3 Período fechado

`finance_period_closes` (empresa × mês): depois de fechado, títulos com competência no mês e baixas no mês **não mudam** (validação no service). Reabrir exige `finance.settings` e fica auditado. É o que o contador recebe (§11).

### 4.4 Filial e rateio

Título tem `branch_id` nulo (custo da empresa, ex.: contador) ou da filial. DRE por filial mostra custos da empresa numa linha separada "Custos corporativos (não rateados)". Rateio automático por % fica `[A DECIDIR]` para depois.

### 4.5 Idempotência (padrão do projeto)

Todo título automático tem `source_type`, `source_id` e `source_key` **únicos por empresa** (`unique(company_id, source_type, source_key)`). Webhook repetido, job reprocessado ou observer duplo não cria segundo título. Mesma regra do `TransactionService`.

---

## 5. Modelo de dados

Todas as tabelas com `company_id` + trait `BelongsToCompany`; valores `decimal(15,2)`; percentuais `decimal(7,4)`.

**`finance_accounts`**

| Coluna | Uso |
|---|---|
| `branch_id` (nulo) | Caixa físico é por filial; banco pode ser da empresa |
| `type` | `bank` \| `cash` \| `vindi` \| `marketplace` \| `acquirer` \| `credit_card` \| `other` |
| `name`, `provider` | "Itaú PJ", provider `ifood`/`stone`/`cielo`/`rede`/`getnet`/`pagbank`/`mercadopago`/`vindi`… |
| `bank_code`, `agency`, `account_number` | Validação do OFX (§8.2) |
| `opening_balance`, `opening_date` | |
| `cached_balance`, `balance_cached_at` | |
| `system_key` | Contas criadas pelo sistema: `vindi`, `ifood`, `cash:{branch}` |
| `active` | |

**`finance_categories`** (plano de contas): `parent_id`, `name`, `direction`, `dre_group` (enum §9.1), `system_key` (mapeamento automático, ex.: `sales.chat`, `fees.card`, `cogs.purchases`), `is_system`, `active`, `sort`. Semeado do modelo do §9.1 na ativação; o lojista renomeia/arquiva, não apaga categoria de sistema.

**`finance_entries`** (títulos)

| Coluna | Uso |
|---|---|
| `branch_id`, `direction`, `category_id`, `account_id` (prevista) | |
| `supplier_id` (nulo), `counterparty_name` | Reaproveita `suppliers` do estoque |
| `description`, `document_number`, `notes` | |
| `amount`, `settled_amount` | |
| `competence_date`, `due_date` | |
| `status` | `open` \| `partial` \| `settled` \| `cancelled` |
| `source_type`, `source_id`, `source_key` | `manual`, `payment`, `daily_receivable`, `stock_entry`, `recurrence`, `tax_provision`, `bank_rule`, `marketplace` |
| `recurrence_id`, `installment`, `installments_total` | |
| `expected_fee`, `expected_net` | Recebíveis: taxa prevista (§6) |
| `attachment_path` | Boleto, nota |
| `created_by`, `cancelled_by`, `cancelled_at`, `cancel_reason` | |

Índices: `(company_id, status, due_date)`, `(company_id, competence_date)`, `(company_id, branch_id, competence_date)`, único `(company_id, source_type, source_key)`.

**`finance_settlements`** (baixas): `entry_id`, `account_id`, `settled_at` (date), `amount`, `fee`, `interest`, `fine`, `discount`, `tax_withheld`, `bank_transaction_id` (nulo), `user_id`, `notes`. **Só insert + estorno** (baixa estornada gera linha negativa ligada por `reverses_id`), para manter trilha.

**`finance_transfers`**: `from_account_id`, `to_account_id`, `amount`, `fee`, `transferred_at`, `source_type/source_id` (ex.: `pdv_cash_session`), `from_bank_transaction_id`, `to_bank_transaction_id`.

**`finance_recurrences`**: modelo do título + `frequency` (`monthly`/`weekly`/`yearly`), `day`, `starts_on`, `ends_on`, `last_generated_on`. Job diário gera os próximos 60 dias (configurável) como títulos `open`.

**`acquirer_fee_rules`** (taxa da maquininha, por conta adquirente): `method` (`credit`/`debit`/`voucher`/`pix`), `brand` (nulo = todas), `installments_from`/`installments_to`, `fee_rate`, `fee_fixed`, `settlement_days`, `business_days` (bool), `valid_from`. Lojista preenche da proposta comercial dele; tela com "copiar da taxa padrão".

**`bank_statement_imports`**: `account_id`, `format` (`ofx`/`csv`), `file_hash` (único por conta), `period_start`, `period_end`, `lines`, `user_id`.

**`bank_transactions`**: `account_id`, `import_id`, `external_id` (FITID do OFX ou hash da linha CSV, único por conta), `posted_at`, `amount` (com sinal), `memo`, `payee`, `check_number`, `status` (`unmatched`/`matched`/`ignored`), `matched_at`, `matched_by`.

**`bank_transaction_matches`**: liga 1 linha do extrato a N baixas/transferências (repasse semanal do iFood = muitas vendas). `bank_transaction_id`, `settlement_id` ou `transfer_id`, `amount`.

**`reconciliation_rules`**: `account_id` (nulo = todas), `match_text` (contém, sem acento/maiúscula), `direction`, `amount_min`/`amount_max`, ação (`category_id`, `supplier_id`, `auto_create`), `priority`, `hits`.

**`tax_profiles`** (por CNPJ, §10): `branch_ids` (via pivot) ou `cnpj_root`, `regime` (`mei`/`simples`/`presumido`/`real`), `simples_annex` (padrão `I`), `ibs_cbs_mode` por semestre (`in_das`/`regular`), `state` (UF), `icms_rate_default` (Presumido), `starts_on`, `opening_month`.

**`tax_revenue_history`**: receita bruta mensal de antes do Veddi ou de fora dele (para RBT12). `cnpj_root`, `month`, `amount`, `source` (`manual`/`import`).

**`tax_estimates`**: snapshot por CNPJ × mês: `rbt12`, `bracket`, `nominal_rate`, `deduction`, `effective_rate`, `revenue`, `revenue_st`, `revenue_monophasic`, `estimated_amount`, `breakdown` (json por tributo), `table_version`, `entry_id` (provisão gerada), `paid_amount` (do DAS lançado), `computed_at`.

**`tax_tables`** (seed versionado, editável pelo super admin): `regime`, `annex`, `valid_from`, `valid_to`, `brackets` (json: limite, alíquota, dedução, repartição por tributo). Nunca constante no código.

**`finance_period_closes`**: `month`, `closed_by`, `closed_at`, `reopened_by`, `reopened_at`, `reason`.

**Colunas em tabelas existentes:**
- `companies.finance_module_enabled` (agregado do `BranchModule`, como os outros) + gate `Company::canUseFinance()`.
- `suppliers`: `pix_key`, `bank_code`, `agency`, `account_number`, `default_category_id`.
- `payments`: nada novo; o recebível guarda a taxa prevista.
- `stock_entries`: `finance_entry_generated_at` (evita gerar duas vezes).

---

## 6. Recebíveis consolidados

### 6.1 Regra geral

Cada `Payment` pago gera receita **por competência** (categoria de vendas por canal) e um **recebível** na conta onde o dinheiro vai cair, com taxa e data previstas. A taxa vira despesa de venda na mesma competência.

| Meio | Conta | Data prevista | Taxa prevista | Fonte do real |
|---|---|---|---|---|
| Pix Vindi (chat/totem) | `vindi` | `CompanyTransaction.release_date` | `gatewayFee` do split | Saque no portal → crédito no banco (OFX) |
| Cartão online Vindi | `vindi` | `release_date` (`anticipation_days`) | `gatewayFee` do split | Idem |
| Maquininha (camada 1 e ConnectTEF) | adquirente da filial | `acquirer_fee_rules.settlement_days` | `fee_rate`/`fee_fixed` por bandeira/parcela | Depósito do adquirente no banco (OFX) |
| Dinheiro (PDV) | `cash:{filial}` | Na hora (baixa imediata) | 0 | Fechamento do caixa |
| Pix manual (PDV) | banco padrão da filial `[A DECIDIR]` | Na hora | 0 | OFX |
| iFood / 99Food / Keeta | `marketplace` do canal | Ciclo de repasse configurado (ex.: semanal) | Comissão do contrato (configurável) | API financeira (§6.5) ou OFX |
| Pagamento na entrega | Conforme método confirmado | Conforme método | Conforme método | Conforme método |

### 6.2 Agregação diária (padrão Restaurant365)

Para não criar um título por pedido, o recebível é **agregado por dia × filial × conta × meio (× bandeira/parcelas na maquininha)**: `source_type = daily_receivable`, `source_key = {data}:{filial}:{conta}:{meio}:{bandeira}:{parcelas}`. Cada `Payment` soma no agregado do seu dia (upsert com `lockForUpdate` na linha do agregado). Estorno subtrai do agregado do dia original se ainda aberto; se já baixado, gera título de saída "Estorno" na data do estorno.

A **receita** do DRE também é agregada por dia × filial × canal × categoria. O detalhe por pedido continua nos relatórios de vendas que já existem.

Exceção: cartão parcelado na maquininha com recebimento parcelado gera **uma parcela por mês** (`installment`), cada uma com sua data.

### 6.3 Maquininha

- Na ativação do módulo: uma conta `acquirer` por adquirente usado na filial (o `Payment` da camada 1 já guarda adquirente/bandeira; a maquininha integrada sabe a credenciadora).
- Sem regra de taxa cadastrada: recebível nasce com taxa 0, data D+1 (débito) / D+30 (crédito) e **alerta no painel** "Cadastre as taxas da Stone para ver o líquido certo". Prazos padrão `[A CONFIRMAR]` e editáveis.
- Antecipação automática contratada no adquirente: campo na regra (`settlement_days = 1`, taxa maior).
- Conciliação: o depósito do adquirente no banco é a soma do dia (ou do lote) → match 1:N (§8.3).

### 6.4 Caixa físico (PDV)

- Abertura: nada no financeiro (o troco já está no caixa da filial).
- Venda em dinheiro: entra no agregado diário com baixa imediata na conta `cash:{filial}`.
- Sangria: **transferência** `cash:{filial}` → conta escolhida no PDV (padrão "Cofre da filial", tipo `cash`). Suprimento: transferência inversa.
- Fechamento: diferença contado × esperado vira título "Quebra de caixa" (saída ou entrada) na categoria própria, ligado à `PdvCashSession`. Nada muda na tela do PDV além de um seletor de destino na sangria (opcional; sem módulo, segue igual).
- Depósito do cofre no banco: transferência manual ou sugerida pela conciliação.

### 6.5 Marketplaces

- **iFood:** conta `marketplace` "iFood". Receita = valor do pedido pago pelo cliente (como hoje no pedido); comissão e taxas = despesas de venda; recebível líquido no ciclo do repasse.
  - Fase 1 (F2): comissão configurável (% e tarifa de pagamento online), ciclo de repasse configurável (dia da semana). Conferência pelo extrato do banco.
  - Fase 2 (F7): API Financial do iFood: **vendas** e **eventos financeiros** por pedido (comissão real, promoções custeadas por iFood/loja, reembolsos, retenções) e **conciliação por competência** (arquivo mensal com totalizadores). Substitui o especulativo `getSettlements`. Exige homologação do módulo Financial no iFood `[A CONFIRMAR]` (paths da v3, se comissão vem no pedido ou só no Financial).
  - O lançamento **sai de `CompanyWalletEntry`** e vai para o razão novo (§7.3).
- **99Food / Keeta:** mesmo modelo da fase 1 do iFood (comissão e ciclo configuráveis) até haver API financeira `[A CONFIRMAR]`.

### 6.6 O que não gera recebível

Pedido cancelado antes de pagar; `Payment` `failed`/`pending`; pagamento de módulo do próprio Veddi (isso é despesa do lojista: a assinatura Asaas vira **título de saída recorrente** "Assinatura Veddi", categoria Software, gerado do `Subscription`).

---

## 7. Carteira e repasses: refatoração

### 7.1 Objetivo

Uma fonte por assunto: `CompanyTransaction` = **o que o gateway Vindi/Asaas deve à empresa** (continua); `finance_*` = **o financeiro da empresa** (novo); `CompanyWalletEntry` = **legado só leitura**.

### 7.2 Passos

| # | Mudança | Teste |
|---|---|---|
| R1 | `TransactionService::createForPayment` dispara `PaymentSettledForFinance` (evento pós-commit). O listener do módulo financeiro cria/atualiza o agregado diário (§6.2). Empresa sem módulo: listener retorna na 1ª linha. | Pagamento Pix pago 2× (webhook repetido) gera 1 recebível; empresa sem módulo não grava nada. |
| R2 | `WalletService::creditForOrder` / `debitForRefund` **param de gravar** em `CompanyWalletEntry` atrás de flag `finance.legacy_wallet_entries` (padrão `true` até a migração, depois `false`). | Suíte da carteira verde com a flag ligada e desligada. |
| R3 | Migração de dados: `CompanyTransaction` dos últimos 13 meses → agregados diários + baixas na conta `vindi` quando `release_date` passou. Comando `finance:backfill {company?} --dry-run`, idempotente. | Backfill rodado 2× não duplica; soma bate com `BalanceService`. |
| R4 | Tela **Financeiro > Recebíveis** substitui `Admin/Wallet/CompanyWallet` (rota antiga redireciona). Mantém o botão "Ver saldo na Vindi". Saque feito no portal aparece como **transferência Vindi → banco** sugerida quando o crédito cai no OFX. | Crédito "VINDI"/"YAPAY" no OFX sugere transferência com o valor certo. |
| R5 | `IfoodFinancialReconciliationService` grava no razão novo (conta iFood), não em `CompanyWalletEntry`. | Settlement repetido não duplica; nada do iFood aparece na carteira Vindi. |
| R6 | `VindiReconciliationJob` reescrito: `Payment` pago Vindi × título/agregado existente; alerta no Discord se faltar. Religar no agendador. | Pagamento sem recebível dispara alerta. |
| R7 | Limpeza: `company_balances` (drop), `ReleaseCompanyTransactionsJob` (remover; o saldo já trata a data), `CompanyWithdrawal` e checagens de saque no reconciliador **só depois de confirmar que não há dados úteis em produção** `[A CONFIRMAR]`. | `RouteAccessMatrixTest` e suíte completa verdes. |
| R8 | Saldo e extrato reais da subconta Vindi por API, se existir `[A CONFIRMAR]` com a Vindi/Yapay. Se existir, a conta `vindi` concilia direto, sem esperar o OFX. | — |

**Status (14/12/2026): R1–R6 prontas.** R2: `finance.legacy_wallet_entries` (`FINANCE_LEGACY_WALLET_ENTRIES`, padrão `true`) corta a gravação de `CompanyWalletEntry` em `WalletService`; nada mais lê essa tabela, então virar `false` é seguro (a decisão de virar fica para depois de conferir o backfill em produção). R4: `Admin/Wallet/CompanyWallet` agora lista `CompanyTransaction` (bruto, taxas, líquido, liberação, estornado) para todas as empresas e, com o módulo contratado e `finance.view`, redireciona para `/admin/finance/receivables-sales`; no OFX, crédito com texto `vindi`/`yapay` (`FINANCE_VINDI_STATEMENT_KEYWORDS`) sugere a transferência conta Vindi → banco (`BankReconciliationService::applyVindiTransfer`, desfazer estorna). R5: `IfoodFinancialReconciliationService` entrega cada repasse ao `MarketplaceSettlementService` (corrige comissão do recebível ou lança ajuste; cancelamento não gera linha; sem módulo não grava). R6: `VindiReconciliationJob` confere `CompanyTransaction` (toda empresa) e recebível `finance_payment_postings` (só empresa com módulo e pagamento posterior à ativação), alerta no Discord, agendado diário 03:00. `ReconcileIfoodSettlementsJob` continua desligado até a Financial API do iFood ser confirmada. R7 (14/12/2026) pronta: removidos `ReleaseService`, `ReleaseCompanyTransactionsJob`, `CompanyWithdrawal` e a coluna `company_transactions.withdrawal_id`; a migration `2026_12_23_000001` derruba `company_balances` e `company_withdrawals` só se estiverem vazias (com dado, mantém a tabela e grava `Log::warning` no deploy: conferir o log). Pendente: R8.

### 7.3 O que não muda

`PaymentSplitCalculator`, split enviado à Vindi, `BalanceService`, webhooks e `ProcessRefund`. O módulo financeiro **lê** desses dados; não altera o fluxo de pagamento.

---

## 8. Conciliação bancária (OFX/CSV)

### 8.1 Importação

- **OFX:** parser próprio em `App\Services\Finance\Bank\OfxParser` (SGML 1.x e XML 2.x; `STMTTRN`: `FITID`, `DTPOSTED`, `TRNAMT`, `MEMO`, `NAME`, `CHECKNUM`; `BANKACCTFROM` para validar conta). Sem dependência: as bibliotecas PHP de OFX estão fragmentadas em forks e a original foi abandonada. Arquivo até 5 MB; `libxml` sem entidades externas (mesmo cuidado do `NfeXmlParser`); conversão de charset (bancos brasileiros mandam `CHARSET:1252`).
- **CSV:** assistente de colunas (data, descrição, valor ou crédito/débito, documento), formato de data e separador decimal; **modelo salvo por conta**.
- Deduplicação por `(account_id, external_id)`; CSV sem ID usa hash de `data|valor|memo|ocorrência`. Reimportar o mesmo arquivo não duplica (`file_hash`).

### 8.2 Validação

OFX de outra conta (banco/agência/conta diferentes do cadastro) → aviso e confirmação explícita, como o Alterdata faz.

### 8.3 Casamento automático (ordem)

1. **Regras** do lojista (§8.4).
2. **1:1 exato:** mesmo valor e sinal, baixa/título com data a ±3 dias úteis do lançamento, mesma conta. Um candidato só → casa sozinho. Vários → sugere.
3. **1:N do mesmo provedor:** crédito do adquirente/iFood/Vindi = soma dos recebíveis daquela conta com data prevista a ±2 dias (soma de subconjunto limitada a 40 itens, por janela; se não fechar, sugere o mais próximo e mostra a diferença como "taxa/ajuste").
4. **Transferência:** saída numa conta e entrada noutra de mesmo valor em ±2 dias → sugere transferência.
5. Sobrou: lista "Não identificados" com **lançamento rápido** (categoria, fornecedor, filial) e "Criar regra a partir deste".

Diferença aceita no 1:N vira baixa com `fee` (taxa real maior que a prevista) e alimenta o relatório "Taxa prevista × cobrada por adquirente".

### 8.4 Regras

Texto contém (normalizado) + direção + faixa de valor → categoria, fornecedor e opcionalmente criar e baixar título sozinho. Contador de acertos (`hits`). Sugestões de regra prontas na ativação: tarifa, IOF, juros, DAS/"SIMPLES NACIONAL", "PIX RECEBIDO VINDI", nomes das adquirentes.

### 8.5 Desfazer

Desconciliar volta a linha para `unmatched`; baixas criadas pela conciliação são estornadas (linha negativa), nunca apagadas. Bloqueado em mês fechado.

---

## 9. Relatórios

### 9.1 Plano de contas padrão (restaurante) e DRE

| Grupo DRE (`dre_group`) | Categorias de sistema (exemplos) |
|---|---|
| **Receita bruta** | Vendas chat/cardápio, PDV/balcão, mesa/comanda, totem, iFood, 99Food, Keeta, taxa de entrega cobrada, taxa de serviço (se não repassada `[A DECIDIR]`) |
| **(−) Deduções** | Impostos sobre vendas (DAS/estimativa), cancelamentos e estornos, descontos concedidos |
| **= Receita líquida** | |
| **(−) CMV** | Insumos e mercadorias para revenda, embalagens, (com Estoque Geral: consumo real do período, §9.2) |
| **= Lucro bruto** | |
| **(−) Despesas variáveis de venda** | Taxas de cartão/Pix, comissões de marketplace, entregadores terceirizados, taxa de serviço repassada |
| **= Margem de contribuição** | |
| **(−) Pessoal** | Salários, encargos, benefícios, pró-labore, extras |
| **(−) Ocupação** | Aluguel, condomínio, IPTU, energia, água, gás |
| **(−) Administrativas** | Contador, software (inclui Veddi), tarifas bancárias, manutenção, limpeza |
| **(−) Marketing** | Anúncios, promoções pagas, cupons custeados |
| **= EBITDA (resultado operacional)** | |
| **(±) Financeiras** | Juros, multas, antecipação, rendimentos |
| **(−) Impostos sobre lucro** | IRPJ/CSLL (Presumido/Real) |
| **= Resultado líquido** | |
| Fora do DRE | Investimentos (equipamentos), empréstimos (principal), retiradas de sócios, transferências |

Indicadores no topo: **CMV %**, **custo de pessoal %**, ***prime cost*** (CMV + pessoal) %, margem de contribuição %, ticket médio, ponto de equilíbrio (custos fixos ÷ margem de contribuição %). Sem "faixa ideal" fixa na tela; comparação mês a mês e entre filiais (o `BranchComparisonService` já existe).

### 9.2 CMV

- **Sem Estoque Geral:** CMV = compras lançadas nas categorias de CMV no período (aviso: "aproximado, sem variação de estoque").
- **Com Estoque Geral:** CMV = consumo valorizado do período (`StockCostReport`: vendas pela ficha + perdas + diferença de contagem), por competência. Compras viram **ativo (estoque)**, não despesa: o título da compra fica na categoria "Compras para estoque", fora do DRE, e o CMV vem do consumo. Toggle por empresa `[A DECIDIR]` padrão "com Estoque Geral = consumo".

### 9.3 Fluxo de caixa

Realizado (baixas) + previsto (títulos abertos por vencimento, recebíveis por data prevista, recorrências futuras, provisão de DAS). Por dia/semana/mês, por conta e consolidado, com **saldo projetado** e alerta de dia negativo. Substitui `BalanceService::getFinancialForecast` na tela (o método fica para a API).

### 9.4 Outros

Contas a pagar/receber (vencidos, por fornecedor), extrato por conta, **taxas previstas × cobradas por adquirente/bandeira**, comissões por marketplace, quebras de caixa por operador, despesas por categoria (mês × mês), "vendas sem NFC-e" (alerta de conformidade para quem tem o módulo fiscal).

---

## 10. Tributação

### 10.1 O que o módulo faz e o que não faz

- **Faz:** estima o imposto do mês por CNPJ, gera **provisão** (título "DAS competência MM/AAAA", vencimento dia 20 do mês seguinte), mostra a memória de cálculo, avisa mudança de faixa e limites, compara com o DAS realmente pago.
- **Não faz:** não gera guia, não transmite PGDAS-D, não decide regime. Texto fixo na tela: "Estimativa para planejamento. Confirme com seu contador."

### 10.2 Entidade tributária

- **CNPJ raiz** (8 primeiros dígitos): matriz e filiais somam na mesma receita do Simples. Filiais do Veddi com CNPJ de mesmo raiz → mesmo `tax_profile`. Filial sem CNPJ usa `companies.owner_cpf_cnpj` (e o perfil pede confirmação).
- Empresa Veddi com filiais de **raízes diferentes** (franquia, sócios distintos) → um perfil por raiz.
- **RBT12** = receita bruta dos 12 meses anteriores ao mês. Meses antes do Veddi entram por `tax_revenue_history` (digitação ou CSV); sem histórico, o cálculo usa a regra de início de atividade e mostra o aviso `[A CONFIRMAR com contador]`.

### 10.3 Simples Nacional (Anexo I, comércio: restaurantes, bares, lanchonetes)

**Alíquota efetiva** = (RBT12 × alíquota nominal − parcela a deduzir) ÷ RBT12; **DAS** = receita do mês × efetiva (com segregações, §10.4).

**Faixas do Anexo I** (nominal / dedução) — iguais em 2026 e 2027–2028 até a 5ª:

| Faixa (RBT12) | 2026 | 2027–2028 |
|---|---|---|
| até 180.000 | 4,00% / 0 | 4,00% / 0 |
| 180.000,01–360.000 | 7,30% / 5.940 | igual |
| 360.000,01–720.000 | 9,50% / 13.860 | igual |
| 720.000,01–1.800.000 | 10,70% / 22.500 | igual |
| 1.800.000,01–3.600.000 | 14,30% / 87.300 | igual |
| 3.600.000,01–4.800.000 | 19,00% / 378.000 | **18,90%** / 378.000 |

**Repartição** (o que muda em 2027): até 2026, 1ª faixa = IRPJ 5,50, CSLL 3,50, Cofins 12,74, PIS 2,76, CPP 41,50, ICMS 34,00 (% do DAS). Em 2027–2028, PIS e Cofins saem e entram **CBS 15,33%** e **IBS 0,17%** nas faixas 1–5; na 6ª faixa, IRPJ 13,58, CSLL 10,06, CBS 34,02, CPP 42,34, sem ICMS/IBS. A repartição completa por faixa vai no seed `tax_tables` a partir do texto da LC 123 (até 2026) e da LC 214 / Resolução CGSN 196/2026 (2027+) `[A CONFIRMAR]` linha a linha no texto oficial antes do deploy.

**Avisos automáticos:** RBT12 a menos de 10% da próxima faixa; **sublimite de R$ 3,6 mi** (ICMS/ISS saem do DAS); **limite de R$ 4,8 mi**; mês com receita acima da média que puxa a faixa.

**Opção IBS/CBS fora do DAS (2027+):** a empresa do Simples pode recolher CBS e IBS pelo regime regular, por semestre (janela de set/2026 para o 1º semestre de 2027; março de 2027 para o 2º). O perfil guarda a opção por semestre. Se `regular`: estimativa do DAS **sem** as fatias CBS/IBS e estimativa de CBS/IBS à parte (F8, §10.5).

### 10.4 Base e segregações

**Receita bruta do mês** (por competência, por raiz): Σ pedidos em `Order::CONFIRMED_STATUSES` pagos no mês, valor da venda (itens − desconto + taxa de entrega cobrada), menos cancelados/estornados no mês da venda.

- **Marketplace:** valor total do pedido (a comissão é despesa, não sai da receita do Simples; a jurisprudência recente rejeita excluir comissão de delivery da base dos tributos atuais). Promoção custeada pelo marketplace e repassada à loja entra `[A CONFIRMAR com contador]`.
- **Taxa de serviço/gorjeta:** fora da receita quando marcada como repassada integralmente aos empregados `[A CONFIRMAR com contador]`; configurável por empresa.
- **Base = todas as vendas**, com ou sem NFC-e. O relatório "vendas sem NFC-e" é alerta de conformidade, nunca redutor de base.

**Segregações (reduzem a fatia do tributo correspondente na faixa):**

| Segregação | Como o Veddi identifica | Vigência |
|---|---|---|
| **ICMS-ST** (revenda com ICMS já retido, ex.: refrigerante, cerveja em lata) | `products.fiscal_data.icms_situation` = CSOSN `500` | Até o ICMS sair (2029–2032 reduzindo) |
| **PIS/Cofins monofásico** (bebidas frias, etc.) | NCM do produto na lista monofásica (tabela 4.3.10 da EFD-Contribuições, seed `tax_monophasic_ncm` mantido pelo super admin) | **Só até 12/2026** (PIS/Cofins extintos em 2027) |

Em 2027+, se houver segregação equivalente de CBS para bebidas no Simples `[A CONFIRMAR]`, entra na tabela sem mudar código.

Item do pedido sem produto (avulso, iFood) entra como receita normal, sem segregação.

### 10.5 Outros regimes

| Regime | Estimativa | Fase |
|---|---|---|
| **MEI** | DAS fixo por ano (2026: R$ 82,05 comércio; R$ 87,05 comércio + serviços) em `tax_tables`; **limite R$ 81 mil/ano** com barra de progresso e alerta a 80%/100%/120% (excesso até 20% e acima de 20% têm consequências diferentes `[A CONFIRMAR com contador]`). Verificar se a atividade do restaurante é permitida ao MEI `[A CONFIRMAR]`. | F5 |
| **Lucro Presumido (até 12/2026)** | Mensal: PIS 0,65% + Cofins 3% sobre receita; ICMS = Σ ICMS das NFC-e autorizadas do mês (lido do XML já arquivado) ou alíquota padrão da UF. Trimestral: IRPJ 15% sobre 8% da receita (+10% sobre o que passar de R$ 60 mil/trimestre) e CSLL 9% sobre 12%. | F5 |
| **Lucro Presumido / Real (2027+)** | CBS no **regime específico de bares e restaurantes**: alíquota com redução de 40% sobre a de referência (Senado aprovou 10,5% para 2027; em 2027–2028 a CBS tem −0,1 p.p. por causa do IBS de teste de 0,1%), base excluindo gorjeta repassada até 15% e valores não repassados pelas plataformas, **quando segregados no documento fiscal**. Bebida alcoólica sem redução. Estimativa "antes de créditos" `[A CONFIRMAR]` cálculo exato e ordem das reduções. | F8 |
| **Lucro Real** | Só PIS/Cofins/CBS e ICMS do mês; IRPJ/CSLL fora do escopo. | F8 |

### 10.6 Reforma tributária: o que o financeiro já prepara

| Tema | Situação em 12/12/2026 | Impacto no módulo |
|---|---|---|
| CBS/IBS no Simples (2027) | Dentro do DAS no lugar de PIS/Cofins, salvo opção "por fora" | Tabela 2027–2028 no seed (§10.3); opção por semestre no perfil |
| Regime específico restaurantes | Redução de 40%; adquirente PJ não toma crédito | Só afeta quem está fora do Simples ou optou "por fora" (F8) |
| Exclusões de base (gorjeta ≤ 15%, valores de plataforma) | Precisam estar **segregadas na NFC-e** | Pendência para o módulo fiscal: campos de gorjeta/serviço e intermediação na nota `[A CONFIRMAR]` com a Focus |
| Split payment | 2027: opcional, B2B, Pix/boleto/TED/TEF; obrigatoriedade esperada em 2028; cartões e vouchers depois, sem data; B2C sem data. RAD (recolhimento pelo adquirente) a partir de 01/2027 | Baixa já tem `tax_withheld`; conciliação aceita "líquido = bruto − taxa − tributo retido". Nada a fazer agora em vendas B2C |
| Compras B2B pagas por Pix/boleto com split | O fornecedor recebe líquido; o lojista paga o mesmo valor | Sem efeito no caixa do lojista |
| Crédito ao comprar de fornecedor do Simples | Nota traz CBS/IBS efetivos | Só interessa a quem está fora do Simples (F8) |

### 10.7 Conferência com o DAS pago

Quando o lojista baixa o título "DAS" (ou a conciliação acha "SIMPLES NACIONAL"/"DAS" no extrato), o valor pago grava em `tax_estimates.paid_amount`. Relatório "Estimado × pago" por mês. Diferença acima de 5% → aviso "Verifique segregações e receitas fora do Veddi".

---

## 11. Exportação para o contador

### 11.1 Pacote mensal (ZIP, job em fila, link por e-mail e na tela)

| Arquivo | Conteúdo |
|---|---|
| `notas/` | XMLs e CSV do `FiscalMonthlyExportService` (reaproveitado, não refeito) |
| `vendas_diarias.csv` | Dia × filial × canal × meio: bruto, descontos, taxa de entrega, taxa de serviço, cancelados, líquido; com/sem NFC-e |
| `recebimentos.csv` | Baixas de entrada: data, conta, valor, taxa, origem |
| `pagamentos.csv` | Baixas de saída: data, conta, fornecedor (CNPJ), documento, categoria, valor, juros/multa/desconto |
| `titulos_abertos.csv` | A pagar/receber em aberto no fim do mês |
| `extrato_conciliado_{conta}.csv` | Linhas do OFX com o lançamento ligado |
| `transferencias.csv` | Sangrias, depósitos, saques Vindi, repasses |
| `imposto_estimado.pdf` | Memória de cálculo por CNPJ (RBT12, faixa, segregações) |
| `dre.pdf` | DRE do mês (competência) |
| `dominio_lancamentos.txt` (opcional) | Leiaute "Domínio Sistemas com separador", usando **de-para** categoria → conta contábil do escritório |

### 11.2 De-para contábil

Tela simples: cada categoria recebe o código da conta no plano do escritório (débito/crédito por direção) e o código da conta de cada `finance_account`. Sem de-para, o TXT do Domínio não é gerado (só os CSVs). Outros leiautes (Alterdata, Contmatic, Prosoft) entram por demanda `[A DECIDIR]`.

### 11.3 Papel "Contador"

Novo papel de sistema `contador`: `finance.view`, `finance.reports`, `finance.export`, `fiscal.view`. Sem acesso a pedidos, clientes ou PDV. Convite por e-mail pelo admin. Rotas na `RouteAccessMatrixTest`.

### 11.4 Fechamento do mês

Admin fecha o mês (checklist: extratos importados até o último dia, nada "não identificado", DAS lançado). Gera o pacote. Reabrir é auditado.

---

## 12. Telas (Livewire + Flux, `app/Livewire/Admin/Finance/*`)

Menu **Financeiro** (aparece com o módulo ativo; sem ele, "Carteira" continua como hoje):

| Aba | Conteúdo |
|---|---|
| **Painel** | Saldo por conta, a pagar/receber 7/30 dias, vencidos, projeção de 30 dias (gráfico), CMV %, *prime cost*, imposto estimado do mês. Filtro de filial. |
| **A pagar / A receber** | Lista com filtros (status, vencimento, categoria, fornecedor, filial); criar/editar em modal; parcelar; recorrência; baixar (total/parcial) com conta e data; anexo; ações em lote. |
| **Recebíveis** | Agregados por data prevista e conta (Vindi, adquirentes, iFood…); prevista × real; botão "Ver saldo na Vindi". Substitui a Carteira. |
| **Contas** | CRUD de contas; saldo; extrato da conta. Adquirente: taxas por bandeira/parcela. |
| **Conciliação** | Escolhe conta → importa OFX/CSV → três colunas: casados automaticamente, sugestões (aceitar/recusar), não identificados (lançamento rápido, criar regra). |
| **Fluxo de caixa** | Dia/semana/mês; realizado × previsto; saldo projetado; exportar. |
| **DRE** | Mês ou período, competência/caixa, por filial/consolidado, comparação com mês anterior e mesmo mês do ano anterior; clique na linha abre os títulos. |
| **Impostos** | Por CNPJ: estimativa do mês, memória de cálculo, histórico estimado × pago, faixas, limites. Perfil tributário e histórico de receita. |
| **Contador** | Pacotes gerados, de-para contábil, convite do contador, fechamento de mês. |
| **Configurações** | Plano de contas, regras de conciliação, ciclos de marketplace, banco padrão do Pix manual, taxa de serviço (receita ou repasse). |

Fora do menu: **PDV > Sangria** ganha seletor "destino" (só com módulo); **Estoque > Entradas** mostra "Gerar contas a pagar" com as parcelas da nota.

Onboarding do módulo (wizard de 4 passos): contas (banco + adquirentes, sugeridas a partir dos pagamentos dos últimos 90 dias), taxas das maquininhas, perfil tributário por CNPJ (regime, anexo, receita dos últimos 12 meses), recorrências principais (aluguel, energia, salários). Backfill dos recebíveis roda em fila ao final.

---

## 13. Permissões

Novas: `finance.view`, `finance.manage` (títulos, contas), `finance.settle` (baixar), `finance.reconcile`, `finance.reports`, `finance.export`, `finance.settings` (plano de contas, regras, fechamento, perfil tributário). Migração no padrão de `2026_03_26_100001_seed_default_roles_and_permissions.php`:

- `company_admin`: todas.
- `branch_manager`: `view`, `manage`, `settle`, `reconcile`, `reports` **da própria filial** (padrão `scopedBranchId()`); títulos sem filial (corporativos) só leitura `[A DECIDIR]`.
- `caixa`: nenhuma (continua só no PDV).
- `contador` (novo): §11.3.
- Rotas novas na `tests/Feature/Auth/RouteAccessMatrixTest.php`; isolamento em `tests/Feature/MultiTenancy`.

---

## 14. Integração com o que existe (ganchos)

| Evento existente | Gancho | Efeito |
|---|---|---|
| `TransactionService::createForPayment` (Vindi/Asaas) | evento `PaymentSettledForFinance` pós-commit | Receita + recebível agregado na conta `vindi` |
| `PaymentOrchestrator::processCash` / `processPixManual` / `processCardMachine` / `processSplit` / `confirmDeliveryPayment`; `CardTerminalPaymentResolver` (aprovado) | mesmo evento, disparado do ponto único onde `Payment` vira `paid` `[A CONFIRMAR]` se há um ponto único; senão, observer `Payment::updated` com `wasChanged('status')` | Receita + recebível (caixa/banco/adquirente) |
| `RefundService::markSucceeded` | `PaymentRefundedForFinance` | Ajuste do agregado ou título de estorno |
| `HasCashSession` (sangria/suprimento/fechamento) | chamada ao `CashFinanceService` | Transferências e quebra de caixa |
| `StockEntryService` (entrada `posted`) | `StockEntryPostedForFinance` | Conta(s) a pagar com as duplicatas do XML (`NfeXmlParser` passa a ler `<cobr><dup>`: `nDup`, `dVenc`, `vDup`); sem duplicata: 1 título com vencimento = data da entrada `[A DECIDIR]` |
| iFood/99Food/Keeta: pedido pago | mesmo evento de pagamento | Receita + recebível na conta do marketplace |
| `Subscription` Asaas (assinatura Veddi) | recorrência automática | Despesa "Software – Veddi" |
| Fechamento de mês do fiscal (`FiscalExport`) | reaproveitado no pacote | — |

Regra de ouro (igual ao Estoque Geral): **falha no financeiro nunca derruba pagamento, pedido ou caixa.** Listener em fila (`finance`), idempotente, com retry; erro vai para log `finance` + Discord; job `finance:repair {company} {date}` refaz os agregados de um dia a partir dos `Payment`.

Desempenho: empresa sem módulo = 1 checagem em cache por evento. Com módulo: 1 upsert no agregado do dia por `Payment`, fora da transação do pedido.

---

## 15. Comercial `[A DECIDIR]`

- **Módulo pago** no `AddonModulePricing`: `'finance' => ['column' => 'finance_module_enabled', 'config' => 'finance.addon_monthly_price', ...]`.
- Os módulos hoje são cobrados **por filial**. O financeiro é da empresa (DRE consolidado, contas corporativas). Duas opções:
  1. Preço por empresa (ex.: R$ 79/mês) + R$ 29 por filial adicional; ou
  2. Por filial, como os outros (ex.: R$ 49/filial).
- **30 dias grátis** na ativação, sem cartão.
- Combo sugerido: **PDV + Fiscal + Financeiro** com desconto (o Estoque Geral já é incluso em PDV + Fiscal; o financeiro usa o CMV dele).
- O que fica grátis para todos: a tela atual da Carteira (recebíveis Vindi) e o relatório de vendas.

---

## 16. Fases para o Claude Code

Cada fase: branch própria a partir da `main`, PR pequeno, `vendor/bin/pint` e `vendor/bin/pest` verdes, seção nova no `CLAUDE.md`.

### F0. Base (1,5 semana)
- Migrations do §5 (exceto tributárias), models, `App\Support\Money` (centavos, formatação BR, soma/rateio sem perda), flag `finance_module_enabled` + `BranchModule` + gate `canUseFinance()`, permissões.
- Seed do plano de contas (§9.1) e contas de sistema na ativação.
- `FinanceLedger` (criar título, baixar, estornar baixa, transferir, saldo) com validação de período fechado.
- **Aceite:** testes unitários do ledger (parcial, estorno, transferência com tarifa, período fechado); isolamento entre empresas; empresa sem módulo não grava nada.

### F1. Títulos, recorrência, fornecedores (1,5 semana)
- Telas A pagar / A receber / Contas; recorrência + job diário; anexos; ações em lote; campos novos em `suppliers`.
- `NfeXmlParser` lê duplicatas; entrada de estoque gera contas a pagar.
- **Aceite:** aluguel recorrente gera 2 meses à frente; XML com 3 duplicatas gera 3 títulos; entrada reprocessada não duplica.

### F2. Recebíveis automáticos + carteira (2,5 semanas)
- Evento de pagamento (§14) e agregação diária (§6.2); maquininha com `acquirer_fee_rules`; caixa físico (sangria/suprimento/quebra); marketplaces com comissão e ciclo configuráveis; estorno.
- Refatoração R1–R6 (§7); backfill com `--dry-run`; tela Recebíveis no lugar da Carteira.
- **Aceite:** um teste por canal (chat Pix, cartão online, PDV dinheiro/Pix manual/maquininha, split de comanda com 2 rodadas, totem, iFood, 99Food, Keeta, pagamento na entrega) gera exatamente a receita e o recebível certos; webhook repetido não duplica; estorno ajusta; backfill bate com `BalanceService`.

### F3. Conciliação OFX/CSV (1,5 semana)
- `OfxParser` (fixtures reais de Itaú, Bradesco, BB, Caixa, Santander, Nubank PJ, Inter, Sicoob `[A CONFIRMAR]` arquivos de exemplo), assistente CSV, casamento §8.3, regras §8.4, desfazer.
- **Aceite:** depósito D+1 da Stone casa com o agregado do dia (1:N); tarifa vira despesa por regra; reimportar não duplica; OFX de outra conta pede confirmação.

### F4. DRE, fluxo de caixa, painel (1,5 semana)
- **Status (12/12/2026):** pronta. `FinanceReportService`, telas `Dre` e `CashFlow`, painel com vencimentos. DRE e fluxo exportam CSV (botao na tela, `CsvBuilder`); DRE compara com o periodo anterior ou o mesmo periodo do ano passado (coluna de variacao %, tambem no CSV); CMV pelo consumo do Estoque Geral tem teste (`FinanceF4ExportsTest`, com aviso de insumo sem custo). DRE tambem sai em PDF avulso (periodo e base escolhidos). Graficos prontos (14/12/2026): fluxo de caixa com barras de entrada/saida (realizado e previsto) e linha de saldo em SVG puro (`_cash-flow-chart`), DRE com barras do faturamento ao resultado (`_dre-chart`); a tabela segue como fonte, o grafico so complementa.
- `FinanceReportService` (competência/caixa, filial/consolidado); CMV com e sem Estoque Geral; fluxo projetado; painel; exportações CSV/PDF.
- **Aceite:** DRE de um mês de fixture fecha com a soma das categorias; fluxo projetado mostra a provisão e as recorrências; filtro de filial respeita `scopedBranchId()`.

**MVP = F0–F4 ≈ 9 semanas.**

### F5. Impostos (1,5 semana) — **começar a tabela 2027 antes de 01/01/2027**
- **Status (12/12/2026):** estimadores, tabelas 2026 e 2027–2028, perfil por CNPJ raiz, RBT12 (histórico + vendas), segregação ST/monofásico, provisão do DAS, avisos e estimado × pago prontos, com tela e comando. **A conferir no texto oficial antes do deploy:** repartição 2027 das faixas 2 a 5 (seed assume CBS 15,33 + IBS 0,17 no lugar de PIS/Cofins), lista de NCM monofásico (seed só tem 2201, 2202 e 2203), valor do DAS-MEI 2026 e regra do Presumido. Importação CSV do histórico pronta (14/12/2026: `RevenueHistoryCsvImporter`, na tela Impostos, mês + valor, idempotente por perfil e mês, linha ruim listada sem perder as boas). ICMS do Presumido pelas notas (14/12/2026): `TaxRevenueService::icmsFromNotes` soma o ICMS dos itens do `request_payload` das notas autorizadas de produção do mês (`icms_valor`, ou alíquota sobre a base com redução; CST 00/10/20/70/90); venda sem nota e item sem alíquota usam a alíquota padrão do perfil; o detalhe fica em `breakdown.icms_notes`. Estimado × pago pela conciliação (14/12/2026): débito do extrato com palavra de imposto (`FINANCE_TAX_STATEMENT_KEYWORDS`, palavra inteira) e título `tax_estimate` aberto vencendo até 25 dias depois / 15 antes vira sugestão `tax` (nunca automática); aceitar ajusta o título ao valor do banco (mês fechado: diferença como juros/desconto na baixa) e `paid_amount` = soma das baixas, estornos incluídos. Pendente: IBS/CBS por fora (F8). Tentativa de conferir a repartição 2027 no Planalto (14/12/2026) não chegou aos Anexos (página trunca): continua `[A CONFIRMAR]`; DAS-MEI 2026 de R$ 82,05 (comércio) bate com o salário mínimo de R$ 1.621 pela imprensa, sem fonte oficial lida.
- `tax_profiles`, `tax_tables` (seed 2026 e 2027–2028 do texto oficial), `tax_revenue_history`, `tax_estimates`; `SimplesEstimator`, `MeiEstimator`, `PresumidoEstimator` (2026); segregação ST/monofásico; provisão do DAS; avisos de faixa/limite; estimado × pago.
- **Aceite:** testes com os exemplos de cálculo de fontes públicas (RBT12 de R$ 200 mil na 2ª faixa etc.); mesma venda em dez/2026 e jan/2027 usa tabelas diferentes; duas filiais de mesma raiz somam RBT12; raízes diferentes não somam.

### F6. Contador e fechamento (1 semana)
- **Status (12/12/2026):** pronta sem o TXT do Domínio, sem convite por e-mail e sem aviso por e-mail do pacote. Entregue: papel `contador` abre financeiro em leitura e notas fiscais; tela `Contador` (`/admin/finance/accountant`) com fechamento/reabertura auditados, pacote ZIP em fila, de-para (`accounting_code` em categorias e contas) e lista de contadores; `lancamentos_contabeis.csv` genérico (débito/crédito pelo de-para, regime de caixa). O layout "Domínio Sistemas com separador" (registro 6000, lançamentos em lote) não está na documentação pública da Omie: falta um arquivo-modelo do escritório para gerar o TXT. Aviso por e-mail quando o pacote fica pronto (14/12/2026: `AccountingPackageReady`, enviado pelo `BuildAccountingPackageJob` a quem pediu e aos contadores da empresa, sem anexo e sem valores). Fechamento (14/12/2026): convite por e-mail na tela Contador (`AccountantAccessService::invite`, só `users.manage`): cria ou vincula o usuário como `contador` e manda link assinado de 7 dias (`/admin/convite-contador/{user}`) que leva à definição de senha; o link morre quando a senha muda e nunca leva senha; e-mail de outra empresa é recusado (uma empresa por login). Reenviar e remover acesso na mesma lista. Tipo de usuário criado pela empresa com `finance.export` conta como contador (lista, e-mail do pacote, tela inicial no financeiro). O pacote gera antes o lote fiscal da empresa toda quando não há lote pronto criado depois do fim do mês (`FiscalMonthlyExportService::start` com job encadeado); lote de uma filial só não entra mais. Testes: `tests/Feature/Finance/FinanceCloseoutTest.php`.
- Pacote ZIP, de-para, TXT Domínio com separador, papel `contador`, fechamento/reabertura.
- **Aceite:** pacote de um mês de fixture com todos os arquivos; contador não abre `/admin/orders`; mês fechado bloqueia edição.

### F7. APIs financeiras dos marketplaces (1–1,5 semana, depende de homologação)
- **Status (12/12/2026):** conciliacao de repasse pronta pela via que nao depende de API: relatorio de repasse do portal (CSV com mapeamento de colunas) em `Admin/Finance/MarketplaceSettlements` (`/admin/finance/marketplace-settlements`, `finance.reconcile`), `MarketplaceSettlementService` e tabela `finance_marketplace_settlements` (migration `2026_12_22_000001`). Compara a comissao cobrada por pedido com a taxa prevista do recebivel (`order:{id}:mkt`): recebivel aberto tem a taxa prevista corrigida; ja baixado ou mes fechado recebe lancamento de ajuste (`marketplace_adjustment`, categoria `fees.marketplace`, saida se cobrou a mais, entrada se a menos) com motivo. Idempotente por `(empresa, canal, ref)`. **Pendente:** busca automatica pela API Financial do iFood (path e payload de `IfoodGatewayService::getSettlements` seguem sem confirmacao em sandbox; o conciliador antigo grava em `CompanyWalletEntry`, legado) e API da 99Food/Keeta, se existir. Quando o payload for confirmado basta um adaptador que entregue as linhas normalizadas ao servico.
- iFood Financial (vendas, eventos, conciliação mensal); substitui `getSettlements`; 99Food/Keeta se houver API.
- **Aceite:** competência de fixture do iFood concilia comissão e repasse por pedido; diferença vira ajuste com motivo.

### F8. Reforma 2027+ (1 semana)
- **Status (12/12/2026): nao iniciada de proposito.** Depende de regra a confirmar com contador/texto oficial (ordem das reducoes da CBS no regime de restaurantes, opcao IBS/CBS por fora do DAS, gorjeta/intermediacao na base, repartição 2027 conferida) e de tabelas 2029+ ainda nao publicadas. Estimar com regra chutada geraria numero errado com cara de oficial; ver §18. A estimativa do Simples 2027 (CBS no lugar de PIS/Cofins) ja existe na F5.
- IBS/CBS "por fora" do DAS no Simples; Presumido/Real 2027 (regime específico de restaurantes, antes de créditos); campos `tax_withheld` na conciliação; tabelas 2029+ quando publicadas.

**Total ≈ 14 semanas (1 dev).**

---

## 17. Riscos

| Risco | Mitigação |
|---|---|
| Lojista acha que a estimativa é o imposto oficial | Texto fixo, memória de cálculo, comparação com o DAS pago, papel do contador |
| Tabela tributária errada ou desatualizada | Seed versionado por vigência, revisão linha a linha contra o texto oficial antes de cada deploy, tela do super admin |
| Taxa de maquininha desconhecida | Alerta "cadastre as taxas"; relatório previsto × cobrado mostra a diferença real |
| Ledger novo divergir da carteira Vindi | Backfill com `--dry-run` e comparação com `BalanceService`; reconciliador religado (R6) |
| Volume (milhares de pedidos/dia) | Agregação diária; listener em fila; índices por competência |
| OFX de banco com formato fora do padrão | Fixtures por banco; CSV como saída; parser tolerante e testado |
| API financeira do iFood mudar ou exigir homologação demorada | Fase 1 com comissão configurável + OFX; F7 isolada |
| Split payment mudar datas | Tratado como expectativa; só um campo no modelo |
| Dados de saque antigos (`CompanyWithdrawal`) | Não apagar antes de conferir produção |

---

## 17b. Validação ponta a ponta (14/12/2026)

Dois roteiros de navegador em ambiente isolado (sqlite descartável, HTTP externo bloqueado): `node tests/Browser/finance/e2e.mjs` (31 passos: contratação, telas, lançamentos, conciliação, impostos, contador, papel contador) e `node tests/Browser/finance/e2e-extra.mjs` (14 passos: maquininha e taxa, comissão e repasse de marketplace por CSV, baixa parcial com juros, estorno e cancelamento, recorrência, DRE comparativo e exports CSV/PDF, fluxo de caixa por dia/semana/mês, MEI/Presumido/Real, histórico de receita manual e CSV, fechar mês com bloqueio de lançamento e reabrir, de-para, 768 px e 390 px sem rolagem horizontal). Achados corrigidos: dia da semana do fluxo de caixa saía em inglês (`translatedFormat`), menu ⋯ vazio em título parcial e barra do limite anual do MEI ausente. Observações de produto sem correção: o mapeamento de colunas do CSV de repasse não adivinha pelo cabeçalho; o aviso de pedido aguardando aceite cobre filtros e ações do canto superior direito até ser aceito ou recusado.

---

## 18. Pendências

**A confirmar (fornecedor, contador, teste):**
- Vindi/Yapay: API de saldo e extrato da subconta; identificação do crédito de saque no extrato do banco.
- iFood Financial: paths da v3, campos de vendas/eventos/conciliação, exigência de homologação; se comissão vem no pedido.
- 99Food e Keeta: existência de API financeira.
- Adquirentes: prazos padrão de crédito por modalidade; formato do depósito (por dia, por lote, por bandeira).
- Ponto único onde `Payment` vira `paid` no `PaymentOrchestrator` e no `CardTerminalPaymentResolver`.
- Contador: tratamento de taxa de serviço/gorjeta e de promoções custeadas pelo marketplace na receita do Simples; regra de início de atividade; consequências do excesso do MEI; segregação de CBS para bebidas no Simples em 2027.
- ~~Repartição completa do Anexo I por faixa (2026 e 2027–2028)~~ **Conferida em 15/12/2026** no texto da LC 123 (2026) e da LC 214/2025, Anexo XVIII (2027 em diante); o seed bate. As resoluções são a CGSN 183/2025 e a 190 e 191/2026 (não existe a "196"). Vigência de 2027 fechada e 2029–2033 semeadas em 15/12/2026 (B1).
- Lista de NCM monofásico: seed excessivo corrigido em 15/12/2026 (4 NCM de 8 dígitos, só até 12/2026, segregação desligada por padrão): `docs/financeiro-plano-liberacao.md` B2.
- Atividade de restaurante permitida ao MEI.
- Ordem das reduções da CBS no regime específico (redução de 0,1 p.p. × redução de 40%).
- Campos de gorjeta e intermediação na NFC-e (Focus NFe) para a exclusão de base em 2027.
- Produção: há dados em `company_withdrawals` / `company_balances`?

**A decidir (produto):**
- Preço e modelo de cobrança (§15).
- Banco padrão do Pix manual do PDV.
- Taxa de serviço como receita ou repasse (padrão por empresa).
- CMV por consumo (com Estoque Geral) como padrão.
- Gerente de filial vê custos corporativos?
- Entrada de estoque sem duplicata: vencimento padrão.
- Leiautes contábeis além do Domínio.
- Rateio de custos corporativos entre filiais.

---

## Fontes

- Saipos, controle financeiro: https://saipos.com/sistema-para-restaurante/controle-financeiro-para-restaurante ; https://saipos.com/sistema/lanchonete/controle-financeiro-para-lanchonete ; DRE por competência: https://saipos.com/sistema/restaurante/controle-de-bares-e-restaurantes
- Conta Azul, conciliação e regras: https://contaazul.com/conciliacao-bancaria/ ; https://contaazul.com/tutoriais/como-criar-automacao-de-conciliacao-bancaria-com-ia-na-conta-azul/
- Alterdata, validação do OFX: https://ajuda.alterdata.com.br/koop/financeiro-erp4me-one/conciliacao-bancaria-erp4me-one
- Restaurant365, resumo diário de vendas: https://docs.restaurant365.com/docs/pos-sales-integrations ; https://docs.restaurant365.com/docs/pos-summary-integrations
- iFood Developer, Financial: https://developer.ifood.com.br/pt-BR/docs/guides/modules/financial/api-reconciliation ; https://developer.ifood.com.br/pt-BR/docs/guides/modules/financial/api-antecipation
- Rappi Financial API: https://dev-portal.rappi.com/en/api-reference/financial/
- OFX em PHP (abandonado): https://packagist.org/packages/asgrim/ofxparser
- Omie → Domínio (leiaute com separador): https://ajuda.omie.com.br/pt-BR/articles/9009287-importando-os-lancamentos-contabeis-no-sistema-dominio-leiaute-com-separador
- Anexo I 2026: https://agilize.com.br/artigos/?p=510
- Repartição Anexo I até 2026: https://escritoriodreher.com.br/blog/tabelas-do-simples-nacional/
- Anexo I 2027–2028 e CGSN 196: https://conexescontabilidade.com.br/br/seo/tabela-simples-nacional-2027-anexos-e-a-cbs-no-das/ ; https://www.grupofiscoplan.com.br/resolucao-cgsn-196-simples-nacional-ibs-cbs/ ; https://www.paggo.com.br/blog/tabela-simples-nacional
- Opção IBS/CBS fora do DAS: https://www.cgibs.gov.br/prazo-para-opcao-pelo-simples-nacional-e-escolha-do-modelo-de-recolhimento-do-ibs-e-da-cbs-em-2027-termina-em-30-de-setembro ; https://www.hiperservicos.com.br/orientacoes/simples-nacional-ibs-cbs-regime-regular
- Monofásico e ST no PGDAS-D: https://www.portaltributario.com.br/guia/simples-nacional-produtos-excluidos-dasn-substituicao-tributaria.htm ; https://contadores.cnt.br/projetos/46/noticias/tecnicas/2026/01/21/tributacao-monofasica-e-st-saiba-quais-produtos-excluir-do-pgdas-d-no-simples-nacional.html
- MEI 2026: https://www.contabeis.com.br/noticias/74842/mei-em-2026-veja-o-que-muda-no-das-nota-fiscal-e-regras/
- Lucro Presumido: https://jornalcontabil.com.br/noticia/lucro-presumido-como-funciona-e-quando-vale-a-pena/amp/
- Bares e restaurantes na LC 214: https://www.migalhas.com.br/depeso/428729/reforma-tributaria-19-bares-e-restaurantes ; https://tagdlaw.com.br/reforma-tributaria-parecer-sobre-a-tributacao-do-ibs-e-cbs-nos-bares-e-restaurantes/
- Comissão de delivery na base atual: https://turivius.com/portal/taxas-de-delivery/
- CBS 10,5% em 2027: https://www12.senado.leg.br/noticias/senado-agora/2026/12/09/aliquota-da-cbs-para-2027-aprovada ; https://www.jota.info/coberturas-especiais/pulso-da-reforma/senado-aprova-aliquota-de-105-para-a-cbs-em-2027
- Transição 2027–2033: https://www.infomoney.com.br/?p=2707099
- Split payment: https://documentacao.senior.com.br/exigenciaslegais/noticias/federal/2026/2026-09-03-reforma-tributaria-split-payment-obrigatoriedade-fica-para-2028-confirma-receita-federal ; https://www.letsmoney.com.br/noticias/split-payment-2027-pix-exclui-cartoes/
- Código: `PaymentSplitCalculator`, `TransactionService`, `BalanceService`, `WalletService`, `CompanyWalletEntry`, `CompanyTransaction`, `IfoodFinancialReconciliationService`, `IfoodGatewayService::getSettlements`, `routes/console.php`, `HasCashSession`, `CashClosingReportService`, `Payment`, `StockEntry`, `NfeXmlParser`, `StockCostReport`, `CompanyFiscalConfig`, `FiscalConfigResolver`, `FiscalMonthlyExportService`, `Branch`, `AddonModulePricing`, `BranchModule`, `config/plans.php`, `config/payments.php`.
