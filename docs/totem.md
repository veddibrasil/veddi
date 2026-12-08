# Totem de autoatendimento

Guia de operação e desenvolvimento. O desenho completo e as decisões de produto estão em `docs/plano-totem-autoatendimento.md`; este arquivo descreve o que **está implementado** e o que falta.

## Como funciona

O totem é mais um canal de pedido (`OrderChannel::Totem`, `order_type=pickup`), preso a um aparelho e a uma filial. O cliente monta o pedido na tela, paga (cartão ou Pix na maquininha do totem, Pix na tela quando não há maquininha, ou "pagar no caixa") e recebe uma **senha de retirada** por filial e dia. O pedido só vai para a cozinha/bar **depois de pago**.

Fluxo da tela: atração → consumo (aqui/levar) → cardápio → sugestões → revisão (cupom) → dados (nome/CPF/telefone do cupom) → pagamento → espera (cartão/Pix) → senha.

## Onde está cada coisa

| O quê | Onde |
|---|---|
| Canal e regras de canal | `app/Enums/OrderChannel.php` (totem **não** é marketplace) |
| Aparelho, tokens, pareamento | `app/Models/Kiosk*.php`, `app/Services/Kiosk/KioskPairingService.php`, `app/Http/Middleware/EnsureKioskDevice.php` (persistente no Livewire) |
| Rotas | `routes/web.php`, prefixo `/totem` (`totem` é slug reservado): `/totem/parear`, `/totem/app` (`/totem` redireciona), `/totem/api/heartbeat` |
| Tela do cliente | `app/Livewire/Kiosk/KioskApp.php`, `resources/views/livewire/kiosk/kiosk-app.blade.php`, `resources/css/kiosk.css`, `resources/js/kiosk/kiosk.js` |
| Tema (cores da empresa, contraste) | `app/Services/Kiosk/KioskTheme.php` |
| Cardápio e cotação do carrinho | `app/Services/Kiosk/KioskCatalog.php` (cache `kiosk:menu:*`, invalidado por `MenuCache`) |
| Criar pedido e cobrar | `app/Services/Kiosk/KioskOrderService.php` |
| Senha de retirada | `app/Services/Kiosk/PickupCodeGenerator.php` (`pickup_code_sequences`, por filial e dia local) |
| "Pedido pago" → cozinha | `app/Services/Kiosk/KioskPaidHandler.php` (idempotente por `orders.kiosk_released_at`) |
| Expiração do não pago | `app/Jobs/ExpireKioskOrdersJob.php` (a cada 2 min) |
| Alerta de totem offline | `php artisan kiosk:report-offline` (a cada 5 min) |
| Painel do lojista | `/admin/kiosks` (`app/Livewire/Admin/Kiosks/Index.php`), só `company_admin` |
| Módulo pago | `AddonModulePricing::MODULES['kiosk']`, `config/kiosk.php` |
| Dois PWAs separados | `PwaController`. **Totem**: `/totem/manifest.webmanifest`, `/totem/sw.js`, `/totem/offline`, escopo `/totem/`, abre em `/totem/app`, ícone roxo; tags no `layouts/kiosk` e em `kiosk/pair`. **Fila de senhas**: `/painel-senhas/{token}/manifest.webmanifest`, `/painel-senhas/sw.js`, `/painel-senhas/offline`, escopo `/painel-senhas/`, ícone verde. Views `kiosk/sw.blade.php` e `kiosk/offline.blade.php` servem os dois; ícones em `public/favicon/pwa/`. Os escopos não se cruzam, cada service worker só apaga o próprio cache e `start_url` fica sempre dentro do escopo (sem redirect de barra final) |
| Painel de senhas (TV) | `app/Services/Kiosk/QueueBoard.php`, `QueueBoardController`, view `kiosk/queue-board.blade.php`, rotas `/painel-senhas/{token}` e `/painel-senhas/{token}/dados` (`painel-senhas` é slug reservado; `/totem/painel/{token}` redireciona), link trocado ou desativado limpa a TV, coluna `branches.queue_display_token` |

## Layout da tela do cliente

Redesenhado a partir do protótipo clicável (`docs/plano-totem-autoatendimento.md` §17 e §18). CSS em pixels lógicos (`resources/css/kiosk.css`), Nunito Sans 600/700 (a fonte do sistema), cores da empresa via `KioskTheme` (`--k-*`). A tela é a `KioskApp` com as partes `livewire/kiosk/partials/` (barra superior e anel de tempo).

- **Formato** por classes no `<html>` (`kioskFormat()` em `kiosk.js`, com script no `<head>` para a primeira pintura): `k-portrait`, `k-xl` (lado maior >= 1700 px), `k-tall` (retrato >= 1700 px), `k-compact` (largura lógica < 1400 px: etapas viram "Passo 3 de 5"), `k-short` (altura lógica < 790 px) e `k-narrow` (< 700 px). A escala da interface (`ui_scale`) divide a resolução lógica.
- **Configuração por totem** (painel, "Aparência do totem"): `menu_layout` (coluna ou abas), `columns` (automático ou 2 a 5), `corner_style`, `ui_scale`, `after_add` (diálogo "Adicionado ao pedido" ou faixa com Desfazer) e `low_mode` (retrato alto: conteúdo na metade de baixo).
- **Fluxo ao adicionar**: produto com opções + `after_add=confirm` abre o diálogo (Continuar comprando, Ver meu pedido, Desfazer); produto sem opções, sugestão ou `snack` mostram a faixa de 5 s. "Meu pedido" abre a revisão direto; "Finalizar pedido" passa pelas sugestões (uma vez).
- **Seus dados**: um teclado só, escrevendo no campo em foco (nome em letras, CPF em números com máscara). Pix sem CPF volta aqui com CPF obrigatório e sem "Pular" (`needCpf`, validado também no servidor).
- **Painel de 10" e retrato estreito:** `k-tight` (largura lógica < 1100 em paisagem, ex.: 1024x600) enxuga resumo, revisão e sugestões; `k-slim` (largura < 780, ex.: 720x1280) encolhe o teclado para as 10 teclas caberem e deixa o rodapé quebrar linha em vez de sobrepor botões.
- **Erros do servidor na tela:** `kiosk.js` intercepta os erros do Livewire: 500/419 mostram um aviso e recarregam (carrinho e passo vivem em `KioskSessionStore`), 401 volta ao pareamento, falha de rede só avisa e recarrega depois de 20 s. Nunca aparece o modal nem o `confirm()` nativo do Livewire. Mais de 3 recargas em 1 minuto param e deixam o aviso na tela.
- **Onde o Pix é cobrado** (`KioskOrderService::pixOnTerminal`): maquininha conectada (módulo PDV, ativa, vinculada, da filial e vinculada ao totem) cobra o Pix nela (`payments.card_type=pix`, sem CPF nem telefone, mesma espera e cancelamento do cartão). O **QR na tela** só existe quando não há maquininha conectada (decisão de 04/12/2026): com cobrança aberta o totem avisa para procurar um atendente, e com envio recusado oferece tentar de novo ou o caixa. Não há consulta de "ligada/desligada": máquina fora do ar só aparece no envio. Maquininha é opcional para quem aceita só Pix.
- **Pix na tela exige telefone na filial:** a Vindi recusa a cobrança sem contato e o totem só coleta nome e CPF, então o telefone da filial (DDD + 8/9 dígitos) é o contato. Sem ele o painel não salva o totem com Pix e a tela não oferece Pix (`KioskConfigPayload::branchCanChargePix`).
- **Limites conhecidos**: escala 1,4x em painel de 10" (914x571 lógicos) é só para telas de 15" ou mais: pagamento e espera rolam. Contraste de marca ruim é corrigido pelo `KioskTheme` (texto e borda), não pela cor da empresa.
- **Testes**: `tests/Feature/Kiosk/KioskLayoutTest.php` (regras e tema) e `tests/Browser/kiosk/e2e.js` (fluxo real em 4 formatos; semear de novo a cada execução, o código de pareamento é de uso único).

## Cupom de desconto

Ligado por totem (`kiosks.show_coupon`, padrão **desligado**; `/admin/kiosks` › Configurar › "Aceitar cupom de desconto"). Usa os cupons da empresa (`Admin › Cupons`). Regras em `app/Services/Kiosk/KioskCoupon.php`.

- "Tem cupom?" aparece na revisão só com a opção ligada **e** algum cupom utilizável agora. O código é digitado no teclado da tela.
- Valem percentual, valor fixo e produto grátis. **Frete grátis** é recusado, assim como cupom que zeraria o pedido ou que não pega nenhum item.
- Cupom com **limite por cliente** pede telefone (DDD) na identificação, mesmo com nome e CPF desligados; sem telefone, "Sem cupom". O telefone só é gravado no pedido nesse caso. É declarado pelo cliente, sem confirmação: o limite por cliente no totem é fraco; para campanha com valor alto use também o limite total de usos.
- Cupom preso a uma forma (**dinheiro, Pix ou cartão**) filtra as formas no totem, bloqueia a troca depois de recusa e vale também no recebimento do caixa (PDV › Comandas e página do pedido).
- O desconto é recalculado a cada mudança do carrinho e de novo no `OrderService` (com trava e `expectedTotal`). Pedido cancelado ou vencido devolve o uso.
- 10 códigos errados bloqueiam novas tentativas no totem por 10 min.
- **Limite conhecido:** pedido com brinde (item a R$ 0,00) não emite NFC-e, como no chat e no PDV.
- E2E: `tests/Browser/kiosk/coupon.js`.

## Nota fiscal por totem

Como o "Emitir nota" do PDV, cada totem liga ou desliga a nota (`kiosks.issue_fiscal_note`, padrão ligado; `/admin/kiosks` › "Nota fiscal e segurança do aparelho").

- **Desligada:** o pedido nasce com `orders.fiscal_auto_skip=true` (mesma marca do caixa que desmarca a nota no PDV). A NFC-e automática não emite e o pedido fica "sem nota" no Controle de notas fiscais, onde ainda pode ser emitido à mão. A tela do cliente deixa de falar em nota ("CPF" em vez de "CPF na nota").
- **Ligada:** a nota sai pela **NFC-e automática da filial** (`FiscalAutoIssuePolicy`), depois do pedido pago e liberado, como já era. O painel mostra qual é a situação da filial: automática ligada, só manual (o totem não emite sozinho) ou sem configuração fiscal.
- Não muda o que a defesa fiscal já faz (Pix/voucher da máquina e parcelas travam a emissão).
- Antes de ligar para Pix, resolver a forma `17` e o `endToEndId` (`docs/totem-plano-producao.md`, fase 2).

## Bloqueio do aparelho (PWA)

Um site não consegue impedir o Home/Recentes do Android nem a tecla Windows; isso é do sistema. O totem faz a parte que o navegador permite e a combina com o bloqueio do aparelho. Liga/desliga por totem (`kiosks.lock_screen`, padrão ligado) e **exige o PIN do totem** (é a senha para sair).

**O que o app faz** (`kiosk.js`, `kioskShell`):
- exige **o app instalado** (`config('kiosk.require_install')`, env `KIOSK_REQUIRE_INSTALL`, padrão ligado): aberto numa aba do navegador, uma camada cobre o totem com "Instale o app do totem" (botão "Instalar o totem" quando o navegador oferece o convite `beforeinstallprompt`, guardado cedo no `layouts/kiosk`; no iPad/Safari, passo "Compartilhar › Adicionar à Tela de Início"; senão, "menu ⋮ › Instalar app"). Tela cheia de aba **não** conta. Instalado (`display-mode` fullscreen/standalone/minimal-ui), a camada some; sair do app traz a camada de volta em até 2 s. Com `KIOSK_REQUIRE_INSTALL=false` volta o modo antigo: camada "Toque para continuar" até a tela cheia (para aparelho que não instala, ex.: endereço sem HTTPS);
- a tela de **pareamento** (`/totem/parear`) esconde o campo do código enquanto o navegador oferece instalar (ou no iPad): instalar primeiro, abrir o app "Totem" e parear por lá. Navegador que não oferece instalação (já instalado ou sem suporte) mostra o campo normalmente;
- no desktop (Chrome/Edge) captura Esc/F11 e atalhos pela Keyboard Lock API, bloqueia F5/F12, Ctrl+R/W/T/N/L/P/S/U/O, DevTools e Alt+←, e prende o botão voltar do sistema (`popstate`);
- impede pinça, arrastar e menu de contexto, e mantém a tela acesa (Wake Lock);
- informa no heartbeat o modo de exibição (`display_mode`: fullscreen, standalone ou browser) e se está em tela cheia; o cartão do totem mostra "Ligado · tela cheia" ou "fora da tela cheia" (`last_display_mode`, `last_fullscreen`);
- não bloqueia aparelho que não sabe entrar em tela cheia (iPhone em aba do Safari): sem como cumprir, deixa passar.

**Como o técnico sai:** toque longo (3 s) no logo da atração, ou em "Manutenção" na camada de bloqueio (funciona também na camada de instalação, para configurar o aparelho antes de instalar), PIN, menu administrativo › "Liberar o aparelho (10 min)". Liberado, o app sai da tela cheia e solta as teclas. Ao sair do menu, ou depois de 10 min, trava de novo. Nunca abre o PIN com cartão, Pix ou falha em andamento (`KioskApp::openAdmin`); `adminSuspendLock` só vale no menu aberto e com o bloqueio ligado. PIN errado 5 vezes bloqueia 15 min (já existia).

**Para impedir também Home e atalhos do sistema** (o passo a passo está no painel):
- **Android:** ligar "Fixação de app" com "Pedir PIN antes de liberar" (Configurações › Segurança), abrir o totem e fixar em Recentes. Para soltar, o Android pede o PIN do aparelho.
- **Windows:** "Acesso atribuído" (quiosque de um app) com o Edge em tela cheia no endereço do totem.
- **iPad:** "Acesso Guiado" com código.
- Isso continua sendo o limite do PWA; o bloqueio total e à prova de vandalismo é o app nativo com device owner (K7).

Teste do bloqueio: `tests/Browser/kiosk/lock.js` (camada de instalação, app instalado simulado por `matchMedia`, voltar, atalhos, PIN, liberar/travar, bloqueio desligado) e Pest em `KioskAppTest`, `KioskAdminTest` e `KioskFoundationTest`.

## Implantação de um totem

1. Super Admin ativa **Módulo Totem** na empresa (e, se precisar de mais que 3 totens, ajusta o limite). Cartão ainda exige o módulo PDV.
2. Em **Produtos**, liberar cada produto em "Disponível no Totem" (nasce desligado) e marcar os que sugerem venda extra.
3. Em **Totens**, cadastrar o totem: filial, formas de pagamento, maquininha (se cartão), PIN e mensagens.
4. **Gerar código de pareamento** e digitar no aparelho em `/totem/parear`. O código vale 15 min, é de uso único e aparece uma vez.
5. Pré-requisito da cozinha: a tela do Veddi precisa estar aberta e pareada numa estação com QZ Tray para imprimir a via de produção (o totem não imprime a cozinha sozinho).

### Instalar o app no aparelho (PWA)

O totem é instalável: o Chrome/Edge/Safari abrem `/totem/app` em tela cheia, sem a barra do navegador. A tela **Totens** (`/admin/kiosks`) mostra o endereço do totem e do pareamento com botão Copiar e o passo a passo para o lojista. Resumo:

1. Abrir `https://<domínio>/totem` no aparelho (Chrome no Android/Windows, Edge no Windows, Safari no iPad).
2. Instalar: Android = botão "Instalar o totem" na tela de pareamento ou menu ⋮ › Instalar app; Windows = ícone de instalar na barra de endereço; iPad = Compartilhar › Adicionar à Tela de Início.
3. Abrir o app instalado e **parear dentro dele** (no iPad o app instalado tem armazenamento separado do Safari, então o cookie do pareamento precisa nascer lá).
4. Travar o aparelho no app (Android: fixar tela/app de quiosque; Windows: acesso atribuído).

Detalhes: manifest com `display: fullscreen`, `start_url` `/totem/app`, `scope` `/totem/`, ícones em `public/favicon/pwa/`. O service worker só cobre a **navegação** (se a rede cair mostra `/totem/offline`, que volta sozinho); nenhum dado de Livewire, pagamento ou cliente passa por cache. Para forçar atualização nos aparelhos, troque a versão do cache em `PwaController` (`serviceWorker` ou `boardServiceWorker`). Não é um APK: o app Android nativo (K7) continua pendente.

A maquininha do totem só pode estar em **um** totem, precisa ser da **mesma filial** e estar `active`. O PDV também pode usá-la, uma cobrança por vez: com a máquina ocupada, o outro canal avisa e não envia (o totem oferece tentar de novo ou pagar no caixa). Cobrança em revisão (`needs_review`) não segura a máquina para o PDV.

## Regras que não podem quebrar

- preço e total só no servidor; o aparelho nunca escolhe maquininha, filial nem canal (`KioskApp` guarda tudo em `#[Locked]`);
- pedido do totem só vai para cozinha/impressão **depois de pago e uma vez só** (`KioskPaidHandler`); `NewOrderPlaced::printOnArrival` é falso para totem não pago;
- `OrderChannel::isMarketplace()` nunca inclui o totem; filtros/relatórios têm canal próprio ("Totem");
- a cobrança de cartão é gravada junto com o pedido (commit) e só depois enviada à máquina (`CardTerminalPaymentService::open` + `send`); `sending` parado há mais de 2 min vai para revisão (`FlagStaleCardTerminalPaymentsJob`, `CONNECTTEF_STALE_SENDING_MINUTES`);
- envio da cobrança sem confirmação (conexão ou 5xx nas duas tentativas, mesma referência) nunca vira "falha" no totem: fica `needs_review`, sem nova cobrança e sem cancelamento até a conciliação (`CardTerminalPaymentService::markSendUnconfirmed`); aprovação tardia conclui a venda, e aprovação com pedido já pago por outra cobrança é sinalizada como possível cobrança em dobro;
- cartão aprovado com valor diferente do cobrado nunca libera sozinho: o pedido fica segurado até o gerente decidir em Conciliar maquininha (`docs/maquininha-producao.md`, §7);
- **quem cancela é a maquininha** (decisão de 04/12/2026): a espera não tem botão de cancelar, só a instrução de cancelar nela; chega `pagamento.recusado` e o totem oferece outra forma no mesmo pedido. Cancelamento pelo cliente (`OPERAÇÃO CANCELADA`) e "terminal ocupado" não gastam as 3 tentativas (teto de 10 cobranças por pedido). A remoção pelo sistema só sai pelo link "A maquininha não respondeu" (20 s depois) ou no fim do prazo da tela, porque ela pode calar o aviso da máquina;
- desistência no cartão nunca vira "não pagou" sozinha: fica `cancel_requested`/`needs_review` e quem decide é a máquina, o atendente no próprio totem (PIN, `releaseUnpaidCharge`) ou a conciliação; cobrança de cartão aberta nunca é cancelada pelo job de expiração;
- a tela "Não conseguimos confirmar" continua consultando o pedido: aprovação atrasada mostra a senha e recusa atrasada oferece outra forma;
- uma cobrança de cartão aberta por totem, exceto a que o cliente cancelou e teve a remoção aceita (decisão de 04/12/2026): o totem pede para cancelar na máquina e oferece outra forma (crédito, débito ou Pix no mesmo pedido; caixa em pedido novo), sem gastar o limite de tentativas; a antiga segue pendente em Conciliar maquininha e, se for aprovada depois, o pedido vai ao preparo com aviso no sino (lock no `kiosks`); parcelamento desligado (forma fixa, `parcelas=1`);
- Pix exige CPF válido; QR vencido = pedido cancelado (estoque volta) + **pedido novo com a mesma senha**; Pix pago depois do cancelamento cai no estorno automático existente (`ProcessVindiWebhook`, `$closed`);
- "pagar no caixa" é `payment_on_delivery=true`: o operador recebe em `PDV › Comandas` (fluxo normal de pagamento) ou em `Pedidos › Confirmar pagamento`, escolhe a forma e **precisa de caixa aberto**;
- não há limite de pedidos "pagar no caixa" em aberto (`kiosks.max_open_counter_orders` = 0; a loja pode pôr um em `/admin/kiosks`). Sem pagamento, o pedido expira em 20 min e devolve o estoque;
- token do aparelho (sha256 no banco), PIN, código de pareamento, CPF e telefone nunca vão para log;
- consultas fora de request usam `withoutGlobalScopes()` com `company_id` explícito.

## Impressão: senha, recibo e nota

São **duas impressões**: um **cupom único com senha e recibo**, que sai na hora (itens, total e, se pago, forma, bandeira, autorização e NSU), e a **nota fiscal (DANFE NFC-e)**, separada, quando a SEFAZ autorizar. Assim a nota nunca atrasa a senha. Sem impressora (`none`) o cliente anota ou fotografa a senha (e pode ver o QR da nota na tela). Até 2 vias de cada (`kiosk.print.max_copies`). Falha de impressão nunca mexe no pedido nem no financeiro.

| Documento | Quando sai | Maquininha (`smartpos`) | Impressora do aparelho (`device`) |
|---|---|---|---|
| Cupom (senha + recibo) | automático, também no "pagar no caixa" | imagem PNG, senha grande | senha em fonte 6x6 |
| Nota fiscal | conforme `kiosks.fiscal_print` | imagem PNG com QR Code (~31 mm) | ESC/POS ou HTML com QR |

- **`kiosks.fiscal_print`** (`/admin/kiosks` › "Impressão da nota fiscal"): `ask` (padrão) = o cliente toca em "Imprimir nota fiscal"; `auto` = sai sozinha ao autorizar. A automática é disparada pela tela de pedido confirmado (`refreshDone`, poll de 3 s): a contagem para voltar ao início fica parada por até 90 s enquanto a nota sai, e a NFC-e do totem vai pela fila `default` com 3 s de espera (`FISCAL_AUTO_ISSUE_KIOSK_DELAY`); se o cliente sair antes de a SEFAZ autorizar, não imprime (para não sair papel em cima do pagamento do próximo) e ele pede no balcão.
- O DANFE da maquininha (`KioskTicketText::danfe`) usa itens, descontos e pagamento do que foi enviado à SEFAZ (`request_payload`), não do pedido. Em papel, o QR precisa ter 25 mm ou mais. Troco e tributos aproximados (Lei 12.741) só saem se vierem no envio: **conferir o leiaute com o contador** antes de usar em produção.
- Nada é truncado: nome longo quebra em mais linhas. A imagem tem margem lateral e folga no fim para passar da serrilha.
- Na Smart POS Mercado Pago, impressão que saiu chega como `impressao.falhou` sem código e com "Impressão realizada com sucesso": isso conta como impresso (`ProcessCardTerminalEvent::printedAnyway`).
- **A maquininha decodifica o `base64` como imagem** (confirmado em 03/12 numa Smart POS real: texto puro volta como `impressao.falhou` "Bitmap.getWidth() on a null object").
- O cupom leva `NAO E DOCUMENTO FISCAL` (§ 4º) e não tem nome, CPF ou telefone. O DANFE leva o CPF que o cliente pôs na nota.
- Nota na tela: "saindo" enquanto a NFC-e automática processa; "peça no balcão" quando a filial não emite sozinha, a nota foi rejeitada ou o pedido está fora da automática; nada quando o totem tem a nota desligada ou a empresa não usa o módulo fiscal.
- **Maquininha:** `PrintKioskTicketJob` desenha o texto em PNG (`KioskTicketImage`, GD com FreeType; `CONNECTTEF_PRINT_WIDTH` 32 colunas, `CONNECTTEF_PRINT_PIXELS` 384) e envia ao `/v1/print-jobs`. Exige maquininha no totem, mesmo em totem só de "pagar no caixa" (o painel valida). Referências `kt-` (cupom, acompanhada pelo webhook `impressao.*`) e `kn-` (DANFE, sem acompanhamento). Se a maquininha avisar falha do cupom, a tela de sucesso mostra (poll de 3 s).
- **Impressora do aparelho:** `KioskPrintDocuments` manda ESC/POS e HTML; `resources/js/kiosk/printer.js` escolhe o caminho, guardado no próprio aparelho. Sem escolha, usa o QZ Tray na impressora da filial (nota na marcada para nota fiscal; filial sem impressora: a padrão do computador) e nunca abre o diálogo do navegador. Configurar em: menu administrativo › "Impressora deste aparelho" › "Imprimir teste". `KIOSK_PRINT_COLUMNS`: 48 (80 mm) ou 32 (58 mm).

| Aparelho | Caminho | O que precisa |
|---|---|---|
| Android, ChromeOS, Linux | "Conectar impressora USB" (WebUSB) | térmica ESC/POS no cabo USB; sem diálogo. O Chrome só lembra a permissão de aparelho USB com número de série; sem ele, parear de novo depois de religar |
| Windows, Linux, macOS | **Automática** (padrão): impressora da filial, como no PDV; ou "Escolher no QZ Tray" | QZ Tray aberto na máquina do totem (mesmo preparo do PDV, `docs/qz-tray-setup.md`); sem diálogo. **Preferido** |
| Windows (sem QZ Tray) | "Usar impressora do sistema" | térmica como impressora padrão e Chrome/Edge iniciado com `--kiosk-printing`; sem a flag aparece o diálogo na frente do cliente. O navegador não informa se saiu papel |
| iPad | não suportado | o Safari não tem WebUSB e sempre abre o diálogo: usar a maquininha |
| Totem com impressora embutida (SK210, MK15) | a confirmar | se a impressora não aparecer como USB, só com app nativo e SDK do fabricante (K7) |

Testes: `tests/Feature/Kiosk/KioskPrintingTest.php`. **Falta testar em hardware real** (térmica USB, `--kiosk-printing` e `print-jobs` da maquininha).

## Painel de senhas (TV do salão)

Tela branca, sem login, para a TV: duas colunas, **Preparando** (pedidos do totem pagos e liberados, status `paid`/`preparing`) e **Pronto** (status `ready`, some depois de `kiosk.queue_board.ready_minutes`, 20 min). Mostra só a senha (nunca nome, valor, itens ou telefone). Senha que acaba de ficar pronta pulsa por alguns segundos. É instalável como app próprio ("Senhas", botão "Instalar o painel"). Atualiza por polling em `/painel-senhas/{token}/dados` a cada 3 s, mantém a tela acesa (Wake Lock), tem botão de tela cheia (aparece ao mexer o mouse/tocar) e recarrega a cada 6 h.

- **Acesso:** link secreto por filial (`branches.queue_display_token`, 40 caracteres). Em `/admin/kiosks` o `company_admin` cria, troca (o link antigo morre na hora) ou desativa. Só filial com totem ganha painel. Módulo desligado, filial inativa ou token inválido = 404.
- **Privacidade:** o token está na URL, então a resposta sai com `Cache-Control: no-store`, `Referrer-Policy: no-referrer` (o `SecurityHeaders` respeita a política já definida) e `noindex`. A consulta usa `withoutGlobalScopes()` com `company_id` explícito.
- **Limites:** `kiosk.queue_board.max_per_column` (24) por coluna, com "+N" no excesso; o tamanho dos números diminui conforme a quantidade para não rolar.
- **Escopo:** só pedidos do canal totem (a senha é do totem). Chat, PDV e marketplaces não entram.
- Pendências: som de chamada (o navegador exige um toque para liberar áudio, inviável em TV sem controle), chamada por nome do cliente, voz.

## Operação extra

- **Receber no caixa (mesma tela das comandas):** em `PDV › Comandas` (`TabTerminal`), os pedidos "pagar no caixa" aparecem num bloco **Totem — aguardando pagamento no caixa** acima das mesas, com a senha em destaque (atualiza a cada 10 s). Clicar abre o fechamento normal de comanda (dinheiro com troco, Pix, cartão, split, nota fiscal): `HasOpenTabs::closeTab` trata o totem (`findClosableOrder`, `kioskCounterOrders`) sem desconto manual, sem taxa de serviço e sem consumo de funcionário; trava a linha (`lockForUpdate`) e confere `needsPdvPaymentConfirmation` dentro da transação (dois caixas não cobram duas vezes); o pagamento entra no caixa de quem recebeu e `KioskPaidHandler` libera cozinha/impressão uma vez só. Garçom não vê nem recebe. O caixa precisa estar aberto (a tela já exige). Não há item de menu próprio: o recebimento fica só nesse fluxo do caixa.
- **Fila de leitura** (`/admin/kiosks/caixa`, sem link no menu — o link foi retirado para não duplicar o fluxo do caixa): abrir o pedido e usar `Confirmar pagamento` (forma escolhida, caixa aberto) segue valendo. O kanban de Pedidos **não** recebe pedido do totem (mostra aviso): sem forma de recebimento e sem liberar a cozinha.
- **Impressão:** ver a seção "Impressão: senha, recibo e nota".
- **Defesa fiscal:** cartão aprovado com forma fora de crédito/débito (Pix/voucher da máquina) ou com parcelas no totem vira `needs_review`, alerta `critical` e trava a NFC-e automática do pedido (`fiscal_auto_skip`).
- **Menu administrativo no aparelho:** toque longo (3 s) no logo da atração → PIN (validado no servidor; 5 erros bloqueiam 15 min e alertam). Mostra status e recarrega o cardápio.

- **Cobrança do módulo:** a tela `Assinatura` tem o card "Módulo Totem" (ativar com cartão, cancelar). Entra na mesma fatura Asaas, cobra o proporcional e, ao cancelar, desativa os totens da empresa.
- **Heartbeat:** o aparelho web avisa `/totem/api/heartbeat` a cada 60 s (painel mostra online/offline; `kiosk:report-offline` alerta).
- **Testes do PWA e do painel de senhas:** `tests/Feature/Kiosk/KioskQueueBoardTest.php`.
- **E2E:** `tests/Browser/kiosk/` (Playwright; ver README) cobre o fluxo completo e audita alvos de toque em 4 formatos.

## Pendências (não implementado)

- **K0 (hardware/fornecedor):** formato do `print-jobs` do ConnectTEF, tempo máximo da operação na máquina, `comprovante.visualizar=false` na L400, Pix `17` na NFC-e (Focus), validade real do QR Pix (Vindi).
- **Bancada de impressão** (térmica USB, Windows com `--kiosk-printing`, `print-jobs`), SDK de impressora embutida (Gertec/Elgin) e app Android nativo (K7). O painel de senhas básico (K8) já existe; falta som/voz.
- **NFC-e de Pix no totem:** testar a forma `17` na homologação da Focus antes de prometer.
- Protótipo revisado com lojista e leigos (K1.5), teste de usabilidade (K6), observação por produto no totem, idiomas EN/ES, cobrança de teste R$ 0,01 no menu administrativo.
