# Plano: maquininha integrada no PDV Veddi

> **Decisão atual (10/12/2026):** cada maquininha vinculada custa R$ 60/mês (`CARD_TERMINAL_MONTHLY_PRICE`), somada à assinatura; quem já estava vinculada fica isenta (`payment_terminals.billing_exempt`) até desvincular. Isso substitui a decisão de 30/11/2026 abaixo.

> **Decisão atual (30/11/2026):** a integração com maquininhas é gratuita para empresas com o PDV ativo, sem assinatura própria e sem limite de licenças. As referências abaixo a contratação, módulo próprio, licenças, limites e preços são históricas e não representam mais o produto.

> Versão 2, 28/11/2026. Base: código da `main` de `veddibrasil/veddi` (índice do projeto), documentação pública da API Smart POS do ConnectTEF (lida no navegador em 28/11/2026) e pesquisas registradas nos anexos.
> Itens `[A CONFIRMAR]` dependem de um arquivo que não li ou de resposta do fornecedor. Lista consolidada em §9.

---

## Status de implementação

Branch `feat/maquininha-camada-1` (sem push). Testes da suíte completa passam (3679, 2 pulados; 28/11/2026). Execução local com `RANDFILE=/tmp/veddi-openssl-random` para os testes que geram certificados; Pint validou os 1172 arquivos, os 6 testes JavaScript passaram e o build de produção foi concluído.

| Fase | Situação | O que falta |
|---|---|---|
| F1 Camada 1 (registro com dados de conciliação) | Feita, exceto cadastro de maquininhas manual e seleção de adquirente no registro | Adquirente livre no PDV; `payment_terminals` para o modo manual |
| F2 Fechamento, auditoria e permissões | Bloco de cartões no fechamento e aviso de NSU repetido | Edição pós-venda com permissão `pdv.card_details_edit`; registro manual com motivo |
| F3 Fiscal | Validado em homologação (SEFAZ, cStat 100): `tipo_integracao` 1, `tBand`, `cAut` e `cnpj_credenciadora` (Focus grava no XML, `<CNPJ>` do cartão); débito 04; `connecttef` corrigido | `nome_credenciadora` é aceito mas não aparece no XML; `cnpj_credenciadora` não está no schema documentado da Focus: confirmar com a Focus |
| F4 Maquininha Integrada | Gratuita com PDV ativo; sem licença, assinatura ou MRR próprios | Reconciliar cobranças antigas no Asaas após implantação |
| F5 ConnectTEF base | Cliente, provisionamento, vínculo por QR, webhook, aplicação de aprovado/recusado | `/v1/customers` só aceita chave de produção (03/12/2026): em homologação o cliente é criado no Portal ConnectTEF e o sistema segue direto para o QR. Cliente inativo no portal bloqueia o `/qrcode` |
| F6 Pagamento integrado no PDV | Venda direta pela maquininha. Recusa/falha: mesma forma e carrinho tentam de novo no mesmo pedido; outra forma ou carrinho mudado cancelam o pedido aguardando e refazem a venda (nunca recobra a máquina). Nota do PDV respeitada (automática ou emissão na aprovação) | Comanda integrada (o split já é integrado na venda direta, ver maquininha-producao.md §6.1); maquininha padrão na abertura do caixa; Pix/voucher pela máquina (P5) |
| F7 Cancelamento, sem retorno, estorno | Estorno por `/v1/refunds`; "Cancelar cobrança" na tela de espera (`/v1/queue-removals` + conferência do operador); "Deixar para conciliação" após 3 min; conciliação/descarte do gerente (descarte cancela o pedido); aprovadas depois do cancelamento listadas em Conciliar | Rota de remoção da fila a validar no sandbox; pendências e uso mensal no Super Admin; `SetCardTerminalCustomerActive` no cancelamento do módulo |
| F8 Homologação e piloto | Não iniciado | Depende de chave de sandbox ConnectTEF e de piloto com lojistas |

Itens `[VALIDAR ConnectTEF]` e `[VALIDAR Focus]` no código marcam o que depende de confirmação do fornecedor.

Teste de ponta a ponta em 28/11/2026 (banco isolado, ConnectTEF e Asaas simulados): ativação do módulo com licenças, vínculo por QR e webhook, venda aprovada, recusada, falha de envio, cancelamento, sem retorno, conciliação, estorno e fechamento de caixa. Corrigidos no teste: troca de forma após recusa recobrava a máquina; tela de espera sem saída; fechamento e Relatório PDV ignoravam pagamentos `connecttef`; descarte deixava pedido parado em "aguardando"; QR de vínculo sumia no polling; textos do Garçom no billing do módulo; checkbox de nota ignorado na venda integrada.

Validação do cadastro por filial em 28/11/2026 com as skills `web-design-reviewer` e `playwright`: navegação Filiais → Configurar → Maquininhas, código de ativação, QR desenhado e preservado no polling, cancelamento, renovação após recarregar a página, confirmação simulada pelo processamento do webhook, isolamento entre filiais, limite de licenças, inativação e links para Assinatura, Pagamentos e PDV. Uma venda no navegador usou a maquininha recém-vinculada e terminou com pedido pago e NSU registrado. Layout conferido em 375, 768, 1280 e 1920 px, temas claro e escuro, sem rolagem horizontal da página; formulário acessível pelo teclado e contraste da aba ativa de 6,94:1 no tema escuro. Cobertura automatizada do cadastro em `tests/Feature/Settings/CardTerminalSettingsTest.php`, incluindo expiração, retorno atrasado de vínculo cancelado, associação de máquinas antigas e proteção contra troca de filial pelo navegador. ConnectTEF simulado, sem operação em equipamento físico.

---

## 0. Decisões e escopo

### 0.1 O que foi decidido em 28/11/2026

| # | Decisão |
|---|---|
| D1 | **Requisito:** ao informar o valor no PDV, a cobrança vai sozinha para a maquininha, independentemente da marca. |
| D2 | **Camada 1 entra no escopo e é obrigatória:** registro da venda de cartão com dados de conciliação. Atende quem tem POS comum, é a contingência quando a integração falha, e corrige a NFC-e. |
| D3 | **Integração automática por um único agregador: ConnectTEF.** Nada de integração por adquirente nem TEF com PinPad nesta fase. |
| D4 | **Substituída em 30/11/2026:** a integração é gratuita para empresas com PDV ativo, sem licença por maquininha. |

### 0.2 Como as camadas convivem

| Camada | O que é | Para quem | Instala algo? |
|---|---|---|---|
| **1. Registro com dados de conciliação** | Operador digita o valor na maquininha e registra no PDV tipo, parcelas, bandeira, NSU e adquirente | Todos os lojistas; obrigatória como contingência | Não |
| **2. Integração ConnectTEF** | PDV envia o valor; o app ConnectTEF na Smart POS cobra; o resultado volta por webhook | Lojistas com PDV ativo e Smart POS homologada | Só o app ConnectTEF na Smart POS |

### 0.3 Regras que valem para tudo

- O dinheiro do cartão cai **direto na conta do lojista** na adquirente. Nada passa pela carteira interna do Veddi (§3.12).
- O registro manual da camada 1 **nunca é removido**.
- Tudo respeita `app('current.company')` e o isolamento entre empresas.
- Em estados que exigem pagamento integrado à NFC-e, a camada 1 vira só contingência, com aviso e auditoria (§2.9).
- O split payment tributário não muda a arquitetura; ele torna os dados de cartão obrigatórios na nota (§6).

---

## 1. Estado atual no código

| Peça | Onde | O que faz hoje |
|---|---|---|
| Registro de cartão no PDV | `PaymentOrchestrator::processCardMachine()` | Cria `Payment` com `payment_gateway='card_machine'`, valor e `status='paid'`. Não guarda tipo, parcelas, bandeira, NSU nem adquirente. |
| Dinheiro / Pix manual | `processCash()`, `processPixManual()` | Mesmo padrão. |
| Split de conta no PDV | `processSplit()` + trait `HasSplitPayment` | Valida soma, no máximo uma parte em dinheiro; `credit_card` chama `processCardMachine`. Cada parte tem flag `paid`. |
| Pagamento na entrega | `confirmDeliveryPayment()` + `Admin\Orders\Show::confirmPayment()` | Pedido `pdv` nasce `awaiting_payment`; confirmação cria `Payment`; mapeia `credit_card` → `card_machine`. |
| Fechamento de comanda | `HasOpenTabs::closeTab` | Mesmos métodos, dentro de `DB::transaction`. |
| Fluxo de venda no PDV | `Admin\Pdv\Concerns\HasPaymentFlow::processOrder` | Tudo numa chamada: cria o pedido, grava pagamentos, `DB::commit()`, depois `OrderStatusUpdated` (se pago), `NewOrderPlaced`, `dispatchAutoPrintPayload()` (evento de navegador `order-paid` com `orderId`, `stations`, `printFiscalNote`), `audit('order_created')` e `resetCartForNextOrder()`. Escolha do método em `livewire/admin/pdv/_split-payment.blade.php` (Dinheiro, PIX, Cartão; sem débito). |
| Modelo `Payment` | `app/Models/Payment.php` | Tem `installments`, `card_fee`, `card_fee_rate`, `original_amount`, `webhook_payload`, `idempotency_key`. **Sem `company_id`**. `getExternalIdAttribute()` só lê Vindi e Asaas. `Order::payments()` e `Order::payment()` existem. |
| Carteira | `WalletService::creditForOrder()` | Sem referência externa, registra aviso e **não credita**. É o que mantém `card_machine` fora da carteira. |
| Transações / liberação | `TransactionService::createForPayment()` | Taxa do plano e data de liberação. Não é chamado nos pagamentos manuais do PDV. |
| Webhooks | `VindiWebhookController` → `ProcessVindiWebhook`; rotas `/webhooks/*` sem CSRF e com `throttle` | Controller fino valida token (`hash_equals`) e enfileira. Job com transação, `lockForUpdate`, `idempotency_key` único. |
| Fiscal | `IssueFiscalNoteOnPaid` (escuta `OrderStatusUpdated` com `paid`) → `IssueFiscalNote` → `FiscalNoteService::issue` → `FocusNfeService::buildPayload` | Envia **uma** forma de pagamento com o total, **sem dados de cartão**. `mapPaymentMethod()`: `pix`→`17`, `credit_card`→`03`, `debit_card`→`04`, `cash`→`01`, resto→`99`. Pedido em split sai `99`; todo cartão sai crédito. |
| Estorno | `RefundService`, `ProcessRefund`, `PaymentRefundGatewayInterface` | `getGatewayDriver()` faz `match` (`vindi`, `asaas`) e cai em `OfflineRefundGateway`. `markSucceeded()` marca pagamento e pedido `refunded`. |
| Módulos pagos | `BillingSettings` (Livewire), `CreateAsaasSubscription`, `ProcessAsaasWebhook`, `AsaasService::updateSubscriptionValue` | Cada módulo é flag na `Company` (`pdv_module_enabled`, `fiscal_notes_enabled`, `waiter_module_enabled`) com preço fixo em config (`pdv.addon_monthly_price` 99, `fiscal.addon_monthly_price` 149, `waiter.addon_monthly_price` 99). `combinedAddonExtra()` soma os ativos na mesma assinatura Asaas. Ativação cobra no cartão (`externalReference` `{modulo}_module_activation_{id}`); cancelamento usa `updateSubscriptionValue` a partir do próximo vencimento. Garçom exige PDV e cai junto com ele. Super admin pode ligar módulos sem cobrança. |

---

## 2. Camada 1: registro com dados de conciliação (obrigatória)

Por que é obrigatória mesmo com a integração:
- **Cobertura:** POS comum (Laranjinha+, Moderninha básica etc.) não recebe valor de nenhum sistema.
- **Contingência:** quando internet, ConnectTEF ou a Smart POS falham, a venda continua.
- **Fiscal:** é a mesma estrutura de dados que alimenta a NFC-e da camada 2.
- **Realidade operacional:** o ConnectTEF não impede o operador de cobrar direto no app da adquirente; essa venda precisa ser registrável.

### 2.1 Cadastro de maquininhas (serve às duas camadas)

Tabela `payment_terminals` (trait `BelongsToCompany`):

| Coluna | Tipo | Uso |
|---|---|---|
| `company_id`, `branch_id` | FK | Tenant e filial |
| `name` | string | "Caixa 1", "Balcão" |
| `mode` | enum `manual` \| `connecttef` | Camada |
| `status` | enum `active` \| `pending_identification` \| `inactive` | Na camada 1 é sempre `active` |
| `acquirer_name` | string(40) | "Rede", "Stone"… |
| `acquirer_cnpj` | string(14) | CNPJ da credenciadora (tabela §3.11) |
| `card_terminal_customer_id` | FK nullable | Cliente ConnectTEF (§3.3) |
| `external_terminal_id` | string nullable, índice | `smartposId` do ConnectTEF |
| `serial_number` | string nullable | `numeroSerieTerminal` |
| `identification_reference` | uuid nullable, único | Referência do QR de vínculo |
| `print_customer_receipt`, `print_store_receipt` | bool | Preferências de comprovante |
| `last_operation_at` | timestamp nullable | Monitoramento |

Na camada 1 o lojista cadastra "minha máquina é Rede" **uma vez** e o operador não digita adquirente em toda venda. O vínculo integrado fica em **Filiais > Configurar > Maquininhas**, em `/admin/branches/{branch}/maquininhas`, com aba própria nas configurações da filial. O endereço antigo `/admin/settings/maquininhas` redireciona à lista de filiais.

### 2.2 Migration em `payments`

| Coluna | Tipo | Camada 1 | Camada 2 (ConnectTEF) |
|---|---|---|---|
| `card_type` | `credit` \| `debit` \| `pix` \| `voucher`, nullable | Operador escolhe | `autorizacao.tipoPagamento` |
| `card_brand` | string(30) | Operador escolhe (lista) | `bandeiraCartao` normalizada |
| `card_auth_code` | string(**64**) | Digitado (opcional) | `autorizacao.codigo` (exemplo da doc tem 32 caracteres) |
| `acquirer_transaction_id` | string(35), índice | NSU digitado | `autorizacao.numeroTransacao` |
| `acquirer_name`, `acquirer_cnpj` | string(40), string(14) | Copiados do terminal | Copiados do terminal |
| `payment_terminal_id` | FK nullable | Terminal escolhido | Terminal da cobrança |
| `integration_type` | `manual` \| `integrated` | `manual` | `integrated` (vira `tpIntegra` na NFC-e) |

Índice em `acquirer_transaction_id` **não único** (NSU não é único globalmente). `installments` já existe e passa a ser preenchido. As colunas exclusivas da camada 2 estão em §3.2.

### 2.3 Service e DTO

- `DTOs/CardPaymentDetails`: tipo, parcelas, bandeira, NSU, autorização, terminal.
- `processCardMachine(Order $order, ?float $amount = null, ?CardPaymentDetails $details = null)`: parâmetro novo opcional; nada que já chama quebra.
- `processSplit()`: cada parte `credit_card` aceita a chave `card` com os detalhes.
- `confirmDeliveryPayment()` e o modal de `Orders\Show::confirmPayment()` também coletam os detalhes.
- Detalhes gravados **na mesma transação** do `Payment`, antes do `OrderStatusUpdated` (o listener fiscal emite logo depois).

### 2.4 PDV

- Partial reutilizável em `Terminal` e `TabTerminal`, inserido em `_split-payment.blade.php` (pagamento único e cada parte do split).
- Campos: tipo (débito/crédito), parcelas (só crédito), bandeira, NSU, autorização, terminal (se houver mais de um).
- Configuração por empresa `pdv_card_details_mode`: `basic` (tipo e parcelas; **padrão**), `brand` (+ bandeira), `full` (+ NSU e autorização). Empresa com Módulo Fiscal ativo: sugerir `full`.
- Aviso (não bloqueio) se já houver pagamento da mesma empresa com mesmo NSU, adquirente e dia.
- Com o Módulo Maquininha Integrada ativo, o registro manual aparece como **"Registrar manualmente"** dentro da opção Cartão (§3.6), com motivo obrigatório.

### 2.5 Fechamento de caixa

- `HasClosingReports` e `PrintPayloadController::closing` ganham bloco de cartões: totais por tipo, bandeira, **integrado × manual**, por terminal, e lista com NSU.
- Cartão não entra no "esperado em dinheiro".

### 2.6 Auditoria e permissões

- Corrigir NSU, tipo ou valor depois da venda exige permissão nova `pdv.card_details_edit` e grava em `PdvAuditLog` via `audit()`.
- Registrar manualmente com o módulo ativo grava motivo (`integração indisponível`, `máquina sem integração`, `cliente pagou no app da adquirente`, `outro`) em auditoria.
- Garçom (`pdv.waiter_operate`) continua sem acesso a pagamento.

### 2.7 Estorno na camada 1

- Feito **na máquina**; o Veddi só registra. `card_machine` continua em `OfflineRefundGateway`. `[A CONFIRMAR]` ler essa classe para garantir que marca `succeeded` sem chamada externa.

### 2.8 Fiscal: parar de mandar um pagamento só (vale para as duas camadas)

- `FiscalNoteDTO` passa a levar a **lista de pagamentos** de `Order::payments()`, não `order->payment_method` + total.
- `FocusNfeService::buildPayload` monta `formas_pagamento` com um item por pagamento; campos de cartão da Focus (exemplo da doc: `nome_credenciadora`, `bandeira_operadora`, `numero_autorizacao`). `[A CONFIRMAR]` os nomes de CNPJ da credenciadora e tipo de integração na Focus.
- `mapPaymentMethod()` por pagamento: crédito `03`, débito `04`, Pix `17`, dinheiro `01`, voucher alimentação `10` / refeição `11` (conferir tabela vigente). `split` deixa de existir na nota.
- `tpIntegra`: `1` para `integration_type=integrated`, `2` para `manual`.
- Verificar nas notas de produção se algum estado já rejeita cartão sem grupo de cartão (rejeições 391/392).

### 2.9 Estados com exigência de pagamento integrado

Vários estados exigem que a NFC-e paga com cartão/Pix saia integrada (`tpIntegra=1`, sem digitação). Fontes citam RS (desde 01/01/2024), MT, CE (IN 87/2025), GO (IN 1.608/2025), PB, PE, SC e outros; as listas divergem. `[A CONFIRMAR]` na Sefaz de cada estado com cliente Veddi.

Regra no Veddi: config `fiscal.integrated_payment_required_ufs` (lista de UF). Se a filial está nessas UFs e emite NFC-e:
- O registro manual mostra aviso de que a nota sairá como não integrada.
- O painel do admin mostra o Módulo Maquininha Integrada como recomendado.
- Não bloquear a venda: a decisão de risco é do lojista; o Veddi registra.

### 2.10 Testes da camada 1 (Pest)

- `processCardMachine` grava os campos novos e funciona sem eles.
- Split com duas partes em cartão guarda dados distintos em cada `Payment`.
- Modo `full` bloqueia sem NSU; `basic` não.
- Aviso de NSU duplicado só considera a própria empresa.
- Fechamento soma só a sessão e a empresa corretas.
- `card_machine` com NSU **não** credita carteira.
- `FiscalNoteDTO` com dinheiro + cartão produz duas formas de pagamento, com `tpIntegra=2` no cartão.

---

## 3. Camada 2: integração com o ConnectTEF

### 3.1 Visão geral

```
PDV (navegador)            Veddi (Laravel)                    ConnectTEF                 Smart POS do lojista
     |  escolhe cartão         |                                  |                              |
     |------------------------>| Fase A: Order awaiting_payment   |                              |
     |                         | Payment pending (referencia UUID)|                              |
     |                         |--- POST /v1/payments ----------->|--- operação na fila -------->|
     |                         |<-- 202 {status: processando} ----|                              | cliente paga
     |  tela "aguardando"      |                                  |<----- resultado -------------|
     |                         |<-- webhook pagamento.aprovado ---|                              |
     |                         | grava evento, responde 200       |                              |
     |                         | Job: Payment paid, Order paid,   |                              |
     |                         | OrderStatusUpdated → NFC-e       |                              |
     |<-- Reverb / poll -------| broadcast                        |                              |
     | Fase B: recibo, auditoria, limpa carrinho                  |                              |
```

Fatos da API que moldam o desenho (documentação pública, contrato consolidado em 14/06/2026):
- Autenticação por header `x-api-key`; base `https://api.connecttef.com.br`.
- A resposta do `POST /v1/payments` é **só aceite** (`202`, `status: processando`). Não finalizar a venda com ela: só com `pagamento.aprovado` no webhook.
- **Um webhook para todo o parceiro**, configurado no portal (menu Integração), com token Bearer opcional (usaremos sempre).
- **Não existe endpoint de consulta de pagamento por referência ou ID.** Webhook perdido se resolve no portal (Integrações) com reenvio manual. A orientação é **não iniciar nova cobrança só porque o webhook não chegou**.
- **Não há retentativa infinita** de webhook: falhas ficam no portal para diagnóstico e reenvio.
- O endpoint precisa responder **2xx em 1 a 2 segundos**; processar depois.
- Cada tentativa de pagamento precisa de **referência nova** (UUID no início; algumas adquirentes leem só os 10 primeiros caracteres). Repetir gera `409 REFERENCIA_DUPLICADA`.
- Cobrança do ConnectTEF: **por equipamento ativo que transacionou no mês, sem tarifa por transação**; cadastrar a máquina sem vender não gera cobrança. Valor só por proposta comercial.

### 3.2 Contrato da API usado pelo Veddi

| Operação | Método e rota | Campos principais | Resultado |
|---|---|---|---|
| Cadastrar cliente | `POST /v1/customers` | `identificadorRequisicao`, `documentoCliente`, `razaoSocial`, `email`, `whatsapp` | `201` com `codigoAtivacao` (só no cadastro), `ativo`; `repetida=true` em repetição segura |
| Consultar cliente | `GET /v1/customers/{documento}` | — | Dados e `ativo` |
| Atualizar / ativar / inativar | `PATCH /v1/customers/{documento}` | `razaoSocial`, `email`, `whatsapp`, `ativo` | `ativo=false` bloqueia novas operações e preserva histórico |
| Listar Smart POS do cliente | `GET /v1/customers/{documento}/smartpos` | — | Citado na tabela de erros; `[A CONFIRMAR]` formato |
| Gerar QR de identificação | `POST /qrcode` | `documentoCliente`, `referencia` (livre) | `qrCode`; depois webhook `smartpos.identificado` |
| Solicitar pagamento | `POST /v1/payments` | `referencia` (UUID), `documentoCliente`, `smartposId`, `valorCentavos`, `formaPagamento` (`credito`\|`debito`\|`pix`\|`voucher`), `parcelas`, `parcelamento` (`estabelecimento`\|`administradora`, obrigatório se crédito parcelado), `modoExecucao` (`imediato`\|`manual`), `opcoes.permitirMultiplasFormasPagamento`, `comprovante.{imprimir,visualizar}.{cliente,loja}`, `comprovante.solicitarSegundaVia` | `202` `{referencia, status, mensagem, targets[{smartposId,status}]}`; final por webhook |
| Solicitar estorno | `POST /v1/refunds` | `referencia` nova, `documentoCliente`, `smartposId`, `valorCentavos` (total ou parcial), `pagamentoOriginal.{codigoAutorizacao, numeroTransacao, dadosFinalizacao, tipoPagamento, dataTransacao, horaTransacao}` | Final por webhook `estorno.aprovado` / `estorno.falhou` |
| Remover da fila | `POST /v1/queue-removals` | `referencia` nova, `documentoCliente`, `referenciaOperacao` | `202` `remocao_solicitada` ou `falha_remocao`; **não prova ausência de pagamento** |
| Impressão | `POST` (rota de impressão) | `[A CONFIRMAR]` | Fora do escopo inicial |

Eventos de webhook (envelope `{id, tipo, criadoEm, dados}`; headers `X-ConnectTEF-Event-Id`, `X-ConnectTEF-Event-Type`, `Authorization: Bearer <token>`):

| `tipo` | Dados relevantes | Ação no Veddi |
|---|---|---|
| `smartpos.identificado` | `referencia`, `documentoCliente`, `smartposId`, `numeroSerieTerminal`, `adquirente` (ex.: `REDE`) | Vincular terminal (§3.4) |
| `pagamento.aprovado` | `referencia`, `status`, `valorCentavos`, `formaPagamento`, `parcelas`, `smartposId`, `bandeiraCartao`, `autorizacao.{codigo, numeroTransacao, dadosFinalizacao, tipoPagamento, dataTransacao, horaTransacao}`, `resultadoSmartPOS.{executado, codigoStatus, mensagemOperador}`, `pagamentos[]` se múltiplas formas | Marcar pago (§3.7) |
| `pagamento.recusado` | Idem, com `mensagemOperador` | Marcar recusado |
| `estorno.aprovado` / `estorno.falhou` | `referencia`, `valorCentavos`, `pagamentoOriginal`, `resultadoSmartPOS` | Concluir ou falhar `Refund` |

Erros mapeados para mensagens no PDV: `CAMPO_OBRIGATORIO`, `CAMPO_INVALIDO`, `DOCUMENTO_CLIENTE_INVALIDO`, `VALOR_INVALIDO`, `FORMA_PAGAMENTO_INVALIDA`, `SMARTPOS_OBRIGATORIO_MODO_IMEDIATO`, `WEBHOOK_NAO_CONFIGURADO` (alerta à operação Veddi), `API_KEY_NAO_INFORMADA` / `API_KEY_INVALIDA` (alerta crítico), `CLIENTE_NAO_AUTORIZADO` (403), `SMARTPOS_NAO_ENCONTRADO` (404: "maquininha desvinculada, refaça o vínculo"), `SMARTPOS_INDISPONIVEL`, `REFERENCIA_DUPLICADA` (409), `ERRO_INTERNO` (500).

### 3.3 Modelo de dados

**`card_terminal_customers`** (um cliente ConnectTEF por CNPJ dono das máquinas):

| Coluna | Observação |
|---|---|
| `company_id`, `branch_id` nullable | Filial com CNPJ próprio tem cliente próprio |
| `provider` | `connecttef` |
| `document` | CNPJ/CPF só números; único por `provider` |
| `request_identifier` | `veddi-company-{id}` ou `veddi-branch-{id}` (idempotência do cadastro) |
| `activation_code` | `encrypted`; vem só no cadastro |
| `active` | Espelha `ativo` no ConnectTEF |

**`payment_terminals`**: colunas de §2.1 (`mode=connecttef`, `external_terminal_id`, `serial_number`, `identification_reference`, `status`).

**`payments`** (além de §2.2):

| Coluna | Observação |
|---|---|
| `terminal_charge_id` | uuid, **único**. É a `referencia` enviada. **Não** entra em `getExternalIdAttribute()` (§3.12) |
| `terminal_status` | `sending` \| `sent` \| `queued` \| `cancel_requested` \| `approved` \| `declined` \| `send_failed` \| `needs_review` |
| `terminal_message` | `mensagemOperador` ou erro |
| `terminal_authorization` | json: `codigo`, `numeroTransacao`, `dadosFinalizacao`, `tipoPagamento`, `dataTransacao`, `horaTransacao` (exigidos no estorno, sem alterar valores) |
| `terminal_requested_at`, `terminal_resolved_at` | Monitoramento |

`payment_gateway = 'connecttef'`. `webhook_payload` guarda o evento bruto.

**`card_terminal_events`** (caixa de entrada do webhook):

| Coluna | Observação |
|---|---|
| `provider`, `event_id` | **Único** (`provider`, `event_id`) |
| `type`, `reference` | `tipo`, `dados.referencia` |
| `document` | `dados.documentoCliente` |
| `payload` | json completo |
| `received_at`, `processed_at`, `error` | Reprocessamento e auditoria |

**`card_terminal_usage`** (snapshot mensal para conferir a fatura do ConnectTEF): `company_id`, `month`, `active_terminals`, `approved_count`, `approved_amount`.

**`companies`**: `card_terminal_module_enabled` (bool), `card_terminal_licenses` (int). Ver §4.

### 3.4 Onboarding: cliente e maquininha

**A. Ao ativar o Módulo Maquininha Integrada**
1. Job `ProvisionCardTerminalCustomer` chama `POST /v1/customers` com o CNPJ da empresa (ou da filial), `identificadorRequisicao` fixo e dados de contato.
2. Guarda `activation_code` criptografado. Se `repetida=true`, consulta com `GET` e segue.

**B. Preparar a Smart POS (uma vez por máquina)**
1. Conferir se o modelo está homologado (lista em Anexo B; ex.: Rede só L400).
2. No Portal ConnectTEF: cliente → **Ativar SmartPOS**, seguindo o roteiro da adquirente. Usa o CNPJ do dono da máquina e o código de ativação. Stone, PagBank e Sipag instalam o app pela loja da adquirente (PagBank tem prazo de liberação na Moderninha Smart 2); **Sicredi, Caixa e Bin têm passos extras, incluindo o componente m-SiTef quando indicado**.
3. Quem faz: suporte Veddi na implantação, com o lojista na linha. Depois, roteiro em vídeo para autoatendimento. `[A CONFIRMAR]` se a ativação pode ser toda via API.

**C. Vincular a máquina no Veddi**
1. Admin > Filiais > Configurar > **Maquininhas**. A tela liga Assinatura (ativação e licenças), código de ativação quando disponível, geração do QR, Pagamentos da filial e PDV. Bloqueia se `licenças em uso ≥ card_terminal_licenses` (§4.4); o limite é compartilhado entre todas as filiais da empresa.
2. Veddi cria `payment_terminals` com `company_id` e `branch_id` da filial autorizada, `status=pending_identification` e `identification_reference` (UUID), chama `POST /qrcode` e exibe o QR na tela. Listagem, cancelamento, renovação do QR e inativação respeitam empresa e filial. Maquininhas antigas sem filial podem ser associadas a uma filial sem consumir outra licença.
3. Operador abre o app ConnectTEF na Smart POS e lê o QR.
4. Webhook `smartpos.identificado` → job casa `dados.referencia` com `identification_reference`, confere `documentoCliente` com o cliente da empresa, grava `external_terminal_id`, `serial_number`, `acquirer_name` e `acquirer_cnpj` (tabela §3.11), `status=active`. O polling da tela mostra "Maquininha vinculada". Cancelamento e expiração do QR liberam a licença; confirmação atrasada de vínculo cancelado é recusada.
5. Teste guiado: cobrança de R$ 1,00 + estorno. `[A CONFIRMAR]` se máquina física aceita modo de teste.

Troca de máquina: vincular a nova (novo `smartposId`) e inativar a antiga. Nunca reutilizar o identificador antigo.

### 3.5 Arquitetura de código

| Peça | Responsabilidade |
|---|---|
| `Contracts/CardTerminalGatewayInterface` | `requestPayment(CardTerminalChargeDTO): CardTerminalAck`, `requestQueueRemoval(Payment)`, `requestRefund(Refund)`, `createCustomer(...)`, `setCustomerActive(...)`, `requestIdentificationQr(...)`. Mantém a porta aberta para trocar de agregador ou somar Mercado Pago direto. |
| `Services/Payment/Terminal/ConnectTefClient` | HTTP (`Http::baseUrl()->withHeaders(['x-api-key'=>…])->timeout(10)`), mapeamento de erros `erro.codigo` para exceções tipadas. |
| `Services/Payment/Terminal/ConnectTefGateway` | Implementa o Contract com o client. |
| `Services/Payment/Terminal/CardTerminalPaymentService` | Regra de negócio: fases A e B, split, cancelamento, contingência. Chamado pelo `PaymentOrchestrator`. |
| `DTOs/CardTerminalChargeDTO`, `CardTerminalResultDTO` | Transporte. |
| `Http/Controllers/Webhooks/ConnectTefWebhookController` | Valida token, grava `card_terminal_events`, responde 200, enfileira. |
| `Jobs/ProcessCardTerminalEvent` | Processa por `tipo` (fila `critical`). |
| `Jobs/ProvisionCardTerminalCustomer`, `Jobs/SetCardTerminalCustomerActive` | Ciclo de vida do cliente. |
| `Jobs/FlagStaleCardTerminalPaymentsJob` | A cada 5 min: pendentes sem retorno (§3.8). |
| `Jobs/SnapshotCardTerminalUsageJob` | Dia 1: uso do mês anterior. |
| `Events/CardTerminalPaymentUpdated` (broadcast) | Canal privado `pdv.cash-session.{id}`. |
| `Events/CardTerminalIdentified` (broadcast) | Canal privado `company.{id}.settings`. |
| `Refund/ConnectTefRefundGateway` | Implementa `PaymentRefundGatewayInterface`; novo caso `connecttef` em `RefundService::getGatewayDriver()`. |
| `config/connecttef.php` | `base_url`, `api_key`, `webhook_token`, `timeout`, `default_installment_mode` (`estabelecimento`), `stale_after_minutes` (10). |
| `config/acquirers.php` | Mapa adquirente → nome e CNPJ (§3.11). |

Variáveis de ambiente: `CONNECTTEF_BASE_URL`, `CONNECTTEF_API_KEY`, `CONNECTTEF_WEBHOOK_TOKEN`. A API key **só no servidor**. `[A CONFIRMAR]` se staging precisa de conta/chave de parceiro separada, já que o webhook é um só por parceiro.

### 3.6 Fluxo de pagamento no PDV

**Seleção do terminal.** Ao abrir o caixa (passo `open_cash`), o operador escolhe a maquininha padrão da sessão (`pdv_cash_sessions.payment_terminal_id`). Pode trocar na hora de cobrar.

**Opções em "Cartão" com o módulo ativo:**
- **Maquininha integrada** (padrão): crédito, débito, Pix ou voucher; parcelas no crédito; parcelamento `estabelecimento` por padrão (`administradora` só se a empresa habilitar).
- **Registrar manualmente** (camada 1): motivo obrigatório; aviso se a UF exige integração (§2.9).

**Fase A** (`CardTerminalPaymentService::start`):
1. Transação: cria (ou reutiliza, na comanda) o pedido com `status=awaiting_payment`; cria `Payment` `pending`, `payment_gateway=connecttef`, `integration_type=integrated`, `terminal_charge_id=Str::uuid()`, `terminal_status=sending`, terminal, valor, parcelas, tipo. Commit.
2. Fora da transação: `POST /v1/payments` com `modoExecucao=imediato`, `permitirMultiplasFormasPagamento=false` (o split é do Veddi), comprovante conforme o terminal.
3. Resposta:
   - `202`: `terminal_status=sent` (ou `queued` conforme `targets[].status`).
   - Timeout ou erro de conexão: reenvia **uma vez com a mesma referência**; `409 REFERENCIA_DUPLICADA` = já foi criada → `sent`. Se ainda falhar: `send_failed` e oferece contingência.
   - `4xx`: `send_failed` com mensagem mapeada; `SMARTPOS_NAO_ENCONTRADO` marca o terminal como precisando de novo vínculo.
4. PDV entra no passo novo `awaiting_terminal`: valor, maquininha, mensagem "Conclua o pagamento na maquininha". Na Rede L400 o resultado só volta depois de o operador enviar ou descartar o comprovante na tela final; a tela do PDV avisa isso.
5. **O carrinho não é limpo na fase A.**

**Aguardando o resultado:**
- Echo no canal `pdv.cash-session.{id}` (evento `CardTerminalPaymentUpdated`) + `wire:poll.5s` lendo o `Payment` **do banco** (não há consulta na API).
- Botão **Cancelar cobrança** (§3.8).
- Após 3 minutos sem retorno: painel "Sem retorno" com instruções (§3.8).

**Fase B** (no componente, ao receber `approved`):
- O job já marcou `Payment` e pedido como pagos e disparou `OrderStatusUpdated` (NFC-e). O componente faz o que depende da tela: `dispatchAutoPrintPayload($order)` com `printFiscalNote`, `audit('order_paid_terminal')`, `resetCartForNextOrder()`, passo `success`.
- Se o operador fechou a tela, a venda fica paga e a nota é emitida; só o recibo automático não sai (reimpressão manual).

**Recusa:** `Payment` `failed`, `terminal_status=declined`, mostra `mensagemOperador`. Pedido segue `awaiting_payment`. Operador tenta de novo (**novo `Payment` e nova referência**) ou troca de método.

**Cozinha (`NewOrderPlaced`):** no balcão com maquininha integrada, disparar **depois do pagamento aprovado** para não produzir pedido não pago. Na comanda, o envio à cozinha já acontece antes, como hoje. (Decisão P2 em §8.)

**Split de conta:** cada parte em cartão é uma cobrança separada e **sequencial** (a máquina não aceita outra operação enquanto há pendência). A parte em dinheiro é registrada localmente. A flag `paid` de cada parte vira `true` com o webhook; o pedido só fecha com todas pagas.

**Comanda (`HasOpenTabs::closeTab`):** usa o mesmo serviço; a comanda só fecha na aprovação.

**Pagamento na entrega (`Orders\Show::confirmPayment`):** fase posterior (§5, F7): botão "Cobrar na maquininha".

### 3.7 Webhook

**Rota:** `POST /webhooks/connecttef` com `throttle` (já coberta por `webhooks/*` no CSRF). URL cadastrada no Portal ConnectTEF > Integração, com token.

**Controller** (responder em menos de 1 segundo):
1. `hash_equals(config('connecttef.webhook_token'), bearer)`; senão `401`.
2. Confere `X-ConnectTEF-Event-Id` = `id` do corpo.
3. `insertOrIgnore` em `card_terminal_events` (único por `event_id`).
4. `ProcessCardTerminalEvent::dispatch($eventId)->onQueue('critical')` e responde `200`.

**Job `ProcessCardTerminalEvent`:**
- Ignora evento já `processed_at`.
- Sem `current.company`: resolve pelo registro (`withoutGlobalScopes`), confere que `documentoCliente` é o documento do cliente daquela empresa, faz `bind` e restaura no `finally` (padrão `PropagateFood99StatusJob`).
- `pagamento.aprovado`:
  - `Payment` por `terminal_charge_id` com `lockForUpdate`. Já `paid`: só marca o evento processado.
  - `Payment` com cancelamento já confirmado (§3.8): marca pago mesmo assim (o dinheiro entrou), `terminal_status=needs_review`, alerta crítico no Discord e na tela do gerente.
  - Compara `valorCentavos` com o valor cobrado; divergência: alerta crítico e grava o real.
  - Preenche `card_type`, `card_brand`, `card_auth_code`, `acquirer_transaction_id`, `installments`, `terminal_authorization`, `webhook_payload`; `status=paid`, `terminal_status=approved`.
  - Se todas as partes estão pagas: pedido `paid` e `OrderStatusUpdated` **depois do commit** (dados de cartão já gravados para a nota).
  - Broadcast `CardTerminalPaymentUpdated`; `payment_terminals.last_operation_at`.
- `pagamento.recusado`: `failed`/`declined`, mensagem, broadcast.
- `smartpos.identificado`: §3.4 C.
- `estorno.aprovado` / `estorno.falhou`: `RefundService::markSucceeded` / `markFailed` pelo `Refund` da referência.
- `tipo` desconhecido: registra e marca processado.
- Falha: `error` preenchido, `failed()` alerta no Discord; reprocessamento por comando `php artisan card-terminal:reprocess {eventId}`.

### 3.8 Cancelamento, falta de retorno e contingência

**Cancelar cobrança** (operador desistiu ou cliente vai pagar em dinheiro):
1. `POST /v1/queue-removals` com referência nova e `referenciaOperacao` = `terminal_charge_id`. `terminal_status=cancel_requested`.
2. Isso **não prova** que não houve pagamento. Em Stone e PagBank a remoção pode abortar enquanto a máquina pede o cartão; nas demais não há garantia.
3. A tela pede ao operador que confira a maquininha e confirme **"A cobrança sumiu da maquininha e o cliente não pagou"**. Só então `Payment` vira `cancelled` (auditado). Se depois chegar `pagamento.aprovado`, aplica a regra de §3.7.
4. O pedido **não** é cancelado: volta para a escolha de método com carrinho intacto.

**Sem retorno** (nem aprovação nem recusa):
- Não reenviar cobrança. Painel "Sem retorno" orienta: conferir a tela e o comprovante da maquininha.
  - Se a máquina mostra **aprovado**: gerente aciona **"Conciliar manualmente"** (permissão `pdv.card_terminal_reconcile`) informando NSU e autorização do comprovante; `Payment` vira `paid` com `terminal_status=needs_review` e auditoria. A operação Veddi depois reenvia o evento pelo portal; o job, ao receber, completa os dados.
  - Se mostra **recusado/cancelado**: fluxo de cancelamento acima.
- `FlagStaleCardTerminalPaymentsJob` (5 min): `sent`/`queued`/`cancel_requested` há mais de `stale_after_minutes` → `needs_review`, alerta no Discord e lista em Super Admin > Maquininhas > Pendências, com referência, empresa, terminal e horário (dados que o suporte do ConnectTEF pede).
- Nada é cancelado automaticamente (diferente do `ResolveExpiredVindiPaymentsJob`).

**ConnectTEF fora do ar** (5xx ou timeout repetido no envio): `send_failed` e o PDV oferece **Registrar manualmente** (camada 1, motivo "integração indisponível").

### 3.9 Estorno

- Na tela do pedido, "Estornar" cria `Refund` com `gateway=connecttef` e referência nova; `ProcessRefund` chama `POST /v1/refunds` com `smartposId` e o `terminal_authorization` gravado (data e hora sem alteração). Aceita estorno parcial.
- A operação vai para a mesma maquininha; pode pedir a senha do lojista da adquirente (não há senha ConnectTEF).
- Resultado por webhook: `estorno.aprovado` → `markSucceeded` (pagamento e pedido `refunded`); `estorno.falhou` → `markFailed`, pagamento continua pago.
- `debitForRefund` não faz nada para `connecttef` (sem referência externa e com a guarda da §3.12).

### 3.10 NFC-e integrada

Para `integration_type=integrated`:
- `tPag` pelo `card_type`; `tpIntegra=1`.
- CNPJ da credenciadora = `acquirer_cnpj` do terminal.
- Bandeira (`tBand`) mapeada de `bandeiraCartao` (texto como `VISA CREDITO`): Visa `01`, Mastercard `02`, Amex `03`, Diners `05`, Elo `06`, Hipercard `07`, Cabal `09`, outros `99`. Conferir com a tabela vigente.
- Autorização (`cAut`) = `card_auth_code`. `[A CONFIRMAR]` limite de tamanho do `cAut` na NFC-e e na Focus (o código do ConnectTEF tem 32 caracteres no exemplo).
- Ordem garantida: dados gravados na mesma transação do `paid`, `OrderStatusUpdated` só depois do commit.
- Grupo `YC` do split tributário: `idTransacao` candidato = `numeroTransacao`; `[A CONFIRMAR]` (§6).

### 3.11 Tabela de credenciadoras

`config/acquirers.php`, chave = valor de `adquirente` vindo do ConnectTEF (normalizado em maiúsculas):

| Chave | Nome | CNPJ |
|---|---|---|
| `REDE` | Redecard Instituição de Pagamento S.A. | 01.425.787/0001-04 (rodapé do portal Rede) |
| Demais (`STONE`, `CIELO`, `PAGSEGURO`, `GETNET`, `SICREDI`, `MERCADOPAGO`, `SIPAG`, `VERO`, `BIN`, `CAIXA`…) | — | `[A CONFIRMAR]` com cada adquirente/ConnectTEF antes de produção. **Não preencher de memória.** |

Adquirente desconhecida: terminal ativa, mas alerta à operação; NFC-e sai sem CNPJ até o cadastro (estados com exigência podem rejeitar).

### 3.12 Armadilhas específicas do Veddi

1. **Carteira:** `terminal_charge_id` **não** entra em `getExternalIdAttribute()`; senão `creditForOrder()` credita um valor que já caiu na conta do lojista. Adicionar guarda explícita no `WalletService` para `payment_gateway in ['card_machine','connecttef']`.
2. **`TransactionService::createForPayment()`:** não chamar para `connecttef`.
3. **`card_fee*`:** são do cartão online da Vindi; não usar.
4. **Cancelamento automático:** não reaproveitar lógica de expiração da Vindi.
5. **Referência:** sempre UUID no início, nova por tentativa; nunca prefixo (`PEDIDO_…`).

### 3.13 Segurança e isolamento

- API key só no servidor, em env; nunca no front.
- Webhook: token Bearer obrigatório no nosso lado, idempotência por `event_id`, verificação de `documentoCliente` contra a empresa dona do `Payment`/terminal.
- Canais Reverb privados: `pdv.cash-session.{id}` autoriza só usuários da empresa com acesso ao PDV; `company.{id}.settings` só admins.
- `CardTerminalMultiTenancyTest`: evento com referência da empresa A e documento da empresa B é rejeitado; terminal de A não aparece para B; licenças contadas por empresa.

### 3.14 Observabilidade

- Logs no canal `payments`: envio, aceite, evento, decisão.
- Discord: API key inválida, webhook não configurado, valor divergente, aprovado após cancelamento, pendências antigas, adquirente sem CNPJ.
- Super Admin > Maquininhas: terminais por empresa, último uso, pendências, eventos com erro, uso mensal (`card_terminal_usage`) para conferir com a fatura do ConnectTEF (`[A CONFIRMAR]` se há API de faturas; senão conferência manual com a prévia do portal).

### 3.15 Testes

**Pest (sem rede, `Http::fake`):**
- Client: headers, corpo, mapeamento de cada `erro.codigo`, reenvio com mesma referência tratando `409`.
- Webhook: token inválido `401`; evento duplicado processado uma vez; resposta rápida (só grava e enfileira).
- Job: aprovado, recusado, aprovado repetido, aprovado após cancelamento, valor divergente, documento de outra empresa, identificado, estorno aprovado/falhou, tipo desconhecido.
- Fluxo PDV (Livewire): fase A não limpa carrinho; recusa permite nova tentativa com nova referência; aprovação finaliza; split cartão + dinheiro; comanda.
- Fiscal: `tpIntegra=1`, CNPJ e bandeira corretos; nota só depois do `paid`.
- Carteira não creditada; `TransactionService` não chamado.
- Licenças: bloqueia vínculo acima do contratado.

**Sandbox ConnectTEF:** API key de teste no portal, Smart POS virtual (ex.: `POS-HML-APROVADO`), coleção Postman oficial. Roteiro: cadastrar cliente → QR → identificado → pagamento aprovado → recusado (`[A CONFIRMAR]` como simular) → estorno → remoção de fila → webhook falho e reenvio pelo portal.

**Piloto:** 2 a 3 lojistas de adquirentes diferentes (incluindo um Rede L400 e um Stone), uma semana com monitoramento diário.

---

## 4. Histórico da proposta de cobrança (substituída em 30/11/2026)

As regras abaixo não se aplicam mais. O cadastro e o vínculo de maquininhas são gratuitos com o PDV ativo. Para assinaturas anteriores, executar `php artisan billing:reconcile-free-card-terminals --apply` após a migração, conferindo antes a lista com o mesmo comando sem `--apply`.

### 4.1 Modelo de precificação escolhido: base + licenças por maquininha

| Modelo | Prós | Contras | Veredito |
|---|---|---|---|
| Preço fixo único (como os outros módulos) | Simples | Prejuízo com lojista de muitas máquinas; caro para quem tem uma | Não |
| Pós-pago por máquina ativa no mês (espelho do ConnectTEF) | Custo casado | Fatura variável; a assinatura Asaas é de valor fixo e exigiria ajuste mensal | Não |
| Percentual por transação | Escala com uso | O Veddi não toca no dinheiro; exigiria apurar e faturar volume; o ConnectTEF não cobra por transação | Não |
| **Base com 1 maquininha + licença por maquininha adicional, pré-pago** | Fatura previsível; casa com `updateSubscriptionValue`; o custo real (máquinas que transacionaram) nunca passa das licenças; margem maior em máquinas paradas | Lojista paga licença de máquina reserva | **Sim** |

Justificativa: o ConnectTEF cobra o Veddi por equipamento **ativo que transacionou no mês**. Vendendo licenças (máquinas que o lojista **pode** vincular), o custo do Veddi por empresa fica sempre ≤ licenças × custo unitário, e o lojista tem valor fixo, como nos outros módulos.

### 4.2 Preço sugerido (validar com a cotação)

| Item | Valor sugerido | Config |
|---|---|---|
| Módulo com 1 maquininha | **R$ 59,90/mês** | `card_terminal.addon_monthly_price` |
| Cada maquininha adicional | **R$ 29,90/mês** | `card_terminal.extra_terminal_price` |
| Maquininhas incluídas na base | 1 | `card_terminal.included_terminals` |

Referências: Smart TEF vendido ao lojista por terceiro a R$ 45 (1ª) + R$ 20 (adicional); TEF tradicional R$ 135+/caixa mais PinPad de R$ 800 a 2.000; módulos atuais do Veddi R$ 99 a 149. O preço fica acima do varejo barato porque inclui suporte de implantação e a NFC-e integrada, e bem abaixo do TEF tradicional.

**Regra de piso** (sendo C o custo do ConnectTEF por equipamento ativo): base ≥ 2 × C; adicional ≥ 1,5 × C. Se a cotação vier com C acima de R$ 20, recalcular.

Opcional, para os estados com exigência fiscal: **pacote "Fiscal + Maquininha"** com desconto (ex.: R$ 20/mês) para puxar a venda conjunta. Decisão P1 em §8.

### 4.3 Regras do módulo

- Requer **Módulo PDV** ativo (como o Garçom). Cancelar o PDV cancela o módulo junto.
- Pode ser contratado em qualquer plano (Grátis, Essencial, PRO), como os demais.
- O lojista escolhe a quantidade de licenças na ativação (mínimo 1) e pode aumentar ou reduzir depois.
- Taxas da adquirente continuam entre lojista e adquirente.
- A camada 1 continua grátis e disponível para todos.

### 4.4 Licenças

- `companies.card_terminal_licenses`: quantidade contratada.
- Licença em uso = `payment_terminals` com `mode=connecttef` e `status in (pending_identification, active)`.
- Vincular nova máquina exige licença livre; senão, a tela oferece "Adicionar licença".
- **Aumentar:** cobrança imediata proporcional dos dias restantes no cartão salvo (`createCreditCardCharge`, `externalReference` `card_terminal_licenses_{id}_{timestamp}`); depois `updateSubscriptionValue` com o novo total. Sem cartão salvo: licença liberada e o valor entra a partir do próximo vencimento.
- **Reduzir:** só até o número em uso (inativar máquinas antes); vale a partir do próximo vencimento via `updateSubscriptionValue`.

### 4.5 Implementação no billing atual

| Peça | Mudança |
|---|---|
| Migration `companies` | `card_terminal_module_enabled` (bool, default false), `card_terminal_licenses` (int, default 0) |
| `config/card_terminal.php` | Preços e incluídos (§4.2) |
| `combinedAddonExtra()` | Hoje recebe três bools. Extrair para `Services/Billing/AddonBillingCalculator::forCompany(Company, overrides)` retornando `{amount, description}`, somando `addon_monthly_price + max(0, licenses - included) × extra_terminal_price` quando o módulo está ativo. Usar em `BillingSettings`, `CreateAsaasSubscription` e mudança de plano. Descrição: "Módulo Maquininha Integrada (N maquininhas)". |
| `BillingSettings` (Livewire) + view | Card "💳 Módulo Maquininha Integrada", seletor de quantidade, termos, ativação no mesmo fluxo do Fiscal (cobrança no cartão, `externalReference` `card_terminal_module_activation_{id}`), cancelamento via `updateSubscriptionValue`; cancelar PDV desliga este módulo |
| `ProcessAsaasWebhook` | Tratar as referências `card_terminal_module_activation_*` e `card_terminal_licenses_*` no padrão do `fiscal_addon` (confirmado → ativa; vencido/excluído → desativa) |
| Ativação confirmada | `ProvisionCardTerminalCustomer`; libera menu Configurações > Maquininhas integradas |
| Cancelamento, inadimplência ou bloqueio | `SetCardTerminalCustomerActive(false)` → `PATCH ativo=false` (bloqueia novas operações, preserva histórico); terminais `inactive`; PDV volta só para a camada 1 |
| Reativação | `PATCH ativo=true`; terminais voltam a `active` se não foram trocados |
| Super Admin > Empresas | Checkbox do módulo e campo de licenças como override sem cobrança, como os outros módulos |
| Permissões | `pdv.card_terminal_manage` (vincular/desvincular), `pdv.card_terminal_reconcile` (conciliar manualmente), `pdv.card_details_edit` (camada 1) |

### 4.6 Conta de custo e margem (para a decisão comercial)

Para cada empresa, mês a mês (`card_terminal_usage`):
- Receita = base + adicionais contratados.
- Custo = máquinas que transacionaram × C.
- Margem = receita − custo.

Com 1 licença: margem = 59,90 − C. Com 3 licenças: 119,70 − até 3 × C. Relatório no Super Admin para acompanhar.

---

## 5. Fases e cronograma (estimativa, 1 dev)

| Fase | Entrega | Duração |
|---|---|---|
| F1 | Camada 1: `payment_terminals`, migration em `payments`, DTO, `processCardMachine`/`processSplit` com detalhes, campos no PDV (balcão, comanda, entrega), `pdv_card_details_mode` | 2 semanas |
| F2 | Fechamento de caixa com bloco de cartões, auditoria, permissões, aviso de NSU, estorno manual | 1 semana |
| F3 | Fiscal: lista de pagamentos, débito, fim do `99`, `tpIntegra`, campos de cartão na Focus, aviso por UF | 1 a 1,5 semana |
| F4 | Módulo Maquininha Integrada: `AddonBillingCalculator`, `BillingSettings`, webhook Asaas, licenças, Super Admin | 1 semana |
| F5 | ConnectTEF base: client, Contract, clientes, QR e vínculo de maquininha, webhook (controller + caixa de entrada + job), tabela de credenciadoras | 1,5 semana |
| F6 | Pagamento integrado no PDV: fases A/B, `awaiting_terminal`, Reverb + poll, recusa, split, comanda, NFC-e integrada | 2 semanas |
| F7 | Cancelamento, sem retorno, conciliação manual, pendências, estorno por API, cobrança na entrega, observabilidade, uso mensal | 1 semana |
| F8 | Homologação no sandbox + piloto com 2 a 3 lojistas | 2 semanas |

Total aproximado: **11 a 12 semanas**. F1 a F3 entregam valor sozinhas e podem ir para produção antes.

Em paralelo (comercial/operação):
- Proposta comercial do ConnectTEF: valor por equipamento ativo, SLA, suporte, contrato, ambiente de staging.
- Levantar com os clientes: UF, adquirente e **modelo** da maquininha.
- Confirmar exigência de pagamento integrado nas Sefaz das UFs com clientes.
- Fechar preço final do módulo com a regra de piso (§4.2).

---

## 6. Split payment tributário (IBS/CBS): o que muda

> No código, "split" (`HasSplitPayment`, `processSplit`) é **dividir a conta**. O split da reforma é a **segregação de IBS/CBS na liquidação**. Nas classes novas, usar `PaymentLink`/vinculação para o lado tributário.

### 6.1 O que é e quem executa

- LC 214/2025, arts. 31 a 35: prestadores de serviço de pagamento e operadoras de sistemas de pagamento **segregam e recolhem** IBS e CBS na liquidação.
- **Quem executa é a adquirente/PSP.** O Veddi não calcula nem retém; entrega dados corretos.
- Procedimento padrão ("inteligente"): consulta à plataforma antes de liberar o dinheiro. Simplificado: percentual fixo por ato conjunto.
- Dinheiro fica de fora; parcelado retido proporcionalmente.

### 6.2 Cronograma (fim de novembro/2026)

| Fase | Situação |
|---|---|
| 2026 | Testes, sem penalidades. Testes com PSPs desde 15/10/2026. |
| NT 2026.006 v1.01 | Grupo `YC` e evento `110300`; produção em 16/11/2026; **sem exigência em 2026**. |
| 2027 | Mecanismo no 2º semestre, **opcional e B2B**. |
| 2028 | **Expectativa** de obrigatoriedade B2B, sem ato formal. |
| Meios | Pix, boleto e TED/TEF primeiro; **cartões e vouchers depois, sem data**. |
| B2C | **Sem data.** |
| Ato conjunto RFB/CGIBS | Não publicado. |

### 6.3 Impacto

| Área | Muda? | O quê |
|---|---|---|
| Arquitetura das camadas | Não | O split roda na adquirente. |
| Dados da venda | Sim | Identificador da transação, CNPJ do recebedor/PSP e meio de pagamento vão para o grupo `YC`. Já previstos (§2.2, §3.3). |
| NFC-e | Sim | Lista de pagamentos (F3); grupo `YC` quando a Focus suportar e houver exigência. |
| Conciliação | Futuro | Líquido = bruto − taxa − IBS − CBS. |
| Pagamentos online (Vindi/Asaas) | Sim, fora deste plano | Crédito na carteira terá de vir do valor liquidado pelo PSP. |

### 6.4 Decisões baratas já agora

1. Guardar `numeroTransacao`, autorização e CNPJ da credenciadora (feito). `[A CONFIRMAR]` se `idTransacao` para cartão é o NSU.
2. Mapear métodos para a tabela do Informe Técnico 2026.001 (`tpMeioPgto`). `[A CONFIRMAR]`.
3. Não criar colunas de IBS/CBS retidos; guardar payload bruto.
4. Grupo `YC` só com suporte da Focus e exigência real. `[A CONFIRMAR]` com a Focus.

---

## 7. Riscos

| Risco | Mitigação |
|---|---|
| Dependência de um único agregador | Contract próprio (§3.5); dados normalizados no `Payment`; contrato sem exclusividade |
| Não há consulta de status na API | Caixa de entrada de eventos, pendências a cada 5 min, conciliação manual auditada, reenvio pelo portal |
| Operador cobra direto no app da adquirente (o ConnectTEF não bloqueia) | Camada 1 com motivo e auditoria; relatório integrado × manual por operador |
| Aprovado depois de cancelado | Confirmação humana no cancelamento; alerta e `needs_review` |
| Webhook demora (ex.: tela final da Rede L400) | Aviso na tela do PDV; sem timeout que cancele |
| Máquina não homologada (ex.: Rede só L400) | Checagem na venda do módulo; lista no Anexo B |
| Custo do ConnectTEF acima do esperado | Regra de piso de preço (§4.2); pacote só depois da cotação |
| Crédito indevido na carteira | Guarda explícita (§3.12) e teste |
| CNPJ de credenciadora errado na nota | Tabela só com valores confirmados; alerta de adquirente desconhecida |
| Datas do split tributário mudam | Tratar como expectativa |

---

## 8. Decisões pendentes

| # | Decisão | Recomendação |
|---|---|---|
| P1 | Preço final e pacote "Fiscal + Maquininha" | Fechar após a cotação, com a regra de piso |
| P2 | `NewOrderPlaced` no balcão com maquininha | Depois de aprovado (§3.6) |
| P3 | Quem ativa a Smart POS no portal | Suporte Veddi na implantação; autoatendimento depois |
| P4 | Permitir parcelamento `administradora` | Desligado por padrão; liga por empresa |
| P5 | Voucher (VR/VA) no PDV | Entrar na F6, já que a API aceita `voucher`; hoje o PDV não tem esse método |
| P6 | Padrão de `pdv_card_details_mode` | `basic`; `full` sugerido para quem emite NFC-e |
| P7 | Vendas de liquidação direta em `CompanyTransaction` | Só relatório, sem repasse |

---

## 9. O que não foi verificado

- Código: `OfflineRefundGateway`, `routes/channels.php`, `bootstrap/app.php`, `FiscalNoteDTO`, `FiscalNoteService::buildItems`, `PrintPayloadController`, `HasClosingReports`, `TabTerminal` e `HasOpenTabs` por completo, `config/` (não sincronizado no projeto), `pdv_cash_sessions`.
- ConnectTEF: formato de `GET /v1/customers/{documento}/smartpos`; rota e campos de impressão; como simular recusa no sandbox; se máquina física tem modo de teste; se a ativação da Smart POS pode ser feita por API; se a remoção da fila gera evento próprio; API de faturas; staging com chave/webhook separados; SLA e valor por equipamento ativo.
- CNPJ das credenciadoras além da Rede.
- Exigência de pagamento integrado por UF (fontes divergem).
- Focus NFe: nomes dos campos de CNPJ da credenciadora e `tpIntegra`; tamanho do `cAut`; suporte ao grupo `YC`.
- Tabela de meios do Informe Técnico 2026.001 e o que será `idTransacao` para cartão.

---

## Anexo A. Mapa de adquirentes e integrações diretas (pesquisa de 28/11/2026)

| Adquirente | Integração própria encontrada | Observação |
|---|---|---|
| Mercado Pago Point | API de Orders + webhook HMAC + sandbox | Possível driver direto futuro, se a base justificar |
| Stone | Connect 2.0 (pedido pela API, aparece na máquina, webhook) | Parceria/credenciamento |
| Cielo | LIO/Smart, integração remota (Order Manager) | Desenvolvedor homologado |
| Sicredi | POS, TEF/PinPad, Smart Android, Clover | Sem API pública de nuvem |
| Rede (Itaú) | Laranjinha+ (POS), + TEF, Pin Pad, Smart (L400) | Sem API de terminal no portal do desenvolvedor; e.Rede é e-commerce e será desativada ao longo de 2027 (substituída pelo Itaú Checkout); API de Gestão de Vendas (conciliação D-1, consulta por NSU) disponível para parceiros; CNPJ Redecard 01.425.787/0001-04; FoodPay (Rede + NCR Colibri) é produto fechado |

Conclusão que levou à D3: só um agregador cobre Rede e Sicredi sem PinPad e sem programa no PC.

## Anexo B. Cobertura do ConnectTEF (lista pública, 28/11/2026)

| Adquirente | Modelos |
|---|---|
| Caixa | DX8000, P2 |
| Cielo | L300, N950, LIO On (V3), DX8000, L400 |
| Stone | L400, L300, APOS A8, P2, T8 |
| Clover | Flex, Mini |
| Rede | **L400** (único modelo citado; FAQ manda confirmar a lista vigente antes de contratar) |
| Fiserv / Bin | DX8000, P2 |
| PagSeguro / PagBank | GPOS780, P2, PAX A930, A50, SK800 |
| GetNet | APOS A8, N910, P2, P3, DX8000 |
| Cappta | P2, L300, PAX D150, D180, A920, A910, A77, A920Pro |
| Vero | P2, L300, A11, N950, N950K |
| Sicoob / Sipag | P2, DX8000, X990 |
| Mercado Pago | Point Smart |
| Sicredi | DX8000, P2 |
| Interpag | N910 |
| Adiq | P2, L300, PAX |
| Pinbank | PAX A910, A920, P2 |
| Em homologação | PicPay, Dock, BRB, C6 |

Não coberto: POS comum de qualquer adquirente → camada 1.

## Anexo C. Alternativas avaliadas e descartadas nesta fase

| Opção | Por que não agora |
|---|---|
| Smart TEF (POS Controle), Mob.TEF, PayGo ControlPay | Mesma ideia do ConnectTEF, mas sem lista de modelos, webhook e sandbox documentados publicamente. Plano B se a cotação do ConnectTEF não fechar. |
| API direta por adquirente | Uma integração por adquirente e ainda deixa Rede e Sicredi de fora. Mercado Pago direto fica como opção futura. |
| TEF tradicional com PinPad (SiTef, PayGo) | Exige programa no PC do caixa (ruim para PDV web); R$ 135+/caixa + PinPad de R$ 800 a 2.000. |
| App Veddi dentro da Smart POS | Projeto Android separado, homologação por adquirente. Só com demanda de "PDV na maquininha". |
| Conciliação D-1 pela API da Rede | Com o ConnectTEF o dado chega na hora; só faria sentido para quem fica na camada 1. |

---

## Fontes

- ConnectTEF, guia e referência da API Smart POS: https://connecttef.com.br/docs/smartpos-erp-web-api (pagamento `/api/pagamento`, estorno `/api/estorno`, remoção `/api/remocao-fila`, QR `/api/qrcode`, clientes `/gestao/clientes/*`, `/webhooks`, `/webhooks/retry`, `/erros/comuns`, `/faq`, `/changelog`)
- ConnectTEF, site (adquirentes e modelos, sandbox, módulo Windows): https://connecttef.com.br/
- Preço de referência Smart TEF ao lojista (Lojiva): https://www.lojiva.com.br/recursos/tef-e-maquininha
- Preço de referência SiTef: https://grupoarconect.com.br/tef
- PinPad R$ 800 a 2.000 (SisFood): https://www.sisfood.com.br/solucoes/tef
- Exigência de pagamento integrado por estado: https://blog.cielo.com.br/produtos-e-servicos/como-emitir-nota-fiscal-na-maquina-cartao/ , https://www.unasistemas.com.br/obrigatoriedade-integracao-pagamentos-maquininha-nfce-nfe/ , https://blog.tecnospeed.com.br/integracao-tef-com-a-nfc-e/ , https://faznota.com.br/blog/vinculacao-do-pagamento-na-nfce-sem-tef.php
- Portal do desenvolvedor Rede: https://developer.userede.com.br/e-rede , https://developer.userede.com.br/gestao-vendas , https://developer.userede.com.br/qr-code
- Rede/Itaú, modelos: https://www.itau.com.br/empresas/solucoes-rede/ ; Conexão Itaú: https://www.itau.com.br/empresas/conexaoitau/parceiros
- Mercado Pago Point (Orders): https://www.mercadopago.com.br/developers/pt/docs/mp-point/notifications
- Stone Connect: https://connect-stone.stone.com.br/reference/getting-started-with-your-api
- Cielo LIO: https://developercielo.github.io/en/manual/cielo-lio
- Smart TEF (POS Controle): https://www.smarttef.com.br/ ; Mob.TEF: https://mob.tef.net.br/ ; PayGo adquirentes: https://paygodev.readme.io/docs/redes-adquirentes-carteiras-digitais-e-pix-no-paygo
- LC 214/2025: https://www.planalto.gov.br/ccivil_03/leis/lcp/lcp214.htm
- Split payment, status (nov/2026): https://www.barbieriadvogados.com/split-payment-reforma-tributaria/ ; início por Pix e boleto: https://www.legisweb.com.br/noticia/?id=33330
- NT 2026.006 v1.01: https://www.reformatributaria.com/wp-content/uploads/2026/10/NT_2026.006_v1.01_RTC_VinculacaoPagamento.pdf
- Grupo de cartão na NFC-e: https://ajuda.webmania.com.br/pt-BR/articles/12680736-preencher-nfc-e-para-pagamento-via-cartao-de-credito-e-debito
- Código de referência (repositório): `PaymentOrchestrator`, `HasPaymentFlow`, `HasSplitPayment`, `HasOpenTabs`, `HasAutoPrint`, `WalletService`, `TransactionService`, `VindiWebhookController`, `ProcessVindiWebhook`, `IssueFiscalNoteOnPaid`, `FocusNfeService`, `RefundService`, `BillingSettings`, `CreateAsaasSubscription`, `ProcessAsaasWebhook`, `AsaasService::updateSubscriptionValue`.
