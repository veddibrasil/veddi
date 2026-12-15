# Impressão automática (fila por filial)

## Por que existe

Antes, toda tela aberta da filial (PDV, comandas, "Minha fila" da cozinha/bar) recebia o broadcast do pedido e imprimia por conta própria. Isso trazia dois problemas:

- com duas telas abertas, saíam duas vias do mesmo pedido;
- num computador sem a impressora USB da estação, o QZ Tray escolhia outra impressora de nome parecido, porque compara nomes de forma aproximada.

O caso real foi em Apucarana (15/12). A comanda saía tanto na cozinha quanto no balcão, porque o nome `"Elgin i7 Plus "` coincidia em parte com `"Elgin i7 Plus balcao"`.

Agora cada via é uma linha em `print_jobs`, e só uma tela imprime cada linha.

## Fluxo

1. **Criação da via.** O servidor cria as vias em `App\Services\Printing\PrintQueue`:
   - `queuePaidOrder`: venda paga no PDV. Uma via por impressora ativa com `auto_print`. Cozinha e bar só ganham via quando o pedido tem item da estação.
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

As rotas `admin.print-jobs.*` exigem `orders.view` ou `pdv.operate` e acesso à filial. O garçom não usa a fila: o celular dele não tem QZ Tray, e quem imprime é a tela do caixa ou da cozinha. Uma via de outra empresa responde 404 pelo escopo de empresa.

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

- `php artisan migrate`, que roda a migration `2026_12_26_000001_create_print_jobs_table`;
- `npm run build`.

As telas abertas recebem o JS novo ao recarregar a página.

## Operação

- Em Filiais > Impressoras, o card "Últimas impressões automáticas" mostra o status de cada via, onde ela saiu e o erro. Vias que falharam ou não foram impressas têm o botão "Imprimir de novo".
- Em computador com impressora USB, o nome cadastrado precisa ser igual ao nome no Windows. Em Apucarana, renomeie as impressoras para nomes que não sejam prefixo um do outro, como "Cozinha" e "Balcao".
- Para um computador não imprimir uma estação, desmarque "Imprimir neste computador" no card "Este computador".
