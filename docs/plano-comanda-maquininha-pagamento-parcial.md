# Plano: maquininha na comanda e pagamento parcial com a comanda aberta

Data: 09/12/2026. Estado: implementado e coberto por testes automatizados. Liberação protegida por `PDV_TAB_PAYMENTS_ENABLED`.

## 1. Objetivo

1. **Pagamento parcial**: o caixa recebe parte da conta (uma pessoa paga e vai embora) e a comanda continua aberta. O valor fica gravado na hora, entra no caixa de quem recebeu e aparece no saldo da comanda.
2. **Maquininha integrada na comanda**: cartão e Pix da comanda vão para a maquininha como na venda direta, tanto no pagamento parcial quanto no fechamento.

Ideia central: **todo recebimento da comanda é um `Payment` gravado na hora**. Fechar a comanda passa a ser "receber o saldo (se houver) e encerrar". Pagamento parcial e maquininha usam o mesmo caminho.

## 2. Como é hoje (pontos de partida)

| Ponto | Onde | Situação |
|---|---|---|
| Comanda nunca chama a máquina | `HasCardDetails::supportsIntegratedCharge()` (`false`), só `Terminal.php:323` devolve `true` | cartão e Pix sempre manuais |
| Divisão grava tudo no fim | `HasOpenTabs::closeTab()` (linha 919) | soma das partes = total; um `Payment` por parte numa transação |
| "Recebido" por parte | `_split-parts.blade.php` (`splitPayments.N.paid`) | só tela; some no Esc/recarregar (`TabTerminal::backToCatalog`, linha 404) |
| Fechar mesa inteira | `HasOpenTabs::closeTableTabs()` (linha 1098) | partes distribuídas comanda a comanda; cartão que cobre duas comandas vira dois `Payment` com o mesmo NSU |
| Caixa por sessão | `CashClosingReportService` (linhas 45-50, 87-93, 119-125) | atribui pelo `orders.pdv_cash_session_id` e ignora comanda aberta (`is_open_tab = false`) |
| Aprovação na máquina | `CardTerminalPaymentResolver::approved()` | só fecha pedido em `awaiting_payment`; comanda aberta fica em `pending`, então aprovação nunca fecha a comanda sozinha (desejado) |
| Nota automática | `FiscalAutoIssuePolicy::candidate()` | já ignora `is_open_tab`; a nota só sai ao fechar |
| Cancelamento com parte paga | `Order::hasPartialSplitPayment()` + `OrderCancellationPolicy` | só cobre venda direta (`awaiting_payment` + `split`) |
| Estorno | `RefundService::markSucceeded()` | vira o pedido para `refunded`, o que encerraria a comanda aberta |
| Unir comandas | `OrderService::mergeOpenTabs()` | cancela a origem; pagamentos dela ficariam num pedido cancelado |

## 3. Regras de negócio (propostas)

### 3.1 Saldo

- `pago` = soma dos `Payment` `paid` da comanda; `em_andamento` = cobranças `pending` na máquina.
- `saldo` = `total − pago`; `disponível para cobrar` = `saldo − em_andamento`.
- Nenhum recebimento passa do disponível (checado no servidor, com a linha do pedido travada).
- O total da comanda **nunca pode ficar abaixo do pago**: tirar item, dar desconto, tirar taxa de serviço/couvert ou unir só é aceito se `novo_total ≥ pago`. Senão a tela explica e pede o estorno antes.
- Lançar item novo depois de pagamento parcial é livre: o saldo cresce.

### 3.2 Receber parte (comanda continua aberta)

- Caixa (nunca garçom) escolhe forma e valor (atalhos: saldo, saldo ÷ 2/3/4, valor digitado).
- Dinheiro, Pix manual e cartão manual: `Payment` `paid` na hora, com `pdv_cash_session_id` e `received_by` de quem recebeu.
- Cartão/Pix integrado: `Payment` `pending` na máquina (mesma `CardTerminalPaymentService::open/send` da venda direta); a tela espera a resposta. Aprovado = parte recebida; recusado = nada muda.
- Receber parte **nunca fecha** a comanda, mesmo se o saldo zerar (pode chegar item novo). Saldo zero mostra "Conta paga: fechar comanda".
- Uma cobrança em andamento por comanda. Enquanto ela existir: sem fechar, sem unir, sem tirar item nem dar desconto (lançar item segue livre).

### 3.3 Fechar comanda

- Abre com o saldo (não o total) e a lista do que já foi pago.
- A divisão das partes funciona como hoje, sobre o saldo.
- Partes integradas vão para a máquina uma de cada vez (como na venda direta); as manuais são gravadas no fim.
- Fecha sozinha quando o último pagamento cobre o saldo (decisão de 03/12: menos toques). Status `paid`, `is_open_tab = false`, nota e impressão como hoje.
- Saldo já zero: "Fechar" só encerra (sem pagamento novo).

### 3.4 Fechar a mesa inteira

- Distribuição continua igual, mas sobre o **saldo** de cada comanda (`processSplit` já aceita `$expected`).
- Com `PDV_TAB_PAYMENTS_ENABLED`, o fechamento conjunto envia uma cobrança física pelo saldo da mesa. `pdv_table_charge_allocations` reserva a parte de cada comanda. Só a aprovação cria os recebimentos individuais e fecha as comandas.
- Recusa libera os saldos para nova tentativa. Valor divergente ou aprovação tardia exige conciliação; nenhuma comanda recebe dinheiro antes da resolução.
- O estorno integrado é sempre da cobrança conjunta inteira. Os recebimentos individuais não usam uma referência própria na maquininha.
- Comanda com cobrança em andamento bloqueia o fechamento da mesa.

### 3.5 Desfazer e estornar

- Pagamento manual (dinheiro/Pix manual/cartão manual) pode ser desfeito pelo próprio caixa, com a sessão aberta e a comanda aberta, com motivo e auditoria (`status = cancelled`, nunca apagar a linha).
- Pagamento na máquina só sai por estorno (`RefundService`). O estorno de uma parte da comanda **não** pode virar o pedido para `refunded`: só o `Payment` muda, a comanda segue aberta e o saldo volta a crescer.
- Comanda com pagamento não pode ser cancelada (PDV, Pedidos, `OrderCancellationPolicy`) até estornar ou desfazer tudo.

### 3.6 Caixa e relatórios

- Recebimento entra no caixa de **quem recebeu** (`payments.pdv_cash_session_id`), mesmo se outro caixa fechar a comanda.
- Fechamento de caixa conta recebimentos de comanda aberta: dinheiro na gaveta, cartão e Pix por forma.
- Venda (faturamento, itens vendidos, nota) continua contando só no fechamento da comanda.
- Pagamento antigo sem sessão gravada usa a do pedido (fallback), então o histórico não muda.

## 4. Mudanças técnicas

### 4.1 Banco

- Migration `payments`: `pdv_cash_session_id` (FK nula, `nullOnDelete`, índice), `received_by` (FK `users`, nula) e status textual para registrar `cancelled` no desfazimento manual.
- Sem coluna de saldo no pedido: calculado dos pagamentos.

### 4.2 Domínio

- `Order`: `tabPaidAmount()`, `tabPendingAmount()`, `tabBalance()`, `hasTabPayments()`; `hasPartialSplitPayment()` passa a cobrir comanda aberta com pagamento, ou cria-se `hasTabPayments()` e os três chamadores de hoje passam a checar as duas.
- Novo `App\Services\Pdv\TabPaymentService` (regras fora do Livewire, tudo com `lockForUpdate` no pedido):
  - `receiveManual(Order, method, amount, ?cashReceived, ?card, session, user): Payment`
  - `startTerminalCharge(Order, PaymentTerminal, CardPaymentDetails, amount, session, user): Payment` (chama `lockTerminal` antes de qualquer leitura, como manda a regra de 08/12)
  - `voidManual(Payment, reason, user)`
  - `close(Order, array $finalParts, session, user)`: confere saldo, nenhuma cobrança pendente, grava partes manuais, encerra
  - `assertTotalCoversPaid(Order, float $newTotal)`: chamado por remover item, alterar quantidade, desconto, isenção de taxa e unir
- `PaymentOrchestrator`: os `process*` manuais aceitam `session`/`receivedBy` opcionais e os gravam no `Payment`.
- `CardTerminalPaymentService::open()`: recebe `pdv_cash_session_id`/`received_by` opcionais (`origin = 'pdv_tab'`).
- `CardTerminalPaymentResolver::approved()`: nenhuma mudança de fluxo (comanda em `pending` não fecha). Conferir só: `paidElsewhere` usa `order.total` (ok: pagou acima do total = revisão) e divergência de valor em comanda marca `fiscal_auto_skip` (nota do fechamento fica manual; aceitável, documentar).
- `RefundService::markSucceeded()`: se o pedido é comanda aberta, só o `Payment` vira `refunded`; status do pedido intocado.
- `OrderService::mergeOpenTabs()`: origem com pagamento ou cobrança em andamento é recusada (fase 1). Destino com pagamento é aceito.
- `CashClosingReportService`: trocar `orders.pdv_cash_session_id` por `COALESCE(payments.pdv_cash_session_id, orders.pdv_cash_session_id)` e soltar `is_open_tab = false` nas somas de recebimento (dinheiro, formas, lista de cartões). Vendas e itens seguem pelo pedido fechado.
- Conciliar maquininha (`CardChargeReconciler`): cobrança de comanda parada em `pending` precisa aparecer e ter as mesmas saídas da venda direta (não pagou, registrar manualmente, revisão). Conferir o filtro de hoje, que olha "pagamento dividido incompleto" em `awaiting_payment`.

### 4.3 Livewire / telas

- `TabTerminal`: `supportsIntegratedCharge()` passa a `true` (só para comanda, nunca para pedido do totem recebido no caixa, que segue no `closeTab` atual sem mudança).
- Novo concern `HasTabPayments` (não reusar `HasTerminalCharge`, que cria o pedido na hora da cobrança): estado da cobrança em andamento, `wire:poll` enquanto houver `pending`, cancelar/forçar cancelamento/conferir não pago/registrar manualmente, reusando os métodos do `CardTerminalPaymentService` e as views de espera da venda direta.
- Modal de pagamento da comanda:
  - topo: **Total · Pago · Saldo**; lista dos pagamentos (forma, valor, hora, quem, status), com "Desfazer" nos manuais;
  - dois botões: **Receber parte** (Alt+E) e **Fechar comanda** (F10);
  - nas partes de cartão/Pix: "Maquininha integrada" ou "Registrar manualmente" (Alt+M), igual à venda direta.
- Retomada: como tudo está no banco, recarregar a tela volta para a cobrança `pending` da comanda (sem snapshot em sessão).
- Mapa de mesas e card da comanda: selo "Pago parcial R$ X" e saldo.
- Pré-conta (`CONFERENCIA DE CONTA`): linhas "Já pago" e "Saldo".
- Garçom: vê pago/saldo, não recebe.
- Bloqueios na tela da comanda: remover item, quantidade, desconto, isenção e unir mostram o motivo quando `assertTotalCoversPaid` recusar.
- Atalhos: Alt+E receber parte; mantém Alt+↓/↑, Enter, F7/F8/F9/F4, Alt+R da divisão. Atualizar `pdv-shortcuts.js`, `_shortcuts-help.blade.php` e o teste JS.

### 4.4 Liberação

- Flag `PDV_TAB_PAYMENTS_ENABLED` (padrão `false`) em `config/pdv.php`, opcionalmente com lista de empresas como no 99Food/Keeta. Desligada: comportamento de hoje.
- Maquininha na comanda depende também de maquininha ativa na filial (já é a regra).

## 5. Fases

| Fase | Entrega | Pronto quando |
|---|---|---|
| F0 | Migration, helpers do `Order`, `TabPaymentService` (manual), caixa por `payments.pdv_cash_session_id`, bloqueios de cancelar/unir/total abaixo do pago, estorno sem encerrar comanda | Pest cobre regras e concorrência; caixa antigo bate igual |
| F1 | Tela: receber parte manual, lista e desfazer, saldo no fechamento, mesa inteira sobre saldo, pré-conta e card | E2E isolado: duas pessoas pagam em momentos diferentes, troca de caixa no meio, recarregar a tela |
| F2 | Maquininha na comanda (parcial e fechamento), espera, recusa, cancelar, retomar, conciliação | E2E com ConnectTEF falso: aprovado, recusado, valor divergente, aprovação tardia, máquina ocupada pelo totem |
| F3 | Atalhos, docs públicas (`docs.blade.php`), `docs/maquininha-producao.md` (remover "Comanda continua no registro manual") | Revisão visual claro/escuro, 1024–1920 |

Cada fase vai para a `dev` sozinha, com a flag desligada.

## 6. Testes

Pest (Feature, `tests/Feature/Pdv/TabPaymentsTest.php` e afins):
- receber parte manual grava `Payment` com sessão e usuário, comanda segue aberta;
- recebimento acima do disponível é recusado; duas telas recebendo ao mesmo tempo não passam do saldo;
- remover item/desconto/isenção abaixo do pago é recusado; lançar item é aceito;
- fechar com saldo zero só encerra; fechar com saldo grava o resto e emite a nota uma vez;
- caixa A recebe parte, caixa B fecha: dinheiro de A no fechamento de A, venda em B;
- cancelar comanda com pagamento é recusado (PDV, Pedidos, política);
- estorno de parte não muda o status do pedido;
- unir com origem paga é recusado;
- aprovação na máquina de parte da comanda não fecha a comanda; cobrir o saldo no fluxo de fechamento fecha;
- aprovação acima do total vai para revisão;
- isolamento entre empresas (sessão e comanda de outra empresa recusadas);
- mesa inteira com comandas parcialmente pagas distribui sobre o saldo;
- flag desligada: nada muda (testes atuais de comanda passam sem ajuste).

E2E (harness isolado de `tests/Browser/layout`, ConnectTEF falso de 03/12): os roteiros de F1 e F2 acima, mais teclado.

Rodar `composer lint`, `php artisan test` (com `VIEW_COMPILED_PATH` próprio), `npm run test:js`, `npm run build`.

## 7. Riscos

- **Caixa**: mudar a atribuição para o pagamento mexe no fechamento de todo mundo. O fallback para a sessão do pedido mantém o histórico; testar fechamento antigo antes e depois.
- **Estorno parcial**: hoje o estorno assume pedido encerrado. Revisar todos os caminhos de `markSucceeded` e o reembolso offline.
- **Nota fiscal**: uma nota por comanda com todos os pagamentos, inclusive de caixas diferentes; conferir forma 17/03/04 integrada com CNPJ da credenciadora por `Payment`.
- **Máquina compartilhada** com venda direta e totem: a trava por máquina já existe; a comanda só usa `open/send`.
- **Máquina real**: só ConnectTEF falso/homologação. Validar em máquina real antes de ligar a flag para clientes.

## 8. Decisões (aprovadas em 09/12/2026)

Aprovadas pelo dono do produto conforme a recomendação. Valem como regra: não mudar sem nova decisão.

| # | Pergunta | Decisão |
|---|---|---|
| 1 | Quem recebe parte? | Só caixa e admin. Garçom vê pago e saldo, não recebe |
| 2 | Receber parte que zera o saldo fecha a comanda? | Não. A tela mostra "Conta paga: fechar comanda". O fluxo de fechamento (F10) fecha sozinho quando cobre o saldo |
| 3 | Troca de turno | Recebimento entra no caixa de quem recebeu (`payments.pdv_cash_session_id`); a venda conta no caixa de quem fechou |
| 4 | Desfazer pagamento | Manual (dinheiro, Pix manual, cartão manual): só o caixa com a sessão aberta, comanda aberta, com motivo e auditoria. Na maquininha: só por estorno |
| 5 | Mesa inteira com maquininha | Uma cobrança física pelo saldo combinado; aprovação distribui por comanda; estorno devolve a cobrança inteira |
| 6 | Liberação | Flag `PDV_TAB_PAYMENTS_ENABLED` (padrão `false`) e lista opcional de empresas; desligada, nada muda |
