# Totem de autoatendimento

Guia de operação e desenvolvimento. O desenho completo e as decisões de produto estão em `docs/plano-totem-autoatendimento.md`; este arquivo descreve o que **está implementado** e o que falta.

## Como funciona

O totem é mais um canal de pedido (`OrderChannel::Totem`, `order_type=pickup`), preso a um aparelho e a uma filial. O cliente monta o pedido na tela, paga (cartão na maquininha dedicada, Pix na tela ou "pagar no caixa") e recebe uma **senha de retirada** por filial e dia. O pedido só vai para a cozinha/bar **depois de pago**.

Fluxo da tela: atração → consumo (aqui/levar) → cardápio → sugestões → revisão (cupom) → dados (nome/CPF/telefone do cupom) → pagamento → espera (cartão/Pix) → senha.

## Onde está cada coisa

| O quê | Onde |
|---|---|
| Canal e regras de canal | `app/Enums/OrderChannel.php` (totem **não** é marketplace) |
| Aparelho, tokens, pareamento | `app/Models/Kiosk*.php`, `app/Services/Kiosk/KioskPairingService.php`, `app/Http/Middleware/EnsureKioskDevice.php` (persistente no Livewire) |
| Rotas | `routes/web.php`, prefixo `/totem` (`totem` é slug reservado): `/totem/parear`, `/totem`, `/totem/api/heartbeat` |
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
| Totem instalável (PWA) | `PwaController` (`/totem/manifest.webmanifest`, `/totem/sw.js`, `/totem/offline`), views `kiosk/sw.blade.php` e `kiosk/offline.blade.php`, tags no `layouts/kiosk` e em `kiosk/pair` |
| Painel de senhas (TV) | `app/Services/Kiosk/QueueBoard.php`, `QueueBoardController`, view `kiosk/queue-board.blade.php`, rotas `/totem/painel/{token}` e `/totem/painel/{token}/dados`, coluna `branches.queue_display_token` |

## Layout da tela do cliente

Redesenhado a partir do protótipo clicável (`docs/plano-totem-autoatendimento.md` §17 e §18). CSS em pixels lógicos (`resources/css/kiosk.css`), Nunito Sans 600/700 (a fonte do sistema), cores da empresa via `KioskTheme` (`--k-*`). A tela é a `KioskApp` com as partes `livewire/kiosk/partials/` (barra superior e anel de tempo).

- **Formato** por classes no `<html>` (`kioskFormat()` em `kiosk.js`, com script no `<head>` para a primeira pintura): `k-portrait`, `k-xl` (lado maior >= 1700 px), `k-tall` (retrato >= 1700 px), `k-compact` (largura lógica < 1400 px: etapas viram "Passo 3 de 5"), `k-short` (altura lógica < 790 px) e `k-narrow` (< 700 px). A escala da interface (`ui_scale`) divide a resolução lógica.
- **Configuração por totem** (painel, "Aparência do totem"): `menu_layout` (coluna ou abas), `columns` (automático ou 2 a 5), `corner_style`, `ui_scale`, `after_add` (diálogo "Adicionado ao pedido" ou faixa com Desfazer) e `low_mode` (retrato alto: conteúdo na metade de baixo).
- **Fluxo ao adicionar**: produto com opções + `after_add=confirm` abre o diálogo (Continuar comprando, Ver meu pedido, Desfazer); produto sem opções, sugestão ou `snack` mostram a faixa de 5 s. "Meu pedido" abre a revisão direto; "Finalizar pedido" passa pelas sugestões (uma vez).
- **Seus dados**: um teclado só, escrevendo no campo em foco (nome em letras, CPF em números com máscara). Pix sem CPF volta aqui com CPF obrigatório e sem "Pular" (`needCpf`, validado também no servidor).
- **Painel de 10" e retrato estreito:** `k-tight` (largura lógica < 1100 em paisagem, ex.: 1024x600) enxuga resumo, revisão e sugestões; `k-slim` (largura < 780, ex.: 720x1280) encolhe o teclado para as 10 teclas caberem e deixa o rodapé quebrar linha em vez de sobrepor botões.
- **Erros do servidor na tela:** `kiosk.js` intercepta os erros do Livewire: 500/419 mostram um aviso e recarregam (carrinho e passo vivem em `KioskSessionStore`), 401 volta ao pareamento, falha de rede só avisa e recarrega depois de 20 s. Nunca aparece o modal nem o `confirm()` nativo do Livewire. Mais de 3 recargas em 1 minuto param e deixam o aviso na tela.
- **Pix exige telefone na filial:** a Vindi recusa a cobrança sem contato e o totem só coleta nome e CPF, então o telefone da filial (DDD + 8/9 dígitos) é o contato. Sem ele o painel não salva o totem com Pix e a tela não oferece Pix (`KioskConfigPayload::branchCanChargePix`).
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
3. Em **Totens**, cadastrar o totem: filial, formas de pagamento, maquininha dedicada (se cartão), PIN e mensagens.
4. **Gerar código de pareamento** e digitar no aparelho em `/totem/parear`. O código vale 15 min, é de uso único e aparece uma vez.
5. Pré-requisito da cozinha: a tela do Veddi precisa estar aberta e pareada numa estação com QZ Tray para imprimir a via de produção (o totem não imprime a cozinha sozinho).

### Instalar o app no aparelho (PWA)

O totem é instalável: o Chrome/Edge/Safari abrem `/totem` em tela cheia, sem a barra do navegador. A tela **Totens** (`/admin/kiosks`) mostra o endereço do totem e do pareamento com botão Copiar e o passo a passo para o lojista. Resumo:

1. Abrir `https://<domínio>/totem` no aparelho (Chrome no Android/Windows, Edge no Windows, Safari no iPad).
2. Instalar: Android = botão "Instalar o totem" na tela de pareamento ou menu ⋮ › Instalar app; Windows = ícone de instalar na barra de endereço; iPad = Compartilhar › Adicionar à Tela de Início.
3. Abrir o app instalado e **parear dentro dele** (no iPad o app instalado tem armazenamento separado do Safari, então o cookie do pareamento precisa nascer lá).
4. Travar o aparelho no app (Android: fixar tela/app de quiosque; Windows: acesso atribuído).

Detalhes: manifest com `display: fullscreen`, `start_url`/`scope` `/totem/`, ícones em `public/favicon/`. O service worker só cobre a **navegação** (se a rede cair mostra `/totem/offline`, que volta sozinho); nenhum dado de Livewire, pagamento ou cliente passa por cache. Para forçar atualização nos aparelhos, troque `CACHE` em `kiosk/sw.blade.php`. Não é um APK: o app Android nativo (K7) continua pendente.

Maquininha dedicada: some do seletor do PDV, só pode estar em **um** totem e precisa ser da **mesma filial** e estar `active`.

## Regras que não podem quebrar

- preço e total só no servidor; o aparelho nunca escolhe maquininha, filial nem canal (`KioskApp` guarda tudo em `#[Locked]`);
- pedido do totem só vai para cozinha/impressão **depois de pago e uma vez só** (`KioskPaidHandler`); `NewOrderPlaced::printOnArrival` é falso para totem não pago;
- `OrderChannel::isMarketplace()` nunca inclui o totem; filtros/relatórios têm canal próprio ("Totem");
- a cobrança de cartão é gravada junto com o pedido (commit) e só depois enviada à máquina (`CardTerminalPaymentService::open` + `send`); `sending` parado há mais de 2 min vai para revisão (`FlagStaleCardTerminalPaymentsJob`, `CONNECTTEF_STALE_SENDING_MINUTES`);
- envio da cobrança sem confirmação (conexão ou 5xx nas duas tentativas, mesma referência) nunca vira "falha" no totem: fica `needs_review`, sem nova cobrança e sem cancelamento até a conciliação (`CardTerminalPaymentService::markSendUnconfirmed`); aprovação tardia conclui a venda, e aprovação com pedido já pago por outra cobrança é sinalizada como possível cobrança em dobro;
- cartão aprovado com valor diferente do cobrado nunca libera sozinho: o pedido fica segurado até o gerente decidir em Conciliar maquininha (`docs/maquininha-producao.md`, §7);
- desistência no cartão nunca vira "não pagou" sozinha: fica `cancel_requested`/`needs_review` e a conciliação decide; cobrança de cartão aberta nunca é cancelada pelo job de expiração;
- uma cobrança de cartão aberta por totem (lock no `kiosks`); parcelamento desligado (forma fixa, `parcelas=1`);
- Pix exige CPF válido; QR vencido = pedido cancelado (estoque volta) + **pedido novo com a mesma senha**; Pix pago depois do cancelamento cai no estorno automático existente (`ProcessVindiWebhook`, `$closed`);
- "pagar no caixa" é `payment_on_delivery=true`: o operador recebe em `PDV › Comandas` (fluxo normal de pagamento) ou em `Pedidos › Confirmar pagamento`, escolhe a forma e **precisa de caixa aberto**;
- token do aparelho (sha256 no banco), PIN, código de pareamento, CPF e telefone nunca vão para log;
- consultas fora de request usam `withoutGlobalScopes()` com `company_id` explícito.

## Painel de senhas (TV do salão)

Tela branca, sem login, para a TV: duas colunas, **Preparando** (pedidos do totem pagos e liberados, status `paid`/`preparing`) e **Pronto** (status `ready`, some depois de `kiosk.queue_board.ready_minutes`, 20 min). Mostra só a senha (nunca nome, valor, itens ou telefone). Senha que acaba de ficar pronta pulsa por alguns segundos. Atualiza por polling em `/totem/painel/{token}/dados` a cada 3 s, mantém a tela acesa (Wake Lock), tem botão de tela cheia (aparece ao mexer o mouse/tocar) e recarrega a cada 6 h.

- **Acesso:** link secreto por filial (`branches.queue_display_token`, 40 caracteres). Em `/admin/kiosks` o `company_admin` cria, troca (o link antigo morre na hora) ou desativa. Só filial com totem ganha painel. Módulo desligado, filial inativa ou token inválido = 404.
- **Privacidade:** o token está na URL, então a resposta sai com `Cache-Control: no-store`, `Referrer-Policy: no-referrer` (o `SecurityHeaders` respeita a política já definida) e `noindex`. A consulta usa `withoutGlobalScopes()` com `company_id` explícito.
- **Limites:** `kiosk.queue_board.max_per_column` (24) por coluna, com "+N" no excesso; o tamanho dos números diminui conforme a quantidade para não rolar.
- **Escopo:** só pedidos do canal totem (a senha é do totem). Chat, PDV e marketplaces não entram.
- Pendências: som de chamada (o navegador exige um toque para liberar áudio, inviável em TV sem controle), chamada por nome do cliente, voz.

## Operação extra

- **Receber no caixa (mesma tela das comandas):** em `PDV › Comandas` (`TabTerminal`), os pedidos "pagar no caixa" aparecem num bloco **Totem — aguardando pagamento no caixa** acima das mesas, com a senha em destaque (atualiza a cada 10 s). Clicar abre o fechamento normal de comanda (dinheiro com troco, Pix, cartão, split, nota fiscal): `HasOpenTabs::closeTab` trata o totem (`findClosableOrder`, `kioskCounterOrders`) sem desconto manual, sem taxa de serviço e sem consumo de funcionário; trava a linha (`lockForUpdate`) e confere `needsPdvPaymentConfirmation` dentro da transação (dois caixas não cobram duas vezes); o pagamento entra no caixa de quem recebeu e `KioskPaidHandler` libera cozinha/impressão uma vez só. Garçom não vê nem recebe. O caixa precisa estar aberto (a tela já exige). Não há item de menu próprio: o recebimento fica só nesse fluxo do caixa.
- **Fila de leitura** (`/admin/kiosks/caixa`, sem link no menu — o link foi retirado para não duplicar o fluxo do caixa): abrir o pedido e usar `Confirmar pagamento` (forma escolhida, caixa aberto) segue valendo. O kanban de Pedidos **não** recebe pedido do totem (mostra aviso): sem forma de recebimento e sem liberar a cozinha.
- **Impressão da senha** (`printer_mode=smartpos`): `PrintKioskTicketJob` envia texto ASCII de largura fixa (`CONNECTTEF_PRINT_WIDTH`, padrão 32) ao `/v1/print-jobs`. A **senha sai em letras grandes** (5 linhas de blocos `#`, só ASCII) e repetida em linha simples embaixo. Quem escolhe **pagar no caixa** recebe o cupom "PAGUE NO CAIXA" na hora da escolha (a tela de senha some em 20 s e o cupom é o que ele leva ao balcão; também sai ao trocar do cartão para o caixa); quem paga por cartão/Pix recebe "RETIRE NO BALCAO" depois de pago, uma vez só. Pagou no caixa depois de já ter o cupom: não imprime outro. A tela mostra a senha grande e, no modo smartpos, "Pegue o cupom com a senha na maquininha". O formato do `base64` ainda é **A CONFIRMAR** com o ConnectTEF (teste de bancada). Falha só marca `orders.kiosk_ticket_status` (`queued|sent|printed|failed`); `impressao.*` nunca toca o financeiro e só atualiza o pedido que tem a referência exata da impressão (`orders.kiosk_ticket_ref`, `kt-{pedido}-{uuid}`), com o documento do cliente conferido quando o evento o traz.
- **Defesa fiscal:** cartão aprovado com forma fora de crédito/débito (Pix/voucher da máquina) ou com parcelas no totem vira `needs_review`, alerta `critical` e trava a NFC-e automática do pedido (`fiscal_auto_skip`).
- **Menu administrativo no aparelho:** toque longo (3 s) no logo da atração → PIN (validado no servidor; 5 erros bloqueiam 15 min e alertam). Mostra status e recarrega o cardápio.

- **Cobrança do módulo:** a tela `Assinatura` tem o card "Módulo Totem" (ativar com cartão, cancelar). Entra na mesma fatura Asaas, cobra o proporcional e, ao cancelar, desativa os totens da empresa.
- **Heartbeat:** o aparelho web avisa `/totem/api/heartbeat` a cada 60 s (painel mostra online/offline; `kiosk:report-offline` alerta).
- **Testes do PWA e do painel de senhas:** `tests/Feature/Kiosk/KioskQueueBoardTest.php`.
- **E2E:** `tests/Browser/kiosk/` (Playwright; ver README) cobre o fluxo completo e audita alvos de toque em 4 formatos.

## Pendências (não implementado)

- **K0 (hardware/fornecedor):** formato do `print-jobs` do ConnectTEF, tempo máximo da operação na máquina, `comprovante.visualizar=false` na L400, Pix `17` na NFC-e (Focus), validade real do QR Pix (Vindi).
- **Impressão `device`** (impressora do aparelho, SDK Gertec/Elgin) e app Android nativo (K7). O painel de senhas básico (K8) já existe; falta som/voz.
- **NFC-e de Pix no totem:** testar a forma `17` na homologação da Focus antes de prometer.
- Protótipo revisado com lojista e leigos (K1.5), teste de usabilidade (K6), observação por produto no totem, idiomas EN/ES, cobrança de teste R$ 0,01 no menu administrativo.
