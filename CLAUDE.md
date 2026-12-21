# Mister Coxinha

## O que e este projeto

O Mister Coxinha e uma plataforma SaaS multiempresa para operacao de pedidos, cardapio e gestao financeira de negocios de alimentacao.

O sistema cobre quatro frentes principais:

- onboarding publico de novas empresas;
- chat publico de pedidos por empresa;
- painel administrativo da empresa para operacao diaria;
- painel de super admin para governanca da plataforma.

Tambem ha integracoes de pagamento e webhook:

- Asaas para onboarding, taxa de ativacao e cobrancas recorrentes;
- Vindi para PIX e parte do fluxo financeiro;
- carteira (historico e saldo interno por empresa) e conciliacao; saque e antecipacao sao feitos no portal Vindi. O split do pagamento e calculado uma vez em `PaymentSplitCalculator`, gravado no `Payment` (`platform_fee`, `company_net_amount`) e reusado pela carteira e pelas transacoes;
- WhatsApp Cloud API (Meta) para avisar o cliente a cada etapa do pedido, com numero proprio de cada empresa (detalhes na secao "Notificacoes por WhatsApp");
- marketplaces iFood, 99Food e Keeta recebendo pedidos no painel (detalhes nas secoes "Integracao 99Food" e "Integracao Keeta");
- totem de autoatendimento (pedido e pagamento sem atendente, detalhes na secao "Totem de autoatendimento");
- e-mail marketing da plataforma para os usuarios das empresas, com provedor atras de Contract (detalhes na secao "E-mail marketing").

## Stack principal

- Laravel 12
- PHP 8.2+ no projeto, com CI validando em PHP 8.4 e 8.5
- Livewire 4
- Livewire Flux 2 e Blaze
- Vite 7
- Tailwind CSS 4
- Pest 3 para testes
- Laravel Pint com preset `laravel`
- Reverb para eventos em tempo real

## Navegacao no codigo (Graphify)

@AGENTS.md

## Como o produto esta organizado

### Entrada publica

- `GET /cadastro`: onboarding de novas empresas
- `POST /cadastro`: cria empresa, filial inicial e usuario admin
- `GET /{company}`: chat publico da empresa para montar pedido
- `POST /webhooks/asaas`: eventos financeiros do Asaas
- `POST /webhooks/vindi`: eventos financeiros do Vindi
- `POST /webhooks/fiscal`: eventos de nota fiscal
- `POST /webhooks/ifood`: eventos do iFood
- `POST /webhooks/99food`: callbacks da 99Food (assinatura `didi-header-sign`, resposta sempre `{"errno":0,"errmsg":"ok"}`)
- `POST /webhooks/keeta/orders` e `POST /webhooks/keeta/authorization`: eventos de pedido e autorizacoes 1301/1302 da Keeta (assinatura `X-App-Signature`, HMAC-SHA256)
- `GET /integrations/keeta/merchant/{merchantRef}`: cardapio da filial no formato Open Delivery, buscado pela Keeta (`X-API-KEY` por loja)
- `/api/v1/*` (Bearer `vdk_` por empresa) e `/mcp/v1`: API externa de pedidos para atendimento por WhatsApp; `GET /docs/api` e `GET /api/v1/openapi.yaml` publicos
- `GET|POST /webhooks/whatsapp`: verificacao do endpoint e eventos da WhatsApp Cloud API (assinatura `X-Hub-Signature-256`)
- `POST /webhooks/email`: eventos do provedor de e-mail marketing (Resend, assinatura Svix)
- `GET|POST /email/u/{recipient}`, `GET /email/o/{recipient}`, `GET /email/c/{recipient}`: descadastro (One-Click), pixel e redirect de clique do e-mail marketing, todos com URL assinada

### Painel administrativo da empresa

Fica em `/admin` e exige autenticacao. Ha separacao por papeis como `company_admin` e `branch_manager`.

Principais modulos:

- dashboard
- pedidos
- relatorios
- estoque
- suporte
- categorias
- produtos
- filiais
- cupons
- configuracoes
- faturamento
- carteira
- whatsapp (conexao do numero e notificacoes de pedido)
- integracoes (iFood, 99Food e Keeta, por filial; API de pedidos WhatsApp, por empresa)
- usuarios e papeis
- totens (`/admin/kiosks`, modulo pago)

### Painel super admin

Fica em `/superadmin` e opera sem o escopo normal de empresa.

Principais modulos:

- empresas
- usuarios
- permissoes
- taxas/cartoes
- simulacao de pagamento
- conexoes de WhatsApp de todas as empresas (`/superadmin/whatsapp`)
- lojas iFood, 99Food e Keeta de todas as empresas (`/superadmin/integracoes`)
- e-mail marketing: campanhas, templates, segmentos, automacoes e supressoes (`/superadmin/marketing`)

## Estrutura do codigo

### Pastas mais importantes

- `app/Livewire`: interface principal do sistema
- `app/Livewire/Chat`: fluxo publico de pedido
- `app/Livewire/Admin`: painel da empresa
- `app/Livewire/SuperAdmin`: backoffice da plataforma
- `app/Livewire/Onboarding`: telas de onboarding e pagamento pendente
- `app/Services`: regras de negocio e orquestracao
- `app/Contracts`: contratos para servicos e gateways
- `app/DTOs`: objetos de transferencia, como `OnboardingDTO`
- `app/Models`: entidades Eloquent
- `app/Jobs`: processamento assincrono e integracoes
- `app/Http/Controllers`: endpoints HTTP, webhooks e acoes de entrada
- `app/Policies`, `app/Rules`, `app/Exceptions`: autorizacao e regras transversais
- `app/Http/Middleware/EnsureSupplyStockEnabled.php` (`stock.supply`): protege rotas do modulo pago Estoque Geral (exige `canUseSupplyStock() && stock_module_enabled`)
- `app/Support/Stock/OrderSupplyCancelPolicy.php`: politica unificada de prompt "Ja foi produzido?" e decisao de manter/devolver insumos no cancelamento (Pedidos, PDV, Totem, Comandas, iFood)
- `app/Services/Supply/StockTransferService.php`: transferencia atomica de insumos entre filiais com preservacao/recalculo de custo medio ponderado e impacto no CMV (`StockCostReport`)
- `routes/web.php`: fluxo principal do produto
- `routes/settings.php`: rotas auxiliares de configuracao
- `resources/views`: Blade, layouts e views de Livewire
- `tests/Feature` e `tests/Unit`: testes com Pest

### Como as responsabilidades se dividem

- Controllers devem ser finos: recebem request, validam entrada e delegam.
- Services concentram regra de negocio e integracoes.
- DTOs ajudam a transportar dados validados entre camadas.
- Contracts evitam acoplamento direto com gateways externos.
- Jobs ficam com trabalhos assincronos, webhooks e tarefas demoradas.
- Livewire concentra a experiencia interativa e a orquestracao da UI.
- Models representam o dominio e seus relacionamentos, mas regras complexas devem ficar fora deles quando crescerem.

## Contexto de dominio importante

### Multi-tenancy

O sistema e multiempresa. Boa parte do dominio depende de `app('current.company')`.

Implicacoes praticas:

- sempre considere o contexto da empresa atual antes de consultar ou gravar dados;
- use `withoutGlobalScopes()` apenas quando houver motivo claro, como onboarding, super admin ou manutencao interna;
- cuidado para nao vazar dados entre empresas em consultas, listeners, jobs e testes;
- existe cobertura de teste para isolamento por empresa em `tests/Feature/CustomerMultiTenancyTest.php`.

### Login, destino e acesso por papel

Depois de autenticar (login e 2FA: `FortifyServiceProvider`), o usuario vai para `PostLoginDestination`: o link guardado (`url.intended`) so vale se o papel puder abri-lo; senao, a tela principal do papel (`User::homeRouteName()`): `company_admin`/`branch_manager` -> dashboard, `cozinha`/`bar`/`entrega` -> pedidos, `caixa` -> PDV, `garcom` -> mesas/comandas, tipo da empresa -> primeira tela que as permissoes liberam, sem nada -> `admin.no-access`. `fortify.home` e `/` (decide pelo papel).

Regras que nao podem quebrar:

- dashboard e so do painel administrativo (`User::canAccessDashboard`): papel operacional nunca abre; tela sem a permissao de ver responde 403 no `mount`, nunca abre em modo leitura;
- rota nova do painel entra em `tests/Feature/Auth/RouteAccessMatrixTest.php` (papel x tela); fora da lista de um papel, o teste exige 403;
- nao fixar `admin.dashboard` em redirect/link: use `url('/')` ou `homeRouteName()`.

### Planos e faturamento

Os planos ficam em `app/Enums/Plan.php`.

Cada plano pode definir:

- mensalidade;
- taxa por pedido;
- taxa de ativacao;
- limite de pedidos;
- limite de filiais;
- se possui assinatura mensal.

### Onboarding

O onboarding cria:

- empresa;
- filial inicial;
- usuario administrador;
- cliente Asaas;
- cobranca de taxa de ativacao quando aplicavel.

Fluxo atual:

1. `RegisterCompanyController` recebe os dados validados.
2. `OnboardingDTO` normaliza a entrada.
3. `OnboardingService` cria cliente no Asaas antes da transacao.
4. Dentro de transacao, cria empresa, filial e usuario.
5. Plano `free` ativa de imediato.
6. Planos pagos ficam em `PENDING_PAYMENT` ate confirmacao por webhook.

### Pedidos e pagamentos

O fluxo de pedido passa principalmente por:

- `app/Livewire/Chat/OrderChat.php`
- concerns em `app/Livewire/Chat/Concerns`
- `app/Services/OrderService.php`
- `app/Services/PaymentOrchestrator.php`

Regras importantes:

- o preco final deve ser calculado no servidor;
- disponibilidade de produto e filial deve ser validada no backend;
- estoque e cupom fazem parte da criacao do pedido;
- taxa da plataforma e valor liquido precisam ser calculados no backend;
- o gateway pode variar por metodo de pagamento;
- o aceite e igual em todo canal: telas e alarme usam `Order::awaitingAcceptance()`, `OrderAcceptance` e o partial `orders/partials/order-acceptance`, nunca uma regra por canal.

### Webhooks e processamento assincrono

Webhooks e jobs sao parte critica da plataforma.

Cuidados:

- handlers devem ser idempotentes;
- logs de pagamento e pedido precisam preservar contexto;
- transicoes de status devem evitar duplicidade;
- ao alterar pagamento, revisar efeitos em pedido, carteira, saldo e notificacoes.

### Notificacoes por WhatsApp

Cada empresa conecta o proprio numero (Embedded Signup da Meta, com coexistencia com o app WhatsApp Business) e recebe os avisos do pedido por templates aprovados na WABA dela. Guia completo, com a configuracao do app Meta (callback, campos do webhook, variaveis de ambiente): `docs/whatsapp.md`. A documentacao publica para o restaurante fica em `resources/views/docs.blade.php` (secao `#whatsapp`).

Onde esta cada coisa:

- `app/Services/Messaging`: `WhatsAppService` (regras: template, remetente, opt-in), `MetaGraphClient` e `MetaCloudApiProvider` (Graph API, atras dos Contracts `WhatsAppProviderInterface` e `WhatsAppManagementInterface`), `WhatsAppOnboardingService`, `WhatsAppTemplateProvisioner`, `WhatsAppWebhookProcessor`, `WhatsAppConnectionMonitor` (alertas diarios) e `WhatsAppCriticalLog` (canal `discord`);
- `app/Jobs`: `CompleteWhatsAppOnboarding` (fila `critical`), `ProvisionWhatsAppTemplates`, `SendWhatsAppOrderNotificationJob` e `ProcessWhatsAppWebhook` (fila `whatsapp`);
- `app/Models`: `WhatsAppConnection` (uma por empresa; token e PIN criptografados e `hidden`), `WhatsAppTemplate`, `WhatsAppMessage`, `WhatsAppSetting` (toggles por evento);
- `config/whatsapp_templates.php`: os 10 templates (nome, corpo, variaveis, exemplo); mudar o texto de um template aprovado exige um template novo;
- telas: `app/Livewire/Admin/Settings/WhatsAppSettings` (`/admin/settings/whatsapp`, so `company_admin`), secao "Notificacoes WhatsApp" em `Admin/Orders/Show`, `app/Livewire/SuperAdmin/WhatsApp/Connections`; front do signup em `resources/js/admin/whatsapp-signup.js`;
- opt-in do cliente no chat: `OrderChat::$whatsappOptIn` gravado por `HasCustomerProfile` via `CustomerService::registerWhatsAppOptIn`.

Fluxo: conectar (`pending`) -> onboarding (`provisioning`) -> templates criados na Meta (`templates_pending`) -> todos aprovados via webhook (`active`). Fora disso: `error` e `disconnected`. O envio so ocorre com conexao `active` (ou fallback para o numero da plataforma com `WHATSAPP_FALLBACK_TO_PLATFORM`).

Regras que nao podem quebrar:

- so notifica pedidos `channel=chat` que nao sejam PDV, e so clientes com opt-in da propria empresa e sem opt-out;
- uma mensagem por `order_id + event` (idempotencia em `whatsapp_messages`); falha permanente nao retenta, temporaria retenta;
- consultas de conexao fora de request/tenant usam `withoutGlobalScopes()` com `company_id` explicito; nunca cruzar dados entre empresas;
- nunca logar token, app secret, PIN, `code` do signup, telefone nem texto de cliente (canal `whatsapp` so leva ids e codigos);
- o `code` do Embedded Signup e de uso unico: a troca por token nunca e retentada.

Comandos e operacao:

- `php artisan whatsapp:send-test {telefone} [--company=]`: envia um template de teste (ignora opt-in);
- `php artisan whatsapp:sync-templates [--company=] [--platform] [--pending]`: recria/sincroniza templates e atualiza qualidade/limite (`--platform` inscreve o app e cria os templates na WABA do numero da plataforma; `--pending` so conexoes aguardando templates, agendado a cada 30 min para recuperar webhook perdido);
- `php artisan whatsapp:check-connections`: monitoramento diario (agendado as 09:00 em `routes/console.php`; antes atualiza qualidade/limite dos numeros ativos na Graph API); avisa os `company_admin` por sino do painel e e-mail quando a coexistencia fica sem uso do app por 12+ dias, a conexao entra em erro ou a qualidade do numero fica vermelha;
- localmente `composer dev` e o Horizon (ambiente `local`) consomem `critical,default,whatsapp,low,marketing`; em producao os workers estao no `cloud.yaml`.

Pendencia conhecida: o evento `awaiting_payment` (codigo PIX por WhatsApp) ainda nao tem template nem gatilho; o toggle aparece desabilitado como "em breve".

### Integracao 99Food

Pedidos da 99Food pelo 99Food Protocol, no mesmo molde do iFood: app parceiro unico (`config/food99.php`) e uma `Food99Integration` por filial. Tudo atras de `FOOD99_ENABLED`, com `FOOD99_COMPANY_IDS` opcional para limitar quem ve a tela e conecta (`Company::canUseFood99Integration()`); loja ja ligada segue operando. Guia completo, roteiro da loja de teste e itens a validar: `docs/99food-homologacao.md`. O plano e a documentacao da 99 sao NDA e ficam fora do repositorio (publico).

Onde esta cada coisa: `app/Services/Food99` (cliente, auth, gateway atras de `Food99GatewayContract`, importacao, acoes, status, horarios, cardapio, loja, monitor), `app/Support/Food99/Food99OrderDetails`, `app/DTOs/Food99OrderDTO`, jobs `*Food99*`, tela `app/Livewire/Admin/Settings/Food99IntegrationSettings` (+ `Concerns/ManagesFood99Store`), `app/Livewire/SuperAdmin/Integrations/Connections` e partials `food99-*` dos pedidos.

Regras que nao podem quebrar:

- o que vale pra qualquer marketplace pergunta `OrderChannel::isMarketplace()` / `$order->marketplaceDetails()`, nunca `=== 'ifood'`; o que e so do iFood fica no modulo iFood;
- webhook so valida, persiste com `dedupe_key` (a 99 nao manda id de evento) e enfileira; responde `errno 0` inclusive pra reentrega e tipo desconhecido;
- ids da 99 sao int64: colunas string, `JSON_BIGINT_AS_STRING`, nunca float/JS; dinheiro vem em centavos e e convertido no DTO;
- a tela chama a 99 antes de mudar o status local; callbacks so avancam etapa (nunca regridem);
- a lista de lojas autorizadas e do app inteiro: nunca mostrar pro restaurante (ele informa o ID da propria loja e confirma o nome antes de ligar);
- token e `app_secret` nunca vao pro log; consultas fora de request usam `withoutGlobalScopes()` com `company_id` explicito.

### Integracao Keeta

Pedidos da Keeta pela Keeta Open Delivery API, no mesmo molde da 99Food: app parceiro unico (`config/keeta.php`, token do app `app_level_token` em cache) e uma `KeetaIntegration` por filial. Tudo atras de `KEETA_ENABLED`, com `KEETA_COMPANY_IDS` opcional (`Company::canUseKeetaIntegration()`). Guia completo, roteiro da SIT e itens a validar: `docs/keeta-homologacao.md`.

Onde esta cada coisa: `app/Services/Keeta` (assinatura, cliente, gateway atras de `KeetaGatewayContract`, auth/onboarding, importacao, acoes, status, polling, cardapio, loja, monitor), `app/Support/Keeta/KeetaOrderDetails`, `app/DTOs/KeetaOrderDTO`, jobs `*Keeta*`, tela `app/Livewire/Admin/Settings/KeetaIntegrationSettings`, concerns `HandlesKeetaOrders`/`HandlesKeetaRequests` e partials `keeta-*` dos pedidos.

Regras que nao podem quebrar:

- toda chamada de saida assina `X-App-Signature` sobre o JSON canonico (RFC 8785) e envia exatamente esse JSON; webhook so valida, persiste com `event_id` unico (o mesmo evento pelo webhook e pelo polling vira um so) e enfileira, respondendo 204;
- o vinculo usa so as lojas da autorizacao recebida no callback (com `state` da filial), nunca a lista do app; loja ja ligada em outra filial e recusada; sem `merchantOnboarding` nenhum evento chega;
- a tela chama a Keeta antes de mudar o status local; eventos so avancam etapa; 422 e acao repetida (rele o pedido e aplica a etapa real); cancelamento pela loja so cancela com o evento `CANCELLED` (unico ponto que devolve estoque);
- dados `ENC_` nunca vao para campo de cliente; `batchDecrypt` so na entrega propria;
- ids da Keeta sao int64: colunas string, `JSON_BIGINT_AS_STRING`; valores do pedido vem em reais, metadata de reembolso em centavos;
- token, `client_secret`, `menu_api_key` e corpo das chamadas nunca vao pro log; consultas fora de request usam `withoutGlobalScopes()` com `company_id` explicito.

### API externa de pedidos (WhatsApp)

Sistema de terceiro (bot de WhatsApp) le loja/cardapio/cupons, cota, cria pedido e acompanha por `/api/v1` (Bearer `vdk_...`, uma chave por empresa gerada em `/admin/settings/api`) e pelo servidor MCP `/mcp/v1`. Pedido entra como `OrderChannel::WhatsApp` (`isDirect()`: mesmo aceite, alarme, expiracao e estorno do chat). Tudo atras de `EXTERNAL_API_ENABLED` + `EXTERNAL_API_COMPANY_IDS` (`Company::canUseExternalApi()`). Guia: `docs/api-pedidos-whatsapp.md`; doc publica `/docs/api`; especificacao `docs/openapi/api-v1.yaml` (rota nova entra no YAML, `ApiDocsTest` confere).

Onde esta cada coisa: `app/Services/ExternalApi` (catalogo, loja, checkout, webhooks), `app/Http/Controllers/Api/V1`, `routes/api.php`, middleware `AuthenticateApiCredential`, observers `*ApiWebhookObserver`, `SendApiWebhookJob`, `app/Mcp`.

Regras que nao podem quebrar:

- tenant so do token; preco/total so no servidor (`expected_total` so detecta diferenca, 409 `price_changed`); cotacao e criacao pelo mesmo `ApiCheckoutService`;
- um pedido por `Idempotency-Key`, um webhook por `(credencial, event_key)`; webhook assinado (`X-Veddi-Signature`), so https publico em producao (`WebhookUrlGuard`);
- regra nova do chat que vale para pedido direto usa `OrderChannel::directValues()`; o aviso pelo nosso WhatsApp continua so `chat` (cliente da API e avisado pelo parceiro);
- token, segredo, CPF, telefone, endereco e corpo do webhook nunca vao para log; so o hash do token no banco.

### Impressao automatica (fila por filial)

Impressao automatica de cupom (venda paga no PDV, producao de pedido aceito, "Finalizar Pedido" da comanda) vira linha em `print_jobs` via `App\Services\Printing\PrintQueue`; o agente JS (`resources/js/admin/print-agent.js`, no PDV, comandas e "Minha fila" de cozinha/bar) disputa a via com UPDATE condicional e so uma tela imprime. Guia: `docs/impressao.md`.

Regras que nao podem quebrar:

- nunca imprimir automatico direto do broadcast na tela: toda via automatica nasce na fila (`dedupe_key` unico por evento); criar via nunca derruba venda/aceite/comanda;
- impressora USB so imprime com nome exato instalado no computador (`findInstalledPrinter`), nunca o match aproximado do QZ;
- via de comanda guarda itens e quantidades do envio (via atrasada nao repete itens lancados depois);
- nota fiscal continua so na tela que cobrou; totem (`resources/js/kiosk/printer.js`) fora da fila.
- todo envio ao QZ (`sendToPrinter` com `meta.source`) vira linha em `print_logs` e toda consulta da fila atualiza `print_agents` (`App\Services\Printing\PrintMonitor`, tela Filiais > Impressoras); registro nunca derruba a impressao e so guarda ids, estacao e nome da impressora.

### Totem de autoatendimento

O cliente pede e paga sozinho num aparelho preso a uma filial (`OrderChannel::Totem`, `order_type=pickup`), com senha de retirada por filial e dia. Guia, implantação e pendências: `docs/totem.md`; plano completo e decisoes de produto: `docs/plano-totem-autoatendimento.md`.

Onde esta cada coisa: `app/Services/Kiosk` (`KioskOrderService`, `KioskPaidHandler`, `KioskPairingService`, `KioskCatalog`, `KioskTheme`, `PickupCodeGenerator`, `KioskConfigPayload`, `KioskOrderStatus`), `app/Models/Kiosk*`, `app/Livewire/Kiosk/KioskApp` (tela do cliente) e `app/Livewire/Admin/Kiosks/Index` (painel, `/admin/kiosks`), `EnsureKioskDevice` (middleware persistente do Livewire), `ExpireKioskOrdersJob`, `kiosk:report-offline`, `config/kiosk.php`. Rotas `/totem/*` (slug `totem` reservado). Dois PWAs separados (`PwaController`): totem (escopo `/totem/`, abre em `/totem/app`) e fila de senhas da TV (escopo `/painel-senhas/`, slug reservado), cada um com manifest, ícone, service worker e offline próprios; os escopos nunca se cruzam e `start_url` fica dentro do escopo. Painel de senhas: `QueueBoard`, `QueueBoardController`, link secreto por filial em `/painel-senhas/{token}`, só senha, 404 para token inválido. Modulo pago em `AddonModulePricing::MODULES['kiosk']`.

Regras que nao podem quebrar:

- preco e total so no servidor; o aparelho nunca escolhe maquininha, filial nem canal (estado da tela e `#[Locked]`, o carrinho vai ao `OrderService` sem preco);
- `OrderChannel::isMarketplace()` nunca inclui o totem; chat, marketplaces e relatorios tem filtro proprio "Totem";
- pedido do totem so vai a cozinha/impressao/NFC-e depois de pago e uma vez so (`KioskPaidHandler`, `orders.kiosk_released_at`); cartao, Pix (webhook e polling) e recebimento no caixa chamam o mesmo ponto;
- quem cancela e a maquininha: a espera nao tem botao de cancelar (a remocao pelo sistema cala o aviso da maquina); troca de forma fica no mesmo pedido;
- desistencia no cartao nunca vira "nao pagou" sozinha (`cancel_requested`/`needs_review`); cobranca de cartao aberta nunca e cancelada por job; uma cobranca aberta por totem, menos a cancelada pelo cliente com remocao aceita (o totem libera sozinho, a cobranca fica na conciliacao e aprovacao tardia avisa o admin); sem parcelamento;
- Pix vai para a maquininha do totem quando ha uma conectada (`KioskOrderService::pixOnTerminal`, sem CPF); o QR na tela (exige CPF) so existe em totem sem maquininha conectada, nunca como saida de maquina ocupada ou que recusou o envio; QR vencido cancela o pedido (estoque volta) e abre outro com a mesma senha; pagamento tardio cai no estorno automatico de pedido encerrado;
- uma maquininha por totem (unique), que o PDV tambem pode usar; `CardTerminalPaymentService::open` trava o terminal e recusa segunda cobranca em andamento (`needs_review` e remocao aceita nao bloqueiam), e quem abre dentro de transacao propria chama `lockTerminal` antes de qualquer leitura; produto novo nasce `available_in_totem=false`;
- token do aparelho (so o sha256 no banco), PIN, codigo de pareamento, CPF e telefone nunca vao para log; consultas fora de request usam `withoutGlobalScopes()` com `company_id` explicito.

### E-mail marketing

Campanhas do super admin para os usuarios das empresas (`company_admin` e `branch_manager`); o `company_admin` entra em todo segmento e `companies.email` soma ao publico quando `MARKETING_REQUIRE_OPT_IN=false`; clientes finais dos restaurantes nunca entram. Guia completo (fluxo, filas, provedor, variaveis de ambiente, entregabilidade): `docs/email-marketing.md`.

Onde esta cada coisa:

- `app/Services/Marketing`: `AudienceResolver` (publico, cruza empresas com Query Builder de proposito), `TemplateRenderer` + `EmailHtmlSanitizer` + `Placeholders` (blocos -> HTML, variaveis), `CampaignService` (ciclo e checklist), `SuppressionService`, `TrackingService`, `CampaignStatsService`, `AutomationService`; modelos prontos em `DefaultEmailTemplates`, `DefaultEmailSegments`, `DefaultEmailCampaigns`, `DefaultEmailAutomations` (instalam por nome, sem sobrescrever) e `SuppressionCleanup` (limpeza da lista); provedores em `Providers/` atras de `EmailMarketingProviderInterface` (`MARKETING_EMAIL_PROVIDER=mail|resend`);
- `app/Jobs`: `BuildCampaignRecipients`, `DispatchCampaignBatch`, `SendCampaignEmail`, `ProcessEmailProviderWebhook`, `RefreshCampaignStats` (fila `marketing`, worker proprio);
- `app/Models`: `EmailTemplate`, `EmailSegment`, `EmailCampaign` (`kind=automation` para passos de automacao), `EmailCampaignRecipient`, `EmailEvent`, `EmailSuppression`, `EmailAutomation*`; enums `Email*` em `app/Enums`;
- telas: `app/Livewire/SuperAdmin/Marketing/*`; config em `config/marketing.php`; mailer `marketing` em `config/mail.php`.

Regras que nao podem quebrar:

- conteudo do usuario nunca e compilado como Blade; variaveis so da lista fechada (`TemplateRenderer::VARIABLES`), substituidas com escape;
- uma mensagem por pessoa por campanha (`unique(campaign_id, email)`, transicoes de status com UPDATE condicional, reserva `queued -> sending`, `Idempotency-Key`, `provider_event_id` unico);
- supressao (descadastro, bounce permanente, spam) e opt-out conferidos ao montar o publico e de novo antes de cada envio; com `MARKETING_REQUIRE_OPT_IN=true` so recebe quem tem `users.marketing_opt_in_at`;
- todo e-mail leva link de descadastro assinado e `List-Unsubscribe-Post: List-Unsubscribe=One-Click`; o redirect de clique so aceita links do HTML da campanha;
- o banco guarda datas no fuso da aplicacao (`America/Sao_Paulo`), nunca converter para UTC antes de gravar;
- logs do canal `marketing` so levam ids e contagens: nunca e-mail de destinatario, chave ou segredo do provedor.

Comandos: `marketing:dispatch-scheduled` (a cada minuto), `marketing:run-automations` (a cada 15 min) e `marketing:prune-events` (diario), agendados em `routes/console.php`.

### Relatorios de custo do estoque

`Admin/Stock/CostReports` consulta uma filial permitida por vez, com o estoque geral ativo e permissao `supplies.manage` ou `supplies.receive`. `StockCostReport` cruza movimentos, fotos de consumo e vendas confirmadas. A margem bruta usa o subtotal dos itens, custo historico de insumos e, na revenda, estimativa pelo custo da ultima entrada lancada ate a venda. Perdas por cancelamento com consumo mantido aparecem pelo periodo dos movimentos.

O CMV real por insumo exige duas contagens fechadas no periodo. O calculo usa os saldos conciliados no fechamento mais compras liquidas entre as contagens, e compara com o custo das baixas liquidas de vendas no mesmo intervalo. A revenda tem CMV estimado pelas vendas do periodo, pois a contagem cobre insumos.

### Financeiro do lojista (em construcao, F0-F5)

Modulo pago (`AddonModulePricing::MODULES['finance']`, por filial) de contas a pagar/receber, recebiveis, conciliacao, DRE e impostos. Atras de `FINANCE_ENABLED` + `FINANCE_COMPANY_IDS` opcional (`Company::canUseFinance()`), e so grava com o modulo contratado (`Company::hasFinanceModule()`). Plano completo, fases F0-F8 e pendencias: `docs/plano-modulo-financeiro.md`. Hoje existem a F0 (tabelas, models, plano de contas, razao) e a F1 (contas a pagar/receber, contas financeiras, recorrencia, compra do estoque virando conta a pagar). A F2a/F2b ligam a operacao ao financeiro: `Payment` pago, pedido de marketplace aceito e caixa do PDV (sangria, suprimento, quebra) viram receita, recebivel agregado por dia e transferencias. Tambem ja existem: parcela mensal de cartao parcelado na maquininha (`acquirer_fee_rules.monthly_installments`: um agregado por mes, `ref` `payment:{id}:p{n}`), tela Recebiveis das vendas (`Admin/Finance/Receivables`, `/admin/finance/receivables-sales`, so leitura) e `finance:backfill {company?} [--months=13] [--dry-run]` (idempotente; marketplaces nao, pois nao tem `Payment`). A F3 (conciliacao bancaria) esta pronta: `app/Services/Finance/Bank` (`OfxParser` proprio, sem XML parser; `CsvStatementParser` com mapa de colunas salvo em `finance_accounts.settings.csv_map`; `BankStatementImporter` idempotente por `file_hash` e `unique(account_id, external_id)`, OFX de outra conta so entra com confirmacao; `BankReconciliationService`: regras > 1:1 exato > lote 1:N do mesmo provedor por soma de subconjunto > transferencia entre contas) e a tela `Admin/Finance/Reconciliation` (`/admin/finance/reconciliation`, permissao `finance.reconcile`). So regra com "criar e baixar" e 1:1 exato sem ambiguidade aplicam sozinhos; a diferenca de um deposito vira taxa (a menos) ou juros (a mais) no maior titulo e o servidor recalcula a sugestao ao aceitar. Desconciliar estorna (linha negativa) e cancela titulo criado pela propria conciliacao. Refatoracao da carteira R1-R6 pronta (`docs/plano-modulo-financeiro.md` §7): `WalletService` so grava `CompanyWalletEntry` com `finance.legacy_wallet_entries` (legado, nada le); `/admin/wallet` lista `CompanyTransaction` e, com o modulo, redireciona para Recebiveis; credito `vindi`/`yapay` no OFX sugere transferencia Vindi -> banco; `IfoodFinancialReconciliationService` alimenta `MarketplaceSettlementService`; `VindiReconciliationJob` (diario 03:00) alerta no Discord pagamento sem `CompanyTransaction`/recebivel; R7 pronta (migration `2026_12_23_000001` so derruba `company_balances`/`company_withdrawals` vazias); falta R8. A F5 (impostos) esta pronta para estimativa: `app/Services/Finance/Tax` (`TaxEstimationService` cria um perfil por CNPJ raiz das filiais, estima o mes e provisiona o DAS como titulo a pagar `source_type=tax_estimate`, vence dia 20 do mes seguinte; `SimplesEstimator` Anexo I, `MeiEstimator`, `PresumidoEstimator` so ate 12/2026; `TaxRevenueService` = RBT12 por historico digitado ou vendas do Veddi, segregacao ICMS-ST pelo CSOSN 500 e monofasico pelo NCM em `tax_monophasic_ncm`; tabelas por vigencia em `tax_tables`, seed na migration `2026_12_20_000001`, dentro de `DefaultTaxTables`), tela `Admin/Finance/Taxes` (`/admin/finance/taxes`, so `company_admin`) e `finance:estimate-taxes` (diario 05:00, so perfis ja abertos na tela; provisao so com `finance_settings.tax.provision`). E estimativa para planejamento, nunca apuracao: nao gera guia nem PGDAS-D. O historico de receita (RBT12) tambem entra por CSV (`RevenueHistoryCsvImporter`, tela Impostos). ICMS do Presumido vem das notas autorizadas do mes (`TaxRevenueService::icmsFromNotes`); guia de imposto no extrato casa com o titulo `tax_estimate` pela sugestao `tax` da conciliacao (`FINANCE_TAX_STATEMENT_KEYWORDS`, nunca automatica) e o pago da estimativa e a soma das baixas. Pendente: IBS/CBS por fora do DAS, Presumido/Real 2027+ (F8) e conferir a repartição 2027 e os NCM monofasicos no texto oficial. A F4 esta pronta: `FinanceReportService` (DRE por competencia ou caixa, consolidado ou por filial; fluxo de caixa realizado + previsto com saldo corrente e primeiro dia negativo) e as telas `Admin/Finance/Dre` (`/admin/finance/dre`) e `CashFlow` (`/admin/finance/cash-flow`), ambas so leitura e com `finance.reports`; exportam CSV e o DRE compara com periodo anterior/ano passado. Taxa de maquininha/Pix/marketplace sai do recebivel agregado (previsto, ou o real quando ja baixado) como despesa variavel; CMV vem do consumo do Estoque Geral (`StockCostReport`) quando o modulo esta ativo, senao das compras em CMV (`finance_settings.cmv_mode = purchases` forca esse modo); categoria `off_statement` e lancamento sem categoria ficam fora do DRE (sem categoria aparece em aviso). Filtros de data usam `whereDate` (SQLite grava `date` com hora).

Onde esta cada coisa: `app/Services/Finance/FinanceLedger` (titulo, baixa, estorno de baixa, transferencia, saldo), `FinanceSetupService` + `DefaultChartOfAccounts` (plano de contas e contas de sistema, idempotente), `app/Support/Money` (centavos), `ManualEntryService` (avulso, parcelado, recorrente), `RecurrenceService` + `finance:generate-recurrences` (diario 04:00), `PaymentReceivableService` (recebivel diario; `PaymentFinanceObserver` em `Payment::saved` e `OrderFinanceObserver` em `Order::saved` para iFood/99Food/Keeta, que nao tem `Payment`; idempotente por `finance_payment_postings.ref`; estorno encolhe o agregado ou, se ja baixado, cria saida `payment_refund`; taxa da maquininha em `acquirer_fee_rules`, comissao e repasse dos marketplaces em `companies.finance_settings.marketplaces.*`, ambos editados em `Admin/Finance/Settings`), `CashFinanceService` (sangria/suprimento = transferencia caixa<->cofre e fechamento = quebra de caixa, via `PdvAuditLogFinanceObserver`), `StockEntryFinanceService` (duplicatas da NF-e em `stock_entries.payment_installments`; chamado por `StockEntryService::post/reverse` sem nunca derrubar o lancamento), models `Finance*`/`Bank*`/`Tax*`, middleware `finance.module`, `app/Livewire/Admin/Finance` (Dashboard, Entries para pagar/receber, Accounts), `config/finance.php`.

Regras que nao podem quebrar:

- dinheiro em centavos inteiros nos services (`Money`); `decimal(15,2)` so no banco; sem `float` em conta nova;
- baixa so insere; estorno e linha negativa ligada por `reverses_id`; mes fechado (`finance_period_closes`) nao muda;
- titulo automatico e idempotente por `(company_id, source_type, source_key)`; falha no financeiro nunca derruba pagamento, pedido ou caixa (listener em fila, F2);
- `CompanyWalletEntry` e legado (nada le): nao criar lancamento novo nele; o razao novo e `finance_*` (R2 da refatoracao da carteira, F2);
- consultas fora de request usam `withoutGlobalScopes()` com `company_id` explicito;
- rota nova do financeiro entra em `RouteAccessMatrixTest`; o papel `contador` abre so a leitura (grupo `company_admin,branch_manager,contador`, cada tela confere a permissao no mount) e a tela `Accountant`; gravar exige `finance.manage/settle/settings`.

A F7 esta pronta pela via CSV: `Admin/Finance/MarketplaceSettlements` (`/admin/finance/marketplace-settlements`, `finance.reconcile`) importa o relatorio de repasse do portal e `Finance/Marketplace/MarketplaceSettlementService` compara a comissao real por pedido com a taxa prevista do recebivel (aberto: corrige a taxa; baixado ou mes fechado: lancamento `marketplace_adjustment` em `fees.marketplace`), idempotente por `(empresa, canal, ref)` em `finance_marketplace_settlements`. API Financial do iFood segue pendente (payload sem confirmacao) e a F8 (IBS/CBS por fora, Presumido/Real 2027+) depende de regra oficial a confirmar. A F6 (contador e fechamento) esta pronta: `app/Services/Finance/Accountant` (`PeriodCloseService`: checklist = mes terminou (bloqueia) + extratos ate o ultimo dia + nenhuma linha "nao identificada" + imposto estimado/lancado (so confirma); fechar usa `finance_period_closes` e `FinanceLedger::assertMonthOpen` ja bloqueia o mes; reabrir exige motivo; tudo em `finance_period_close_logs`. `AccountingPackageService` monta o ZIP no job `BuildAccountingPackageJob`: vendas_diarias, recebimentos, pagamentos, titulos_abertos, transferencias, extrato_conciliado por conta, `lancamentos_contabeis.csv` (so com de-para, regime de caixa, sugestao), dre.pdf, imposto_estimado.pdf (so se ha estimativa), `notas/` copiado do lote fiscal ja gerado e LEIA-ME; `CsvBuilder` protege formula; ao ficar pronto o job avisa por e-mail `AccountingPackageReady` quem pediu e os contadores, sem anexo) e a tela `Admin/Finance/Accountant` (`/admin/finance/accountant`, `finance.export`; fechar/reabrir/de-para so `finance.settings`; download `finance.accountant.download` escopado por empresa). De-para: `finance_categories.accounting_code` e `finance_accounts.accounting_code`. Convite do contador por e-mail (`AccountantAccessService`, link assinado de 7 dias em `/admin/convite-contador/{user}` que leva a definicao de senha e morre quando a senha muda); tipo customizado com `finance.export` conta como contador; o pacote gera o lote fiscal do mes se faltar. Pendente: layout TXT do Dominio (a doc publica nao traz; precisa de arquivo-modelo do escritorio).

### Notas recebidas via Focus NFe (MD-e / E6)

`FocusReceivedNfeService` integra `/v2/nfes_recebidas` (listagem incremental por `versao`/`X-Max-Version`, download `.xml` e manifestacao `ciencia`). Ativacao e opt-in por filial/CNPJ em `Admin/Stock/Settings` (`company_fiscal_configs.received_nfe_enabled`), habilitando `habilita_manifestacao` na Focus NFe e registrando webhook `nfe_recebida` em `POST /webhooks/fiscal/received` (`FocusReceivedNfeWebhookController`, autenticado por `x-focus-nfe-token`). Cada nota completa entra como rascunho (`source = 'focus'`) via `NfeXmlParser` + `StockEntryService::importFromXml`, idempotente por `access_key`. Fallback agendado: `stock:sync-focus-nfes` a cada 30 min em `routes/console.php`.

## Boas praticas para contribuir neste projeto

### Regras gerais

- preserve o padrao existente antes de introduzir nova abstracao;
- prefira alteracoes pequenas e consistentes com o modulo afetado;
- nao mova regra de negocio para Blade ou para a camada de view;
- nao confie em dados calculados no cliente para preco, taxa ou total;
- evite acoplamento direto a gateways; prefira Contracts e Services;
- em mudancas sensiveis, revise efeitos em multi-tenancy, autorizacao e webhooks.

### Ao trabalhar com Livewire

- mantenha nomes de propriedades e metodos claros e alinhados ao fluxo atual;
- reaproveite `Concerns` quando o comportamento pertencer ao chat ou a um fluxo compartilhado;
- evite colocar consultas pesadas repetidas no ciclo de renderizacao;
- preserve a experiencia do usuario em fluxos longos, principalmente no chat de pedidos.

### Ao trabalhar com Services e dominio

- prefira services para regras com multiplos passos;
- use transacoes quando a operacao precisa ser atomica;
- valide invariantes de negocio no backend mesmo que a UI ja valide;
- ao mexer em cobranca, garanta consistencia entre `Order`, `Payment`, saldo e notificacoes.

### Ao trabalhar com Models

- mantenha relacionamentos explicitos e casts corretos;
- evite inflar models com muita orquestracao;
- se precisar burlar escopo global, documente a razao no codigo.

### Ao trabalhar com testes

- adicione ou ajuste testes quando mudar comportamento;
- para regra de negocio, prefira teste de feature cobrindo o fluxo real;
- para helpers, enums e pequenas regras isoladas, use unit tests;
- em fluxos multiempresa, sempre teste isolamento de dados.

## Fluxo funcional do sistema

### Fluxo de onboarding

1. A empresa se cadastra em `/cadastro`.
2. O sistema cria os registros iniciais e associa o admin.
3. Se o plano for pago, a empresa fica pendente de taxa de ativacao.
4. O webhook confirma o pagamento.
5. A empresa e ativada e pode operar no painel.

### Fluxo do cliente final

1. O cliente entra na rota publica da empresa por slug.
2. O chat identifica empresa e filial disponivel.
3. O cliente monta carrinho, informa dados e escolhe pagamento.
4. O pedido e criado com validacao de preco, estoque e cupom no backend.
5. O pagamento e iniciado pelo gateway adequado.
6. O status do pedido evolui via eventos, painel admin e webhooks.

### Fluxo operacional da empresa

1. A equipe acessa `/admin`.
2. Gerencia cardapio, estoque, filiais, cupons e configuracoes.
3. Acompanha pedidos e suporte em tempo real.
4. Consulta faturamento, carteira, saldo e acoes financeiras.

## Fluxo recomendado de desenvolvimento

1. Ler a rota, componente Livewire, service e model envolvidos.
2. Confirmar se ha impacto de multi-tenancy, permissao ou pagamento.
3. Implementar no menor ponto coerente da arquitetura.
4. Rodar `composer lint`.
5. Rodar `php artisan test` ou `./vendor/bin/pest`.
6. Rodar `npm run build` se houver alteracao de frontend/assets.

## Comandos principais

- Instalacao inicial: `composer setup`
- Ambiente local completo: `composer dev`
- Lint: `composer lint`
- Verificacao de lint: `composer lint:check`
- Testes: `php artisan test`
- Testes via Pest: `./vendor/bin/pest` (se estourar memoria: `php -d memory_limit=1G ./vendor/bin/pest`)
- Build de assets: `npm run build`
- Dev frontend: `npm run dev`

## Observacoes de ambiente

- O CI configura credenciais do Flux antes do `composer install`.
- Os testes usam `sqlite` em memoria conforme `phpunit.xml`.
- `composer dev` sobe servidor Laravel, queue listener, pail, Vite e Reverb em paralelo.
- O repositorio pode estar com alteracoes locais em andamento; revise antes de sobrescrever arquivos ja mexidos.
