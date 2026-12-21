# Impressão automática (fila por filial)

## Por que existe

Antes, toda tela aberta da filial (PDV, comandas, "Minha fila" da cozinha/bar) recebia o broadcast do pedido e imprimia por conta própria. Isso trazia dois problemas:

- com duas telas abertas, saíam duas vias do mesmo pedido;
- num computador sem a impressora USB da estação, o QZ Tray escolhia outra impressora de nome parecido, porque compara nomes de forma aproximada.

O caso real foi em Apucarana (15/12). A comanda saía tanto na cozinha quanto no balcão, porque o nome `"Elgin i7 Plus "` coincidia em parte com `"Elgin i7 Plus balcao"`.

Agora cada via é uma linha em `print_jobs`, e só uma tela imprime cada linha.

## Fluxo

1. **Criação da via.** O servidor cria as vias em `App\Services\Printing\PrintQueue`:
   - `queuePaidOrder`: venda paga no PDV (venda direta, sem comanda). Uma via por impressora ativa com `auto_print` e `print_direct_sales` ("Imprimir vendas diretas do PDV", ligado por padrão). Cozinha e bar só ganham via quando o pedido tem item da estação. Loja que vende pronto no balcão desliga `print_direct_sales` na cozinha: a venda sai só no caixa, e aceite e comanda continuam iguais. Categoria sem estação vale para cozinha e bar.
   - `queueProduction`: pedido de fora do PDV, na chegada (`NewOrderPlaced::$printOnArrival`) ou no aceite (`OrderAcceptedForProduction`), pelo listener `QueueProductionPrintJobs`. Vale só para cozinha e bar com `auto_print`.
   - `queueTab`: "Finalizar Pedido" da comanda. Vale para toda impressora ativa de cozinha e bar, com ou sem `auto_print`. A via guarda os itens e quantidades daquele envio. Os motivos são `tab` (primeiro envio) e `tab_more` (só os itens novos, impressos como "ITEM NOVO"). "Reimprimir tudo" sai sem itens gravados, com a comanda inteira.
   - `queueReprint`: botão "Imprimir de novo" em Filiais > Impressoras.
2. **Sem duplicidade.** `dedupe_key` é único. O mesmo evento nunca cria duas vias:
   - `paid:{pedido}:{estação}`;
   - `production:{pedido}:{estação}`, a mesma chave na chegada e no aceite;
   - `tab:{pedido}:{estação}:{uuid do envio}`.
3. **Aviso às telas.** O evento `PrintJobQueued` vai para o canal `orders.{empresa}` e as telas consultam a fila na hora. Sem Reverb, elas pegam a via na consulta seguinte (`PRINT_QUEUE_POLL_SECONDS`, padrão 15 s).
4. **Quem imprime.** O agente de impressão (`resources/js/admin/print-agent.js`) roda no PDV, nas comandas e na "Minha fila" de cozinha e bar:
   - impressora USB: só pega a via se o nome exato da impressora estiver instalado neste computador (sem espaços nas pontas e sem diferenciar maiúsculas);
   - impressora de rede: só pega a via com o QZ Tray conectado;
   - o painel "Este computador" (Filiais > Impressoras) desliga estações por computador, com a preferência salva no `localStorage`.
5. **Disputa.** Para pegar a via, o agente faz um `UPDATE` condicional (`pending` → `printing`) em `POST /admin/print-jobs/{id}/claim`. Só uma tela consegue. Depois ela confirma em `complete` ou devolve em `fail`.
6. **Arrumação.** Ao listar, o servidor arruma a fila:
   - via sem confirmação há mais de 120 s volta para a fila e gasta uma tentativa;
   - na 3ª tentativa a via fica como `failed`;
   - via com mais de 30 min vira `expired` ("Não impressa").

Continuam como antes:

- **Impressão da nota fiscal (NFC-e).** Sai só na tela que cobrou, pelo evento `order-paid` com `printFiscalNote`.
- **Botões manuais de imprimir.** Imprimem direto.
- **Totem.** `resources/js/kiosk/printer.js` não usa a fila.

## Acesso

As rotas `admin.print-jobs.*` exigem `orders.view` ou `pdv.operate` e acesso à filial para usuários da empresa. Cozinha e bar só podem listar, reservar, confirmar ou devolver vias da própria estação. Entrega e garçom não acessam a fila. Uma via de outra empresa responde 404 pelo escopo de empresa.

## Configuração

`config/printing.php`, seção `queue`. Variáveis de ambiente:

| Variável | Padrão | O que controla |
| --- | --- | --- |
| `PRINT_QUEUE_MAX_AGE_MINUTES` | 30 | idade máxima da via, em minutos |
| `PRINT_QUEUE_CLAIM_TIMEOUT_SECONDS` | 120 | tempo, em segundos, até uma via pega sem confirmação voltar para a fila |
| `PRINT_QUEUE_MAX_ATTEMPTS` | 3 | tentativas antes de a via ficar como `failed` |
| `PRINT_QUEUE_RETRY_DELAY_SECONDS` | 10 | espera, em segundos, antes de tentar de novo depois de uma falha |
| `PRINT_QUEUE_POLL_SECONDS` | 15 | intervalo, em segundos, entre as consultas das telas |

## Deploy

- `php artisan migrate`, que roda as migrations `2026_12_26_000001_create_print_jobs_table`, `2026_12_30_000001_create_print_logs_and_agents_tables` e `2026_12_31_000001_add_print_direct_sales_to_branch_printers`;
- `npm run build`.

As telas abertas recebem o JS novo ao recarregar a página.

## Operação

- Em Filiais > Impressoras, o card "Últimas impressões automáticas" mostra o status de cada via, onde ela saiu e o erro. Vias que falharam ou não foram impressas têm o botão "Imprimir de novo".
- Em computador com impressora USB, o nome cadastrado precisa ser igual ao nome no Windows. Em Apucarana, renomeie as impressoras para nomes que não sejam prefixo um do outro, como "Cozinha" e "Balcao".
- Para um computador não imprimir uma estação, desmarque "Imprimir neste computador" no card "Este computador".

### Registro de impressão e controle das filas

Fica em Filiais > Impressoras, acima de "Últimas impressões automáticas", e atualiza a cada 15 s (`App\Livewire\Admin\Branches\PrintMonitor`, regra em `App\Services\Printing\PrintMonitor`).

- **Computadores e filas.** Toda consulta da fila (`GET /admin/print-jobs` com `agent`, `qz`, `printers[]`, `page`) grava o computador em `print_agents`: id do navegador (`veddi.print-agent-id`), usuário, tela, estações ligadas, impressoras instaladas e QZ Tray. Ligado = visto há menos de 2 min. Cada estação mostra as vias paradas e os computadores que conseguem imprimir nela (mesma regra do `print-agent.js`). Alertas: nenhum computador ligado imprime a estação, via parada há mais de 1 min, ou o mesmo nome USB em dois computadores. "Descartar vias paradas" (só `branches.update`) passa as vias pendentes da estação para "não impressa".
- **Registro de impressão.** Todo envio ao QZ Tray, de qualquer origem, chama `POST /admin/print-logs` depois de enviar ou falhar (`print_logs`). Origens: `queue` (fila), `manual` (botão do cupom), `fiscal_auto`, `fiscal_manual`, `closing` (fechamento) e `test` (página de teste). Filial, pedido e estação vêm da via ou do pedido no servidor. **Repetido** marca o mesmo pedido enviado de novo à mesma estação ou impressora em até 30 min: é o papel a mais, com o computador e o usuário que mandaram.
- O registro guarda só ids, nomes de impressora e estação. `print_logs` e `print_agents` com mais de 30 dias são apagados todo dia (`print-monitor-prune`).
- Botão de imprimir (cupom do pedido, pré-conta, nota fiscal na térmica): o mesmo pedido e estação não sai de novo enquanto o envio anterior está em andamento nem nos 15 s seguintes (`resources/js/admin/print-guard.js`). A tela avisa quanto falta. Se a impressão falhar ou cair na impressão do navegador, a trava é liberada na hora. A trava vale por aba.
- Uma aba aberta antes do deploy só começa a registrar depois de recarregada (F5). Até lá ela consulta a fila sem `agent` e continua com todas as estações permitidas.

## Largura do cupom por impressora

O cupom nunca é montado "para 80 mm" em geral: cada impressora dita a largura do que sai nela.

- **Colunas por linha.** O padrão vem do papel (`config/printing.php`: 58 mm = 32, 80 mm = 48). Modelos que imprimem menos (alguns de 80 mm saem com 42) têm o ajuste "Colunas por linha" em Filiais > Impressoras (`branch_printers.columns`, opções em `BranchPrinter::COLUMN_OPTIONS`). `BranchPrinter::receiptColumns()` e `Branch::receiptColumns($estacao)` devolvem o valor final; o cupom térmico, o PDF e o cupom do totem usam o mesmo.
- **Área imprimível.** A cabeça térmica imprime 8 pontos por mm e uma coluna da fonte padrão ocupa 12 pontos, ou seja, **1,5 mm por coluna** (32 col = 48 mm no papel de 58; 48 col = 72 mm no de 80). O que passa disso, perto das bordas do papel, o driver corta. Por isso os cupons em PDF/HTML (`ThermalReceiptPaper::printableWidthMm`) ficam centralizados nessa largura e as bordas do papel ficam em branco.
- **QR Code da NFC-e.** O módulo é escolhido pelo tamanho da URL e pela largura da bobina (`ThermalWriter::qrModuleSize`, `QrCodeFit`): URL longa em 58 mm com módulo 6 passava dos 384 pontos e não lia.
- **Texto que não pode ser partido** (endereço de consulta da NFC-e) é centralizado e só quebrado em pedaços da largura da linha quando não cabe (`ThermalWriter::unbroken`).

### Calibrar uma impressora nova

1. Filiais > Impressoras: cadastre e salve a impressora.
2. Clique em "Imprimir teste" (precisa do QZ Tray neste computador). Sai a régua `1234567890...` e os colchetes `[----]` das duas bordas.
3. Se a régua quebrar em duas linhas ou perder a ponta, reduza as colunas; se sobrar bastante espaço à direita, aumente. Salve e imprima o teste de novo.

### Auditoria automática

`tests/Feature/Printer/ThermalWidthAuditTest.php` decodifica os bytes ESC/POS (`tests/Support/EscPosDecoder.php`) como a bobina os imprimiria, com a largura efetiva de cada linha (caracteres x multiplicador de tamanho), e falha se qualquer linha de qualquer cupom (cada estação, NFC-e, fechamento, página de teste) passar das colunas da impressora, em 58 mm/32, 80 mm/48, 80 mm/42 e 58 mm/30, com nomes enormes, palavras sem espaço, acentos, opções, observações e valores grandes. Também confere que o QR cabe nos pontos da bobina e que os PDFs ficam dentro da área imprimível. Cupom novo entra nessa lista.

Limite do que dá para provar sem papel: a decodificação é simulada. A faixa preta (modo reverso) e a altura dupla variam por modelo, e só a régua impressa mostra as colunas reais do aparelho.

Deploy: `php artisan migrate` (migration `2026_12_27_000001_add_columns_to_branch_printers_table`) e `npm run build`.

## Diagnóstico após reiniciar o PC ou o QZ Tray

O navegador executa o agente. Após reiniciar o PC, abra o QZ Tray, entre na Veddi e mantenha aberta uma tela que atende à estação. Confira a filial e o perfil do navegador. A seleção de estações em **Este computador** fica no armazenamento local desse navegador por filial. Uma página de configuração aberta sozinha não consome a fila.

Com vias pendentes e QZ indisponível, o agente agenda a próxima consulta em até 5 s após a rodada. A abertura da conexão tem limite de 20 s. Antes de reservar uma via, o agente verifica se a conexão reutilizada responde em até 5 s. A descoberta USB tem limite de 10 s. Esses tempos não garantem impressão em 5 s. O navegador pode suspender abas em segundo plano.

Se o QZ aceitar a via e falhar a confirmação por rede ou erro 5xx, o agente repete a confirmação uma vez. Se ambas falharem, confira o papel e o estado da fila antes de reimprimir. O servidor pode liberar a via após o prazo da reserva. A aceitação pelo QZ não confirma saída física.

### Validação em uma estação de teste

1. Use filial de teste e uma via identificável por cenário. Registre horário, estação, ID da via, estado da fila e número de cópias.
2. Reinicie o PC. Abra a tela operacional antes do QZ e gere uma via. Confira que fica pendente. Inicie o QZ e valide uma única cópia sem recarregar a página.
3. Repita com o QZ iniciado antes da tela. Feche e reabra o QZ entre dois pedidos. Verifique os dois IDs no papel.
4. Suspenda e retome o PC. Teste com duas abas da mesma filial. Confirme uma cópia por via e nenhuma em outra filial.
5. Repita para USB e rede. No USB, remova a impressora de teste e mantenha outra de nome parecido. A via deve aguardar a impressora exata.
6. Para investigar falhas, compare os registros do console com os prefixos `[print-agent]` e `[auto-print]`, o histórico da fila e o spooler do sistema operacional.

### Cupom saindo duas vezes no mesmo lugar

A fila entrega cada via uma vez: confira em "Últimas impressões automáticas" (uma linha por estação, uma tentativa). Se o papel sai em dobro mesmo assim:

- **Duas estações no mesmo aparelho.** Venda do PDV gera via "Geral" (com preço) e "Cozinha" (`== COZINHA ==`). Se as duas filas do Windows (ex.: "Bematech - PDV" num computador e "MP-4200 TH" no outro) são a mesma impressora física, ou a impressora da cozinha fica no caixa, os dois papéis saem juntos. No PowerShell de cada computador: `Get-Printer | Select Name,PortName,Shared`.
- **Contar envios no Windows.** Cada via vai ao spooler com o nome `Veddi via {id} {estação}`. Ligue o log (`wevtutil sl Microsoft-Windows-PrintService/Operational /e:true`) e veja o evento 307: dois eventos com o mesmo id = dois envios; um evento e duas folhas = driver, porta ou impressora.
- **Aba aberta durante um deploy.** O bundle novo chegava por `wire:navigate` sem recarregar a página e ligava os listeners do PDV em dobro (nota fiscal impressa duas vezes). `resources/js/admin/bundle-guard.js`, primeiro import do `app.js`, recarrega a aba quando isso acontece.

## Configuração rápida por perfil

O guia do QZ Tray fica no painel **Impressão** e na configuração da filial. Todos os perfis com acesso ao painel podem consultar as instruções e conferir as impressoras locais. No cadastro USB, use **Buscar impressoras neste computador** e selecione o nome encontrado pelo QZ Tray ou digite o nome manualmente. A edição da filial mantém as permissões existentes.

Abra **Impressão** no cabeçalho do PDV, de Mesas / Comandas ou de Pedidos. O painel verifica o QZ Tray e mostra o horário da consulta. Se o QZ ainda estiver iniciando, deixe o painel aberto para repetir a verificação ou clique em **Verificar novamente**. Uma conexão com o QZ não confirma a disponibilidade física de uma impressora de rede.

1. Confira a filial, a estação, o nome, a largura do papel e o número de colunas. Para USB, o nome precisa coincidir com o instalado no sistema.
2. Marque **Imprimir neste navegador** nas estações que este computador deve atender. Clique em **Salvar**. A escolha vale para todos os perfis desse navegador, por filial. Fechar ou pressionar Esc descarta as alterações. Uma via já reservada termina o envio.
3. Com permissão de edição da filial, use **Imprimir teste** para conferir a régua no papel. **Configurar impressoras da filial** abre em outra aba o cadastro de destinos e os ajustes de impressão automática. A escolha local não ativa uma impressora desativada na filial.
4. Mantenha aberta uma tela que consome a fila. Depois de mudar o cadastro em outra aba, reabra o painel para atualizar a lista.

| Perfil e tela | Acesso no painel | Consome vias |
| --- | --- | --- |
| Caixa no PDV e nas comandas | Estações da filial selecionada | Sim |
| Cozinha e bar em Minha fila | Própria estação | Sim |
| Gestor com `branches.update` em Pedidos | Filiais permitidas, atalhos de configuração e teste | Não |
| Entrega, garçom e demais usuários da lista geral sem edição da filial | Diagnóstico | Não |

A referência para conferir a impressora e validar a largura com uma via de teste foi o [treinamento do Gestor de Pedidos do iFood, página 16](https://s3.amazonaws.com/nws.ifood.com.br/nws/01-03-2019EmailBoasVindas/Treinamento%20Gestor%20de%20Pedidos.pdf#page=16). A recuperação da conexão e os limites de acesso seguem a fila da Veddi.
