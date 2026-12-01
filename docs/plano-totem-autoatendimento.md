# Plano: totem de autoatendimento Veddi

> Versão 2 (validada), 30/11/2026. Parte da v1 (mesma data) e acrescenta a validação contra o código da branch `feat/maquininha-camada-1` (HEAD `42109bc9`), a leitura da documentação do ConnectTEF, do Mercado Pago Point e do Android (30/11/2026) e a revisão de todos os fluxos.
> Marcadores: `[A CONFIRMAR]` = depende de fornecedor ou teste em hardware. `[A DECIDIR]` = escolha de produto. Lista final em §15.
> Referências a arquivos usam o nome do código. A v1 continua valendo onde não é corrigida aqui.
>
> **Decisões de produto fechadas em 30/11/2026:** (1) módulo do totem a **R$ 199,00/mês**; (2) `available_in_totem` = `false` em todos os produtos (existentes e novos), liberação manual; (3) parcelamento **desligado**; (4) Pix que expira ou é pago fora do prazo: **mostrar mensagem, estornar automaticamente e gerar novo QR** (§4.5); (5) "Pagar no caixa" **ligado por padrão**.

---

## 0. Resumo e o que mudou da v1

O desenho central da v1 está certo: **totem = mais um canal de pedido, preso a um aparelho e a uma filial**, reaproveitando `OrderService::createOrder`, `CardTerminalPaymentService`, `ProcessCardTerminalEvent`, `PaymentOrchestrator::processPix` e `EscPosPrinterService`. A validação encontrou **4 premissas erradas** e **10 lacunas** que quebrariam o fluxo em produção. Nenhuma muda a arquitetura; todas entram nas fases abaixo.

**Premissas erradas na v1:**

| # | v1 dizia | Código mostra | Efeito |
|---|---|---|---|
| E1 | §10: módulo pago no padrão "Maquininha Integrada", com licença por aparelho, `AddonModulePricing`, e "o cartão do totem consome uma licença de maquininha" | O commit `42109bc9` (30/11) **removeu** cobrança e licenças da maquininha. Ela é gratuita com PDV ativo (`pdv_module_enabled`, gate em `CardTerminalLinkService:49` e `CardTerminalSettings`). `AddonModulePricing::MODULES` só tem `pdv`, `fiscal`, `waiter`. `PaymentTerminal::LICENSED_STATUSES`/`scopeLicensed` ainda existem, sem uso de cobrança | §10 reescrita (§12). Não existe "licença por aparelho" para copiar: o totem é o primeiro item com cobrança por unidade |
| E2 | §5.2 modo `none`: "WhatsApp se tiver telefone" | `WhatsAppService:252` só notifica `channel=chat`, com opt-in da empresa e template aprovado. Totem nunca entra | Tirar WhatsApp do MVP (§8.4) |
| E3 | §3.4 passo "Order awaiting_payment, channel=totem" cria e já transmite pedido como o chat | `NewOrderPlaced` calcula `printOnArrival = order_type !== 'pdv' && !waitsForAcceptance() && !isClosed()`. Para `totem` em `awaiting_payment` isso dá **true**: a cozinha imprimiria pedido **não pago** | Regra nova de disparo (§7.2) |
| E4 | §3.5 / §6 "Pix: webhook Vindi já existente" cobre cozinha e NFC-e | `ProcessVindiWebhook` (linhas 235/385) só dispara `OrderStatusUpdated`. Quem dispara `NewOrderPlaced` no chat é a tela, na criação, e o print acontece no **aceite** (`OrderAcceptedForProduction`). Totem não tem aceite | Pix pago nunca chegaria à cozinha. Ponto único novo (§7.2) |

**Lacunas (não estavam na v1):** cliente anônimo (G1), expiração de pedido do totem (G2), Pix expira em 30 min na Vindi mas o totem em 5 (G3), filtros e relatórios que classificam totem como "chat" (G4), rede de segurança fiscal que ignora o totem (G5), "pagar no caixa" depende de `payment_on_delivery` (G6), coluna `available_in_totem` e default (G7), `kiosk.payment_terminal_id` único e bloqueio no PDV (G8), concorrência de cobrança por totem (G9), ordem de envio ao ConnectTEF e `formaPagamento` opcional (G10). Tudo tratado abaixo.

---

## 1. Validação ponto a ponto (v1 × código × documentação)

### 1.1 Confirmado

| Afirmação da v1 | Evidência |
|---|---|
| `ProcessCardTerminalEvent` dispara `OrderStatusUpdated` e `NewOrderPlaced` no servidor depois da aprovação | `ProcessCardTerminalEvent::handle`, `$paidOrder` → `afterCommit`. Cozinha não depende da tela |
| Resolver idempotente, trata aprovado-depois-de-cancelado | `CardTerminalPaymentResolver::approved`: `lockForUpdate`, `status==='paid'` retorna null, `needsReview` quando `cancel_requested`/`cancelled` ou pedido fechado, divergência de valor vira `critical` |
| `requestCancel` não dá a cobrança por cancelada | Só grava `terminal_status=cancel_requested`; `confirmNotPaid` é do operador. Serve ao totem (§4.4) |
| `FlagStaleCardTerminalPaymentsJob` leva sem retorno à conciliação | `sent/queued/cancel_requested` após `stale_after_minutes` (10) → `needs_review`, log `critical`. **Atenção:** o prazo é 10 min, a v1 fala em 3 min para o totem; ver §4.5 |
| `OrderChannel::isMarketplace()` quebraria com `Totem` | `return $this !== self::Chat`. Também usado em `isMarketplaceValue`, `marketplaceValues`, `Order::isMarketplaceOrder`, `OrderService` (resolveProducts, `$isMarketplace`), `AutoIssueFiscalNotes`, `FiscalAutoIssuePolicy`, `Orders\Index::applyChannelFilter`. Todos mudam de comportamento se o totem virar "marketplace" |
| `$enforceSelfServiceRules` só vale para `chat` | `OrderService:98`: `orderType !== 'pdv' && channel === 'chat'` |
| Canais Reverb exigem usuário | `routes/channels.php`: todos os canais privados dependem de `$user` |
| Aceite igual em todo canal e não toca para totem | `whereAwaitingAcceptance` só lista `chat` (não-PDV), `ifood`, `99food`, `keeta`. Totem fica fora: o alarme não toca. `waitsForAcceptance()` = false para totem |
| `EscPosPrinterService` gera bytes no servidor | `buildOrderReceipt`, `buildFiscalNoteReceipt`, `buildClosingReceipt`; rota atual exige usuário (`PrintPayloadController::authorizeAccess`) |
| `ChatDeviceProfile` como molde de token de aparelho | `token_hash`, `expires_at`, `revoked_at`, `data` criptografado |
| `ConnectTEF POST /v1/print-jobs` existe | Doc lida em 30/11: `referencia`, `documentoCliente`, `smartposId`, `conteudo.tipo="base64"`, `conteudo.base64`; 202; eventos `impressao.concluida`/`impressao.falhou`, ambos sem efeito financeiro |

### 1.2 Esclarecido pela documentação do ConnectTEF (resolve itens `[A CONFIRMAR]` da v1)

| Item v1 | Resposta |
|---|---|
| Aceita omitir `formaPagamento`? | **Sim, é opcional.** Valores: `credito`, `debito`, `pix`, `voucher`. Omitida, "o Smart POS usa o fluxo padrão disponível". Hoje `CardTerminalPaymentService::payload()` sempre envia `credito`/`debito` e `parcelas` |
| Pular tela final do comprovante | Existe `comprovante.visualizar.cliente/loja` (conforme disponibilidade do Smart POS) e `comprovante.imprimir.cliente/loja` (impressão **no Smart POS**) e `solicitarSegundaVia`. Falta confirmar na L400 se `visualizar=false` evita a espera do operador |
| Formato do `base64` do print-jobs, tamanho máximo, largura | **Não consta na página.** Só o exemplo (texto ASCII). Segue `[A CONFIRMAR]` com o ConnectTEF e em bancada |
| Payload de `impressao.falhou` | Não documentado. Tratar só `id` do evento, `dados.referencia` e `dados.status` |
| Tempo máximo da operação na máquina / uso sem operador | **Não documentado**; nada sobre autoatendimento. Segue `[A CONFIRMAR]` e entra no piloto K0 |
| Resposta do webhook | 2xx em 1–2 s e processar depois (o controller atual já só persiste e enfileira) |

### 1.3 Esclarecido sobre Mercado Pago Point (driver futuro)

- `SELF_SERVICE`: `expiration_time` PT30S a PT3H (padrão **15 s**, abaixo do mínimo declarado: inconsistência da página); `screen_time` PT5S–PT5M (padrão 15 s; ao estourar, **cancela**); leitura do cartão no máximo 60 s; `print_on_terminal`: `seller_ticket`, `no_ticket`, `buyer_ticket` (padrão); `default_type`: só `credit_card`/`debit_card` (sem `qr` no self-service); cancelamento de order `at_terminal` é assíncrono (HTTP 202 e só vale com webhook), e exige `x-allow-cancelable-status: at_terminal` e Point Smart 1/2. A v1 afirmava "configurações bloqueadas"; a página fala só em "acesso restrito". Eventos de webhook não constam nessa página.
- Mantém o papel da v1: segundo driver, só se o piloto K0 reprovar a Smart POS via ConnectTEF.

### 1.4 Esclarecido sobre Android (impacta o app, K7)

- **Lock task mode só funciona com app permitido por um DPC** (`setLockTaskPackages`). Sem DPC, `startLockTask()` cai em *screen pinning*, que **o usuário sai quando quiser**. Logo, o totem público exige o app Veddi Totem como *device owner* ou um MDM/kiosk launcher que faça esse papel. A v1 já dizia "device owner"; fica explícito que **navegador quiosque + screen pinning não protege contra cliente mexendo no Android**.
- Início no boot e provisionamento por QR **não constam** na página (estão nas páginas de dedicated devices, não lidas). `[A CONFIRMAR]` em K0.
- Android 9+: `setLockTaskFeatures` controla Home/Notificações/Teclado; Android 6+ dá para sair removendo o pacote da lista.

---

## 2. O que já existe vs o que falta (resumo do código)

Existe e é reutilizado sem mudança de comportamento: `CardTerminalPaymentResolver`, `ProcessCardTerminalEvent`, `ConnectTefWebhookController`, `CardChargeReconciler`, `FlagStaleCardTerminalPaymentsJob`, `StockService`, `CartOptionPricing`, `MenuCache`, `PaymentSplitCalculator`, `EscPosPrinterService`.

Precisa mudar: `OrderChannel`, `OrderService` (3 pontos), `CardTerminalPaymentService::payload`, `NewOrderPlaced::printOnArrival`, `ProcessVindiWebhook` (um disparo), `Orders\Index::applyChannelFilter`, `SoldItemsReportService`, `SoldItemsFilters`, `SoldItems`, `SalesInsightsService`, `IssueControl`, `AutoIssueFiscalNotes` (pré-filtro), `ResolveExpiredVindiPaymentsJob` (não; job novo), PDV (esconder maquininha do totem).

Novo: tabelas `kiosks`, `kiosk_device_tokens`, `kiosk_pairing_codes`, `pickup_code_sequences`; middleware `kiosk.device`; `app/Livewire/Kiosk/*`; `KioskOrderService`; `ExpireKioskOrdersJob`; `KioskPaidHandler`; telas de configuração; módulo pago.

---

## 3. Modelo de dados (v1 corrigido e completado)

### 3.1 Pedido

| Mudança | Detalhe |
|---|---|
| `OrderChannel::Totem='totem'` | Label "Totem". `isMarketplace()` passa a `in_array($this, [Ifood, Food99, Keeta], true)`. `availabilityColumn()` devolve `'available_in_totem'` para `Totem` (é o que `OrderService:55` já consulta; sem isso o totem cairia em `available_in_delivery`). `logChannel()` → `'orders'`. Teste unitário que percorre `OrderChannel::cases()` e afirma `isMarketplace` esperado para cada um |
| `order_type` | `pickup`. Não criar tipo novo (muitos filtros usam `order_type`) |
| `orders.consumption` | `here` \| `to_go`, nullable, vai na via da cozinha e na senha |
| `orders.kiosk_id` | FK nullable, `nullOnDelete` não: usar `restrictOnDelete` (totem com pedidos não se apaga; só `disabled`/arquivado) |
| `orders.pickup_code` | Senha por **filial e dia local**. Tabela `pickup_code_sequences (branch_id, date, last)` com `lockForUpdate`; o dia é o da filial (`config('app.timezone')`, `America/Sao_Paulo`, sem converter para UTC: regra do projeto). Índice único `(branch_id, pickup_date, pickup_code)`. Se `last` passar de 999, continua em 1000 (nunca reinicia no mesmo dia) |
| `products.available_in_totem` | **Decidido: default `false`, em produtos existentes e novos.** O lojista libera produto a produto, com ação em massa "liberar selecionados/categoria no totem". Os outros canais usam default `true`, mas o totem exige foto e nome curto bons. A migration cria a coluna com `->default(false)`; `Product` e os formulários de criação não a preenchem com `true` |
| `products.suggest_in_totem` | bool, para a tela "Que tal uma bebida?" |
| `orders.payment_on_delivery` | **`true` no "pagar no caixa"** (G6). Isso reaproveita `needsPdvPaymentConfirmation()`, `Orders\Show::confirmPayment` e o gate fiscal "aguardando recebimento" sem código novo |

### 3.2 Cliente do pedido (G1)

`createOrder` exige `customerId` ou `buyerData` (`$customerId === null && !$buyerData` lança "Cliente não encontrado nesta empresa."). Totem anônimo usa **`buyerData`**, sem criar `Customer`:

```php
buyerData: [
    'name' => $nome ?: 'Totem '.$pickupCode,   // sempre preenchido
    'phone' => $telefone ?: null,
    'tax_id' => $cpf ?: null,                  // só dígitos, só se cliente informou
]
```

`Order::getCustomerAttribute` já monta um `Customer` virtual a partir do `buyer_data` (nome, phone, email, tax_id). Consequências a testar: `NewOrderPlaced` mostra o nome ("Totem 042"), `processPix` recebe o `Customer` virtual, e a NFC-e usa `fiscalRecipient` (CPF) quando informado. Não gravar telefone sem consentimento e sem finalidade (§9.4).

### 3.3 Tabela `kiosks` (v1 + ajustes)

Colunas da v1, com estas mudanças: `payment_terminal_id` com **índice único** (G8); `payment_methods` json (`card`, `pix`, `counter`); `printer_mode` (`none`, `device`, `smartpos`); `send_to_kitchen_when` **removido** (a v1 oferecia `placed` para "pagar no caixa"; isso mandaria pedido não pago para a cozinha e contradiz a regra de negócio; manter só `paid`); `idle_reset_seconds` (padrão 60, mínimo 30); `payment_wait_seconds` (padrão 180 para a tela de espera); `pix_wait_seconds` (padrão 300); `max_open_counter_orders` (padrão 3); `max_order_total` (decimal, opcional); `admin_pin_hash` (bcrypt/argon, nunca em claro); `pin_failed_attempts`, `pin_locked_until`; `opens_at/closes_at` não: usa o horário da filial já existente; `theme` json; `last_seen_at`, `last_ip`, `app_version`, `device_model`, `last_paper_ok`, `last_printer_ok`; `deleted_at` (soft delete).

`kiosk_device_tokens`: como a v1 + `kiosk_id` índice único parcial "um ativo" (`revoked_at IS NULL`, garantido em transação).
`kiosk_pairing_codes`: como a v1.

### 3.4 Pagamento

`payments.origin` (`pdv` | `totem`) nullable, só para relatório e log (v1 §3.2). Cobrança do totem grava `payment_terminal_id` do `kiosks.payment_terminal_id`, nunca vindo do cliente.

---

## 4. Pagamento no totem

### 4.1 Formas e regras de combinação

| Forma | Gate | Dinheiro |
|---|---|---|
| Cartão (Smart POS) | `company.pdv_module_enabled` (herdado do gate da maquininha), terminal `active` dedicado ao totem | Conta do lojista na adquirente |
| Pix na tela | Pix online ativo na empresa (mesmo critério do chat) | Carteira Veddi com split (`PaymentSplitCalculator`) |
| Pagar no caixa | **Ligado por padrão** em todo totem novo (decidido); o admin pode desligar | Conforme o caixa |

Se nenhuma forma estiver apta (ex.: maquininha inativa, Pix desligado e "no caixa" desligado), o totem mostra "Fora do ar" e **não abre** (§6.1). Se só o cartão falhar, esconde só o botão do cartão.

### 4.2 `CardTerminalPaymentService`: mudanças

- `payload()` passa a aceitar `formaPagamento` nulo (totem sem forma fixa): omite a chave, **e** omite `parcelas`/`parcelamento` quando não há forma. Com forma `pix`/`voucher`, `parcelas` = 1. Assinatura nova: `start(Order, PaymentTerminal, ?CardPaymentDetails, float, string $origin = 'pdv')`. `CardPaymentDetails` é só `credito|debito` hoje e `toPaymentAttributes()` grava `integration_type='manual'` que o service depois sobrescreve; no totem sem forma, `card_type` nasce nulo e o resolver preenche pelo `formaPagamento` do webhook (`cardType()` hoje devolve nulo para `pix`/`voucher`: **ajustar** para gravar `pix`/`voucher` ou, no mínimo, não perder a informação em `terminal_authorization`).
- **NFC-e (validado no código, §16.3):** `FiscalNoteService:111` converte todo pagamento `connecttef` que não seja `card_type=debit` em **crédito** (`credit_card` → `03`). Se a máquina cobrasse Pix ou voucher, a nota sairia como crédito, errada. Por isso o totem **só envia `credito`/`debito`** (nunca omite a forma) e o `CardTerminalPaymentResolver::approved` passa a tratar `formaPagamento` fora de `credito|debito` como anomalia: grava, marca `needs_review`, alerta `critical` e bloqueia a emissão automática da nota do pedido (`fiscal_auto_skip=true`) até o gerente conferir. Pix do totem é sempre o Pix da tela (`17`).
- **Parcelamento desligado (decidido).** Para garantir isso, o totem **não omite** a forma: a tela do totem pergunta "Crédito ou Débito" e envia `formaPagamento` fixa com `parcelas=1` (sem `parcelamento`). Omitir a forma deixaria o cliente escolher parcelas na máquina. O resolver continua gravando `parcelas` do webhook; se vier `> 1` mesmo assim, o pedido é aceito (dinheiro entrou), recebe `needs_review` e alerta. A omissão de `formaPagamento` fica como opção futura, ligada a um parâmetro por totem (`card_ask_form`).
- **Uma cobrança aberta por totem (G9)**: `kiosk` + `Payment` pendente. Implementar com trava: `Kiosk::lockForUpdate()` na transação que cria a cobrança; falha com "Já existe uma cobrança aberta neste totem". A mesma Smart POS não pode ter cobrança do PDV e do totem ao mesmo tempo, mas como a maquininha é exclusiva do totem (G8), a trava por totem basta.

### 4.3 Dedicação da maquininha (G8)

- `kiosks.payment_terminal_id` único.
- Maquininha com totem some do seletor do PDV: `Terminal::selectedIntegratedTerminal()` / lista de terminais ganham `->whereNotIn('id', Kiosk::pluck('payment_terminal_id'))` (usar escopo `PaymentTerminal::availableForPdv()`).
- Vincular totem exige terminal da **mesma filial** (`PaymentTerminal.branch_id` já existe por filial desde `846e8e96`) e `status=active`.
- Se a maquininha ficar `inactive` (`SMARTPOS_NAO_ENCONTRADO` já faz isso em `failSend`), o totem esconde o cartão na próxima leitura de configuração (poll do heartbeat) e alerta o painel.

### 4.4 Fluxo do cartão (revisado)

```
Totem                       Veddi                                     ConnectTEF/Smart POS
carrinho "Pagar cartão" →   KioskOrderService::place():
                              transação: trava totem, confere limites, createOrder(channel=totem,
                              status=awaiting_payment, payment_on_delivery=false, buyerData),
                              pickup_code, CardTerminalPaymentService::start(origin=totem)
                            (sem NewOrderPlaced aqui)                   →  POST /v1/payments
tela "Siga na maquininha"
poll 2 s GET /totem/orders/{id}/status  ←  webhook pagamento.aprovado
                            resolver: paid → ProcessCardTerminalEvent: OrderStatusUpdated + NewOrderPlaced
"Senha 042" + impressão
```

1. O servidor escolhe a maquininha; nada vem do cliente.
2. Recusa (`declined`): payment `failed`, pedido segue `awaiting_payment`. Tela oferece "Tentar de novo" (nova `referencia`, mesmo pedido), "Pagar com Pix" (cancela a cobrança falha e abre Pix **no mesmo pedido**; `reserveAttempt` do orquestrador já trata tentativas) ou "Pagar no caixa" (vira `payment_on_delivery=true`; só se esta forma estiver ativa). Limite de 3 tentativas de cartão por pedido, depois só Pix/caixa.
3. Falha de envio (`send_failed`/`SMARTPOS_INDISPONIVEL`): mensagem amigável, mesmas saídas. Alerta `warning` ao painel.
4. **Desistência** (botão "Cancelar" ou inatividade durante a espera): `requestCancel` e volta ao início. O pedido não é cancelado na hora: o `Payment` fica `cancel_requested` e o pedido `awaiting_payment` até o job de expiração/conciliação decidir (§7.3). Se chegar `pagamento.aprovado` depois, o resolver marca pago + `needs_review` e o pedido **segue para a cozinha** (o dinheiro entrou). O painel mostra o alerta com o código da cobrança para o gerente decidir entre entregar ou estornar. **Decidir o padrão no K0**: o caminho "pagou e foi embora" gera pedido pronto sem cliente; mitigação: senha só imprime se o totem ainda está na tela de espera (§5.5).
5. **Sem resposta** em `payment_wait_seconds` (180 s): tela "Procure um atendente. Código **T1-4F2A**" (código curto derivado do `terminal_charge_id`), `markForReview`, volta ao início depois de 30 s. O prazo do job de pendência (`stale_after_minutes=10`) é maior que o do totem: a tela libera o totem em 3 min, mas a cobrança só vai para `needs_review` aos 10 min. Para o totem, passar 3 min direto para `needs_review` (`markForReview` já existe).
6. Pedido não pago **nunca** vai para a cozinha (§7.2).

### 4.5 Pix na tela (G3)

- **Regra decidida: mostrar mensagem, estornar e gerar novo QR.** `PaymentOrchestrator::processPix` grava `expires_at = now()+30min` fixo e a cobrança Vindi continua pagável por 30 min, mesmo depois de o totem esconder o QR (`pix_wait_seconds`, 5 min). Fluxo:
  1. **Validade do QR (corrigido na validação, §16.2):** `VindiService::createPixCharge` **não envia nenhum campo de expiração** à Vindi/Yapay; `expires_at` (30 min) é só local e a validade real do QR é a padrão da Vindi, que a documentação alcançável não informa. Logo o parâmetro `?int $ttlMinutes` de `processPix` só ajusta o `expires_at` local (usado pelos jobs de conferência) e **não encurta** o QR. Tratar a janela real como "desconhecida, até 30 min ou mais" e contar com os passos 3–5 (cancelar pedido + estorno automático). `[A CONFIRMAR]` em sandbox: por quanto tempo um Pix gerado continua pagável.
  2. **QR vence na tela** (`pix_wait_seconds`): o totem mostra "O tempo do QR acabou. Se você já pagou, o valor será devolvido automaticamente." com os botões **"Gerar novo QR"** e "Pagar de outra forma". Antes de oferecer, o servidor consulta `VindiService::getTransactionStatus`: se já estiver `Aprovada`, segue o fluxo normal de pago (sem mensagem de vencimento).
  3. **Novo QR = novo pedido.** O servidor cancela o pedido antigo (`OrderService::cancelBySystem($order, 'Totem: QR Pix vencido', 'kiosk_pix_expired')`, que restaura estoque) e cria **outro pedido** com o mesmo carrinho e a mesma senha de retirada (`pickup_code` copiado, sem consumir sequência nova). Não reaproveitar o pedido: `reserveAttempt` sem `attempt` devolve a cobrança Vindi pendente existente (mesmo QR), e duas cobranças pagas no mesmo pedido só geram alerta "estornar manualmente" no `ProcessVindiWebhook`.
  4. **Pagamento do QR antigo depois do cancelamento (cliente pagou no fim):** cai no caminho que **já existe** em `ProcessVindiWebhook` para pedido cancelado (`$closed`): registra o recebimento (carteira/transação) e chama `OrderService::refundPaymentForClosedOrder`, que inicia o estorno automático (`RefundService::initiateRefund`, motivo `payment_after_cancel`) com alerta `critical` no Discord. Nada vai para a cozinha. Se o totem ainda estiver na tela de QR vencido, o poll do pedido antigo vê `cancelled` + estorno e mostra "Recebemos seu pagamento fora do prazo. O valor foi devolvido. Gere um novo QR."
  5. **Corrida pagamento × cancelamento:** `cancelBySystem` trava o pedido (`lockForUpdate`) e recusa se existir `Payment` pago; o webhook também trava. Quem chegar primeiro vence; os dois desfechos são cobertos (pago e segue, ou cancelado e estornado). Teste obrigatório com os dois sentidos.
  6. **Falha do estorno automático:** `RefundService` já registra e alerta; o painel mostra o pedido cancelado com estorno pendente na conciliação. `[A CONFIRMAR]` prazo de estorno Pix na Vindi e se há estorno parcial/total por API no fluxo atual (`initiateRefund` é usado hoje no webhook, logo existe).
- **CPF no Pix (decidido pelo código, §16.2):** o chat exige CPF para qualquer pagamento online (`HasPaymentFlow:410`: `taxId` `required` quando não é pagamento na entrega, regex de CPF). Pix online no totem segue a mesma regra: **CPF obrigatório antes de gerar o QR**, com teclado numérico e validação no servidor; a NFC-e usa esse mesmo CPF (`fiscalRecipient`). Cartão e "pagar no caixa" mantêm CPF opcional. Isso elimina o risco de a Vindi recusar `cpf` vazio sem depender da documentação (não alcançável).
- "Prefere cartão?" durante o QR: cancela o pedido do Pix como no vencimento (passos 3–4) e abre o cartão em **pedido novo**. Não há cancelamento da cobrança Vindi no fluxo atual: o QR antigo fica pagável até `expires_at` e, se pago, é estornado automaticamente pelo caminho do passo 4.

### 4.6 Pagar no caixa

- Pedido `awaiting_payment`, `payment_on_delivery=true`, `order_type=pickup`, `channel=totem`, com senha. O operador abre o pedido (`Orders\Show`), usa "Confirmar pagamento" (`confirmPayment`), que chama `PaymentOrchestrator::confirmDeliveryPayment`. Isso **já** libera NFC-e (gate `needsPdvPaymentConfirmation`) e fechamento.
- Falta: **disparar a cozinha quando o operador confirma** (hoje `confirmPayment` só faz `OrderStatusUpdated`). Passa a chamar `KioskPaidHandler` quando `channel=totem`.
- Limites: `max_open_counter_orders` por totem; expiração em 20 min (job §7.3), que também restaura estoque.
- Fila do operador: lista "Pedidos do totem aguardando caixa" no PDV e no painel da filial, com senha em destaque e botão receber (dinheiro/cartão do PDV/Pix manual). **A v1 não previu essa tela**; sem ela, o operador não acha o pedido.

---

## 5. Fluxos do cliente no totem (tela e estados)

> Telas, textos, layout e wireframes completos em **§17**. Esta seção descreve só estados e regras de negócio.

### 5.1 Máquina de estados

`idle` → `consumption` → `menu` → `cart` → `identify` (opcional) → `payment` (cartão | pix | caixa) → `waiting` → `done` / `failed` / `abandoned`. Qualquer estado volta a `idle` pelo reset por inatividade (aviso de 10 s antes). Estado do carrinho **no servidor** (sessão do totem em `kiosk_sessions` ou cache com TTL), não só no Livewire, para sobreviver a recarga da página e reinício do app. Chave: `kiosk_id`; um carrinho por totem (um cliente por vez).

### 5.2 Abertura e fechamento

- Fora do horário da filial ou filial inativa/pausada: tela "Estamos fechados" sem cardápio.
- Cozinha pausada / estoque zerado: `MenuCache` e `branch_product.available` já tratam; o produto some. **Revalidar no pagamento**: `createOrder` já recusa produto indisponível (`OrderPlacementException`), a tela mostra "X acabou" e mantém o resto do carrinho.
- Conta da empresa bloqueada/`PENDING_PAYMENT`, módulo inativo ou totem `disabled`: o middleware retorna 403 e o totem mostra "Totem indisponível".

### 5.3 Carrinho e preço

Preço, opções e total vêm do servidor. Usar `expectedTotal` do `createOrder` (`CheckoutPriceChanged`) para o caso de preço mudar entre carrinho e pagamento: tela "O valor mudou" com o novo total. Cupom opcional: `CouponService::revalidateForOrder` já revalida na transação. **Validado no código:** cupom com `max_uses_per_customer` lança "Informe seu telefone para usar este cupom." quando o comprador é anônimo (sem `customerId`) e o telefone não tem 10–11 dígitos (`assertBuyerCanUse`). Regra do totem (decidida pelo código, não por preferência): cupom **sem** limite por cliente funciona sem identificação; cupom **com** limite por cliente só aparece se o cliente informar telefone na etapa de identificação; sem telefone, o totem não oferece cupom (§16.4).

### 5.4 Identificação opcional

Nome (para chamar), CPF na nota, telefone (só se o cliente quiser contato). Teclado numérico na tela, máscara e validação de CPF no servidor. Consentimento LGPD curto na tela quando coleta CPF/telefone, e **nada** em log (regra do projeto para PII).

### 5.5 Senha e impressão

- A senha aparece na tela com 3 dígitos grandes e "Retire no balcão quando chamarem".
- Impressão só depois de `paid`. A tela confirma impressão quando houver sinal (`impressao.concluida` no modo `smartpos`, retorno da ponte no modo `device`); se falhar, a tela mostra a senha grande e "Anote sua senha" (nunca bloquear a venda por falha de impressora) e o painel recebe alerta.
- Reimpressão: o totem não tem botão de reimprimir; o operador reimprime pelo pedido.

### 5.6 Concorrência no mesmo aparelho

Cliente B toca na tela enquanto A está na espera do cartão: bloquear a tela (`waiting` não aceita outro carrinho). Após `done`, a tela volta ao início em 20 s ou ao toque. Dois totens da mesma filial têm carrinhos e senhas independentes, mas senha única por filial/dia.

---

## 6. Segurança (v1 mantida; correções e acréscimos)

Mantido: pareamento por código de 8 caracteres com hash, token de 256 bits com `sha256`, cookie `HttpOnly/Secure/SameSite=Strict`, rotas `/totem/*` separadas de `/admin`, escopo mínimo, PIN no servidor, revogação.

Acréscimos:

| Ponto | Regra |
|---|---|
| Tenant | Middleware `kiosk.device` faz `app()->instance('current.company', $company)`; o escopo global de empresa é o mesmo do chat. Jobs/webhooks do totem usam `withoutGlobalScopes()` com `company_id` explícito, como o resto do projeto |
| CSRF/Livewire | O totem usa Livewire: o token do aparelho precisa estar no cookie e o `Livewire\Mechanisms\PersistentMiddleware` deve incluir `kiosk.device` (mesma auditoria da memória "Livewire Locked": `#[Locked]` em `kioskId`, `orderId`, `paymentId`). Propriedades públicas que o cliente poderia forjar viram `#[Locked]` ou `computed` |
| Rate limit | 60 req/min por totem para rotas normais; pareamento 5/10 min por IP **e** por código; PIN 5 erros → 15 min (`pin_locked_until`) com alerta |
| Pedido de outro totem | `GET /totem/orders/{id}`: `order.kiosk_id = kiosk.id` e criado há menos de 30 min; senão 404 (não 403, para não revelar existência) |
| Impressão | `GET /totem/print/ticket/{order}`: só pedidos do totem, `paid`, e `printed_at` controla reimpressão (limite) |
| Aparelho roubado | Revogar apaga o token; o app limpa a sessão no próximo 401 e volta à tela de pareamento |
| Logs | Canal `orders`/`payments`: só ids. Nunca CPF, telefone, nome, código de pareamento, PIN, token |
| Ponte JS | Só na origem Veddi; expõe `print`, `heartbeat`, `appInfo` |
| Substituição de aparelho | Pareamento novo mata o token antigo; histórico preservado |

### 6.1 Heartbeat

`POST /totem/heartbeat` a cada 60 s: versão, energia, papel, impressora. Responde com a **configuração atual** (formas de pagamento ativas, aberto/fechado, manutenção), que o totem aplica sem reiniciar. Sem heartbeat por 3 min = `offline` no painel; por X horas em horário de funcionamento = alerta no Discord.

---

## 7. Pós-pagamento: cozinha, fiscal, carteira, notificações

### 7.1 O que acontece quando o pedido do totem fica pago

| Efeito | Cartão | Pix | Caixa |
|---|---|---|---|
| `status=paid` | resolver | `ProcessVindiWebhook` | `confirmDeliveryPayment` |
| Carteira/transação (`creditForOrder`, `createForPayment`) | no PDV, cartão integrado vai direto ao lojista; usar o mesmo critério do PDV (sem crédito de carteira); **conferir** como o PDV trata para não duplicar | sim (webhook) | sem carteira |
| `OrderStatusUpdated` | sim | sim | sim |
| Cozinha/bar (`NewOrderPlaced` com `printOnArrival=true`) | `ProcessCardTerminalEvent` já faz | **falta** | **falta** |
| NFC-e | observer `OrderFiscalObserver` → `FiscalAutoIssuePolicy::candidate` (OK para totem); depende de `auto_issue_enabled` da filial | idem | idem, após `confirmPayment` (gate `needsPdvPaymentConfirmation`) |
| Estoque | já baixado na criação (`deductForOrder`) | idem | idem |
| WhatsApp | não (§1) | não | não |

### 7.2 Ponto único de "pedido do totem pago" (corrige E3/E4)

Criar `App\Services\Kiosk\KioskPaidHandler::handle(Order $order)`, chamado **depois do commit** por: `ProcessVindiWebhook` (quando `channel=totem` e virou `paid`), `Orders\Show::confirmPayment` (idem) e `CardChargeReconciler` (já dispara os dois eventos; manter). Para o cartão, `ProcessCardTerminalEvent` já dispara; **não** chamar o handler de novo (evitar impressão dupla): o handler é idempotente por `orders.kiosk_released_at` (UPDATE condicional `whereNull`), e o job do cartão passa a chamá-lo em vez de disparar à mão para pedidos totem.

O handler: marca `kiosk_released_at`, dispara `NewOrderPlaced` (que imprime na chegada se `printOnArrival`) e, no modo `smartpos`/`device`, enfileira `PrintKioskTicketJob`.

`NewOrderPlaced::__construct` muda:

```php
$this->printOnArrival = $order->order_type !== 'pdv'
    && ! $order->waitsForAcceptance()
    && ! $order->isClosed()
    && ! in_array($order->status, ['pending', 'awaiting_payment'], true);  // novo: nunca imprime não pago
```

Para canais existentes isso não muda nada (chat usa `waitsForAcceptance`, marketplace entra com status já confirmado). Teste de regressão para cada canal.

### 7.3 Expiração (G2)

Hoje `ExpireUnacceptedChatOrders` e `ResolveExpiredVindiPaymentsJob::expireAbandonedChats` filtram `channel='chat'`. Pedido do totem em `awaiting_payment` nunca expira: **estoque preso, cupom consumido, senha queimada**. Novo `ExpireKioskOrdersJob`, a cada 2 min, `withoutOverlapping`:

- Candidatos: `channel=totem`, `status in (pending, awaiting_payment)`, sem `Payment` pago.
- Cartão: só cancela se **nenhum** `Payment connecttef` estiver com `terminal_status in (sending, sent, queued, cancel_requested, needs_review)`. Cobrança em aberto bloqueia o cancelamento (dinheiro pode entrar); quando `FlagStale…` ou o gerente resolver (`confirmNotPaid`), o pedido libera.
- Pix: o job cancela depois de `expires_at + 5 min` consultando `VindiService::getTransactionStatus` (lógica de `expireAbandonedChats`, sem o job do chat conhecer o totem); o cancelamento por QR vencido na tela (§4.5) acontece antes, na ação do cliente ou do poll. Pix pago depois do cancelamento é estornado automaticamente.
- Caixa: 20 min (`max_wait`), sem pagamento.
- Cancelamento: `OrderService::cancelBySystem($order, 'Totem: pagamento não concluído', 'kiosk_expired')` (restaura estoque, histórico, `OrderStatusUpdated`). **Cupom já está coberto:** `Coupon::countedUsages()` ignora usos de pedidos `cancelled`/`refunded`, então cancelar libera o uso sem código novo (validado, §16.4); precisa só de teste de regressão.
- Agendar em `routes/console.php`.

### 7.4 Fiscal (G5)

- Observer: OK (`candidate()` não depende de chat, e `waitsForAcceptance()` é falso).
- **Rede de segurança** `fiscal:auto-issue`: pré-filtro SQL `order_type=pdv OR chat_accepted_at NOT NULL OR status != paid` exclui totem `paid` sem `chat_accepted_at`. Incluir `OR channel = 'totem'` e teste cobrindo.
- `fiscalRecipient` com CPF informado; sem CPF, NFC-e sem destinatário (padrão).
- `fiscal_auto_skip`: o PDV põe `true` quando emite na aprovação; o totem **não** emite na aprovação: deixa `false` e usa o observer.
- Quando a filial não tem emissão automática, o pedido do totem aparece no Controle de notas normalmente (`IssueControl`): ajustar filtro `'chat'` (linha 489) que hoje é `order_type != pdv AND channel NOT IN marketplace` e passaria a incluir o totem como chat; adicionar filtro próprio "Totem" e **excluir** o totem do "Chat".

### 7.5 Relatórios e filtros que classificam errado (G4)

| Local | Hoje | Mudança |
|---|---|---|
| `Orders\Index::applyChannelFilter` (`'chat'`) | `order_type in (delivery,pickup)` e não marketplace → inclui totem | Excluir `channel=totem`; novo valor `'totem'` |
| `SoldItemsReportService:56` | `orderType==='pdv' ? 'pdv' : 'chat'` | `channel==='totem' ? 'totem' : ...` |
| `SoldItemsFilters::CHANNELS`, `SoldItems::CHANNELS/OWN_CHANNELS` | `chat, pdv, ifood, 99food, keeta` | adicionar `totem`; `OWN_CHANNELS` inclui totem |
| `SalesInsightsService::CHANNEL_FLAGS/LABELS` | sem totem | adicionar (`available_in_totem`, "no totem") |
| `IssueControl:489` | ver §7.4 | idem |
| Fechamento de caixa | v1 propôs bloco "Totem" | Totem **não pertence a sessão de caixa** (não há `pdv_cash_session_id`); relatório próprio "Totem" por aparelho e forma. "Pagar no caixa" entra na sessão de quem recebeu **via `confirmDeliveryPayment`**: verificar se vincula `pdv_cash_session_id`; se não, vincular |
| Dashboards/faturamento | usam status confirmados | totem entra por `CONFIRMED_STATUSES`; conferir somas por canal |

### 7.6 Aceite

Totem não passa por aceite: `waitsForAcceptance()` é falso, `whereAwaitingAcceptance` não o lista, o alarme não toca. `OrderAcceptance::accept` cairia no `ChatOrderAcceptance` por `default` se alguém chamasse com pedido totem; nunca é chamado, mas incluir teste "totem não aparece em `awaitingFor`".

### 7.7 Estorno e cancelamento depois de pago

- Cartão: estorno pelo fluxo existente (`/v1/refunds`, `CardTerminalRefundResolver`). Garantir que `Orders\Show` mostre "Estornar" para pedido totem pago com `Payment connecttef` (hoje a ação vive no PDV/pedido; conferir).
- Pix: `RefundService`/`refundPaymentForClosedOrder` existentes.
- Cancelar pedido do totem pago e em preparo: mesmas regras do chat/PDV, sem aceite.

---

## 8. Impressão (revisão)

### 8.1 Vias

Igual à v1: senha do cliente, comprovante do cartão (da máquina), DANFE opcional, produção (cozinha/bar).

### 8.2 Modos

| Modo | Estado | Ajuste |
|---|---|---|
| `smartpos` | MVP | O formato do `base64` **não é documentado** (só exemplo ASCII). Pode aceitar só texto simples, sem ESC/POS e sem imagem/logo. **Tratar como texto de largura fixa** (cabeçalho, senha em linha larga, itens, total). Gerar com um novo `buildKioskTicketText(Order)` (largura configurável, 32 colunas padrão, sem acentos por precaução) e **validar em bancada** quais caracteres e quebras funcionam. Não prometer logo nem fonte grande. A senha grande vem da tela, não do papel |
| `device` | K7 | Ponte do app para SDK Gertec/Elgin. Usar ESC/POS (`EscPosPrinterService::buildKioskTicket`) |
| `none` | sempre | Senha na tela. **Sem WhatsApp** |

`PrintKioskTicketJob`: `referencia` nova (UUID) por tentativa; 409 `REFERENCIA_DUPLICADA` = já chegou; webhook `impressao.concluida|falhou` atualiza `orders.kiosk_ticket_status`; falha **não** altera o financeiro e dispara alerta com limite (não spammar: agrupar por totem/10 min).

### 8.3 Produção na cozinha

Imprime pelo browser com QZ Tray (`kitchen-print.js`, `HasAutoPrint`, evento `orders.{company}`). Requer tela do Veddi aberta e pareada. **Risco operacional**: loja com totem e sem PDV aberto não imprime na cozinha. Mitigação: indicador no painel "nenhuma tela de produção conectada" (precisa de heartbeat das telas; hoje não existe: custo extra) **ou** entrega K7 fase 3 (impressão de rede pelo app). Documentar como pré-requisito de instalação.

### 8.4 WhatsApp (E2)

Fora do escopo. O totem não coleta opt-in de WhatsApp, não envia template e `WhatsAppService` continua restrito a `channel=chat`. Se quiserem "avisar quando ficar pronto" no futuro, é o painel de senhas (K8) ou um novo template aprovado com opt-in no totem.

---

## 9. Segurança, privacidade e conformidade

1. **LGPD**: CPF e telefone só com finalidade clara na tela; apagados do estado do totem no reset; retenção do `buyer_data` segue a regra do chat. O consentimento do telefone não vale como opt-in de marketing nem de WhatsApp.
2. **PCI**: nenhum dado de cartão passa pelo totem ou pelo Veddi (a Smart POS cuida). Pix: QR vem da Vindi.
3. **Dados fiscais**: CNPJ da credenciadora e dados do cartão vêm do webhook, já tratados.
4. **Auditoria**: eventos de pareamento, revogação, troca de PIN, mudança de maquininha e formas de pagamento no `PdvAuditLog` (ou log `kiosk`) com `user_id`.

---

## 10. Painel, super admin, operação

Igual à v1, com acréscimos:

- Permissões: `kiosk.manage` (config/pareamento, só `company_admin`), `kiosk.view` (status), `kiosk.receive` (receber no caixa; pode ficar com `orders.update`).
- Tela "Pedidos do totem aguardando caixa" (§4.6).
- Alertas Discord: cobrança sem retorno, aprovada depois de cancelada, totem offline em horário de funcionamento, 3 falhas de impressão seguidas, Pix pago depois do prazo e estornado automaticamente (e falha desse estorno), 5 erros de PIN.
- Comandos: `kiosk:expire-orders` (opcional, mesma lógica do job) e `kiosk:report-offline`.
- `docs/totem.md` (guia de instalação para a equipe) e seção pública em `resources/views/docs.blade.php` quando for ao ar. Atualizar `CLAUDE.md` com a seção "Totem" (regras que não podem quebrar, abaixo).

### Regras que não podem quebrar (para o `CLAUDE.md`)

- preço e total só no servidor; o totem nunca escolhe a maquininha, a filial ou o canal;
- pedido do totem só vai para cozinha/NFC-e/impressão depois de `paid` e uma vez só (`kiosk_released_at`);
- `OrderChannel::isMarketplace()` nunca inclui o totem;
- desistência do cliente nunca dá "não pagou" sozinha: vai para conciliação;
- token do aparelho, PIN, código de pareamento, CPF e telefone nunca vão para log;
- consultas fora de request usam `withoutGlobalScopes()` com `company_id` explícito.

---

## 11. Testes (matriz obrigatória)

**Unit:** `OrderChannel` (`isMarketplace`, `availabilityColumn`, `marketplaceValues` por caso do enum); `NewOrderPlaced::printOnArrival` por canal/status; geração de `pickup_code` (concorrência, virada de dia, 1000+); `CardTerminalPaymentService::payload` com e sem forma.

**Feature:**
- `KioskMultiTenancyTest`: token A não lê cardápio/pedido/impressão da B; totem da filial 1 não vende produto só da 2; maquininha de um totem não aparece no PDV nem em outro totem; totem não vê pedido de outro totem da mesma empresa.
- Pareamento: código expira, uso único, rate limit, 5 erros invalidam, revogação derruba na hora, re-pareamento mata token antigo.
- Pedido: produto sem `available_in_totem` recusado; pausa de produto por filial respeitada; estoque baixa e **restaura** na expiração; cupom revalidado; `CheckoutPriceChanged`; `buyerData` anônimo cria pedido; Order com `customer` virtual funciona em `NewOrderPlaced`.
- Cartão: aprovado → paid + NFC-e enfileirada + cozinha uma vez; recusado → tentativa nova; sem resposta → `needs_review`; desistência → `cancel_requested`; aprovado depois → paid + `needs_review` + pedido segue; webhook duplicado não duplica impressão; documento de outra empresa rejeitado; duas cobranças simultâneas no mesmo totem (uma falha).
- Pix: pago → cozinha dispara uma vez; pago depois do reset → `needs_review` e alerta; expiração só cancela depois de consultar Vindi.
- Caixa: limite de pedidos abertos; `confirmPayment` libera cozinha e NFC-e; expira em 20 min e restaura estoque.
- Regressão: chat, PDV, iFood, 99Food, Keeta não mudam (impressão, aceite, relatórios, fiscal).
- Relatórios: totem fora do filtro "Chat", presente em "Totem", e em itens vendidos.
- Impressão: `print-jobs` com Http fake (202, 409, 5xx), webhook `impressao.falhou` sem tocar o financeiro.

**E2E isolado** (receita da memória "Validação do fluxo do chat"): sqlite forçado, fake ConnectTEF, fake Vindi.

**Bancada K0 (hardware real):** roteiro com cliente leigo em Stone, PagBank, Cielo, Rede L400, Mercado Pago: tempo de ponta a ponta, tela final do comprovante, cancelar no meio, cartão recusado, retirar cartão cedo, cliente sai, tela de menu da adquirente exposta, senha de lojista, Pix na máquina, `formaPagamento` omitida, `comprovante.visualizar=false`, `print-jobs` com texto/ESC/POS/imagem e tamanho máximo.

---

## 12. Módulo pago (reescrito, E1)

**Estado atual:** não há padrão de licença por aparelho em produção. O commit `42109bc9` apagou colunas e telas de cobrança da maquininha; `AddonModulePricing::MODULES` tem `pdv`, `fiscal`, `waiter` (flag booleana em `companies` + preço em config + rótulo na fatura). Maquininha integrada é **gratuita com PDV ativo**.

**Opções para o totem `[A DECIDIR]`:**

| Opção | Como | Prós/contras |
|---|---|---|
| **A. Módulo único, preço fixo** | `MODULES['kiosk'] = ['column'=>'kiosk_module_enabled','config'=>'kiosk.addon_monthly_price','label'=>'Módulo Totem']` | Reusa tudo (`SubscriptionBillingService`, tela de assinatura, proporcional, override). Simples. Não cobra por totem |
| **B. Módulo + valor por totem adicional** | A + `kiosk.extra_price_per_unit` e contagem de `kiosks` ativos acima do 1º na fatura | Alinha com mercado (1º + adicionais da Saipos). Exige estender `extraFor()` e a fatura Asaas (hoje só flags). Maior esforço e risco de cobrança errada; a lição da cobrança dupla da empresa 5 pede testes fortes |
| **C. Grátis com PDV** | Sem módulo | Não monetiza; só se for estratégia de retenção |

**Decidido (30/11/2026): opção A, R$ 199,00/mês por empresa.** `MODULES['kiosk'] = ['column' => 'kiosk_module_enabled', 'config' => 'kiosk.addon_monthly_price', 'default' => 199.00, 'label' => 'Módulo Totem']`, com `KIOSK_ADDON_MONTHLY_PRICE=199.00` no `.env.example`. Cobrança, proporcional, ativação por cartão, cancelamento no próximo vencimento e override no Super Admin seguem o padrão do PDV/Fiscal/Garçom. Como o preço é **por empresa e não por aparelho**, limitar a quantidade de totens: `kiosk.max_per_company` (config + override por empresa no Super Admin). Valor padrão sugerido: **3** `[A CONFIRMAR com você]`, para um lojista não instalar 20 totens por R$ 199. Cobrança por totem adicional (opção B) fica para depois do piloto, com testes fortes de fatura (lição da cobrança dupla da empresa 5).

Regras: gate = `kiosk_module_enabled` **e** `pdv_module_enabled` para cartão (herdado do gate da maquininha, não por regra do totem); Pix e caixa só dependem do módulo do totem. Ao cancelar o módulo: totens vão a `disabled` no próximo vencimento, pedidos em aberto concluem. Override no Super Admin e MRR em `SuperAdmin\Dashboard`/`CompanyCommercialInsights`. Custo do ConnectTEF por máquina ativa **não está no plano atual** (maquininha ficou gratuita): confirmar com o fornecedor antes de fixar preço.

---

## 13. Fases (revisadas)

| Fase | Entrega | Dur. |
|---|---|---|
| **K0** | Bancada hardware (§11) e perguntas ao ConnectTEF/Focus/Vindi (§15). Decide: forma do cartão, impressão, Pix sem CPF | 1 sem (paralelo a K1) |
| **K1** | Migrations; `OrderChannel::Totem` + correção de `isMarketplace` + `availabilityColumn` + testes por caso; `kiosks`, tokens, pareamento, middleware, `KioskMultiTenancyTest`; filtros e relatórios (§7.5); `NewOrderPlaced` | 2 sem |
| **K1.5** | Protótipo clicável das telas (§17.12), revisado com lojista e 5 leigos | 0,5 sem |
| **K2** | Tela do totem (atração → senha, §17), sessão de carrinho no servidor, `KioskOrderService`, `pickup_code`, "pagar no caixa" + fila do operador, `ExpireKioskOrdersJob`, `KioskPaidHandler` | 2,5 sem |
| **K3** | Cartão (payload sem forma, trava por totem, desistência/sem resposta, tentativas), Pix (TTL, pago-depois), fiscal (safety net, filtro) | 2 sem |
| **K4** | Impressão `smartpos` (texto), webhook de impressão, alertas; DANFE/QR na tela | 1 sem |
| **K5** | Módulo pago (opção A), limite por empresa, painel de status, relatório do totem, alertas, docs e `CLAUDE.md` | 1 sem |
| **K6** | Piloto com 2 lojistas | 2 sem |
| **K7** | App "Veddi Totem" (WebView, device owner, ponte de impressão, heartbeat, boot) | 3 sem |
| **K8** | Painel de senhas, canal Reverb, MP Point `SELF_SERVICE`, cobrança por unidade | 2–3 sem |

Até o piloto (K1–K6): **~10,5 semanas** (v1: ~9). Com app nativo: **~13,5**. A diferença vem da fila do operador, do job de expiração, do tratamento do Pix tardio e da revisão de relatórios, que não estavam na v1.

---

## 14. Riscos (v1 + novos)

| Risco | Mitigação |
|---|---|
| Smart POS pouco amigável ao cliente sozinho | K0 por adquirente; lista de combinações aprovadas; driver MP como plano B |
| Pix pago depois do prazo (30 min Vindi × 5 min totem) | TTL menor se a Vindi permitir; pedido do QR vencido é cancelado; pagamento tardio cai no estorno automático existente (`$closed` → `refundPaymentForClosedOrder`); novo QR é pedido novo; alerta `critical`. Risco residual: falha do estorno (conciliação manual) |
| Cliente paga e vai embora (cartão aprovado depois de cancelar) | `needs_review`, pedido segue para cozinha, gerente decide; alerta imediato |
| Estoque/cupom preso por pedido abandonado | `ExpireKioskOrdersJob` + restauração; verificar reversão de cupom |
| Cozinha não imprime (sem QZ aberto) | Pré-requisito documentado; indicador; K7 fase 3 |
| Impressão `smartpos` só texto | Validar em bancada; senha grande na tela |
| Relatórios misturam totem com chat | §7.5 e testes de regressão |
| Tela travada/cliente sai do app | Device owner + lock task (não screen pinning); heartbeat; recarregar página |
| Totem invadido ou roubado | Token por aparelho, revogação, escopo mínimo, PIN no servidor |
| Internet cai | "Fora do ar, peça no caixa"; sem offline no MVP |
| Cobrança por totem errada (E1) | Opção A primeiro; teste forte antes de B |
| Mudança em `NewOrderPlaced` quebra outro canal | Teste por canal/status |

---

## 15. Pendências

**A confirmar com fornecedor/teste (restantes depois da validação de 30/11; detalhes em §16):**
- ConnectTEF (suporte/sandbox, a documentação pública não responde): formato, tamanho e largura do `conteudo.base64` do `print-jobs`; payload de `impressao.falhou`; tempo máximo da operação na máquina e o que acontece se o cliente sair; novo pagamento com operação pendente no mesmo Smart POS (fila ou rejeição); `comprovante.visualizar=false` na Rede L400; resposta das perguntas do FAQ sobre autoatendimento.
- Focus NFe: se o schema aceita `forma_pagamento` `17` (Pix) e o grupo de cartão com `cnpj_credenciadora` (a página lista só `01–05`, `10–13`, `99`; o projeto já envia `17` e `cnpj_credenciadora`). Só o suporte da Focus confirma.
- Vindi/Yapay: duração real do QR Pix; prazo do estorno Pix; documentação (login necessário). Testar em sandbox.
- Gertec SK210 / Elgin MK15: SDK de impressão e recursos de quiosque (documentação atrás de cadastro; datasheet 404).

**A decidir (produto):**
- **Fechadas:** módulo R$ 199,00/mês (opção A); `available_in_totem` = `false`; parcelamento desligado; Pix vencido/pago tarde = mensagem + estorno + novo QR; "Pagar no caixa" ligado por padrão.
- Limite de totens por empresa (sugestão: 3) e validade do QR na tela (sugestão: 5 min, configurável por totem).
- Cupom com limite por cliente no totem: esconder.
- Quem recebe o alerta de cobrança pendente: `company_admin` + `branch_manager`.

---

## 16. Validação dos pontos restantes (30/11/2026)

Resultado de cada item aberto da §15 depois de cruzar código e documentação pública. "Resolvido" = respondido por evidência; "Aberto" = a fonte pública não responde e precisa de teste ou do fornecedor.

### 16.1 ConnectTEF (docs lidas em 30/11/2026: guia, pagamento, impressão, webhooks/retry, erros, changelog)

| Ponto | Resultado |
|---|---|
| `formaPagamento` opcional | **Resolvido**: opcional; valores `credito`, `debito`, `pix`, `voucher`. O totem não omite (§4.2) |
| Formato do `print-jobs` | **Aberto**: só "Base64" (exemplo ASCII, "COMPROVANTE CONNECTTEF" sem quebra de linha); sem tamanho máximo, largura ou formato (texto/ESC-POS/imagem). A intro fala em "comprovantes, imagens e outros conteúdos", sem especificar. Segue a decisão de gerar **texto** e validar em bancada |
| `impressao.falhou` | **Aberto**: sem exemplo; usar `id`, `dados.referencia`, `dados.status`, `dados.resultadoSmartPOS.mensagemOperador` (campos compartilhados dos eventos). Implementar leitura defensiva |
| `pagamento.recusado` | Sem exemplo; mesmos campos. O resolver atual já trata (`declined`), usando `mensagemOperador` |
| Timeout da operação, cliente que sai, fila | **Aberto**: a doc não fala. O "fila" da API é o *card manual para operador* (`modoExecucao=manual`) e a remoção da fila (`/v1/queue-removals`, já usada em `requestCancel`) não pôde ser lida. Vale o plano: nunca tratar sumiço como "não pagou" |
| Pagamento com operação pendente no mesmo terminal | **Aberto** (só título de FAQ). Mantida a trava por totem do §4.2 e um teste de bancada |
| Retentativa de webhook | **Resolvido**: sem retentativa infinita; falha = 4xx/5xx/timeout; reenvio manual pelo portal do parceiro (lista temporária); "o mesmo evento pode chegar mais de uma vez"; deduplicar por `id` e `dados.referencia`; sem garantia de ordem declarada. O `ConnectTefWebhookController` já persiste e enfileira; **requisito novo:** o totem não pode depender de um único webhook (§16.5 "reconciliação ativa") |
| Autoatendimento/totem | **Aberto**: só título de FAQ ("Quais adquirentes devo avaliar para autoatendimento?") sem resposta. Pergunta direta ao ConnectTEF |
| Modelos suportados | **Resolvido**: Stone (Positivo L400/L300, APOS A8, P2, T8), Cielo (L300, N950, LIO On, DX8000, L400), Rede L400, PagSeguro (GPOS780, P2, PAX A930/A50/SK800), GetNet, Cappta, Vero, Sicoob/Sipag, Mercado Pago Point Smart, Clover, Fiserv, Caixa, Sicredi, Bin, Adiq, Pinbank; PicPay, Dock, BRB e C6 "em homologação". Usar como base da lista de homologados do totem, depois do K0 |
| Rede L400 comprovante | **Aberto**: nada na doc; FAQ "Desativar a impressão elimina a tela final de comprovante?" sem resposta |
| Changelog | Só 2 entradas (28/05 e 14/06/2026): API jovem, risco de mudança. Registrar versão do contrato no log do totem |

### 16.2 Vindi/Yapay (Pix) — documentação pública inacessível, validado pelo código

A documentação do Intermediador está atrás de login (`intermediador.yapay.com.br` → signin, `api.` 404, `dev.yapay.com.br` conexão resetada). O que o **código em produção** prova:

| Ponto | Resultado |
|---|---|
| CPF obrigatório no Pix | **Resolvido por decisão de produto + evidência**: o chat exige CPF no online (`HasPaymentFlow:410`). Totem Pix pede CPF (§4.5) |
| E-mail | Resolvido: ausente cai no genérico `cliente{hash}@sememail.veddi.com.br` (`VindiService::resolveCustomerEmail`) |
| Expiração do QR | **Aberto**: `createPixCharge` não envia campo de validade (`payment_method_id=27`, `url_notification`, split). Não há como encurtar o QR por API conhecida; ver §4.5 item 1 |
| Cancelar Pix pendente | **Sem suporte no código**: não existe chamada de cancelamento de transação pendente; só estorno de pago (`PATCH /transactions/cancel` com `refund_amount`, `VindiRefundGateway`). O plano já não depende disso |
| Estorno do Pix pago | **Resolvido o fluxo, aberto o prazo**: `VindiRefundGateway::requestRefund` devolve `succeeded` se o status vier `Cancelada`/`Estornada`, senão `in_progress` até o webhook; falha vira `markFailed` + aviso à empresa; `ProcessRefund` é idempotente (`PaymentRefund` único por pagamento+valor). `markSucceeded` marca pagamento `refunded`, pedido `refunded`, debita carteira e atualiza `company_transactions`. Prazo até o pagador receber: testar em sandbox |
| Pedido cancelado e pago depois | **Resolvido**: `ProcessVindiWebhook` (`$closed`) credita a carteira e chama `refundPaymentForClosedOrder` com `reason=payment_after_cancel`. É o caminho da decisão 4 |
| Duas cobranças pagas no mesmo pedido | **Resolvido**: só alerta `critical` "estornar manualmente" (por isso novo QR = pedido novo) |

### 16.3 Fiscal (Focus NFe) — docs em `doc.focusnfe.com.br`

| Ponto | Resultado |
|---|---|
| Valores de `forma_pagamento` | A página lista `01`, `02`, `03`, `04`, `05`, `10–13`, `99`; **não lista `17` (Pix)**. O projeto já envia `17` para Pix (`FocusNfeService::mapPaymentMethod`); não há, neste levantamento, evidência de NFC-e de Pix autorizada pela SEFAZ (a homologação fiscal de cartão foi validada, a de Pix não consta). **Testar `17` em homologação Focus antes de prometer NFC-e para Pix no totem** |
| Campos de cartão | `tipo_integracao`, `nome_credenciadora`, `bandeira_operadora` (`01` Visa, `02` Master, `03` Amex, `99` Outros), `numero_autorizacao`. O texto cita `cnpj_credenciadora` mas o schema não o lista (o código já comenta isso e o envia mesmo assim; ver commit `77c21873`) |
| Voucher | `10–13` (vales) existe na Focus, mas o código mapeia voucher para `99` (default) e **o `connecttef` não distingue voucher**. Por isso totem não aceita voucher na máquina |
| Pix via máquina | Código converteria em crédito (`FiscalNoteService:111`); bloqueado por design (§4.2) |
| `cpf_destinatario` | Sem descrição de formato na página; NFC-e sem destinatário é o padrão do projeto e nada exige destinatário. Enviar só dígitos validados |
| `valor_troco` | Não aparece na doc; o totem não recebe dinheiro, então não se aplica |
| ECONF | Existe `POST /nfce/{referencia}/econf`; não faz parte do totem |

### 16.4 Código do Veddi (validado)

| Ponto | Resultado |
|---|---|
| Cupom revertido no cancelamento | **Resolvido, sem vazamento**: `Coupon::countedUsages()` exclui usos de pedidos `cancelled`/`refunded`; `hasReachedMaxUses` e `hasReachedMaxUsesForBuyer` usam esse escopo. `cancelBySystem` não precisa reverter nada. (Corrige a dúvida da v1/v2.) Teste de regressão |
| Cupom anônimo | `assertBuyerCanUse` exige telefone de 10–11 dígitos se o cupom tem limite por cliente e não há `customerId`. Regra de §5.3 |
| "Pagar no caixa" no fechamento | **Resolvido**: `confirmDeliveryPayment` reatribui `pdv_cash_session_id` à sessão aberta de **quem confirma** (mesma filial). Se o operador não tem sessão aberta, mantém o valor anterior (nulo no totem): **exigir caixa aberto para confirmar pagamento do totem** |
| Gateway do "pagar no caixa" | `confirmDeliveryPayment` mapeia `payment_method` (`cash`→dinheiro, `credit_card|card`→`card_machine`, `pix`→`pix_manual`). O totem grava `payment_method='cash'` ou, melhor, o operador escolhe a forma ao receber; hoje a tela só confirma. **Ajuste:** tela de recebimento do totem pede a forma (dinheiro/cartão/Pix manual) e passa para `confirmDeliveryPayment` |
| Estorno de pedido do totem | **Resolvido**: o reembolso manual de `Orders\Show` (`initiateRefund`) é independente de canal e usa `getGatewayDriver` (`vindi`, `asaas`, `connecttef`, offline). Estorno de cartão da maquininha usa `ConnectTefRefundGateway` com `dataTransacao` gravada |
| Carteira no cartão integrado | **Resolvido**: o `CardTerminalPaymentResolver` e o `ProcessCardTerminalEvent` não creditam carteira nem criam `company_transactions` (o dinheiro cai na adquirente). Igual ao PDV. O estorno por `markSucceeded` chama `debitForRefund`/atualiza transações: **testar que não debita carteira inexistente** em cartão integrado (hoje o caminho do estorno de cartão já é usado no PDV) |
| Taxa da plataforma no totem | `OrderService` calcula `fee`/`net_value` por `FeeCalculator` para qualquer canal; cartão integrado não passa por `PaymentSplitCalculator`. Decisão a documentar: a taxa do totem em cartão segue o que o PDV faz hoje (confirmar com a regra de cobrança de taxa do PDV) |
| Aceite | Resolvido: totem fora de `whereAwaitingAcceptance`; `waitsForAcceptance()` falso |
| `ProcessCardTerminalEvent` | Dispara `NewOrderPlaced` com `printOnArrival` correto só se o pedido estiver `paid` (guarda nova de §7.2) |

### 16.5 Requisitos novos descobertos nesta rodada

1. **Reconciliação ativa de cobrança de cartão** (webhook sem retentativa infinita e "pode chegar mais de uma vez"): job que, para cobrança do totem `pending` há mais de `payment_wait_seconds`, **marca `needs_review`** (já previsto) e avisa; o ConnectTEF não oferece consulta de cobrança documentada, então a conferência final é manual na máquina/portal. Alerta imediato se o webhook falhar repetidamente (monitor de `card_terminal_events` sem `processed_at`).
2. **Caixa aberto obrigatório** para receber pedido do totem no caixa (sessão para o fechamento).
3. **Forma de recebimento** escolhida pelo operador no "pagar no caixa".
4. **Defesa no resolver** para `formaPagamento` inesperada (Pix/voucher), com bloqueio da emissão automática (§4.2).
5. **Registro da versão do contrato ConnectTEF** e leitura defensiva de eventos sem exemplo (`impressao.falhou`).

### 16.6 Hardware e Android

| Ponto | Resultado |
|---|---|
| Lock task mode | **Resolvido**: só apps permitidos por um DPC (`setLockTaskPackages`); Android 5.0+ em dispositivo totalmente gerenciado; a partir do 9.0 `setLockTaskEnabled(true)` no `startActivity` e `setLockTaskFeatures` (Home, Notificações, Teclado…). Sem DPC, só screen pinning (usuário sai) |
| Provisionamento do device owner | **Resolvido (parcial)**: desenvolvimento = `adb shell dpm set-device-owner pacote/.AdminReceiver` com aparelho sem contas; produção = QR code após *factory reset* (páginas do Google com os extras do QR não foram alcançadas). Alternativas: TestDPC, Android Management API, EMM terceiro. Custo: o app Veddi Totem precisa ser o DPC (ou usar EMM) |
| Iniciar no boot | **Resolvido**: tornar o app a *home app* com `addPersistentPreferredActivity` (`ACTION_MAIN` + `CATEGORY_HOME` + `CATEGORY_DEFAULT`); `RECEIVE_BOOT_COMPLETED` não é citado na página |
| Endurecimento | Restrições `DISALLOW_FACTORY_RESET`, `DISALLOW_SAFE_BOOT`, `DISALLOW_MOUNT_PHYSICAL_MEDIA`, `DISALLOW_ADD_USER`, `DISALLOW_ADJUST_VOLUME`; tela sempre ligada; instalação silenciosa de APK pelo DPC (6.0+); congelar OTA até 90 dias |
| Gertec SK210 | **Aberto**: portal `developer.gertec.com.br` exige cadastro (documentação, SDKs e APIs atrás de login); datasheet 404; plugin Flutter de terceiros (`consys_gertec_plugin`) expõe `printText`, `printQRCode`, `feedPaper`, `cutPaper`, `scanBarcode` e não declara ESC/POS, USB nem recursos de quiosque. Impressão `device` no SK210 usa **API de texto/QR**, não necessariamente bytes ESC/POS: ajustar a ponte (`print(base64)` vira "texto estruturado" no SK210) |
| Elgin MK15 | **Aberto**: lista do site: Android, tela 15,6", impressora 250 mm/s, R$ 5.901,10 (variante Celeron J4125 à parte); nenhum SDK/EMM público encontrado |
| Efeito no plano | K7 passa a depender de cadastro no portal Gertec e de aparelho em mãos antes de estimar. K0 inclui obter o SDK. Navegador quiosque (Fully Kiosk) continua sendo a ponte do piloto, **sem proteção real** contra o cliente sair, então piloto só em ambiente supervisionado ou com o SK210 já em modo quiosque de fábrica `[A CONFIRMAR]` |

### 16.7 O que mudou no plano por causa desta rodada

- §4.5 item 1: `ttlMinutes` não encurta o QR (Vindi não recebe validade).
- §4.5 CPF: **obrigatório no Pix**, seguindo o chat.
- §4.2 NFC-e: defesa para Pix/voucher vindos da máquina.
- §5.3 e §7.3: cupom não precisa de reversão; regra de telefone para cupom com limite.
- §4.6/§7: caixa aberto e forma de recebimento no "pagar no caixa".
- §8.2: impressão `device` no SK210 por API de texto; `smartpos` segue texto.
- §13: K0 inclui SDK Gertec/Elgin e perguntas ao ConnectTEF, Focus e Vindi.

---

## 17. Fluxo de telas e layout do totem

> Acrescentado em 30/11/2026. Base: pesquisa de mercado (CPlug, Saipos, Goomer, PagBank), padrões de acessibilidade (WCAG 2.2, Revised 508/ADA, Lei 13.146/2015) e as skills de revisão de UX, microinterações e design responsivo. Os wireframes são ASCII para revisão de fluxo, não arte final. Valores marcados **(proposta)** são decisão de projeto a validar no K0/K6 com cliente leigo. O que veio de fonte está identificado.

### 17.1 O que o mercado faz (resumo útil para o desenho)

| Fonte | O que mostra | Como entra no Veddi |
|---|---|---|
| **CPlug** (manual "Autoatendimento V2") | Tela inicial configurável: **vídeo ou slide de imagens**, recomendado 960×863 px e até 1 MB; **mensagem de primeira tela** e **mensagem de sucesso** editáveis; "Comer no local" / "Para viagem" ligável ou desligável (a escolha vai para a produção/embalagem); **pop-up de sugestões** ("Que tal completar seu pedido?") ao tocar em finalizar quando o produto tem sugestão; **voucher/cupom** antes do pagamento; pedir **nome**, **CPF/CNPJ na nota** e **número da mesa**, cada um ligável; cores **primária** (botões, destaques) e **secundária** (texto, ícones) por loja; **horário de funcionamento**: fora dele o totem fica na tela inicial e, ao tocar, mostra o horário; pedido em andamento no fechamento pode terminar; **bloqueio de estoque em tempo real** (produto sem estoque não entra no carrinho; opção obrigatória sem estoque bloqueia o produto principal; dois totens disputando a última unidade: o segundo é barrado ao finalizar); "**fixar aplicação**" (quiosque); área administrativa abrindo ao **segurar o logo** + senha de administrador, com histórico de vendas, atualizar dados, dispositivos conectados e exportar logs | Mesma estrutura de telas e as mesmas chaves de configuração por totem (§3.3). Adotamos: tela inicial com mídia, mensagens editáveis, consumo ligável, sugestões, nome/CPF opcionais, cores por empresa, horário, admin por toque longo no logo + PIN |
| **PagBank (PagTotem)** | Jornada de 4 passos: escolhe e põe no carrinho → paga na máquina → pega o comprovante **com o número do pedido** → espera a retirada no balcão. Pagamento por todas as bandeiras, voucher, Pix, QR e aproximação | É o modelo mental do cliente: **senha impressa e retirada no balcão** |
| **Saipos** | Totem de 15,6" (com impressora integrada, cobra por aproximação/Pix) e tablet de 11"; "personalizar escolhas" e pagar sem atendente; a imagem do totem menor mostra uma **sugestão de sobremesa**; cliente do segmento relata ticket médio "até 20%" maior (alegação do fornecedor, sem método) | Dois formatos de tela (§17.8); sugestão de sobremesa/bebida |
| **Goomer** | Mini-totem de **layout em duas colunas** e totem vertical; "Totem Clover" junta maquininha e impressora | Layout de duas colunas (categorias + produtos) como padrão; a maquininha integrada no mesmo aparelho é o cenário ideal |
| **Lacunas da pesquisa** | As fontes **não** descrevem: tempo de inatividade, tela de espera do pagamento, mensagem de recusa, falta de papel, formato da senha, idioma, painel de senhas por tela. O manual da CPlug não traz passo a passo de telas; o fluxo abaixo é **composição nossa** a partir desses blocos | Telas e textos desta seção são **proposta** |

Padrões de acessibilidade que valem como referência (fonte pública lida em 30/11/2026):

- **Alvo de toque (WCAG 2.2):** mínimo AA 24×24 px CSS (critério 2.5.8); AAA **44×44 px** (2.5.5), com recomendação de tamanho maior para controles usados com frequência, difíceis de desfazer, perto da borda e em tarefas sequenciais. Pagamento em totem cumpre os quatro.
- **Alcance (Revised 508, ICT 407.8; ADA 308):** peças operáveis entre **380 mm e 1220 mm** do piso; alcance frontal sobre obstáculo: 1220 mm até 510 mm de profundidade e 1120 mm até 635 mm; espaço para joelhos de 685 mm de altura quando a aproximação é frontal. Para o Brasil a referência técnica é a ABNT NBR 9050, **que não pôde ser consultada**: os valores acima são norte-americanos e servem de piso, não de laudo.
- **Texto (ICT 402.4):** altura de caractere mínima de 4,8 mm (3/16") onde não há ampliação. Contraste: a norma exige apenas "contraste visual"; usar 4,5:1 para texto e 3:1 para componentes (WCAG 1.4.3/1.4.11, conhecimento do projeto, não lido nesta rodada).
- **Tempo (ICT 407.5; WCAG 2.2.6):** quando há resposta com prazo, avisar **visualmente e por som/toque** e permitir pedir mais tempo; avisar a duração da inatividade que causa perda de dados.
- **Sem depender de cor (ICT 410/411)** e **no máximo 3 piscadas por segundo** (ICT 408.3) — vale para a tela de atração animada.
- **Privacidade (ICT 405):** mesma privacidade de entrada e saída; PIN e CPF mascarados.
- **Voz e fone (ICT 402.2):** totens "fechados" devem ter saída de voz por conector padrão. **Não está no MVP** (Brasil: Lei 13.146/2015 art. 55 exige desenho universal em equipamento aberto ao público e art. 62 recibo em formato acessível sob pedido). Registrar como risco e item da Fase K8 (§17.12).
- **Não consultado:** artigo da NN/g sobre quiosque (404). O tamanho físico recomendado do dedo em milímetros não veio de fonte; usar a proposta abaixo.

### 17.2 Princípios de desenho (proposta)

1. **Um objetivo por tela**; no máximo uma ação primária, sempre no mesmo lugar (canto inferior direito em paisagem, base em retrato).
2. **Progresso visível:** faixa de 5 passos no topo do fluxo de compra (Pedido · Revisão · Seus dados · Pagamento · Senha).
3. **Reconhecer em vez de lembrar:** foto grande, preço sempre junto do nome, carrinho sempre visível.
4. **Erro prevenido antes de tratado:** opção obrigatória indica "Escolha 1" e bloqueia o botão com o motivo escrito; produto indisponível some antes.
5. **Nunca prender o cliente:** "Voltar" e "Recomeçar" em todas as telas, exceto na espera do cartão (lá só "Cancelar").
6. **Dado pessoal é opcional e com motivo escrito** ("CPF na nota", "Telefone para avisar o cupom").
7. **Sem hover.** Estados: normal, pressionado, desabilitado, foco (para teclado/leitor USB). Nada depende de passar o dedo por cima.
8. **Cor nunca sozinha:** sucesso com ícone ✓ e texto; erro com ícone ! e texto.

### 17.3 Mapa do fluxo

```mermaid
stateDiagram-v2
    [*] --> Atracao
    Atracao --> Fechado: fora do horário
    Fechado --> Atracao: abre
    Atracao --> Consumo: toque
    Consumo --> Cardapio
    Cardapio --> Produto: toca no produto
    Produto --> Cardapio: adicionar / voltar
    Cardapio --> Sugestoes: Finalizar (há sugestão)
    Cardapio --> Revisao: Finalizar (sem sugestão)
    Sugestoes --> Revisao
    Revisao --> Cardapio: adicionar mais
    Revisao --> Dados
    Dados --> Pagamento
    Pagamento --> EsperaCartao: cartão
    Pagamento --> Pix: Pix (CPF obrigatório)
    Pagamento --> SenhaCaixa: pagar no caixa
    EsperaCartao --> Sucesso: aprovado
    EsperaCartao --> Recusado: recusado / falha
    EsperaCartao --> SemRetorno: sem resposta
    Recusado --> Pagamento: tentar de novo / outra forma
    Pix --> Sucesso: pago
    Pix --> PixExpirado: QR venceu
    PixExpirado --> Pix: novo QR (pedido novo)
    PixExpirado --> Pagamento: outra forma
    SemRetorno --> Atracao: procure um atendente
    SenhaCaixa --> Atracao: 20 s ou toque
    Sucesso --> Atracao: 20 s ou toque
    Cardapio --> Atracao: inatividade (aviso 10 s)
```

Regras de transição que valem em todo o fluxo:

| Regra | Valor |
|---|---|
| Inatividade (Consumo, Cardápio, Produto, Sugestões, Revisão, Dados, Pagamento) | `idle_reset_seconds` (padrão 60). Aviso de 10 s antes (§17.7). Ao zerar, apaga carrinho e dados e volta à Atração; se houver pedido em `awaiting_payment` sem cobrança aberta, ele é cancelado pelo job (§7.3) |
| Espera do cartão | **Não** usa inatividade: usa `payment_wait_seconds` (180) |
| Espera do Pix | `pix_wait_seconds` (300) |
| Sucesso / Senha no caixa | 20 s e volta à Atração (toque também volta) |
| Voltar | Cada tela volta à anterior sem perder o carrinho. Do Pagamento volta à Revisão (o pedido só existe depois que o cliente escolhe a forma) |
| Pedido só nasce no servidor ao escolher a forma de pagamento | Antes disso, só o carrinho da sessão do totem (§5.1) |

### 17.4 Telas (conteúdo, ações, estados e erros)

Textos entre aspas são microcopy proposta (PT-BR, tom direto, verbos de ação). Toda tela tem **barra de topo** (logo da loja à esquerda; "Recomeçar" à direita, menos na Atração, na espera do cartão e no Sucesso) e a **faixa de progresso** nas telas de compra.

**T0 Atração (tela de descanso)**
- Mídia em loop (vídeo ou slides, `kiosks.theme.attract_media`; CPlug sugere 960×863 px, ≤1 MB — usar WebP/MP4 até 3 MB e fallback com banner estático). Sem piscar acima de 3 vezes por segundo.
- Mensagem de boas-vindas editável ("Peça aqui, sem fila"), botão grande **"Toque para começar"** pulsando devagar (1,5 s, só opacidade; desligado com `prefers-reduced-motion`).
- Rodapé: horário de hoje, logo. Toque longo (3 s) no logo abre o **menu administrativo** (§17.6).
- **Estados:** *Fechado* (fora do horário da filial): mídia + "Abrimos às 11h. Volte em breve." sem botão; ao tocar, mostra o horário (comportamento CPlug). *Sem internet / manutenção*: "Fora do ar. Faça seu pedido no caixa." *Sem forma de pagamento apta*: igual a fora do ar.
- Pré-carrega o cardápio (`MenuCache`) enquanto está nesta tela, para a T2 abrir instantânea.

**T1 Consumo**
- Título "Onde você vai comer?". Dois cartões grandes lado a lado: **"Comer aqui"** (ícone mesa) e **"Para levar"** (ícone sacola). Toque seleciona e avança (sem botão Continuar: é escolha única).
- Gravado em `orders.consumption` e impresso na via da cozinha e na senha.
- Desligável (`kiosks.ask_consumption=false`): pula direto à T2 com `here`.

**T2 Cardápio** (tela principal)
- Layout em **duas colunas** (padrão Goomer/mercado): **trilho de categorias** à esquerda (ícone + nome, 1 por linha, rolagem vertical) e **grade de produtos** à direita (3 colunas em 1280 px, 2 em 10", 4 em 15,6" paisagem; retrato: trilho no topo, grade abaixo). **Barra do carrinho** fixa na base: "Meu pedido · 3 itens · R$ 45,90" + **[Finalizar]** (primário).
- Cartão de produto: foto 4:3, nome (até 2 linhas), preço grande; selo "Mais pedido" se configurado. Produto com opção abre a T3; sem opção, o toque no **[+]** adiciona direto (animação de voo até o carrinho, §17.7).
- Produto pausado/sem estoque **não aparece** (`available_in_totem`, `branch_product.available`, `BranchPause`, estoque). Se algum item do carrinho ficar indisponível, o aviso aparece na Revisão (T5) e bloqueia o avanço até remover (comportamento de estoque em tempo real da CPlug).
- Categoria vazia some do trilho. Sem produto algum liberado para o totem: tela de manutenção ("Cardápio indisponível") e alerta ao painel.

**T3 Produto (folha deslizante sobre o cardápio, não troca de tela)**
- Foto grande, nome, descrição curta, preço. Grupos de opção em blocos: título + regra ("Escolha 1 · obrigatório", "Escolha até 3 · opcional") e opções como botões grandes com preço do adicional. Quantidade com **[–] 1 [+]**.
- Botão **[Adicionar · R$ 25,90]** desabilitado, com a causa escrita embaixo ("Falta escolher: Ponto da carne"), até as regras obrigatórias serem atendidas (`CartOptionPricing::assertRequiredGroupsSelected` valida de novo no servidor).
- Observação livre ao produto **desligada no MVP** (exigiria teclado completo; `[A DECIDIR]` depois do piloto).
- Fechar: **[Voltar]** e toque fora da folha.

**T4 Sugestões** (pop-up na tela de Cardápio, uma única vez por pedido)
- Gatilho: ao tocar **[Finalizar]** se existir produto com `suggest_in_totem` que não está no carrinho. Título "Que tal completar seu pedido?" (texto do CPlug), até 3 sugestões em cartões com foto, **[Adicionar]** em cada, e **[Não, obrigado]** (secundário, igual peso visual para não ser enganoso). Não reaparece se o cliente voltar.

**T5 Revisão ("Meu pedido")**
- Lista de itens: foto pequena, nome, opções escolhidas em texto cinza, **[–] qtd [+]** e **[Remover]**. À direita (ou abaixo em retrato): resumo com subtotal, desconto, **total em destaque** e botões **[Continuar]** (primário) e **[Adicionar mais itens]** (secundário).
- **Cupom:** linha "Tem cupom?" aparece só se a empresa tiver cupom ativo e visível ao totem; abre teclado alfanumérico; erros específicos ("Cupom expirado", "Pedido mínimo de R$ 30"). Cupom com limite por cliente exige telefone (T6).
- Total recalculado no servidor (`expectedTotal` e `CheckoutPriceChanged`): se mudar, faixa amarela "O valor mudou. Confira o novo total." com o item afetado marcado.
- Item indisponível: cartão do item cinza com "Acabou" e **[Remover]**; **[Continuar]** desabilitado com o motivo.
- Carrinho vazio: "Seu pedido está vazio" e **[Voltar ao cardápio]**.

**T6 Seus dados (opcional)**
- Título "Quer informar seus dados?". Três campos, cada um ligável por totem (`ask_name`, `ask_cpf`, `ask_phone`), com legenda do motivo:
  - **Nome** — "Para chamarmos você" (teclado alfabético). Vazio → "Totem 042".
  - **CPF na nota** — "Para sair com CPF na nota fiscal" (teclado numérico com máscara, validado no servidor). **Obrigatório só se o cliente escolher Pix** (volta aqui com o foco no CPF).
  - **Telefone** — só aparece se houver cupom com limite por cliente aplicado.
- Botões **[Continuar]** e **[Pular]**. Linha de privacidade: "Usamos seus dados apenas neste pedido e na nota fiscal." Nada é salvo depois do reset (§9).
- Campos usam **teclado virtual do Veddi** (§17.9), nunca o teclado do Android.

**T7 Pagamento**
- Título "Como você quer pagar?" e **total fixo** em destaque. Cartões grandes, só os habilitados:
  - **Cartão** (crédito ou débito) — ícone de cartão.
  - **Pix** — ícone QR.
  - **Pagar no caixa** — "Receba sua senha e pague no balcão".
- **Cartão** abre uma segunda linha: **[Crédito]** · **[Débito]** (sem parcelamento, decisão 3). Toque cria o pedido, a cobrança e vai à T8.
- **Pix** sem CPF informado: vai à T6 com foco no CPF; depois gera o QR (T9).
- **Pagar no caixa:** cria o pedido `payment_on_delivery` e vai à T11b.
- Botão **[Voltar]** para a Revisão. Nenhuma forma disponível: mensagem "No momento só aceitamos pagamento no caixa" ou tela de fora do ar.

**T8 Espera do cartão**
- Título "Siga na maquininha". Ilustração grande indicando **onde fica a maquininha** (figura configurável por totem: "à direita", "abaixo da tela"). Três passos numerados: **1** Aproxime, insira ou passe o cartão · **2** Digite a senha se pedir · **3** Aguarde a confirmação.
- Anel de contagem regressiva com o tempo restante de `payment_wait_seconds`; valor a pagar visível. **[Cancelar]** (único botão, secundário) com confirmação de 1 toque ("Cancelar pagamento?" [Sim, cancelar] [Continuar pagando]).
- Poll de 2 s no pedido. Bip curto quando aprovado.
- **Saídas:** aprovado → T11; recusado → T10; sem resposta no prazo → T10b; cliente cancela → `requestCancel` e volta à Atração (§4.4 item 4). Toque em qualquer outra área não faz nada (o cliente seguinte não interfere).

**T9 Pix**
- Título "Pague com Pix". **QR grande** (lado mínimo 40% da altura útil, ≥ 360 px) com fundo branco e margem; ao lado, os passos: "1 Abra o app do seu banco · 2 Escolha Pix · 3 Escaneie este código". Contagem regressiva em `mm:ss` (`pix_wait_seconds`), total do pedido, **[Pagar com cartão]** e **[Cancelar]**.
- Sem "copia e cola" na tela (impossível colar num totem). Poll de 2 s no pagamento Vindi; aprovado → T11.
- **T9b QR vencido** (§4.5): mensagem "O tempo do QR acabou. Se você já pagou, o valor será devolvido automaticamente." com **[Gerar novo QR]** e **[Pagar de outra forma]**. Se o servidor encontrar o pagamento confirmado, vai direto ao Sucesso sem mostrar o vencimento.

**T10 Recusado / falha**
- Ícone e título "Pagamento não aprovado" + a mensagem da maquininha em texto simples (`terminal_message`, já higienizada, até 120 caracteres). Botões: **[Tentar de novo]** (nova referência; até 3 vezes), **[Pagar com Pix]**, **[Pagar no caixa]** e **[Recomeçar]**. O carrinho é mantido.
- **T10b Sem resposta:** "Não conseguimos confirmar. **Procure um atendente** e informe o código **T1-4F2A**". Fica 30 s e volta à Atração; cobrança vai à conciliação (§4.4 item 5).
- **Maquininha indisponível** (`send_failed`): mesma tela, sem a opção de tentar de novo no cartão.

**T11 Sucesso**
- Fundo da cor primária, ícone ✓ desenhado em 200 ms, **mensagem de sucesso editável** ("Pedido confirmado!").
- **Senha em tamanho gigante** ("042"), com legenda "Sua senha. Retire no balcão quando chamarmos." e linha "Comer aqui" / "Para levar".
- Linha de impressão: "Imprimindo sua senha…" → "Senha impressa ✓"; se falhar ou o modo for `none`: "Anote sua senha ou tire uma foto da tela" (nunca bloqueia a venda).
- Botão **[Novo pedido]** e contagem "Voltando ao início em 20 s". Apaga carrinho e dados na saída.
- **T11b Senha no caixa:** igual, com título "Pague no caixa", senha em destaque e "Informe a senha 042 ao atendente para pagar. Seu pedido só será preparado depois do pagamento." (e impressão da senha, se houver).

**T12 Aviso de inatividade** (sobreposição sobre qualquer tela de compra)
- "Ainda está aí?" com contagem de 10 s e **[Continuar]**; som curto de alerta (alerta visual **e** sonoro, ICT 407.5). Qualquer toque continua. Ao zerar, reset.

### 17.5 Mensagens de erro e vazio (microcopy proposta)

| Situação | Texto | Ação |
|---|---|---|
| Produto acabou durante a compra | "Ops, [nome] acabou. Escolha outro item." | Remover / voltar |
| Opção obrigatória faltando | "Falta escolher: [grupo]" | Botão desabilitado |
| Cupom inválido | Motivo específico do servidor (expirado, mínimo, esgotado) | Tentar outro |
| CPF inválido | "Confira o CPF: precisa ter 11 números." | Corrigir ou Pular |
| Valor mudou | "O valor mudou. Confira o novo total." | Continuar |
| Maquininha indisponível | "A maquininha está indisponível. Pague com Pix ou no caixa." | Outras formas |
| Pix indisponível | "Pix indisponível no momento." | Outras formas |
| Falta de internet | "Estamos sem conexão. Faça seu pedido no caixa." | Reconecta sozinho a cada 5 s |
| Impressora sem papel | Cliente: "Anote sua senha." Operador: alerta no painel e Discord | — |

### 17.6 Menu administrativo (no próprio totem)

- Entrada: **toque longo de 3 s no logo** na Atração → teclado numérico de PIN (6 dígitos, mascarado, validado no servidor; 5 erros bloqueiam 15 min, §6).
- Menu em tela cheia (só depois do PIN): **Status** (conexão, fila de impressão, maquininha ativa, versão), **Recarregar cardápio**, **Testar impressora**, **Testar maquininha** (cobrança de teste de R$ 0,01 `[A CONFIRMAR]` se o ConnectTEF/adquirente permite), **Exportar logs**, **Parear de novo**, **Sair do modo quiosque** (app: só com PIN e confirmação; navegador: fecha o quiosque). Histórico das últimas 10 vendas do totem, **sem dados pessoais** (só senha, hora, valor, forma, status).
- Fecha sozinho em 60 s e volta à Atração. Toda ação grava auditoria (§9).

### 17.7 Microinterações e movimento (skill `micro-interactions`)

| Elemento | Comportamento | Tempo/curva |
|---|---|---|
| Botão (qualquer) | Pressionado: `scale(.97)` e sombra menor; sem hover | 100 ms, ease-out |
| Cartão de produto | Pressionado: realce da borda; abre a folha com slide-up | 200 ms, ease-out |
| Adicionar ao carrinho | A miniatura da foto "voa" até a barra do carrinho; o contador "bate" (escala 1,1) e o total anima | 300 ms, ease-out; contador 200 ms elástico |
| Opção selecionada | Borda grossa na cor primária + ✓ (cor + ícone) | 100 ms |
| Quantidade [–]/[+] | Número troca com leve deslizamento | 100 ms |
| Erro de campo | Tremida de 4 px no campo e mensagem abaixo | 200 ms |
| Sucesso | ✓ desenhado por traço (`stroke-dashoffset`) | 200 ms com atraso de 50 ms |
| Contagem (anel) | Animação contínua linear (progresso, não estado) | contínuo |
| Atração | Botão "Toque para começar" respira (opacidade 0,85↔1) | 1,5 s ease-in-out; sem piscar > 3×/s |
| Carregando >300 ms | Esqueleto do conteúdo; texto "Aguarde…" se passar de 2 s | — |

Regras: nenhuma animação é necessária para entender a tela; respeitar `prefers-reduced-motion` (o app Android repassa a configuração); desabilitado = sem animação e opacidade reduzida; um feedback por vez.

### 17.8 Layout e dimensões

**Formatos de aparelho a suportar (design em unidades relativas, sem px fixos):**

| Formato | Tela | Orientação | Resolução de referência |
|---|---|---|---|
| Mesa/parede pequeno (Gertec SK210 e tablets) | 10–11" | Paisagem | ~1280×800 (referência; resolução do SK210 **não confirmada**) |
| Totem de balcão/chão (Elgin MK15 e similares) | 15,6" | Paisagem ou retrato | 1920×1080 / 1080×1920 |
| Totem vertical grande | 21–27" | Retrato | 1080×1920 |

**Sistema responsivo (skill `responsive-design`):**
- **Mobile-first não se aplica; kiosk-first:** um único documento com `container-type: size` no wrapper de tela; pontos de quebra por **proporção** (`@container (aspect-ratio < 1)` = retrato) e por **largura** (`min-width: 1700px` = 15,6"+). Nada de breakpoints de celular.
- **Unidade base fluida:** `--u: clamp(8px, min(0.8vw, 1.28vh), 14px)`; espaçamento em múltiplos de `--u` (1, 2, 3, 4, 6, 8). Tipografia com `clamp()`.
- Grade de produtos: `grid-template-columns: repeat(auto-fill, minmax(calc(var(--u) * 28), 1fr))` (2–4 colunas conforme a tela).
- Sem rolagem horizontal; rolagem vertical só no trilho de categorias, na grade, na lista da Revisão e na folha do produto, com barra de rolagem larga (≥ 12 px) e **indicador de "há mais"** (gradiente na borda), porque o gesto de rolar não é óbvio em quem usa pouco touch.
- `100vh` fixo no wrapper (`height:100dvh`), `overflow:hidden` no `body`, `overscroll-behavior:none`, `touch-action: manipulation`, zoom desabilitado (`user-scalable=no`; decisão de quiosque, justificada porque o texto já nasce grande), `user-select:none`, menu de contexto bloqueado, `-webkit-tap-highlight-color: transparent`.

**Escala de alvo e texto (proposta; validar no K0/K6 com 10 pessoas leigas):**

| Item | Valor | Racional |
|---|---|---|
| Alvo de toque mínimo | **11 mm ≈ 64 px** a ~149 ppi (10") e ≈ 62 px a ~141 ppi (15,6") | Acima do AAA 44 px da WCAG; maior que o dedo adulto em uso rápido. O valor em mm é regra de projeto, **não** veio de fonte |
| Botão primário | altura ≥ 88 px, largura ≥ 280 px | Ação sequencial e irreversível (WCAG 2.5.5) |
| Espaço entre alvos | ≥ 12 px | Evita toque no vizinho (2.5.8 exige 24 px de círculo sem interseção) |
| Texto essencial (preço, botão, senha, total) | **≥ 36 px** (altura de caractere ≈ 4,8 mm a 149 ppi, que é o mínimo do ICT 402.4) | Referência de legibilidade a ~50 cm |
| Texto corrente | ≥ 28 px; nunca abaixo de 24 px | — |
| Nome do produto / preço | 32 / 36 px bold | — |
| Título de tela | 56 px | — |
| Senha | 200–260 px | Lida de longe |
| Contraste | texto ≥ 4,5:1; componentes e bordas ≥ 3:1 | Cor primária da empresa passa por validação automática: se o texto branco ou preto não atingir 4,5:1, usa o que atingir e avisa o admin |
| Cantos / sombra | raio 20 px; sombra suave; sem texto em imagem | — |
| Fonte | uma família sans (a do app: `Nunito Sans`, `--font-sans` em `resources/css/app.css`), 2 pesos (500 e 700) | Menos peso de carga e boa leitura |

**Zonas e alcance (proposta, a partir das faixas 380–1220 mm das normas citadas):**
- Em aparelho **vertical ≥ 21"** todas as ações interativas ficam nos **60% inferiores da tela**; o topo só tem logo e progresso (informação). Um botão **"Acessibilidade"** (ícone, canto superior) liga o **modo baixo**: a interface inteira se comprime para a metade inferior (`transform` com ancoragem na base) e reduz a densidade. Registrar a altura de instalação no manual: **centro do alvo mais baixo ≥ 380 mm e mais alto ≤ 1220 mm do piso**, com 685 mm livres sob a mesa se houver aproximação frontal. No Brasil, conferir com a NBR 9050 antes do piloto.
- Barra do carrinho e botões primários ficam na **borda inferior** (mais perto da mão).

### 17.9 Wireframes (paisagem 1280×800, depois retrato)

**T0 Atração**
```
┌────────────────────────────────────────────────────────────────────────────┐
│                                                                            │
│                  [  VÍDEO / SLIDES EM LOOP  (tela cheia)  ]                │
│                                                                            │
│                       Peça aqui, sem fila                                  │
│                                                                            │
│                ┌────────────────────────────────────┐                      │
│                │         TOQUE PARA COMEÇAR         │                      │
│                └────────────────────────────────────┘                      │
│                                                                            │
│  Hoje: 11h às 23h                                          [LOGO] ← 3 s    │
└────────────────────────────────────────────────────────────────────────────┘
```

**T1 Consumo**
```
┌────────────────────────────────────────────────────────────────────────────┐
│ [LOGO]                                                         Recomeçar   │
│                         Onde você vai comer?                               │
│        ┌─────────────────────────┐      ┌─────────────────────────┐        │
│        │          🍽              │      │           🛍             │        │
│        │       COMER AQUI        │      │        PARA LEVAR       │        │
│        └─────────────────────────┘      └─────────────────────────┘        │
└────────────────────────────────────────────────────────────────────────────┘
```

**T2 Cardápio (2 colunas)**
```
┌────────────────────────────────────────────────────────────────────────────┐
│ [LOGO]   Pedido ● Revisão ○ Dados ○ Pagamento ○ Senha ○       Recomeçar    │
├───────────────┬────────────────────────────────────────────────────────────┤
│ ▌Lanches      │ ┌──────────┐  ┌──────────┐  ┌──────────┐                   │
│  Bebidas      │ │  [foto]  │  │  [foto]  │  │  [foto]  │                   │
│  Porções      │ │ X-Burger │  │ X-Bacon  │  │ Veggie   │                   │
│  Sobremesas   │ │ R$ 25,90 │  │ R$ 29,90 │  │ R$ 27,90 │                   │
│  Combos       │ │      [+] │  │      [+] │  │      [+] │                   │
│               │ └──────────┘  └──────────┘  └──────────┘                   │
│  (rola ↓)     │ ┌──────────┐  ┌──────────┐  ┌──────────┐      (rola ↓)      │
├───────────────┴────────────────────────────────────────────────────────────┤
│ 🛒 Meu pedido · 3 itens · R$ 45,90                       [   FINALIZAR   ] │
└────────────────────────────────────────────────────────────────────────────┘
```

**T3 Produto (folha sobre o cardápio)**
```
┌────────────────────────────────────────────────────────────────────────────┐
│ ░░░░░░░░░░░░░░░░░░░░░░░░ cardápio escurecido ░░░░░░░░░░░░░░░░░░░░░░░░░░░░ │
│ ┌────────────────────────────────────────────────────────────────────────┐ │
│ │ [foto grande]      X-Burger                                  [Voltar] │ │
│ │                    Pão, burger 160 g, queijo, alface    R$ 25,90      │ │
│ │                    Ponto da carne · Escolha 1 · obrigatório           │ │
│ │                    ( ) Mal passado  (●) Ao ponto  ( ) Bem passado     │ │
│ │                    Adicionais · até 3 · opcional                      │ │
│ │                    [ ] Bacon +R$ 5,00   [ ] Ovo +R$ 3,00              │ │
│ │                    [ – ]  1  [ + ]      [ ADICIONAR · R$ 25,90 ]     │ │
│ └────────────────────────────────────────────────────────────────────────┘ │
└────────────────────────────────────────────────────────────────────────────┘
```

**T4 Sugestões**
```
┌────────────────────────────────────────────────────────────────────────────┐
│               Que tal completar seu pedido?                                │
│   ┌────────┐ ┌────────┐ ┌────────┐                                         │
│   │ [foto] │ │ [foto] │ │ [foto] │                                         │
│   │ Refri  │ │ Batata │ │ Sorvete│                                         │
│   │ [ADIC.]│ │ [ADIC.]│ │ [ADIC.]│                                         │
│   └────────┘ └────────┘ └────────┘                                         │
│                                        [Não, obrigado]                     │
└────────────────────────────────────────────────────────────────────────────┘
```

**T5 Revisão**
```
┌────────────────────────────────────────────────────────────────────────────┐
│ [LOGO]   Pedido ○ Revisão ● Dados ○ Pagamento ○ Senha ○       Recomeçar    │
├──────────────────────────────────────────────┬─────────────────────────────┤
│ [f] X-Burger · Ao ponto + Bacon              │ Subtotal        R$ 45,90    │
│     [–] 1 [+]                  R$ 30,90 [x]  │ Cupom (BEMVINDO) –R$ 4,59   │
│ [f] Refrigerante 350 ml                      │ ─────────────────────────   │
│     [–] 1 [+]                  R$ 7,00  [x]  │ TOTAL           R$ 41,31    │
│ [f] Batata média                             │                             │
│     [–] 1 [+]                  R$ 8,00  [x]  │ Tem cupom? [ digitar ]      │
│                                              │ [   CONTINUAR   ]           │
│ [ + Adicionar mais itens ]                   │ [ Adicionar mais itens ]    │
└──────────────────────────────────────────────┴─────────────────────────────┘
```

**T6 Seus dados**
```
┌────────────────────────────────────────────────────────────────────────────┐
│ Quer informar seus dados?                                                  │
│ Nome (para chamarmos você)         [ Maria_______________ ]                │
│ CPF na nota (opcional)             [ 123.456.789-0_ ]                      │
│ ┌──────────── teclado virtual (alfabético ou numérico) ──────────────────┐ │
│ │  1  2  3   ·  q w e r t y u i o p  ·  ...               [ ⌫ ] [ OK ]   │ │
│ └────────────────────────────────────────────────────────────────────────┘ │
│ Usamos seus dados só neste pedido e na nota.        [Pular] [ CONTINUAR ]  │
└────────────────────────────────────────────────────────────────────────────┘
```

**T7 Pagamento**
```
┌────────────────────────────────────────────────────────────────────────────┐
│ [LOGO]   Pedido ○ Revisão ○ Dados ○ Pagamento ● Senha ○       Voltar       │
│                       Como você quer pagar?          TOTAL  R$ 41,31       │
│  ┌───────────────────┐   ┌───────────────────┐   ┌───────────────────┐     │
│  │        💳          │   │        ▦ QR        │   │        🧾          │     │
│  │      CARTÃO       │   │        PIX         │   │ PAGAR NO CAIXA    │     │
│  └───────────────────┘   └───────────────────┘   └───────────────────┘     │
│   (ao tocar Cartão: [ CRÉDITO ] [ DÉBITO ])                                │
└────────────────────────────────────────────────────────────────────────────┘
```

**T8 Espera do cartão**
```
┌────────────────────────────────────────────────────────────────────────────┐
│                         Siga na maquininha                                 │
│        ┌──────────────────────┐         ① Aproxime, insira ou passe o     │
│        │  [ilustração: seta   │            cartão                          │
│        │   para a maquininha] │         ② Digite a senha se pedir          │
│        └──────────────────────┘         ③ Aguarde a confirmação            │
│            ( ◔ 2:41 )        Valor: R$ 41,31                               │
│                                                    [   Cancelar   ]        │
└────────────────────────────────────────────────────────────────────────────┘
```

**T9 Pix**
```
┌────────────────────────────────────────────────────────────────────────────┐
│                           Pague com Pix                                    │
│    ┌──────────────────┐       ① Abra o app do seu banco                    │
│    │   ▓▓ QR CODE ▓▓  │       ② Escolha Pix                                │
│    │   (≥ 360 px)     │       ③ Escaneie este código                       │
│    └──────────────────┘       Valor R$ 41,31      ( ◔ 4:12 )               │
│                                [ Pagar com cartão ]   [ Cancelar ]         │
└────────────────────────────────────────────────────────────────────────────┘
```

**T11 Sucesso**
```
┌────────────────────────────────────────────────────────────────────────────┐
│                       ✓  Pedido confirmado!                                │
│                                                                            │
│                              SUA SENHA                                     │
│                               0 4 2                                        │
│                      Comer aqui · Retire no balcão                         │
│                      Imprimindo sua senha…  /  Anote sua senha             │
│                  [  NOVO PEDIDO  ]            Voltando em 20 s             │
└────────────────────────────────────────────────────────────────────────────┘
```

**T2 em retrato (1080×1920)** — o trilho de categorias vira faixa horizontal no topo, a grade usa 2 colunas, a barra do carrinho fica na borda inferior (zona de alcance), e todo botão de ação está nos 60% inferiores.
```
┌──────────────────────────┐
│ [LOGO]         Recomeçar │  ← só informação (zona alta)
│ Lanches Bebidas Porções ▸│  ← faixa de categorias (rola →)
├──────────────────────────┤
│ ┌────────┐  ┌────────┐   │
│ │ [foto] │  │ [foto] │   │
│ │ X-Burg.│  │ X-Bacon│   │
│ │ 25,90 +│  │ 29,90 +│   │
│ └────────┘  └────────┘   │
│ ┌────────┐  ┌────────┐   │  ← ações interativas nos 60% inferiores
│ │  ...   │  │  ...   │   │
│ └────────┘  └────────┘   │
├──────────────────────────┤
│ 🛒 3 itens R$ 45,90 [FINALIZAR] │
└──────────────────────────┘
```

### 17.10 Implementação no Veddi (como isso vira código)

- **Rotas** `/totem/*` (§6), layout próprio `resources/views/layouts/kiosk.blade.php` (sem Flux nem sidebar), Tailwind 4 com tokens por CSS variables injetadas do `kiosks.theme` e da empresa: `--k-primary`, `--k-on-primary` (calculada para contraste), `--k-secondary`, `--k-radius`, `--k-u`.
- **Componentes Livewire** (`app/Livewire/Kiosk`): `Attract`, `ConsumptionPicker`, `Menu` (+ `ProductSheet`), `Suggestions`, `Cart`, `Identify`, `PaymentChoice`, `CardWait`, `PixWait`, `Result`, `AdminSheet`. Um componente raiz `KioskApp` orquestra o passo atual (`step`), lê/grava a **sessão de totem no servidor** e delega ao `KioskOrderService`. Componentes compartilhados em Blade: `<x-kiosk.button>`, `<x-kiosk.card>`, `<x-kiosk.progress>`, `<x-kiosk.keyboard>`, `<x-kiosk.countdown>`.
- **Teclado virtual** (Alpine, sem dependência): modos `numeric` e `alpha` (QWERTY de 3 linhas), máscara de CPF, **nenhum `<input>` focável pelo teclado do sistema** (`inputmode="none"`, `readonly` e foco por JS), para o Android não abrir o IME nem expor configurações. Mascarar PIN.
- **Inatividade:** Alpine `idleGuard` (eventos `pointerdown`/`touchstart` zeram o relógio); aviso em `idle_reset_seconds - 10`; ao zerar chama `$wire.resetSession()` e limpa estado local.
- **Atualização:** `wire:poll.2s` **somente** em T8 e T9 (e `wire:poll.60s` para o heartbeat de configuração); nunca poll em telas de navegação. `#[Locked]` em `kioskId`, `orderId`, `paymentId`, `step`; ações validam o passo no servidor (não se avança sem passar pela Revisão).
- **Imagens:** miniaturas WebP já dimensionadas por uso (grade 480 px, folha 960 px, atração 1280); `loading="lazy"` com reserva de espaço (`aspect-ratio`) para não saltar o layout; pré-carregar categorias vizinhas.
- **Som:** três sons curtos (toque opcional desligado, aprovado, alerta de inatividade) com volume do totem configurável; sem som de fundo.
- **Idioma:** pt-BR no MVP; textos em arquivo de tradução (`lang/pt_BR/kiosk.php`) para permitir EN/ES depois (`[A DECIDIR]`).
- **Config por totem** (§3.3 + esta seção): `ask_consumption`, `ask_name`, `ask_cpf`, `ask_phone`, `show_suggestions`, `show_coupon`, `welcome_message`, `success_message`, `attract_media`, `terminal_hint` (onde está a maquininha), `sound_volume`, `accessibility_mode_enabled`. Todos com padrão seguro e pré-visualização no painel.

### 17.11 Testes de fluxo e de interface (acrescentar à §11)

- **E2E (Playwright, skill `playwright`)** nos três tamanhos (1280×800, 1920×1080, 1080×1920): caminho feliz com cartão fake, Pix fake e caixa; recusa → tentar de novo; QR vencido → novo QR; cancelamento na espera; reset por inatividade (apaga carrinho/CPF); produto some durante a compra; valor muda; cupom válido/inválido; fora do horário; sem internet.
- **Auditoria automática de alvo:** script que percorre cada tela e falha se algum elemento interativo tiver menos de 64 px de lado ou menos de 12 px de distância do vizinho; checagem de contraste do tema da empresa.
- **Acessibilidade:** axe nas telas principais; navegação por teclado/leitor USB (foco visível e ordem lógica); verificação de que nenhuma animação passa de 3 piscadas por segundo e de que `prefers-reduced-motion` desliga os movimentos.
- **Teste de usabilidade (K6):** 10 pessoas leigas, tarefas "pedir um lanche com bebida e pagar no cartão", "pagar com Pix", "trocar um item", medindo tempo total, toques errados, pedidos de ajuda e abandono; meta inicial (proposta): ≥ 90% concluem sozinhos e mediana < 2 min.

### 17.12 Fases e pendências desta seção

- **K1.5 (novo, 0,5 semana):** protótipo clicável (HTML estático, sem backend) das telas T0–T12, revisado com o lojista e com 5 pessoas leigas **antes** de construir o K2. Reduz retrabalho na tela mais cara do projeto.
- **K2** passa a incluir o layout `kiosk`, os componentes, o teclado virtual e o `idleGuard`; **K6** inclui o teste de usabilidade de §17.11. O custo do K2 sobe cerca de **0,5 semana** (total até o piloto ~11 semanas).
- **K8:** modo baixo de acessibilidade avançado, saída de voz por conector (ICT 402) e idiomas EN/ES.
- **A confirmar:** resolução real do SK210 e do MK15; altura de instalação segundo a ABNT NBR 9050; se o ConnectTEF/adquirente permite cobrança de teste de R$ 0,01 pelo menu administrativo; largura de papel e formato da senha impressa (§8).
- **A decidir:** observação livre por produto (desligada no MVP); idiomas; se o totem mostra "Mais pedido"; se a tela de atração toca som.

---

## 18. Validação do protótipo, white label e formatos maiores (30/11/2026)

Resultado da segunda rodada: protótipo clicável com 4 formatos, tema vindo das configurações da empresa, fluxo "continuar comprando" e auditor automático. Ferramentas usadas: skills `ui-ux-design-review`, `web-design-guidelines` (regras da Vercel, lidas em 30/11/2026), `responsive-design`, `micro-interactions` e `playwright` (Chromium headless). O protótipo e os scripts de teste ficam fora do repositório (scratchpad); o auditor roda dentro da página (botões "Validar esta tela" e "Validar todas as telas deste formato").

### 18.1 Fonte e texto: bate com o sistema?

| Ponto | Sistema (código) | Protótipo v1 | Corrigido |
|---|---|---|---|
| Família | `--font-sans: 'Nunito Sans', 'Avenir LT Pro', 'Avenir', ui-sans-serif, system-ui, sans-serif…` em `resources/css/app.css:13`; o chat (`layouts/chat.blade.php`) usa `font-sans` no `<body>` | **Bricolage Grotesque** nos títulos (fora do sistema) | Só **Nunito Sans**. Medido no navegador: 1 família em todo o totem |
| Pesos | O chat carrega `nunito-sans:300,400,500,600,700` (e `montserrat`) em `fonts.bunny.net` | Peso **800** (não carregado: sintetizado pelo navegador) | Só **600 e 700**. O auditor reprova qualquer peso fora de 300–700 (pegou o `<b>` padrão, que dava 900) |
| Fonte secundária | `--font-secondary: 'Gotham Book', 'Gotham', 'Montserrat'…` só no admin (rótulos e botões do painel) | — | **Não usar** no totem, que é público como o chat |
| Hospedagem | bunny.net no chat | Google Fonts (limite do artefato) | No Laravel, reaproveitar o mesmo `<link>` do chat (`preconnect` + `fonts.bunny.net`), com `display=swap`, ou hospedar localmente para o totem funcionar sem internet externa |
| Idioma e tom | Chat em pt-BR, verbos diretos | — | pt-BR, reticências com o caractere `…`, números como numerais, sem "Continuar" genérico (ver 18.3) |
| Tamanhos | Chat usa texto de 14–16 px (tela de celular) | — | **Mínimo 24 px** no totem (regra de projeto, §17.8), pois o cliente está a ~50 cm de uma tela de 10"+ |

### 18.2 White label: o que vem da empresa e o que é do totem

As seis colunas de cor, `name`, `tagline` e `logo_path` **já existem** em `companies` (schema `2026_03_26_000001_create_schema`: defaults `#5c347f`, `#19273c`, `#5c347f`, `#e36831`, `#D97706`, `#cad1d8`; validação `^#[0-9A-Fa-f]{6}$` em `Admin/Settings/CompanySettings`; logo em S3 via `Company::logo_url`). O componente `company-theme` já injeta essas cores como variáveis CSS no chat (`--mc-red`, `--mc-red-dark`, `--mc-red-light`, `--mc-gold`, `--mc-gold-light`, `--mc-cream`). O totem faz o mesmo: **não cria cadastro de marca novo**.

| Token do totem | Fonte | Uso |
|---|---|---|
| `--k-primary` | `companies.primary_color` | Botões principais, ícone de adicionar, fundo da tela de sucesso |
| `--k-on-primary` | **calculado** (branco ou `#111`, o de maior contraste) | Texto sobre a cor primária |
| `--k-ink` | `companies.primary_color_dark` | Textos, barra do carrinho, tela de atração |
| `--k-ink-soft` | `primary_color_dark` misturado 22% com branco | Texto secundário |
| `--k-hi` / `--k-hi-on` | `companies.secondary_color` / calculado | Contador do carrinho, anel de foco |
| `--k-bg`, `--k-rail`, `--k-line` | `companies.accent_color` misturado com branco/preto | Fundo, coluna de categorias, bordas decorativas |
| `--k-edge` | **calculado**: `primary_color_dark` clareado até **3,3:1** contra o fundo | Borda de campos e opções (identificam o controle; WCAG 1.4.11 pede 3:1) |
| `name`, `logo_path` | `companies.name`, `companies.logo_url` | Barra superior e atração (sem logo: inicial do nome sobre a cor primária) |
| `tagline` | `companies.tagline` | Subtítulo da atração |
| `primary_color_light`, `secondary_color_light` | — | **Não usadas** no totem |

**O que é só do totem** (novas colunas/JSON em `kiosks`, com padrão herdado da empresa): `welcome_message`, `success_message`, `after_add` (`confirm` ou `snack`), `menu_layout` (`rail` ou `tabs`), `columns` (`auto`, 2 a 5), `corner_style` (`soft`, `sharp`, `round`), `ui_scale` (0,8 a 1,4), `low_mode`, `mount_bottom_cm`, mais as chaves já previstas (`ask_*`, formas de pagamento, tempos).

**Regras de segurança do tema:**
- Toda cor passa por validação de contraste **no salvamento** da tela de configuração do totem (as 7 verificações listadas no painel do protótipo: texto sobre primária, texto sobre fundo, texto secundário, texto sobre categorias, branco sobre a cor escura, contador, borda dos campos). Reprovou: aviso com a razão e sugestão automática (texto branco ou preto; borda mais escura). A empresa **pode** ter uma cor de marca ruim, mas o totem nunca renderiza ilegível.
- **Testado com 3 empresas** (defaults do Veddi em roxo/azul, "Pizzaria Napoli" vermelho/verde, "Café Aurora" verde-azulado/dourado): após o ajuste da borda, nenhuma reprovou os 7 testes. O defeito achado: a borda derivada do `accent_color` dava **1,7 a 1,9:1**, abaixo do mínimo; por isso `--k-edge` passou a ser calculada.
- A cor não é injetada como estilo livre do usuário: validar `^#[0-9A-Fa-f]{6}$` no servidor (já existe) e só então escrever as variáveis; nenhum HTML vindo da empresa.
- O logo vem de `logo_url` (S3). No totem, **cachear** o logo no aparelho (o totem não deve falhar sem internet por causa de imagem).

### 18.3 Fluxo logo depois de adicionar ao carrinho

Problema encontrado no protótipo v1: ao tocar em adicionar, a folha fechava e só o contador da barra mudava. Cliente não sabia se deu certo, e não havia caminho óbvio para continuar ou fechar o pedido. Nova regra (configurável em `kiosks.after_add`):

| Origem da adição | `after_add = confirm` (padrão) | `after_add = snack` |
|---|---|---|
| Produto com opções (folha) | Diálogo **"Adicionado ao pedido"** com `2× Refrigerante lata` e as opções, o resumo `Seu pedido: 3 itens · R$ 19,50` e os botões **[Continuar comprando]** (primário), **[Ver meu pedido]** e **[Desfazer]** | Faixa fixa acima da barra do carrinho: `✓ Refrigerante lata adicionado` + [Desfazer] + [Ver pedido], some em 5 s |
| Produto sem opções (toque no +) | Sempre a faixa com [Desfazer] e [Ver pedido] (um diálogo a cada refrigerante seria tap demais) | Igual |
| Sugestões (pop-up) | Adiciona e mantém o pop-up para escolher mais de um | Igual |

Garantias validadas em teste (17 verificações, todas passaram):
- **[Continuar comprando]** volta ao cardápio **na mesma categoria** e com a rolagem preservada (testado: Bebidas continua selecionada).
- O cartão do produto passa a mostrar **"2 no pedido"** (reconhecimento, não memória).
- **[Desfazer]** desfaz só a última adição (quantidade e linha), no diálogo e na faixa.
- A barra do carrinho tem duas áreas: tocar em **"Meu pedido · R$ …"** abre a revisão; **[Finalizar pedido]** passa pelas sugestões (uma vez) e depois pela revisão.
- Na revisão, o botão **[+ Continuar comprando]** (antes "Adicionar mais itens") volta ao cardápio com a categoria preservada. Mesmo termo nas três telas.
- As sugestões **não reaparecem** depois de dispensadas na mesma sessão.
- A faixa deixou de ser sobreposta: ocupa espaço entre a grade e a barra do carrinho, para **não cobrir produtos** que o cliente quer tocar (o auditor achou 3 sobreposições com a versão flutuante).

Rótulos mais específicos (regra "não usar Continuar genérico", Vercel): Revisão → **[Seguir para seus dados]**; Dados → **[Ir para o pagamento]**; Pagamento por cartão → **[Crédito à vista]** / **[Débito]**; espera → **[Cancelar pagamento]**; aviso de inatividade → **[Continuar pedido]**.

### 18.4 Formatos maiores

Quatro formatos validados: **10″ paisagem 1280×800**, **15,6″ paisagem 1920×1080**, **10″ retrato 800×1280** e **27″ retrato alto 1080×1920**. Mais **escala da interface** de 0,8× a 1,4× (divide a resolução lógica: 1,4× num painel 1920×1080 renderiza como 1371×771, com tudo maior).

Como o layout se adapta (sem breakpoints de celular):
- Grade de produtos: `repeat(auto-fill, minmax(300px, 1fr))` (3 colunas em 1280, 5 em 1920, 2 em 800, 3 em 1080), ou número fixo de colunas por configuração.
- Telas grandes (`xl`: lado maior ≥ 1700 px): coluna de categorias 300 px, resumo 480 px, folha de produto e pop-ups centralizados com largura máxima (1240 e 1400 px), botões de pagamento maiores, QR de 460 px, senha de 300 px, teclado com teclas de até 130 px.
- Retrato: categorias viram faixa horizontal; resumo da revisão passa para baixo; botões de pagamento em coluna; etapas viram **"Passo 3 de 5 · Seus dados"** quando a largura é menor que 1200 px (as 5 pílulas empurravam o nome da loja para "Mi…" no retrato alto).
- **Modo baixo** (só retrato alto): o conteúdo ocupa os 66% inferiores da tela e o topo vira uma faixa informativa. Tudo que se toca fica ao alcance de quem está sentado ou de baixa estatura.
- **Altura de instalação configurável**: o auditor converte a posição de cada controle em centímetros do piso (diagonal e proporção do painel + `mount_bottom_cm`) e reprova controle acima de **122 cm** ou abaixo de **38 cm** (faixa das normas lidas no §17.1; a NBR 9050 segue não consultada). Padrões do protótipo: 100 cm (paisagem 10″), 90 cm (15,6″), 100 cm (retrato 10″), **55 cm (retrato 27″ de chão)**. No 27″ de chão, o controle mais alto fica a 1,15 m; por isso o retrato alto **não** deve ser instalado com a base acima de ~60 cm sem o modo baixo.

### 18.5 Resultado da auditoria automática

Auditor embutido (executado no Chromium com Playwright) em **22 telas × 4 formatos = 88 combinações**, mais **10 cenários de configuração** (empresas Napoli e Café, modo baixo, abas e 2 colunas com cantos retos, escala 0,8× e 1,4×, aviso rápido, 5 colunas). Critérios:

| Critério | Regra | Origem |
|---|---|---|
| Alvo de toque | ≥ 64 px nos dois lados | Proposta (§17.8); WCAG 2.5.5 pede 44 |
| Espaço entre alvos | ≥ 12 px (retângulos recortados pela área de rolagem) | WCAG 2.5.8 (spacing) |
| Texto | ≥ 24 px, família Nunito Sans, peso 300–700 | Proposta + fonte do sistema |
| Contraste do texto | ≥ 4,5:1 (erro abaixo de 3:1; aviso entre 3 e 4,5) | WCAG 1.4.3 |
| Texto cortado e fora da tela | sem corte nem extrapolação | — |
| Alcance | controles entre 38 e 122 cm do piso | ICT 407.8 / ADA 308 |
| Cores da empresa | 7 pares de contraste | WCAG 1.4.3 e 1.4.11 |

Defeitos achados e corrigidos (todos pelo auditor ou pelo olhar nos screenshots):
1. Peso 800 e família fora do sistema (18.1).
2. Categorias a 8 px entre si (mínimo 12); teclas a 11,9 px.
3. Logo da atração com alvo de 56 px; teclado do retrato 10″ com tecla de 63,7 px; contadores `qty` de 60 px (agora 68).
4. Faixa de "adicionado" sobrepondo produtos (agora no fluxo da tela).
5. Texto longo cortando o nome em `.nm` e `.op` da revisão (`overflow-wrap:anywhere`) e legenda "Maquininha à direita" fora da caixa tracejada.
6. **Só visíveis nos screenshots, não no auditor:** teclado do retrato 27″ saindo da tela (as teclas passavam de 1080 px; agora flexíveis com `flex:1 1 0`), nome da loja truncado ("Mi…"), cartões de 2 colunas com foto altura excessiva (proporção 16:9 nesse caso), formulário de dados sem espaço em telas de 771 px de altura (agora rola e mantém o campo em foco visível).
7. Borda de campos com 1,7–1,9:1 (18.2).

**Resultado final: 0 erros nas 88 combinações e nos 10 cenários**; 17 de 17 verificações do fluxo "adicionar ao carrinho"; 0 erros de JavaScript.

**O que o auditor não cobre (continua para o K6, com aparelho real):** nitidez e brilho da tela sob luz forte, toque com dedo molhado ou luva, tempo real de resposta, impressora e maquininha reais, leitor de tela e voz (fora do MVP, §17.1), e a conferência da altura de instalação com a NBR 9050.

### 18.6 Regras da Vercel (Web Interface Guidelines) aplicadas

Lidas em `raw.githubusercontent.com/vercel-labs/web-interface-guidelines`. As regras são para web em inglês; adotadas as que servem a um totem, e registradas as exceções:

| Regra | Situação |
|---|---|
| Botões com `<button>`, nada de `div` com clique | Atendido; campos de texto são `<input readonly inputmode="none">` com `<label for>` (v1 usava `div`) |
| Ícone sozinho com `aria-label`; decorativos com `aria-hidden` | Atendido (botões de quantidade, remover, apagar, fotos e SVGs) |
| Atualização assíncrona com `aria-live` | Atendido (`role="status"` na faixa, motivo do botão desabilitado, erros com `role="alert"`) |
| Foco visível (`:focus-visible`) | Atendido (anel de 4 px na cor de destaque; útil para teclado e leitor USB) |
| Sem `transition: all`; só `transform` e `opacity`; respeita `prefers-reduced-motion` | Atendido (verificado: teste de fluxo roda com movimento reduzido) |
| `touch-action: manipulation`, `overscroll-behavior: contain` em modais e listas | Atendido |
| Reticências com `…`, numerais, tom ativo | Atendido |
| Placeholder com exemplo e `…`; `autocomplete="off"` e `spellcheck="false"` em campos que não são de login | Atendido |
| **Zoom desabilitado é anti-padrão** | **Exceção consciente** no totem (quiosque: o texto já nasce ≥ 24 px e pinça atrapalharia o cliente seguinte). Registrar no plano |
| Título e botões em "Title Case" | **Não adotada**: regra do inglês; mantemos a caixa de frase do português |
| "Não usar rótulos genéricos como Continuar" | Adotada (18.3) |
| Lista com mais de 50 itens deve virtualizar; imagens com largura e altura explícitas, `lazy` | Aplicável ao cardápio real: reservar espaço com `aspect-ratio` e carregar miniaturas WebP dimensionadas (§17.10) |

### 18.7 Mudanças no restante do plano

- **§17.4 T2/T3/T5:** atualizadas para o fluxo 18.3 (confirmação, faixa, "N no pedido", barra do carrinho com duas áreas, "+ Continuar comprando").
- **§17.8:** formatos acrescentados (15,6″ paisagem 1920×1080 e retrato 27″ 1080×1920 como alvos), escala da interface, modo baixo configurável e altura de instalação.
- **§17.10:** tema via CSS variables **lidas de `companies`** (não de `kiosks.theme`); `kiosks.theme` guarda só sobrescritas opcionais. Fonte `Nunito Sans` pelo mesmo `<link>` do chat.
- **§3.3:** novas colunas em `kiosks`: `after_add`, `menu_layout`, `columns`, `corner_style`, `ui_scale`, `low_mode`, `mount_bottom_cm`, `welcome_message`, `success_message`, `theme` (sobrescritas).
- **§11 (testes):** o auditor e o teste de fluxo viram testes Playwright do repositório (`tests/Browser`), rodando nos 4 formatos e com 3 temas de empresa (padrão Veddi e duas cores de risco para contraste).
- **K1.5:** o protótipo clicável já existe (link no PR/chat); a fase passa a ser **revisão com lojista e 5 leigos**, não construção.


## Fontes

Mantidas as da v1, mais:
- ConnectTEF, solicitar impressão: https://connecttef.com.br/docs/smartpos-erp-web-api/api/impressao ; solicitar pagamento: https://connecttef.com.br/docs/smartpos-erp-web-api/api/pagamento (lidas em 30/11/2026).
- Android, lock task mode: https://developer.android.com/work/dpc/dedicated-devices/lock-task-mode
- Mercado Pago Point, processamento: https://www.mercadopago.com.ar/developers/pt/docs/mp-point/payment-processing
- Código lido nesta validação: `OrderChannel`, `OrderService::createOrder/resolveProducts/cancelBySystem`, `CardTerminalPaymentService`, `CardTerminalPaymentResolver`, `ProcessCardTerminalEvent`, `FlagStaleCardTerminalPaymentsJob`, `PaymentOrchestrator::processPix`, `ProcessVindiWebhook`, `ResolveExpiredVindiPaymentsJob`, `NewOrderPlaced`, `HasOrderAcceptance`, `HasChatAcceptance`, `OrderAcceptance`, `FiscalAutoIssuePolicy`, `AutoIssueFiscalNotes`, `Orders\Index`, `Orders\Show::confirmPayment`, `PrintPayloadController`, `AddonModulePricing`, `Company`, `PaymentTerminal`, `BranchPaymentMethods`, commit `42109bc9`.
- Validação de 30/11/2026 (§16): ConnectTEF webhooks/retry, erros comuns, FAQ (títulos), changelog: https://connecttef.com.br/docs/smartpos-erp-web-api/webhooks/retry ; Focus NFe, emitir NFC-e: https://doc.focusnfe.com.br/reference/emitir_nfce ; Android dedicated devices: https://developer.android.com/work/dpc/dedicated-devices e `/cookbook`; Gertec developer portal: https://developer.gertec.com.br/ ; plugin SK210: https://pub.dev/packages/consys_gertec_plugin ; Elgin Mini Kiosk MK15: https://www.elgin.com.br/automacao-comercial/terminal-de-autoatendimento
- Fluxo e layout (§17, 30/11/2026): CPlug, guia do totem V2 e páginas "horário de funcionamento" e "estoque em tempo real": https://manual.cplug.com.br/books/autoatendimento-cplug ; Saipos: https://saipos.com/sistema/totem-de-autoatendimento ; Goomer (GiroNews, 28/04/2026 e 03/09/2025); PagBank, PagTotem: https://blog.pagbank.com.br/conheca-o-pagtotem ; WCAG 2.2 alvo mínimo e aprimorado e tempo limite: https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum.html , `/target-size-enhanced.html` , `/timeouts.html` ; Revised 508 (ICT 402, 405, 407, 408, 410, 411) e ADA 305–309: https://www.access-board.gov/ict/ , https://www.access-board.gov/ada/ ; Lei 13.146/2015: https://www.planalto.gov.br/ccivil_03/_ato2015-2018/2015/lei/l13146.htm . Não consultados: artigo de quiosque da NN/g (404) e ABNT NBR 9050.

## 19. Implementação e correções ao plano (30/11/2026, branch `feat/totem-autoatendimento`)

Ao executar o plano contra o código apareceram divergências. O que **está implementado** e o que **mudou** em relação às seções acima (guia vivo em `docs/totem.md`):

**Correções ao plano**

| Seção | Plano dizia | O código mostrou | Feito |
|---|---|---|---|
| §7.2 | `NewOrderPlaced::printOnArrival` falso para `pending`/`awaiting_payment` em **qualquer** canal | Marketplace (iFood/99Food/Keeta) entra como `pending` já confirmado: a regra geral deixaria de imprimir na chegada | Trava **só do totem** (`channel=totem` e não pago); teste de regressão por canal |
| §4.6 | "Pagar no caixa" reaproveita `needsPdvPaymentConfirmation()` | Cobrança de cartão recusada (`failed`) conta como "pagamento registrado" e esconde o botão Confirmar pagamento | Para o totem, só pagamento não `failed` conta |
| §4.5/§7.3 | Job novo cancela Pix vencido | `ResolveExpiredVindiPaymentsJob` já cancela Pix expirado e recupera pagamento por polling | `ExpireKioskOrdersJob` ignora pedido com Pix pendente; o **polling** do job existente também chama `KioskPaidHandler` (sem isso o Pix recuperado nunca chegaria à cozinha) |
| §6 | `kiosk.device` no Livewire | `/livewire/update` não roda middleware de rota | Registrado como middleware **persistente** do Livewire (token revogado derruba a tela na hora) |
| §4.2 | `CardTerminalPaymentService::start` com forma opcional | Forma opcional faria o cliente escolher parcelas na máquina | Forma sempre fixa (`credito`/`debito`), `parcelas=1`; `start()` ganhou só o parâmetro `origin` |

**Implementado (K1 a K3 + parte do K5)**: canal `Totem` e correção de `isMarketplace`; migrations (`kiosks`, tokens, pareamento, sessão do carrinho, senha por filial/dia, colunas em pedidos/produtos/pagamentos/empresas); pareamento (código de uso único, hash, rate limit por IP e por código, token 256 bits, revogação, re-pareamento); middleware com tenant do token; cardápio filtrado por `available_in_totem`, disponibilidade e estoque; carrinho cotado no servidor; `KioskOrderService` (caixa, cartão, Pix, limites, trava por totem, tentativas, desistência, sem resposta, troca para o caixa); `KioskPaidHandler` ligado a cartão, Pix (webhook e polling) e recebimento no caixa (com forma de recebimento e caixa aberto obrigatório); expiração; tela completa do cliente (T0 a T12, teclado virtual, inatividade, QR, tema white label com contraste); painel `/admin/kiosks`; toggles no produto; filtros e relatórios (Pedidos, Controle de notas, Itens vendidos, Insights, rede de segurança fiscal); módulo pago no Super Admin e em `AddonModulePricing`; alerta de totem offline; 58 testes novos.

**Segunda rodada (mesmo dia)**: defesa de NFC-e no resolver (Pix/voucher/parcelas), fila do caixa, impressão da senha na Smart POS (texto; formato A CONFIRMAR) e menu administrativo com PIN no aparelho.

**Fora desta entrega** (continuam em §15 e em `docs/totem.md`): K0 (hardware/fornecedor), impressão `device`, app Android (K7), painel de senhas (K8), protótipo clicável revisado com lojista e leigos (K1.5) e teste de usabilidade (K6).

**Terceira rodada**: cobrança self-service do módulo (card em Assinatura: ativar, cancelar, desativa totens) e validação ponta a ponta no navegador (Playwright, 42 verificações: pareamento, regra obrigatória, caixa, cartão aprovado/recusado por webhook, Pix com CPF, PIN, alvos >= 64 px em 4 formatos, painel e recebimento). A validação achou e corrigiu: teclado do PIN não limpava após erro e o aparelho web não enviava heartbeat (painel sempre "Nunca conectou").
