# Plano: correções da revisão de maquininha e permissões

Revisão de `4399724e..93e38421` (branch `dev`), feita em 08/12/2026 por leitura de código. Nada foi executado nem testado em máquina real. Linhas citadas são desse estado.

## Decisões antes de começar

| # | Decisão | Recomendação |
|---|---------|--------------|
| D1 | Totem e PDV continuam dividindo a maquininha, ou volta a ser dedicada? | Manter o compartilhamento e travar por terminal (etapa 2). Reverter `01fd3c08` é a alternativa se o teste real mostrar mistura de cobranças. |
| D2 | Cobrança em `needs_review` bloqueia a maquininha? | Não. O PDV permite "deixar para a conciliação e seguir vendendo"; bloquear pararia a máquina até o gerente agir. Risco aceito: envio sem confirmação não trava o outro canal. |
| D3 | Impressão térmica (`geral`) restrita por estação, como o PDF? | Deixar como está se a cozinha que vende no PDV precisa do cupom completo. |

## Etapa 1: trava de "mover maquininha" (bug)

**Problema:** `app/Livewire/Admin/Settings/CardTerminalSettings.php:399` filtra `['sent', 'received']`. O status `received` não existe, então a máquina muda de filial com cobrança em `sending`, `queued`, `received_by_terminal`, `cancel_requested` ou `needs_review`.

**Correção:** `->where('status', 'pending')->whereIn('terminal_status', KioskOrderService::OPEN_CHARGE_STATES)`.

**Teste:** `tests/Feature/Settings/CardTerminalSettingsTest.php:632` grava o status inexistente. Trocar por um dataset com cada estado de `OPEN_CHARGE_STATES`.

## Etapa 2: uma cobrança por maquininha (risco financeiro)

**Problema:** não há trava por terminal. Se a máquina enfileirar (`ackStatus()` devolve `queued`), o cliente do totem pode pagar o valor do balcão, ou o inverso.

**Correção:** em `CardTerminalPaymentService::open()`, ponto único do PDV e do totem, dentro da transação:

1. `lockForUpdate` na linha de `payment_terminals`;
2. procurar `payments` do mesmo `payment_terminal_id`, `status = pending`, `terminal_status` em `sending`, `sent`, `queued`, `received_by_terminal`, `cancel_requested`, com `notRemovalRequested()`;
3. se houver, lançar `PdvPaymentException('A maquininha está com outra cobrança em andamento. Aguarde ela terminar.')`.

O totem já converte a exceção em "maquininha indisponível". No PDV, conferir o caminho de `HasTerminalCharge.php:341`: o pedido já existe quando `start()` lança, então não pode sobrar pedido ou estoque preso.

**Testes:** PDV bloqueado por cobrança do totem e o inverso; liberado após aprovação, recusa, remoção pedida e `needs_review`; split continua cobrando a segunda parte.

**Documentação:** atualizar `CLAUDE.md:290`, `docs/totem.md:109` e o rótulo "maquininha dedicada" em `resources/views/livewire/admin/kiosks/index.blade.php`.

## Etapa 3: documento ao mover de filial

**Problema:** mover troca só `branch_id`. Quando cada filial tem o próprio CPF/CNPJ, o destino passa a cobrar no documento da origem.

**Correção:** em `moveToBranch()`, comparar `CardTerminalLinkService::documentFor($company, $targetBranch)` com `$terminal->customer?->document`. Diferente ou ausente: recusar e orientar a vincular a máquina de novo na filial de destino.

**Testes:** empresa com documento próprio move; filiais com documentos diferentes não movem.

## Etapa 4: fechamento de caixa

**Problema:** `CashClosingReportService::pendingTerminalCount` (linha 261) não conta split parcialmente pago, que `sessionPendingTerminalCount` conta. A tela avisa e o relatório mostra 0.

**Correção:** deixar uma só consulta no service (pública) e usar nos dois lugares.

**Teste:** em `tests/Feature/Pdv/CashClosingReportTest.php`, split com uma parte paga conta 1 na tela e no relatório.

## Etapa 5: canal em tempo real do garçom

**Problema:** `routes/channels.php:24` nega quem só tem `pdv.waiter_operate`, mas `TabTerminal` assina o canal por `HasAutoPrint`.

**Correção:** aceitar também `pdv.waiter_operate` quando `waiter_module_enabled`.

**Teste:** em `tests/Feature/BroadcastChannelsTest.php`, garçom entra com o módulo ligado e é negado com ele desligado.

## Etapa 6: sino por filial

**Problema (`app/Livewire/Admin/NotificationBell.php`):**

- `markRead` e `markAllRead` não filtram filial; `read_at` é compartilhado, então um gerente marca como lidos os avisos das outras;
- o filtro de filial roda depois do `limit(30)`, e a filial com pouco movimento vê o sino quase vazio.

**Correção sem migration:** um método único que devolve os avisos permitidos para a filial (buscar uma janela maior, como 200, filtrar e cortar em 30), usado em `render`, `markRead`, `markAllRead` e `clearAll`. Uma coluna `branch_id` em `company_notifications` resolve de vez, mas exige migration e ajuste em quem cria os avisos: fica para depois.

**Testes:** gerente da filial A não altera `read_at` da filial B; com 30 avisos mais novos de B, os de A continuam visíveis.

## Etapa 7: limpeza

- Remover `Payment::TERMINAL_SEND_UNCONFIRMED` e o uso em `KioskOrderStatus.php:66`: nunca é gravado.
- Criar constante para `'Conciliada manualmente'` e usar em `CardChargeReconciler`, `CardChargeReconciliation` e `PendingReconciliationCount`.

## Ordem de entrega

| Commit | Etapas |
|--------|--------|
| `fix(maquininha)`: trava de mover e documento | 1, 3 |
| `fix(maquininha)`: uma cobrança por terminal | 2 |
| `fix(pdv)`: pendências no fechamento | 4 |
| `fix(auth)`: garçom e sino por filial | 5, 6 |
| `refactor(maquininha)`: constantes | 7 |

## Verificação

1. `./vendor/bin/pint` só nos arquivos alterados.
2. `php -d memory_limit=1G ./vendor/bin/pest`, forçando sqlite (o `.env` local pode apontar para produção).
3. Nenhuma etapa pede migration.
4. Em máquina real, antes de produção: enviar cobrança do PDV com o totem aguardando na mesma maquininha, e o inverso.
