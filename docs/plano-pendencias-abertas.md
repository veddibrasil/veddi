# Plano do que ainda está aberto (21/12/2026)

Referência: [plano de melhorias operacionais](plano-melhorias-operacionais.md), seção "Validação das ondas 3 e 4". O backlog menor da onda 4 foi fechado e testado nessa data; este plano cobre o que sobrou. A ordem é a de prioridade.

## 1. Fechar a sessão paralela de UX — FEITO (22/12/2026)

Corrigido: `orders/index.blade.php` voltou a usar `<x-admin.order-status>` (selo vermelho) e o botão "Ativar som" do alarme usa `brand`. Os dois testes passam; a suíte completa deu 5313 passando e 3 falhas transitórias de taxa de serviço/rateio (arquivos da sessão paralela de importação de cardápio em edição), que passam isoladas. Tabela original abaixo, para histórico.

| Teste | Causa | Correção |
| --- | --- | --- |
| `OrderStatusBadgeTest` ("pedido aguardando aceite fica vermelho...") | `orders/index.blade.php` mostra "Aguardando aceite" num `<span>` âmbar próprio (linha ~341) em vez de `<x-admin.order-status>`. | Voltar ao componente `x-admin.order-status`, que já devolve o selo vermelho "Aguardando aceite", ou mudar o teste e a regra de cor juntos (decisão de design). |
| `LayoutStandardTest` ("botão do painel usa brand...") | O botão âmbar de ativar som em `order-acceptance-alarm.blade.php` usa `bg-amber-100`. | Trocar por `brand` ou incluir a exceção no teste com justificativa. |

Pronto quando: `vendor/bin/pest tests/Feature/Admin/OrderStatusBadgeTest.php tests/Unit/Ui/LayoutStandardTest.php` passa e a suíte completa volta a zero falhas. `AiGuideTest` só falhou em rodada paralela enquanto `app/Services/Ai` era editado; reconfirme depois que essa sessão terminar.

## 2. Testes que faltam em ambiente real

Decisões de 22/12/2026: os testes de ambiente real rodam no ambiente de desenvolvimento depois que o usuário subir a branch; IBS/CBS foi adiado para março; o aviso Pix por WhatsApp será feito de outra forma (modelo `pedido_aguardando_pagamento` fora do plano).

- **Código de 4 dígitos no rastreio do cliente**: exige sessão do chat. Roteiro: fazer um pedido no chat em banco descartável, abrir `/{empresa}/acompanhar` em outro navegador, errar e acertar o código. Conferir mensagem de erro, limite de tentativas e que o código não vai para log.
- **Push do `/gestor`**: gerar chaves VAPID (comando em `config/manager.php`), definir `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` e `VAPID_SUBJECT` só no ambiente de teste, instalar o app no celular e disparar um alerta. Conferir inscrição, entrega com a tela bloqueada e remoção da inscrição vencida (HTTP 410).
- **Homologação fiscal de IBS/CBS (ADIADO para março/2027)**: a autorização de uma nota em homologação segue sem validação externa. Validar as sugestões com a contabilidade antes de ligar `FISCAL_IBSCBS_FALLBACK_BY_NCM` em produção.
- **Modelo WhatsApp `pedido_aguardando_pagamento` (DESCARTADO: abordagem nova a definir)**: existe só no código. Para ligar o aviso Pix, criar e aprovar o modelo na conta da Meta e só então ligar `WHATSAPP_CHAT_OPT_IN_ENABLED`.

## 3. Open Finance: fluxo de conexão (PAUSADO: decisão de preço, sem Pluggy por ora)

Mantenha o card escondido. Retomar só quando houver decisão de preço e credenciais de produção.

Hoje nada cria `BankOpenFinanceConnection` nem chama `createConnectToken`, então o card nunca aparece para um cliente real.

1. Rota autenticada que chama `createConnectToken` e devolve o token ao navegador (escopada por empresa e filial).
2. Widget Pluggy Connect na tela de conexão bancária (carregar o script só nessa tela), com `onSuccess` enviando o `itemId` ao servidor.
3. Callback que valida o `itemId` com a API, grava `BankOpenFinanceConnection` e dispara a primeira sincronização.
4. Estados da tela: conectar, conectado, `login_error` (reconectar), desconectar.
5. Testes de feature com o provedor simulado e teste de isolamento por empresa; webhook já exige segredo em produção.

Depende de: credenciais Pluggy de produção e decisão de preço (módulo pago ou incluído). Sem isso, mantenha o card escondido.

## 4. Teste grátis de módulo: "Contratar agora" durante o trial (DECIDIDO: opção B)

Decisão de 22/12/2026: fica a opção B (deixar o trial acabar e só então contratar). Nenhum código a fazer.

`SubscriptionBillingService::activateModule` recusa módulo já ativo e alterá-lo mexe na cobrança do Asaas. Decisão necessária antes de codar:

- **A.** Converter o trial em contratado: encerrar o trial e criar o item de cobrança no Asaas com data de início hoje, sem cobrar duas vezes.
- **B.** Deixar o trial acabar e só então permitir contratar (hoje).

Se for A: teste em sandbox do Asaas cobrindo trial no meio do ciclo, cancelamento logo após contratar e idempotência do clique duplo. Verificar também o caso da cobrança dupla da empresa 5 (já corrigida em `SubscriptionBillingService`).

## 5. Publicação (nada foi enviado ainda)

A branch `feat/melhorias` tem todo o trabalho commitado localmente e não foi mesclada em `dev` nem em `main`.

1. Rodar `composer lint:check`, `npm run build`, `npm run test:js` e a suíte PHP completa depois do item 1.
2. Aplicar as migrações **antes** de carregar o código novo nos processos web e de fila, nesta ordem:
   - `2026_12_30_000001_add_prep_time_and_eta_columns`
   - `2026_12_30_100000_create_chat_funnel_sessions`
   - `2026_12_30_100001_add_branch_sla_warning`
   - `2027_01_05_000001_create_channel_pricing_tables`
   - `2027_01_05_000002_create_cart_upsell_tables`
   - `2027_01_05_000003_add_table_qr_ordering`
   - `2027_01_05_000004_create_crm_tables`
   - `2027_02_01_000001_create_wave_three_tables`
   - `2027_03_01_000001_create_wave_four_tables`
   - `2027_03_02_000001_add_ai_called_at_to_menu_import_jobs`
3. Conferir variáveis no Cloud: `EXTERNAL_API_*` se aplicável, `WHATSAPP_CHAT_OPT_IN_ENABLED` (manter desligada até o item 2), chaves VAPID (item 2), segredo do webhook do Open Finance.
4. Depois do deploy: abrir a loja pública de uma empresa real e conferir preço, horário e JSON-LD; abrir Reservas, Escalas e Rateio com um usuário real.

## 6. Observações de risco

- O cache da loja pública é descartado por observer; edição em massa por query builder (`->update()`) não dispara observer e fica até 300 s com dado antigo.
- A tolerância de reserva (`hold_minutes`) só avisa na lista; não cancela nem libera lugar sozinha. Se o restaurante quiser liberação automática, é uma decisão de produto (comando agendado que marca "Não veio").
- O ajuste manual do rateio altera o valor pago a cada pessoa, mas não o `distributed_cents` calculado do acerto; a tela mostra os dois valores e o lançamento no financeiro usa o final.
