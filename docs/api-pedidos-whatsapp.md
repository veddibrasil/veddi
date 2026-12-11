# API externa de pedidos (atendimento por WhatsApp)

Um sistema de terceiro (bot ou plataforma de atendimento por WhatsApp) vende pelos restaurantes da VEDDI. Ele lê a loja, o cardápio e os cupons, cota o carrinho, cria o pedido e acompanha cada etapa. Os pedidos entram no painel como canal `whatsapp` ("WhatsApp (API)") e passam pelo mesmo aceite, alarme, impressão, expiração e estorno dos pedidos do chat.

- Documentação pública para o parceiro: `/docs/api` (`resources/views/docs-api.blade.php`).
- Especificação: `docs/openapi/api-v1.yaml`, servida em `/api/v1/openapi.yaml`. O teste `ApiDocsTest` confere que rotas e YAML batem.
- Servidor MCP para agentes de IA: `/mcp/v1`. Usa a mesma chave e os mesmos services da API.
- Plano e decisões: `docs/plano-api-pedidos-whatsapp.md`.

## Ligar

1. Defina `EXTERNAL_API_ENABLED=true`. Para liberar só algumas empresas, use `EXTERNAL_API_COMPANY_IDS=5,12`; vazio libera todas. O gate é `Company::canUseExternalApi()`.
2. Rode `php artisan migrate`, que cria `api_credentials` e `api_webhook_deliveries`.
3. O `company_admin` abre **Integrações → API de pedidos (WhatsApp)** (`/admin/settings/api`). Ali ele gera a chave, cadastra a URL do webhook, envia um teste e reenvia entregas que falharam.
4. O parceiro recebe a chave (`vdk_...`) e segue `/docs/api`.

Com a flag desligada, a tela responde 404 e toda chamada da API responde 403 `forbidden`.

## Onde está cada coisa

| Parte | Arquivos |
|---|---|
| Rotas | `routes/api.php` (prefixo `/api/v1`, nome `api.v1.*`), registrado em `bootstrap/app.php` |
| Autenticação | `AuthenticateApiCredential` (alias `api.credential`): Bearer → `ApiCredential` pelo sha256 → bind de `current.company` e `current.api_credential` |
| Chave e segredo | `ApiCredentialService` (gerar, revogar, segredo do webhook), model `ApiCredential` |
| Leitura | `ApiStore` (empresa, filiais, horário, pausa, entrega, pagamento), `ApiCatalog` (cardápio, categorias, produtos, preço de opção), `ApiCouponQuery`, `ApiCustomerQuery`, `ApiOrderQuery`, `ApiMeta` |
| Pedido | `ApiOrderInput` (validação), `ApiCartMapper` (itens → carrinho), `ApiCheckoutService` (`quote`, `place`, `cancel`, `regeneratePix`), `ApiOrderPresenter` (resposta e payload do webhook) |
| Erros | `ExternalApiException` + `ApiErrorRenderer`, que gera o formato `{"error":{code,message,details}}` para todo `api/*`. Os códigos ficam em `ApiMeta::ERROR_CODES` |
| Webhooks | `WebhookDispatcher` (eventos, `event_key`, debounce), `SendApiWebhookJob`, `WebhookSigner`, `WebhookUrlGuard` (SSRF), observers `OrderApiWebhookObserver`, `PaymentApiWebhookObserver` e `StoreApiWebhookObserver` |
| Tela | `app/Livewire/Admin/Settings/ApiIntegrationSettings` + blade; card no hub de integrações |
| Limites | `RateLimiter` `external-api` e `external-api-orders` em `AppServiceProvider` |
| MCP | `routes/ai.php` (`/mcp/v1`, middleware `api.credential` + `throttle:external-api`), `app/Mcp/Servers/VeddiOrdersServer`, `app/Mcp/Tools/*` (base `ApiTool`: erro no formato da API; criar/cancelar/Pix contam no limite de pedidos), `app/Mcp/Resources/*` (guia em `resources/mcp/guia-api-pedidos.md`, OpenAPI, meta, webhooks), `app/Mcp/Prompts/*` (`atendente_pedidos`, `integrar_api`) |
| Testes | `tests/Feature/ExternalApi/*` (fixture em `helpers.php`; `ApiMcpTest` cobre o MCP, `ApiDocsTest` confere rotas × OpenAPI) |

## Regras que não podem quebrar

- **Preço, taxa, desconto e total só no servidor.** O `expected_total` enviado pelo parceiro só serve para detectar diferença (409 `price_changed`); ele nunca define valor. Cotação e criação passam pelo mesmo `ApiCheckoutService`, então a cotação é igual ao pedido.
- **O tenant vem só do token.** Filial, produto, categoria e pedido de outra empresa respondem 404. Pedido de outro canal da mesma empresa não aparece na API. Fora de request (job, observer), as consultas usam `withoutGlobalScopes()` com `company_id` explícito.
- **Um pedido por `Idempotency-Key`.** O `checkout_key` é `api_` + sha256(`empresa:chave`), protegido por `Cache::lock`. Reenviar a mesma chave devolve o mesmo pedido com `Idempotent-Replayed: true`.
- **Um envio de webhook por `(credencial, event_key)`.** Eventos de pedido usam `order:evento:status`. Eventos da loja são agrupados em janelas de 60 s. O `catalog.updated` só dispara quando muda a assinatura do cardápio, que exclui a quantidade em estoque. Sem isso, cada venda dispararia o evento.
- **O pedido da API é pedido direto** (`OrderChannel::isDirect()`): usa a configuração de pagamento `chat` da filial, o aceite manual, o alarme, a expiração sem aceite, a expiração do Pix e o estorno do chat. Ao mexer em regra do chat, confira se ela vale para `directValues()`.
- **Nosso WhatsApp não avisa o cliente da API.** O aviso de status pelo nosso número continua só para `channel=chat`. Quem avisa é o parceiro, pelo webhook. Assim o cliente não recebe mensagem dupla.
- **Disponibilidade usa `available_in_delivery`**, o mesmo cardápio do chat. O `catalog` tira item pausado, sem insumo ou sem estoque. Já o `/products` mostra o status, para o bot explicar "acabou".
- **Erro de negócio não vai para o log** (`dontReport(ExternalApiException)`). Em erro inesperado em `api/v1` ou `mcp/v1`, o `Handler` grava o input como `[redacted]`.
- **Nunca logar** token, segredo, CPF, telefone, endereço nem corpo do webhook. O canal `external_api` leva só ids e códigos. Do token, só o hash fica no banco. A chave e o segredo aparecem uma vez na tela (`#[Locked]`).
- **Webhook só em https e nunca para IP privado ou loopback em produção** (`WebhookUrlGuard`, conferido ao salvar e a cada envio). Fora de produção, http local é aceito para teste.

## Operação e suporte

- **Webhook falhando:** a tela mostra as últimas 50 entregas com o código HTTP, e o botão "Reenviar" põe a entrega de volta na fila. O job tenta 8 vezes em cerca de 2 h. Um 4xx diferente de 408 e 429 é falha permanente: confira a URL e a assinatura do lado do parceiro. O hub de integrações marca "atenção" quando houve falha nas últimas 24 h.
- **O parceiro diz que o preço mudou:** é o 409 esperado, porque o cardápio ou a taxa mudou entre a cotação e o pedido. O corpo do erro traz a cotação nova.
- **Pedido não aparece para o parceiro:** confira se o canal é `whatsapp` e se a empresa da chave é a mesma do pedido.
- **Chave vazada:** revogue na tela (efeito imediato) e gere outra.
- **Limpeza:** o histórico de webhooks é apagado depois de `keep_days` (30) pelo agendamento `external-api-webhook-prune`.
- **Logs:** canal `external_api` (vai para `storage/logs/laravel.log` e Nightwatch).

## Em aberto

- Recebedor fiscal (CPF na nota) não é enviado pela API.
- Pausas agendadas que começam ou terminam sozinhas, sem gravar nada no banco, não disparam `branch.paused`/`branch.resumed`. O parceiro deve consultar `/status` antes de vender.
- Cupom sem flag `public`: a lista mostra todos os vigentes da empresa.
- Escrita de catálogo pela API (criar ou editar produto, cupom ou pausa) está fora do escopo.
- `catalog.updated` compara com a assinatura do último cardápio entregue (`ApiCatalog::served`). Se o parceiro nunca leu o cardápio, ou se o cache foi limpo, a primeira invalidação dispara o evento mesmo sem mudança.
- Cobrança como módulo pago (`AddonModulePricing`): por ora só existe a flag de config.
