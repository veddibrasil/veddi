# Totem: plano para produção

Atualizado em 01/12/2026. Parte do que está implementado (`docs/totem.md`) e do desenho original (`docs/plano-totem-autoatendimento.md`). Este arquivo só lista o que falta para o módulo ir ao ar, em ordem, com critério de pronto. Prazos são estimativas, não compromissos.

## 1. Onde estamos

**Pronto e testado:** fluxo completo da tela (atração até a senha), pagamento por cartão (ConnectTEF), Pix na tela (Vindi) e "pagar no caixa" (recebido em PDV > Comandas), liberação única para cozinha/impressão (`KioskPaidHandler`), expiração de pedidos não pagos, pareamento, PWA, painel de senhas da TV, painel do lojista, cobrança do módulo, heartbeat e alerta de totem offline. 101 testes Pest do totem passam e a auditoria de layout em 8 tamanhos de tela (1024x600 a 2160x3840) não acusa corte, sobreposição ou alvo menor que 64 px.

**Corrigido na revisão de 01/12:** revisão e sugestões em 1024x600, teclado e rodapé em 720x1280, `newQr` abrindo segundo pedido se o Pix fosse pago na corrida, Pix oferecido em filial sem telefone, e erros do Livewire (500/419/401/sem rede) que abriam modal ou `confirm()` nativo no aparelho.

**Ainda não é produção porque:** a branch `feat/totem-autoatendimento` está empilhada sobre a integração da maquininha, que também não foi para a `main`, e faltam validações que dependem de hardware, fornecedor e SEFAZ (seções 3 a 5).

## 2. Fase 0: levar o código à produção (sem ligar para nenhum cliente)

Ordem importa: o totem depende da maquininha.

1. **Revisar e mesclar a integração da maquininha** (`feat/maquininha-camada-1`, plano em `docs/plano-integracao-maquininha.md`). Pendências conhecidas dela que afetam o totem: webhook com token vazio (recusa tudo), CNPJ das credenciadoras além da Rede, Super Admin > Maquininhas.
2. **Mesclar `feat/totem-autoatendimento`** em `dev` e depois `main`. Há 19 commits à frente da `main`; as migrations do totem vêm junto com as da maquininha:
   - `2026_11_28_000001` a `000004` (detalhes de cartão e tabelas da maquininha);
   - `2026_11_30_000001` (remove colunas de cobrança da maquininha);
   - `2026_11_30_000002` (colunas do totem em tabelas existentes), `000003` (tabelas do totem), `000004` (`branches.queue_display_token`).
   Rodar `migrate` **antes** do código novo (regra do projeto) e conferir em staging com cópia do banco, não só em sqlite.
3. **Variáveis no Cloud:** `CONNECTTEF_BASE_URL`, `CONNECTTEF_API_KEY`, `CONNECTTEF_WEBHOOK_TOKEN` (obrigatório, vazio recusa todo webhook) e `CONNECTTEF_PRINT_WIDTH` se a bobina não for de 32 colunas. Confirmar `APP_URL` público (a Vindi recusa `url_notification` com host local).
4. **Agendador e fila:** conferir que `expire-kiosk-orders` (a cada 2 min) e `kiosk:report-offline` (a cada 5 min) aparecem em `schedule:list` e que a fila `default` tem worker. O job de impressão `PrintKioskTicketJob` usa a fila `default`.
5. **Build de assets:** `npm run build` inclui `kiosk.css` e `kiosk.js` (já estão nos `input` do `vite.config.js`). Depois do deploy, abrir `/totem/parear` e conferir que o CSS carrega.
6. **Mensagens no Discord:** o canal `discord` recebe alertas críticos do totem (PIN bloqueado, cartão em revisão, totem offline). Confirmar que o webhook de produção está configurado.

**Pronto quando:** staging sobe com as migrations, `php artisan test` não regride fora do que já falhava por ambiente (view compilada com caminho `/var/www/html`) e o parear/pedido "pagar no caixa" funciona em staging.

### Verificado em 03/12/2026

- Migrations `2026_11_28_000001` a `2026_12_02_000002` (12, inclui as do guia de primeiros passos) em **MySQL 8** descartável: sobem sobre o esquema da `main`, revertem e sobem de novo. Falta repetir com cópia do banco de produção (volume de dados).
- Testes do totem rodam também em MySQL 8 (antes da mudança de valor divergente); `schedule:list` mostra `expire-kiosk-orders`, `kiosk:report-offline` e `FlagStaleCardTerminalPaymentsJob`; `cloud.yaml` tem worker `critical` e `default`; `npm run build` gera `kiosk.css`/`kiosk.js`; merge com `origin/main` sem conflito.
- Corrigido: aprovação da maquininha rejeitada em empresa com dois cadastros ConnectTEF (troca de CPF/CNPJ); estorno sem resposta marcado como falho (permitia estornar duas vezes); webhook de estorno antes da referência ficava órfão; expiração do totem parava com 100 cobranças em revisão; inatividade na tela de falha agora libera o pedido; Pix em totem sem campo de CPF prendia o cliente.

**Resolvido em 03/12:** valor aprovado na maquininha diferente do cobrado segura o pedido até o gerente liberar ou cancelar (`docs/maquininha-producao.md`, §7). Muda a regra do plano da maquininha §3.7, que só gravava o valor real e alertava.

**Resolvido em 03/12 (não é do totem, vai no mesmo deploy):** cobrança dupla na ativação do cadastro. Antes de cobrar, o sistema consulta o Asaas pela referência da empresa (`setup_fee_{id}`) e reaproveita cobrança já paga; a assinatura usa `activation_sub_{id}` (as mensalidades herdam a referência, por isso é separada) e é reaproveitada ou limpa. Falha de gravação não estorna: a próxima tentativa ou o webhook concluem. A assinatura aberta pelo webhook da taxa passa a vencer no mês seguinte (antes vencia no dia seguinte, cobrando o 1º mês de novo). Cobrança paga de valor menor que o do plano ou em análise de risco bloqueia nova tentativa e, no primeiro caso, alerta no Discord. Consultas conferidas no sandbox do Asaas.

## 3. Fase 1: bancada de hardware (K0), 1 semana, em paralelo à Fase 0

Precisa de uma maquininha real de teste por adquirente que o primeiro cliente usa, o aparelho do totem e acesso ao suporte do ConnectTEF.

| # | Teste | Critério de pronto | Se falhar |
|---|---|---|---|
| H1 | Cobrança crédito e débito com a maquininha dedicada | Aprovada chega por webhook em até poucos segundos e o pedido libera cozinha uma vez | Corrigir mapeamento; sem isso não há cartão no piloto |
| H2 | Cliente desiste na maquininha e volta à tela | Pedido fica `cancel_requested`/`needs_review`, nunca "não pagou" sozinho | Ajustar tempo de espera na tela |
| H3 | Maquininha sem resposta (rede caiu, aparelho desligado) | Tela vai para "procure um atendente", conciliação mostra a cobrança | Documentar procedimento do gerente |
| H4 | Nova cobrança com operação pendente no mesmo aparelho | Documentar: fila ou rejeição | A trava "uma cobrança por totem" já cobre; só registrar |
| H5 | Rede L400: `comprovante.visualizar=false` evita a espera do operador? | Cliente não precisa tocar na maquininha depois de aprovar | Aceitar a tela final e orientar na tela do totem |
| H6 | Impressão da senha (`print-jobs`): enviar texto ASCII de 32 colunas | Papel sai legível, sem caracteres estranhos, com corte | Testar ESC/POS ou imagem; se nada servir, piloto **sem** impressão e senha só na tela |
| H7 | Webhook `impressao.falhou` | Pedido marca `failed` e o painel avisa | Ajustar leitura defensiva |
| H8 | Térmica USB no aparelho (Android) pelo menu "Conectar impressora USB"; religar a impressora e o aparelho | Senha, recibo e DANFE saem sem diálogo; continua pareada depois de religar | Trocar de térmica ou ir de maquininha |
| H9 | Windows com `--kiosk-printing` e térmica padrão | Sai sem diálogo, largura certa, com corte | Ajustar driver (papel 80 mm, corte) |

Perguntas por escrito ao ConnectTEF: formato e tamanho máximo do `base64` do `print-jobs`, tempo máximo da operação na máquina, comportamento com cliente que sai, resposta do FAQ de autoatendimento e quais adquirentes eles recomendam para totem.

**Riscos de pagamento achados na revisão de código de 01/12 (serviço de maquininha compartilhado com o PDV; decidir antes do piloto):**

| # | Risco | Onde | Proposta |
|---|---|---|---|
| R1 | **Tratado em 01/12 (só falta a bancada H3).** Timeout ou 5xx nas duas tentativas virava `send_failed` (falha definitiva); se a maquininha recebeu a cobrança, o cliente que tentava de novo pagava duas vezes. | `CardTerminalPaymentService::send` e `CardTerminalPaymentResolver::approved` | No **totem**, falha ambígua de envio (conexão ou 5xx, mesma referência nas duas tentativas) deixa o pagamento pendente em `needs_review`: o cliente vai para "procure um atendente", não há nova cobrança nem cancelamento automático, e se a aprovação chegar depois o pedido paga uma vez. No **PDV nada muda** (o operador olha a máquina e registra à mão). No resolver, aprovação sobre envio dado como falho ou com o pedido já pago por outra cobrança é aceita, sinalizada em `needs_review` e logada como `critical` (possível cobrança em dobro). Custo: uma queda de rede no envio pede conferência do gerente em Conciliar antes de nova cobrança no totem. Testar em H3. |
| R2 | **Tratado em 01/12.** A chamada HTTP à ConnectTEF (10 s, 2 tentativas) rodava dentro da transação que trava o totem; se o commit falhasse depois de a máquina aceitar, a cobrança ficava órfã. | `KioskOrderService::place` e `retryCard`, `CardTerminalPaymentService` | O pedido e a cobrança pendente (`sending`) são gravados e confirmados no commit; só depois a máquina é acionada (`CardTerminalPaymentService::open` dentro da transação, `send` depois). A cobrança nunca existe na máquina sem existir no banco, a trava do totem não fica presa durante o HTTP e um erro inesperado no envio deixa o pagamento em `sending` (o cliente cai em "procure um atendente" e não há nova cobrança). O PDV segue usando `start()` (abrir e enviar juntos). |
| R3 | **Tratado em 01/12.** Pagamento preso em `sending` (processo morto entre gravar e enviar) nunca ia para revisão: travava o cartão do totem ("já existe cobrança aberta") e o job de expiração ignorava o pedido para sempre. | `FlagStaleCardTerminalPaymentsJob` | O job (a cada 5 min) agora também manda para `needs_review` o que ficou em `sending` há mais de `CONNECTTEF_STALE_SENDING_MINUTES` (padrão 2 min; o envio normal dura segundos), com a mensagem "confira na máquina antes de cobrar de novo". Vale para totem e PDV. O gerente resolve em Conciliar. Uma cobrança presa fica até ~7 min sem o totem aceitar cartão. |
| R4 | **Tratado em 01/12.** O evento `impressao.*` atualizava o pedido pelo id solto na referência (`kt-{id}-...`), sem conferir a empresa. | `ProcessCardTerminalEvent::markTicket`, `PrintKioskTicketJob` | A referência de cada impressão (`kt-{pedido}-{uuid}`) é guardada no pedido (`orders.kiosk_ticket_ref`, migration `2026_12_01_000002`) antes do envio, e o evento só atualiza o pedido do totem que tem **exatamente** essa referência. Se o evento trouxer `documentoCliente`, ele precisa ser o da empresa do pedido (como nos eventos de pagamento e estorno); como o payload de `impressao.falhou` não é documentado, a falta do documento não impede a atualização. |

**Decisão ao fim da fase:** modo de impressão do piloto (`none` com senha na tela, ou `smartpos` validado).

## 4. Fase 2: Pix e fiscal, 3 a 5 dias, em paralelo

1. **Vindi:** em sandbox, medir a validade real do QR Pix e o prazo do estorno do Pix pago depois do prazo da tela. Registrar no `docs/totem.md`.
2. **NFC-e de Pix:** a Focus não lista a forma `17` na documentação e o código envia só `numero_autorizacao` para cartão. A Receita do RS exige o `endToEndId` do Pix dinâmico no campo `cAut` desde 01/07/2024 (fonte pública do RS; outros estados variam). Passos:
   - perguntar à Focus se o schema aceita `17` e como enviar o `endToEndId`;
   - ver se a Vindi devolve o `endToEndId` no webhook; se não devolver, não há como cumprir e o piloto deve sair **sem NFC-e automática para Pix**;
   - testar em homologação da SEFAZ do estado do cliente piloto e confirmar com o contador.
3. **NFC-e de cartão:** já tem proteção (forma fora de crédito/débito trava a emissão). Rodar uma emissão de cartão do totem em homologação.
4. **Decidir CPF na nota:** hoje é opcional, exceto no Pix (obrigatório). Confirmar que isso atende o estado do piloto.

**Pronto quando:** existe uma resposta escrita (Focus, Vindi ou contador) para cada item, e a configuração do piloto reflete o que foi aprovado (nota automática ligada ou desligada para totem).

## 5. Fase 3: aparelho e instalação

1. **Escolher o aparelho do piloto.** O app já exige tela cheia e só libera com o PIN (`docs/totem.md`, "Bloqueio do aparelho"), mas um site não bloqueia o Home do Android nem a tecla Windows: some o bloqueio do sistema. Opções, da mais segura para a mais simples:
   - totem com modo quiosque de fábrica (SK210/MK15 aparecem como compatíveis no CPlug; confirmar o modo quiosque de cada um);
   - tablet Android com app de quiosque (Fully Kiosk ou fixação de tela) e **supervisão do lojista**;
   - em qualquer opção, ligar a fixação de app com PIN (Android), o Acesso atribuído (Windows) ou o Acesso Guiado (iPad); nada disso é à prova de vandalismo ou roubo sem o app nativo (K7).
2. **Tela mínima suportada:** 1024x600 em escala normal funciona depois da correção, mas 10" com `ui_scale` 1,4 ainda rola em pagamento e espera. Orientar o lojista a manter a escala 1,0 abaixo de 15".
3. **Tela 4K em retrato (2160x3840):** a interface não ocupa a tela (`ui_scale` máximo 1,4). Para totem de 32" ou mais, usar o zoom do navegador/DPR do aparelho até haver escala maior. Só vale tratar se o primeiro cliente tiver esse formato.
4. **Roteiro de instalação** (já em `docs/totem.md`): ativar módulo, liberar produtos em "Disponível no Totem", cadastrar totem (filial **com telefone**, formas de pagamento, maquininha dedicada, PIN), gerar código, parear **dentro do app instalado**, travar o aparelho.
5. **Pré-requisitos do lojista:** tela do Veddi aberta e pareada numa estação com QZ Tray para imprimir a via da cozinha; caixa aberto no PDV para receber "pagar no caixa"; impressora/painel de senhas se quiser a TV.
6. **Fonte de internet:** a Nunito vem de `fonts.bunny.net`. Se o piloto tiver internet instável, hospedar a fonte localmente (melhoria pequena).

## 6. Fase 4: piloto supervisionado (K6), 2 semanas, 1 ou 2 lojistas

**Antes de ligar:**
- checklist H1 a H7 e a Fase 2 concluídos;
- escolher lojistas com maquininha de adquirente já testada na bancada, filial com telefone cadastrado e operador treinado;
- plano de contingência impresso no balcão: "totem fora do ar, pedir no caixa" (o totem já mostra isso quando nenhuma forma de pagamento está apta).

**Durante:** acompanhar todo dia nas primeiras 48 h e depois 2 vezes por semana:
- pedidos em `needs_review` (cartão aprovado sem cliente, pagamento tardio de Pix);
- estornos automáticos de Pix pós-cancelamento;
- pedidos de caixa vencidos (limite de 3 abertos por totem por 20 min pode travar "pagar no caixa" em horário de pico: ajustar `max_open_counter_orders`);
- totens offline (alerta no Discord);
- falhas de impressão (`orders.kiosk_ticket_status = failed`);
- erros de tela no log (o aviso "Algo deu errado" só aparece para o cliente depois de um erro real do servidor).

**Métricas para decidir:** taxa de conclusão (pedido criado e pago), tempo médio do pedido, pedidos abandonados por forma de pagamento, tickets de suporte por semana.

**Critério de go/no-go para abrir a outros clientes:**
- zero cobrança dupla e zero cartão aprovado sem pedido entregue sem explicação;
- menos de 5% de pedidos em revisão manual;
- NFC-e emitida corretamente para cartão (e para Pix, se foi decidido);
- operador do lojista consegue resolver `needs_review` sem ligar para você.

**Plano de volta atrás (rollback), sem deploy:**
1. desligar o módulo na empresa (Super Admin) ou desativar o totem em `/admin/kiosks`, o que revoga o acesso do aparelho;
2. pedidos aguardando pagamento seguem as regras de expiração, e cobrança de cartão aberta nunca é cancelada pelo sistema;
3. se o problema for de código, reverter o deploy; as migrations do totem são aditivas e não precisam ser desfeitas.

## 7. Fase 5: depois do piloto (não bloqueia o início)

Priorizar conforme o que o piloto mostrar.

- **App Android nativo (K7):** modo quiosque real (device owner), impressora do aparelho (`printer_mode=device`, SDK Gertec/Elgin), início no boot, atualização remota. Maior ganho de segurança e de impressão; depende de cadastro no portal Gertec e de aparelho em mãos antes de estimar.
- **Acessibilidade:** modo de alcance (baixar a parte de cima da tela para cadeirante), ampliação e navegação por áudio, como o McDonald's. Checar a norma brasileira aplicável antes de prometer conformidade.
- **Pix por aproximação (NFC)** e outros leitores, se o mercado do cliente pedir.
- **Painel de senhas:** som ou voz de chamada.
- **Produto:** idiomas EN/ES, observação por produto, cobrança de teste de R$ 0,01 no menu administrativo. Cupom **feito em 03/12** (`docs/totem.md`).

## 8. Decisões tomadas em 01/12/2026

- **Maquininha:** o cliente usa **Smart POS** pelo ConnectTEF (é o que o totem já integra). Falta a bancada H1 a H5 com a máquina do primeiro cliente.
- **Impressão:** a senha vai no cupom da maquininha (modo smartpos), em letras grandes, **também para quem paga no caixa** (impresso na escolha), e fica na tela. Falta validar o formato do `print-jobs` na bancada (H6); se não servir, o piloto segue só com a senha na tela.
- **Nota fiscal:** opção ligada/desligada **por totem**, como no PDV. Ligada, sai pela NFC-e automática da filial; desligada, o pedido fica "sem nota" no Controle de notas. Antes de ligar para Pix, a fase 2 precisa responder a forma `17` e o `endToEndId`.
- **Aparelho:** PWA com tela cheia obrigatória, atalhos travados e saída só com o PIN do totem, combinado com o bloqueio do próprio aparelho (fixar app com PIN no Android, Acesso atribuído no Windows, Acesso Guiado no iPad). O bloqueio total contra vandalismo continua sendo o app nativo (K7).

## 8b. Decisões que ainda dependem de você

1. **Primeiro cliente piloto e a maquininha/adquirente dele**: define o que testar na bancada.
2. **Nota fiscal para Pix no piloto:** ligada ou desligada no totem (depende da Fase 2).
3. **Aparelho do piloto** (Android com fixação de app e PIN, ou Windows com Acesso atribuído) e quem supervisiona a instalação.
4. **Preço e comunicação:** o módulo está em R$ 199,00 por mês por empresa, com limite de 3 totens. Confirmar antes de vender.
5. **Ordem de merge com a maquininha:** mesclar a integração da maquininha primeiro ou levar as duas juntas num único deploy.

## 9. Resumo da ordem

| Quando | O quê |
|---|---|
| Semana 1 | Fase 0 (merge, migrations em staging, variáveis) em paralelo com Fase 1 (bancada) e Fase 2 (Pix/fiscal) |
| Semana 2 | Fase 3 (aparelho e instalação) e ajustes que a bancada pedir; decisão go/no-go do piloto |
| Semanas 3 e 4 | Fase 4: piloto supervisionado em 1 ou 2 lojas |
| Depois | Fase 5 conforme os dados do piloto; K7 (app nativo) se o piloto confirmar a necessidade |
