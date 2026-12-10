# Plano — API de pedidos para sistema externo via WhatsApp

## Contexto

Um sistema externo (bot/plataforma de atendimento por WhatsApp, de terceiro) vai vender pelos restaurantes do VEDDI. Ele precisa ler a loja e o cardápio, cotar o carrinho, criar o pedido e acompanhar o status. Hoje não existe API por token: não há Sanctum, `routes/api.php`, webhook de saída nem documentação OpenAPI. O único `/api` (`routes/web.php:376`) usa sessão.

Decisões já tomadas:
- **Consumidor:** sistema externo. Cada empresa ativa a integração no painel.
- **Credencial:** uma chave por empresa. Cada chamada informa a filial (`branch_id`).
- **Pagamento:** na entrega/retirada (dinheiro com troco, maquininha, Pix na entrega) + **Pix online Vindi**. Para o Pix online, a API devolve o QR e o copia-e-cola.
- **Status:** webhook assinado (HMAC) a cada etapa, com retentativa, e GET para conferência e polling.

Resultado: API REST `/api/v1` completa (loja, horários, entrega, pagamento, categorias, produtos, cupons, cliente, cotação, pedido, Pix, cancelamento), webhooks, tela de chave no painel, documentação pública (`/docs/api` + OpenAPI), servidor MCP para agentes de IA e testes. Preço, taxa, estoque e cupom são calculados só no servidor, reaproveitando `OrderService`. O pedido entra no painel com o mesmo aceite, alarme, impressão e relatórios do chat.

## Arquitetura

### Canal novo `whatsapp`
- `app/Enums/OrderChannel.php`: adicionar `case WhatsApp = 'whatsapp'` (label "WhatsApp (API)"). `availabilityColumn()` retorna `null`, então `OrderService` usa `available_in_delivery`, o mesmo do chat. Sem coluna nova em products.
- Novo helper `isDirect()` / `directValues()` (chat + whatsapp): pedido direto com a loja, com preço e cobrança VEDDI e aceite manual. Trocar as checagens `=== 'chat'` que valem para os dois:
  - `app/Models/Concerns/HasChatAcceptance.php:13,34` e `HasOrderAcceptance.php:77` (alarme/`awaitingAcceptance`)
  - `app/Services/Order/OrderService.php:89` (forma de pagamento usa a config **chat** da filial, `BranchPaymentMethods::chatChoice`), `:102` (`$enforceSelfServiceRules`), `:750` (cancelar), `:1005` (`cancelUnacceptedChat`)
  - `app/Jobs/ExpireUnacceptedChatOrders.php:17` e `ResolveExpiredVindiPaymentsJob.php:70` (Pix vencido/abandonado)
  - `resources/views/livewire/admin/notifications.blade.php:23` (som do chat), `NewOrderPlaced`
  - filtro de canal em `Admin/Orders/Index.php:301` e nos relatórios (opção "WhatsApp")
- **Não muda** `WhatsAppService.php:252`: o aviso de status pelo nosso número continua só para `chat`. Quem avisa o cliente da API é o sistema externo, pelo webhook. Assim o cliente não recebe mensagem dupla.
- `orders.channel` é string, então o canal novo não exige migration.

### Rotas e autenticação
- `routes/api.php` registrado em `bootstrap/app.php` (`withRouting(api: ...)`, prefixo `/api`). Grupo `api`: sem sessão, sem CSRF, sem `IdentifyCompany`.
- Tabela `api_credentials`: `company_id`, `name`, `key_prefix` (visível, ex. `vdk_3f9a`), `token_hash` (sha256, unique, hidden), `webhook_url`, `webhook_secret` (encrypted, hidden), `active`, `last_used_at`, `revoked_at`, `created_by`. Model `ApiCredential` com `BelongsToCompany`.
- `app/Services/ExternalApi/ApiCredentialService`: `issue()`, `rotate()`, `revoke()`, `findUsable()`, `rotateWebhookSecret()`. Copia `KioskPairingService`: token `vdk_` + `bin2hex(random_bytes(32))`, só o hash no banco, mostrado uma vez.
- Middleware `AuthenticateApiCredential` (alias `api.credential`), no molde de `EnsureKioskDevice`:
  - lê `Authorization: Bearer`, busca pelo hash com `withoutGlobalScopes()`
  - confere empresa ativa e o gate
  - faz bind de `current.company` e `current.api_credential` **a partir do token**
  - atualiza `last_used_at` no máximo 1x/min
  - responde 401 em JSON
- Gate: `config/external_api.php` (`EXTERNAL_API_ENABLED`, `EXTERNAL_API_COMPANY_IDS`, limites, timeout do webhook) e `Company::canUseExternalApi()`, no padrão de `canUseKeetaIntegration()` (`Company.php:500`).
- Rate limit: `RateLimiter::for('external-api')` por credencial (120/min) e `external-api-orders` (30/min), em `AppServiceProvider.php:179`.
- Formato de erro único: `{"error": {"code": "branch_closed", "message": "...", "details": {...}}}`. Render JSON para `api/*` em `bootstrap/app.php`. Códigos de negócio:
  - `branch_closed`, `branch_paused`, `product_unavailable`, `insufficient_stock`, `invalid_options`
  - `delivery_unavailable`, `delivery_out_of_area`, `below_minimum`
  - `coupon_invalid`, `payment_method_unavailable`, `tax_id_required`, `schedule_invalid`
  - `price_changed` (409), `order_not_cancellable`

## Endpoints `/api/v1`

Todas as rotas exigem Bearer. `{branch}`, `{product}` e `{order}` são resolvidos dentro da empresa do token; outra empresa responde 404.

### Loja
| Método | Rota | Uso |
|---|---|---|
| GET | `/company` | nome, slug, aceita pedidos (`OrderChat::companyAcceptsOrders` extraído), agendamento ligado + antecedência mínima |
| GET | `/branches` | filiais aptas (`Branch::canReceiveChatOrders`): endereço, telefone, `open_now`, horários por dia, pausa ativa, `offers_delivery`, formas de pagamento por tipo (`paymentMethodsFor('chat', type)`), pedido mínimo e frete grátis acima de |
| GET | `/branches/{branch}/status` | leve, para checar antes de vender: aberto agora, próxima abertura, motivo da pausa |
| GET | `/branches/{branch}/schedule-slots?date=` | horários agendáveis (`Branch::scheduleTimeSlotsForDate`) |

Refatoração: mover `HasPaymentFlow::branchOpenNow` (virada de dia) para `Branch::isOpenNow()`. O chat e a API passam a usar o mesmo método.

### Horários, pausas, entrega e pagamento da filial
| Método | Rota | Uso |
|---|---|---|
| GET | `/branches/{branch}` | filial completa (mesmo item de `/branches`) |
| GET | `/branches/{branch}/hours` | horário por dia da semana (`business_hours`/`hoursForDay`, `available_days`), janelas de agendamento (`scheduling_slots`) e fuso |
| GET | `/branches/{branch}/pauses` | pausa ativa e próximas pausas (`BranchPause`: motivo, início, fim, anual) |
| GET | `/branches/{branch}/delivery` | regras de entrega (`DeliverySetting`): tipo de taxa (`flat`/`neighborhood`/`distance`/`zone`), taxa fixa, bairros atendidos com taxa (`DeliveryNeighborhood` ativos), faixas de km (`DeliveryDistanceTier`), raio, pedido mínimo, frete grátis acima de, e se exige coordenadas |
| POST | `/branches/{branch}/delivery/fee` | endereço (+ subtotal opcional) → atende?, taxa, grátis?, mínimo e código do erro (`DeliveryService::validate` + `GeocodingService`) |
| GET | `/branches/{branch}/payment-methods?order_type=` | formas aceitas por tipo de pedido (`paymentMethodsFor('chat', type)`): online ou na entrega, se exige CPF, se aceita troco |

### Categorias
| Método | Rota | Uso |
|---|---|---|
| GET | `/categories?branch_id=` | categorias ativas em ordem (`sort_order`). Com `branch_id`, só as que têm produto vendável na filial, com a contagem |
| GET | `/categories/{category}?branch_id=` | categoria + produtos dela (mesmo formato de produto) |

### Produtos
| Método | Rota | Uso |
|---|---|---|
| GET | `/branches/{branch}/catalog?q=` | cardápio completo da filial em uma chamada: categorias → produtos vendáveis → grupos de opção. Envia `ETag`/`version` para o bot cachear (304 com `If-None-Match`) |
| GET | `/products?branch_id=&category_id=&q=&available=&page=` | lista paginada. Com `branch_id`: disponibilidade, estoque restante (quando `track_stock`) e se está pausado na filial. `available=true` filtra só os vendáveis |
| GET | `/products/{product}?branch_id=` | detalhe de um produto: nome, descrição em texto e HTML sanitizado (`description_html`), `price`, `effective_price`, promoção (tipo/valor), `image_url`, `is_variant`, categoria, grupos de opção |
| GET | `/products/{product}/availability` | disponibilidade por filial: `available`, `paused`, `supply_blocked`, `track_stock`, `quantity` |
| GET | `/products/{product}/option-groups` | grupos e opções (min/max/`fixed`/`allow_skip`, `additional_price` efetivo pela regra de `CartOptionPricing`, `default_qty`, `max_qty`, opção pausada marcada `available=false`) |

- `app/Services/ExternalApi/ApiCatalog`: query no molde de `KioskCatalog::sellableQuery()` (`KioskCatalog.php:160`) e `OrderChat::getMenuProperty()` (L686), trocando a coluna para `available_in_delivery`. O `catalog` **não** devolve item pausado nem sem estoque. `/products` devolve todos os ativos com o status, para o bot explicar "acabou hoje".
- Preço da opção: um só método (`ApiCatalog::optionPrice`) que replica `CartOptionPricing`, com teste comparando os dois.
- Cache de 60 s com chave nova invalidada em `MenuCache::forgetBranch()` (`app/Services/Order/MenuCache.php:29`).
- Produto `active=false`, soft-deleted ou `available_in_delivery=false` responde 404 (não vaza item interno do PDV).

### Cupons
| Método | Rota | Uso |
|---|---|---|
| GET | `/coupons?branch_id=` | cupons ativos e vigentes (`active`, entre `starts_at`/`expires_at`, sem `hasReachedMaxUses`): código, tipo (`percentage`/`fixed`/`free_delivery`/`free_product` + produto brinde), valor, pedido mínimo, forma de pagamento exigida, escopo (categorias/produtos), limite por cliente e validade |
| GET | `/coupons/{code}` | um cupom pelo código (case-insensitive). Vencido ou esgotado → 404 `coupon_invalid` |
| POST | `/coupons/validate` | código + `branch_id` + itens + `customer.phone` + `payment_method` (+ `order_type`) → válido?, desconto calculado (`CouponService::validate` + `calculateDiscount`) e mensagem do motivo quando inválido (limite por cliente, mínimo, forma de pagamento, escopo) |

Cupom sem flag de "público": a lista mostra todos os vigentes da empresa (a chave é da própria empresa). O guia orienta o bot a não oferecer código que o cliente não citou. Flag `public` por cupom fica em aberto.

### Enumerações (meta)
| Método | Rota | Uso |
|---|---|---|
| GET | `/meta` | listas fixas que o externo precisa mapear: status de pedido com rótulo (`Order::statusLabel`, L625) e se é final, formas de pagamento, tipos de pedido, tipos de cupom, tipos de taxa de entrega, códigos de erro, eventos de webhook e versão da API |

### Cliente
| Método | Rota | Uso |
|---|---|---|
| GET | `/customers?phone=` | dados para pré-preencher (nome, endereço salvo, se tem CPF): `Customer::findByPhone` e, sem cadastro, o `buyer_data` do último pedido `whatsapp` com o mesmo telefone |
| GET | `/customers/{phone}/orders?limit=` | últimos pedidos `whatsapp` do telefone (itens, total, status, data), para "repetir o último pedido" e para acompanhar |

O cliente é gravado na criação do pedido, via `buyerData` (padrão do chat e do totem). Não existe endpoint de escrita de cliente.

### Cotação
| Método | Rota | Uso |
|---|---|---|
| POST | `/branches/{branch}/quote` | recebe itens, `order_type`, endereço, `coupon_code` e `payment_method`. Devolve linhas com preço do servidor, subtotal, taxa de entrega, desconto, total, `quote_total` e erros por item (indisponível, estoque, opção inválida) |

Na cotação valem as mesmas checagens da criação. Por isso as duas passam por um único `ApiCheckoutService::price()`.

### Pedido
| Método | Rota | Uso |
|---|---|---|
| POST | `/orders` | cria o pedido. Exige o header **`Idempotency-Key`**. Resposta 201 (ou 200 se a chave já foi usada, devolvendo o mesmo pedido) |
| GET | `/orders/{order}` | pedido completo: status, `accepted`, itens, totais, pagamento, Pix pendente, motivo do cancelamento |
| GET | `/orders?status=&updated_since=&external_id=` | lista paginada para conciliação e polling |
| POST | `/orders/{order}/cancel` | cancelamento pelo cliente: `OrderCancellationPolicy::authorizeCustomerCancel` + `OrderService::cancelOrder` (L732). Só antes do aceite; se já foi pago, segue o estorno do chat |
| POST | `/orders/{order}/pix` | gera um Pix novo para pedido `awaiting_payment` com Pix vencido (`processPix(..., $attempt)`) |

GET, lista e ações só alcançam pedidos `channel=whatsapp` da empresa.

Corpo do `POST /orders`:
```json
{
  "branch_id": 3,
  "external_id": "conv-8812",
  "order_type": "delivery",
  "scheduled_at": null,
  "customer": {"name": "Ana", "phone": "44999990000", "tax_id": "12345678909"},
  "address": {"cep": "87000000", "street": "...", "number": "10", "complement": "", "neighborhood": "Centro", "city": "Maringá", "state": "PR", "latitude": null, "longitude": null},
  "items": [{"product_id": 12, "quantity": 2, "notes": "sem cebola",
             "options": [{"group_id": 4, "option_id": 31, "quantity": 1}]}],
  "payment": {"method": "cash", "change_for": 100.00},
  "coupon_code": "BEMVINDO",
  "notes": "",
  "expected_total": 74.90
}
```
Formas aceitas: `cash` (com `change_for`, validado pela regra de troco do chat em `HasPaymentFlow.php:166`, gravado em `cash_received`/`cash_change`), `card_on_receipt`, `pix_on_receipt` e `pix_online` (exige `customer.tax_id`).

`app/Services/ExternalApi/ApiCheckoutService::place()` segue o caminho do chat/totem:
1. Checagens antes do pedido, iguais às de `HasPaymentFlow::orderPlacementAllowed` (L297): empresa aceita pedidos, filial apta, pausa, `isOpenNow`, `scheduleRefusal`/`isWithinSchedulingSlot`, `canDeliver`, forma de pagamento.
2. Endereço: geocodificação (`GeocodingService`) quando `deliveryNeedsCoordinates`; depois `DeliveryService::validate` com o subtotal do servidor (fee, mínimo, raio).
3. Cupom: `CouponService::validate` (L25).
4. `ApiCartMapper`: converte `items[]` para o formato do carrinho (`["{pid}_{i}" => [product_id, qty, notes, options => [group => [selections => [opt => [qty]]]]]]`). Nenhum preço vem do cliente.
5. Lock de cache em `checkout_key = "api:{credential_id}:{Idempotency-Key}"`. Se já existe pedido com essa chave, devolve o pedido.
6. `OrderService::createOrder(customerId: null, buyerData: [... phone_verified: true, whatsapp_opt_in: false], channel: 'whatsapp', checkoutKey, paymentOnDelivery, expectedTotal, coupon, scheduledAt, deliveryFee, externalOrderId: external_id)`. Status igual ao chat: na entrega fica `awaiting_payment`/`scheduled` (o chat usa isso), Pix online fica `pending` até pagar.
7. Depois do commit, dispara `NewOrderPlaced`. Com `pix_online`, chama `PaymentOrchestrator::processPix` de forma síncrona, como `KioskOrderService::startPix` (L489); se falhar, `cancelBySystem(..., 'api_pix_failed')` e erro 502. A resposta leva `payment.pix = {copy_paste, qr_code, expires_at}`.
8. Exceções mapeadas: `CheckoutPriceChanged` → 409 com a nova cotação; `InsufficientStockException`/`DeliveryException`/`CouponException`/`OrderPlacementException` → 422 com o código.

## Webhooks de saída
- Configurados na credencial: `webhook_url` (só https; IP privado/loopback recusado em produção, contra SSRF) e `webhook_secret` (gerado, mostrado uma vez, rotacionável).
- Eventos:
  - `order.created`
  - `order.accepted` (saiu de aguardando aceite para preparing/scheduled)
  - `order.status_changed` (preparing, ready, out_for_delivery, delivered)
  - `order.paid`
  - `order.cancelled` (com motivo)
  - `order.payment_expired`
  - `catalog.updated` com `branch_id` (debounce de 60 s a partir de `MenuCache::forgetBranch`; cobre produto, categoria, opção, preço, pausa de produto e estoque zerado)
  - `coupon.updated` (observer `saved`/`deleted` no `Coupon`)
  - `branch.paused` / `branch.resumed` (observer no `BranchPause` e na pausa manual da loja)
  - `branch.updated` (horário, entrega ou formas de pagamento alterados)
  - `ping` (botão de teste)
- Eventos de empresa (catálogo, cupom, filial) usam `event_key` com timestamp arredondado ao minuto para não repetir em rajada.
- Gatilho: observer `updated` no `Order` quando `wasChanged('status')` e `channel=whatsapp`, com `afterCommit`. O `OrderStatusUpdated` é disparado manualmente em cerca de 36 pontos e alguns caminhos não o disparam, por isso o observer.
- Tabela `api_webhook_deliveries`: `credential_id`, `company_id`, `order_id`, `event`, `event_key` unique (`order_id:event:status`, idempotência), `payload` json, `status`, `attempts`, `response_code`, `next_attempt_at`, `sent_at`.
- Job `SendApiWebhookJob`, no molde de `SendWhatsAppOrderNotificationJob`: `ShouldBeUnique`, `afterCommit`, `tries 8`, backoff `[30,120,300,900,1800,3600]`, timeout de 10 s. 2xx conta como entregue; 4xx (exceto 408/429) é falha permanente.
- Headers: `X-Veddi-Event`, `X-Veddi-Delivery` (uuid), `X-Veddi-Timestamp` e `X-Veddi-Signature: sha256=HMAC(secret, "{timestamp}.{body}")`.
- O payload é o mesmo `OrderResource` do GET, para o externo tratar tudo igual.

## Painel
- `app/Livewire/Admin/Settings/ApiIntegrationSettings.php` + blade, rota `admin.settings.api` (`/admin/settings/api`) no grupo `company.role:company_admin` (`routes/web.php:289`).
- Funções: gerar, rotacionar e revogar a chave (mostrada uma vez); URL e segredo do webhook; botão "Enviar teste"; últimas 50 entregas (evento, status, código, tentativas) com reenviar; link para a documentação.
- Card no hub `Admin/Integrations/Index.php` (L51), item `:current` na sidebar (`sidebar.blade.php:345`), `back-route` para `admin.integrations.index`.
- A `RouteAccessMatrixTest` cobre a rota nova sozinha. Rodar e conferir.

## Documentação

Três camadas, todas na mesma fonte: o OpenAPI é a referência e o resto aponta para ele.

1. **OpenAPI 3.1**: `docs/openapi/api-v1.yaml`, escrito à mão, sem dependência nova.
   - Cobre todos os endpoints, schemas (Product, OptionGroup, Category, Coupon, Branch, Delivery, Quote, Order, Error), exemplos de request/response, códigos de erro e os payloads de webhook (`webhooks:` do 3.1).
   - Servido em `GET /api/v1/openapi.yaml`, público, para importar no Postman/Insomnia ou gerar cliente.
   - Teste que confere que toda rota de `routes/api.php` está no YAML e vice-versa (sem doc desatualizada).
2. **Página pública para o parceiro**: `GET /docs/api` (`resources/views/docs-api.blade.php`), no mesmo layout de `/docs` (`routes/web.php:132`), sem JS de terceiro (CSP de `SecurityHeaders`). Seções:
   - Começando: pedir a chave ao restaurante (tela do painel), base URL, header `Authorization`, limites.
   - Fluxo recomendado do atendimento: status da loja → cardápio → montar item com opções → cotação → dados do cliente → pagamento → pedido → acompanhar.
   - Referência por recurso (loja, categorias, produtos, cupons, entrega, cliente, pedido), com `curl` de cada chamada.
   - Regras de opção (min/max, `fixed`, `allow_skip`, variação), troco, Pix online (QR, validade, gerar novo), agendamento, idempotência, 409 `price_changed`.
   - Webhooks: eventos, payload, retentativa e verificação da assinatura com exemplos prontos em PHP, Node e Python.
   - Erros (tabela de códigos), changelog e versão.
   - Link "Conectar por MCP" (abaixo).
3. **Guia interno**: `docs/api-pedidos-whatsapp.md` (arquitetura, regras que não podem quebrar, operação, como suportar o parceiro) + seção curta "API externa de pedidos" no `CLAUDE.md`.

Na tela do painel (`ApiIntegrationSettings`), links para `/docs/api`, para o OpenAPI e para as instruções do MCP.

## Servidor MCP

O objetivo é que um agente de IA (o próprio bot de WhatsApp, se for baseado em LLM, ou o assistente do desenvolvedor que está integrando) use a API por ferramentas, sem montar HTTP na mão.

- Pacote oficial `laravel/mcp` (Streamable HTTP dentro do próprio Laravel, sem processo novo). Única dependência nova do plano.
- Rota: `Mcp::web('/mcp/v1', VeddiOrdersServer::class)` com o middleware `api.credential`. É **a mesma chave** da API: mesmo tenant, mesmo limite, mesmo log.
- **As ferramentas não reimplementam regra.** Cada uma chama o mesmo service do controller (`ApiCatalog`, `ApiCheckoutService`, `ApiCouponQuery` etc.) e devolve o mesmo Resource em JSON. Assim API e MCP não divergem.
- `app/Mcp/Servers/VeddiOrdersServer.php`, com instruções do servidor descrevendo o fluxo de atendimento e as regras: nunca inventar preço, sempre cotar antes de confirmar, confirmar o resumo com o cliente antes de `create_order`.

Ferramentas (`app/Mcp/Tools/*`):

| Ferramenta | Faz | Anotação |
|---|---|---|
| `get_store_info` | empresa + filiais + aberto agora | leitura |
| `get_branch_status` | aberto, pausa, próxima abertura | leitura |
| `get_branch_hours` | horários e janelas de agendamento | leitura |
| `list_categories` | categorias da filial | leitura |
| `search_products` | busca por nome/categoria, só vendáveis | leitura |
| `get_product` | detalhe + grupos de opção | leitura |
| `get_menu` | cardápio completo da filial | leitura |
| `list_coupons` / `validate_coupon` | cupons vigentes / valida e calcula desconto | leitura |
| `get_delivery_rules` / `calculate_delivery_fee` | regras / taxa para um endereço | leitura |
| `get_payment_methods` | formas por tipo de pedido | leitura |
| `find_customer` / `get_customer_orders` | pré-preencher / repetir pedido | leitura |
| `quote_cart` | cotação com preço do servidor | leitura |
| `create_order` | cria o pedido (exige `idempotency_key`) | escrita, destrutiva |
| `get_order` / `list_orders` | acompanhar | leitura |
| `cancel_order` | cancela antes do aceite | escrita, destrutiva |
| `regenerate_pix` | novo Pix vencido | escrita |

Recursos e prompts:
- Recursos (`app/Mcp/Resources/*`): `veddi://docs/guide` (guia em markdown), `veddi://docs/openapi` (o YAML), `veddi://meta` (status, formas de pagamento e códigos de erro), `veddi://webhooks` (eventos e verificação da assinatura).
- Prompts (`app/Mcp/Prompts/*`): `atendente_pedidos` (roteiro do atendimento por WhatsApp com as regras) e `integrar_api` (passo a passo para o dev: chave → cardápio → pedido de teste → webhook).

Segurança:
- Ferramentas de escrita marcadas `destructive` para o cliente MCP pedir confirmação.
- `create_order` exige `confirmed_total` igual ao da última cotação (vira o `expected_total`).
- Nada de token, CPF ou telefone em log do MCP.

Instruções de conexão na página `/docs/api#mcp`, com exemplo de config (`"url": "https://.../mcp/v1"`, header `Authorization: Bearer vdk_...`) para Claude, Cursor e clientes compatíveis.

## Arquivos (resumo)
- Novos:
  - `routes/api.php`, `config/external_api.php`
  - migrations `api_credentials` e `api_webhook_deliveries`
  - `app/Models/ApiCredential.php`, `ApiWebhookDelivery.php`
  - `app/Http/Middleware/AuthenticateApiCredential.php`
  - `app/Http/Controllers/Api/V1/{Company,Branch,BranchDelivery,Category,Product,Catalog,Coupon,Customer,Quote,Order,Meta}Controller.php`
  - `app/Http/Requests/Api/V1/{Quote,StoreOrder,CancelOrder,DeliveryFee,ValidateCoupon}Request.php`
  - `app/Http/Resources/Api/V1/{Company,Branch,BranchHours,Delivery,Category,Product,ProductAvailability,OptionGroup,Coupon,Order,Quote}Resource.php`
  - `app/Services/ExternalApi/{ApiCredentialService,ApiCatalog,ApiCartMapper,ApiCheckoutService,ApiCouponQuery,WebhookDispatcher,WebhookSigner,WebhookUrlGuard}.php`
  - `app/Observers/{OrderApiWebhookObserver,CouponApiWebhookObserver,BranchApiWebhookObserver}.php`, `app/Jobs/SendApiWebhookJob.php`
  - tela Livewire + blade
  - docs: `docs/openapi/api-v1.yaml`, `docs/api-pedidos-whatsapp.md`, `resources/views/docs-api.blade.php` (rota `/docs/api`)
  - MCP: `app/Mcp/Servers/VeddiOrdersServer.php`, `app/Mcp/Tools/*`, `app/Mcp/Resources/*`, `app/Mcp/Prompts/*`, `routes/ai.php` (ou rota em `routes/api.php`), `composer require laravel/mcp`
- Alterados:
  - `bootstrap/app.php`, `OrderChannel.php`, `Branch.php` (`isOpenNow`), `Company.php` (gate)
  - os pontos `=== 'chat'` listados acima
  - `MenuCache.php`, `AppServiceProvider.php` (limiters), hub de integrações e sidebar
  - `.env.example`

## Regras que não podem quebrar
- Preço, taxa, desconto e total só no servidor. `expected_total` só detecta diferença, nunca define valor.
- Tenant vem só do token. Toda consulta fora do request (job, observer) usa `withoutGlobalScopes()` com `company_id` explícito.
- Um pedido por `Idempotency-Key`, uma entrega por `event_key`.
- Nunca logar token, segredo, CPF, telefone, endereço nem corpo do webhook. O log `external_api` leva só ids e códigos.
- O pedido da API passa pelo mesmo aceite, alarme, impressão, expiração e estorno do chat.

## Execução por fases
1. **Fundação:** canal `whatsapp` + troca dos `=== 'chat'`, `Branch::isOpenNow`, `routes/api.php`, credencial, middleware, limiter, formato de erro, tela do painel.
2. **Loja (filial, horários, pausas, entrega, pagamento) + categorias + produtos + cupons + meta + cliente.**
3. **Cotação + pedido + Pix + cancelamento.**
4. **Webhooks.**
5. **OpenAPI + página `/docs/api` + guia interno.**
6. **Servidor MCP** (ferramentas, recursos e prompts sobre os mesmos services) + E2E final.

Cada fase com testes antes da próxima.

## Verificação
- Pest em `tests/Feature/ExternalApi/` (fixtures no molde de `tests/Feature/Kiosk/helpers.php`):
  - auth: sem chave, chave errada ou revogada → 401; empresa inativa ou gate off → 403
  - multi-tenancy: filial, produto ou pedido de outra empresa → 404; pedido `chat` da mesma empresa não aparece na API
  - catálogo: pausado, sem estoque e `available_in_delivery=false` ficam fora; preço de opção segue `CartOptionPricing`
  - categorias: ordem, só ativas, contagem por filial; produtos: filtros, paginação, disponibilidade por filial, 304 com ETag
  - cupons: só vigentes, vencido/esgotado → 404, `validate` igual ao desconto aplicado no pedido, limite por cliente
  - entrega: taxa por bairro, distância e zona; fora do raio; mínimo; frete grátis
  - meta: status e códigos batem com o enum/constantes do código
  - docs: toda rota de `routes/api.php` está no OpenAPI (e vice-versa); YAML válido; `/docs/api` responde 200 sem login
  - MCP (helpers de teste do `laravel/mcp`): sem chave → 401; `tools/list` traz todas as ferramentas; `quote_cart` = `POST /quote`; `create_order` sem `idempotency_key` ou com total divergente é recusado; isolamento entre empresas igual ao da API
  - cotação = criação: preço do servidor, frete, mínimo, cupom, loja fechada
  - pedido: idempotência, 409 `price_changed`, estoque, troco, forma de pagamento da filial, Pix online com fake Vindi devolve QR, `awaitingAcceptance()` true, `NewOrderPlaced` disparado
  - cancelamento antes e depois do aceite
  - webhooks: assinatura, retentativa, sem duplicata, SSRF recusado, só canal `whatsapp`, sem aviso pelo nosso WhatsApp
  - tela: só `company_admin`, chave mostrada uma vez, só o hash no banco
  - regressão: jobs de expiração e aceite do chat com o canal novo
- `composer lint` (Pint só nos arquivos tocados) e `php -d memory_limit=1G ./vendor/bin/pest` (sqlite; nunca contra o banco de produção).
- E2E local: gerar a chave no painel; sequência `curl` (status → catálogo → cotação → pedido em dinheiro e em Pix online); receptor de webhook local no scratchpad; aceitar no painel e conferir o alarme tocando, o webhook `order.accepted` assinado e as etapas até `delivered`.
- `npm run build` se a tela nova mexer em assets.
- MCP ao vivo: `npx @modelcontextprotocol/inspector` apontando para `http://localhost:8000/mcp/v1` com a chave; rodar o prompt `atendente_pedidos` num cliente MCP e fazer um pedido completo, que precisa aparecer no painel tocando o alarme.
- Importar o OpenAPI no Postman e rodar a sequência básica.

## Em aberto (não bloqueia)
- Escrita de catálogo pela API (criar/editar produto, categoria, cupom, pausar item): fora deste plano. O cardápio segue gerenciado no painel e a API é de leitura + pedido. Se for preciso, entra como fase 6 com escopo de chave (`catalog:write`).
- Flag `public` no cupom, para a lista mostrar só cupons de divulgação.
- Cobrar como módulo pago (`AddonModulePricing::MODULES`)? Por ora fica só o flag de config, igual 99Food/Keeta.
- Coluna própria `available_in_whatsapp` no produto, se o restaurante quiser um cardápio diferente do chat. Por ora reusa `available_in_delivery`.
