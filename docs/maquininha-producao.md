# Maquininha integrada (ConnectTEF): subir para produção

Atualizado em 09/12/2026.

## 1. Atenção: o que vai junto

A integração **não está na `main` nem na `dev`**. A branch `feat/chat-desktop-whatsapp` carrega também o totem, o guia de primeiros passos e o chat de computador. Subir essa branch leva tudo junto; as pendências do totem estão em `docs/totem-plano-producao.md`.

## 2. Variáveis no Laravel Cloud

| Variável | Valor |
|---|---|
| `CONNECTTEF_API_KEY` | chave de **produção** do portal |
| `CONNECTTEF_WEBHOOK_TOKEN` | o mesmo token cadastrado no portal; vazio faz o webhook recusar tudo |
| `CONNECTTEF_BASE_URL` | opcional (`https://api.connecttef.com.br`) |

O vínculo usa o CPF/CNPJ da empresa (`companies.owner_cpf_cnpj`). Sem ele, a tela de maquininhas pede o documento da filial (`branches.card_terminal_document`); na falta dos dois, vale o CNPJ dos Dados fiscais da filial (`branches.cnpj`). Maquininha já vinculada mantém o documento do vínculo.

Fora de produção (`APP_ENV` diferente de `production`), `CONNECTTEF_TEST_DOCUMENT` faz o vínculo usar o CPF/CNPJ de um cliente de teste do portal no lugar do documento da empresa, sem mudar o cadastro nem os dados fiscais. Em produção a variável é ignorada. Nunca versionar o documento.

Antes de clicar em "Gerar API Key" no portal, confira quem usa a chave atual: a nova substitui a anterior.

## 3. Portal ConnectTEF

1. Integração > Webhook: `https://<domínio de produção>/webhooks/connecttef`. O webhook é **um só por parceiro**: enquanto apontar para um ngrok local, produção não recebe resultado nenhum.
2. Cada loja precisa estar cadastrada como cliente **ativo**, com o mesmo CPF/CNPJ que está nos dados da empresa no sistema. Cliente inativo recusa o QR.

## 4. Deploy

- Migrations: `2026_11_28_000001` a `000004` e `2026_11_30_000001` (o `cloud.yaml` já roda `migrate --force`). Faça backup do banco antes.
- Filas: o webhook usa a `critical` e os jobs de apoio a `default`; as duas já estão no `cloud.yaml`.
- Agendador ligado no ambiente (`FlagStaleCardTerminalPaymentsJob`, a cada 5 min).

## 5. Conferência depois de subir

Com uma loja piloto e valor baixo (é dinheiro real):

1. Filiais > Configurar > Maquininhas: gerar o QR, ler na máquina, ver "Ativa".
2. PDV: venda de R$ 1,00 no crédito; conferir pedido pago e NSU.
3. Pedido > Iniciar Reembolso > Na maquininha: **concluir a operação na máquina, inclusive a tela de impressão**, e conferir no app da credenciadora.
4. Repetir a venda no débito e em 2x.

## 6. Situação dos testes

| Cenário | Ambiente real | Homologação |
|---|---|---|
| Vínculo por QR | testado (Mercado Pago) | testado |
| Venda no crédito à vista | testado | testado |
| Recusa | não | testado |
| Estorno aprovado | **não** (a única tentativa voltou `estorno.falhou`, "Impressão cancelada pelo usuário") | testado |
| Débito, cancelar cobrança em andamento, impressão | não | não |

## 6.1 Pagamento dividido na venda direta

- O PDV não parcela: crédito e débito vão sempre em 1x (decisão de 03/12). Se a máquina devolver parcelas mesmo assim, o pagamento guarda o que ela informou.
- A divisão abre ao meio com o primeiro valor selecionado; digitando um valor, os outros se ajustam. Com duas partes, a outra sempre completa o total; com três ou mais, o botão `+ valor` / `− valor` de cada parte joga nela a diferença.
- Desconto, entrega ou itens mudando com a divisão aberta reajustam só as partes não digitadas. Parte marcada como "Recebido" (comanda) não muda sozinha.
- A soma precisa bater no centavo. Várias partes em dinheiro são aceitas: o pedido guarda a soma do recebido e do troco.
- Um toque em "Cobrar" envia os cartões à maquininha, um por vez e em sequência (a tela de espera mostra o que falta e o que receber por fora). "Já passei por fora" mantém o registro manual daquela parte.
- Aprovado o último cartão, dinheiro, PIX e cartão manual são gravados e a venda fecha sozinha. Recusa, valor divergente ou tela recarregada voltam ao checkout ("Concluir venda" quando só falta o que é manual).
- O pedido só vira pago quando os pagamentos cobrem o total, e só então vai para a produção.
- Com parte aprovada, a venda não pode ser descartada, trocar de filial nem mudar de total. Recarregar o PDV no mesmo navegador retoma a venda.
- Pedido com parte paga não muda de status nem é cancelado por Pedidos; com dois cartões, só vira estornado quando os dois forem devolvidos.
- Se a venda ficar parada pela metade por 10 minutos, aparece em Conciliar maquininha como **Pagamento dividido incompleto**: o gerente registra como o restante foi recebido. Para desistir, estornar a parte aprovada na página do pedido.
- Estorno "Na maquininha" de venda dividida devolve só o que passou na máquina; o que foi recebido por fora é devolvido na mão e registrado depois em Reembolso offline.
- Valor aprovado diferente numa parte não segura o pedido: o saldo é recalculado e o caixa ajusta as outras partes (a nota automática fica travada).

## 6.2 Pix na maquininha

- Com maquininha ativa, "PIX" já vem em **Maquininha integrada** (padrão): envia `formaPagamento: "pix"` (sem `parcelas`) e a venda fecha na aprovação. **Já recebi o Pix** registra manualmente (`pix_manual`); no split é a caixa "Já recebi o Pix (não enviar à maquininha)". Sem maquininha ativa, segue manual.

## 6.3 Cobrança conjunta da mesa

- No fechamento da mesa, **Cobrar saldo total da mesa na maquininha** envia uma operação de crédito, débito ou Pix. O sistema reserva o saldo de cada comanda e só distribui os recebimentos quando o webhook aprovar o valor inteiro.
- Recusa libera as comandas para outra tentativa. Sem retorno, o gerente confere o comprovante em **Conciliar maquininha** e informa NSU ou descarta quando não houve cobrança.
- Valor divergente ou aprovação tardia bloqueia a mesa. Depois de devolver o valor na máquina, o gerente registra a devolução externa em **Conciliar maquininha**.
- Após aprovação normal, **Estornar cobrança inteira** na mesma tela solicita um único estorno da operação física. A confirmação marca como estornados os recebimentos distribuídos. Pagamentos anteriores feitos separadamente não são estornados por essa ação.
- Na máquina o dinheiro cai na conta da credenciadora, não na chave Pix da loja: avisar o cliente ao liberar.
- Gravado como `payments.card_type = pix`: caixa e Relatório PDV contam como Pix; NFC-e sai com forma 17 integrada.
- Cobrança de Pix aprovada como cartão (ou o contrário) vai para revisão e trava a nota automática.
- **Ainda não testado em máquina real nem na homologação do ConnectTEF** (só com o provedor simulado, em 03/12). Validar antes de liberar: Pix habilitado na credenciadora, valor de `formaPagamento`/`autorizacao.tipoPagamento` no retorno, estorno de Pix pela máquina e emissão da NFC-e.
- Com `PDV_TAB_PAYMENTS_ENABLED=true`, comanda usa cartão e Pix integrados no recebimento parcial e no fechamento individual. A aprovação parcial mantém a comanda aberta. O fechamento encerra somente após aprovação. Mesa inteira continua manual nesta fase.
- Cada recebimento entra na sessão do caixa que recebeu. A pré-conta e a tela mostram total, pago e saldo.
- Pagamento manual pode ser desfeito pelo mesmo caixa, durante a sessão aberta, com motivo. Pagamento integrado exige estorno.

## 7. Limites conhecidos

- **Valor aprovado diferente do cobrado** (para mais ou para menos): o pedido fica segurado em "aguardando" (`payments.terminal_status = amount_mismatch`), sem cozinha, impressão nem NFC-e automática; o PDV libera o caixa com aviso e o totem manda procurar um atendente. O `company_admin` recebe aviso no sino e resolve em Conciliar maquininha: **Liberar pedido** (diferença acertada com o cliente) ou **Já devolvi: cancelar** (não aciona a máquina; para o sistema estornar, usar a página do pedido). No fechamento de caixa o cartão soma o valor realmente cobrado, mas o total de vendas usa o valor do pedido enquanto ele não for cancelado.
- Estorno sem retorno: o ConnectTEF não tem consulta. **Já estornei na máquina** fica disponível desde o envio. Passados 7 minutos (`CONNECTTEF_REFUND_STALE_AFTER_MINUTES`) a tela do pedido para de consultar e o operador confere a máquina e a credenciadora e marca "devolvido" ou "não foi devolvido". O sistema não remove o estorno da fila da máquina.
- CNPJ de credenciadora: ver a seção 9. Fora da lista, a NFC-e sai sem o CNPJ e o log avisa.
- Comanda usa integração somente quando `PDV_TAB_PAYMENTS_ENABLED` está ativo para a empresa. Desligada, mantém o fluxo manual anterior.
- Maquininha de totem também aparece no PDV; só uma cobrança por vez em cada máquina.
- **PDV e Pedidos (08/12):** a remoção da fila só é enviada quando alcança a máquina (cobrança ainda na fila, ou credenciadora com `remote_abort` em `config/acquirers.php`: PagBank e Stone). Nas demais, o PDV pede para cancelar na própria máquina e fecha quando ela avisar; depois de 20 s aparece **A maquininha não respondeu**, que envia a remoção e pede a conferência do caixa. Não testado em máquina real.
- **Cancelar pelo sistema pode não tirar a cobrança da tela.** Pela FAQ do ConnectTEF, `/v1/queue-removals` também aborta enquanto a máquina pede o cartão só em PagBank e Stone; nas demais (inclusive Mercado Pago) não há garantia. Por isso PDV e totem mandam cancelar também na máquina. No totem a espera nem oferece cancelar: testado em 04/12 (Mercado Pago, débito e Pix), cancelar **só na máquina** gera `pagamento.recusado` "OPERAÇÃO CANCELADA" em segundos, e a remoção enviada antes parece impedir esse aviso. No totem, remoção aceita libera o aparelho e o cliente já escolhe outra forma (a nova vai para a máquina); a cobrança cancelada fica pendente em Conciliar maquininha; só com a remoção recusada ele fica em "Cancele também na maquininha" até a máquina responder, o atendente liberar (**Sou atendente** + PIN, depois de conferir que nada foi cobrado) ou o gerente encerrar na conciliação. Cancelamento feito na máquina pode não gerar webhook (visto em 03/12 na Mercado Pago) e a API não tem consulta. A resposta da remoção fica em `payments.terminal_message` e no log `payments`. A FAQ também diz que a remoção não envia callback próprio (visto de novo em 04/12 com Pix na Mercado Pago, pedido cancelado no totem e na máquina, sem webhook). Totem com maquininha exige PIN no cadastro; sem PIN (cadastro antigo) a tela não mostra "Sou atendente" e aponta Conciliar maquininha.
- O pedido que ficou aguardando depois de uma falha é cancelado ao limpar o carrinho, trocar de filial ou reabrir o PDV no mesmo navegador. Se a sessão expirar, ele fica pendente e precisa ser cancelado em Pedidos.
- Cancelar um pedido pago na maquininha (Pedidos ou PDV) pede o estorno e **mantém o pedido** até a confirmação (`OrderService::settleTerminalBeforeCancel`); confirmado, vira "estornado" e o estoque volta. Estorno não confirmado não é reenviado pelo "cancelar": o operador confere a credenciadora e usa Iniciar Reembolso (offline ou na maquininha). Enquanto isso o pedido segue na cozinha como pago.
- Cancelar um pedido com cobrança em aberto pede a remoção na máquina e é recusado: o desfecho é em Conciliar maquininha.
- **Tela final da credenciadora:** pela FAQ do ConnectTEF, o app da adquirente pode segurar o resultado até alguém tocar na tela, e o ConnectTEF não controla isso. Para autoatendimento a FAQ indica PagBank, Stone, Sicredi, Caixa, Bin e Clover (Mercado Pago fora da lista).

## 8. Como desligar

Defina `PDV_TAB_PAYMENTS_ENABLED=false`. Para liberação gradual, use `PDV_TAB_PAYMENTS_COMPANY_IDS=1,2,3` junto da flag ativa.

Inativar as maquininhas em Filiais > Maquininhas volta o PDV para o registro manual do cartão, sem deploy.

## 9. Compatibilidade de maquininhas (pesquisa de 03/12/2026)

A integração fala só com a API do ConnectTEF, igual para qualquer modelo. Quais modelos funcionam é decidido pelo ConnectTEF; o que muda no Veddi por adquirente é o nome e o CNPJ da NFC-e.

Lista exibida em https://connecttef.com.br/docs/smartpos-erp-web-api/cadastre-smartpos (página comercial, sem data; confirme antes de vender):

| Adquirente | Modelos | CNPJ no Veddi |
|---|---|---|
| Mercado Pago | Point Smart | sim |
| Rede | L400 | sim |
| Cielo | L300, N950, LIO On V3, DX8000, L400 | sim |
| Stone | L400, L300, APOS A8, P2, T8 | sim |
| PagSeguro | GPOS780, P2, PAX A930, A50, SK800 | sim |
| Getnet | APOS A8, N910, P2, P3, DX8000 | sim |
| Fiserv / Bin | DX8000, P2 | sim |
| Cappta | P2, L300, PAX D150, D180, A920, A910, A77, A920Pro | sim |
| SafraPay | não aparece na lista | sim |
| Caixa | DX8000, P2 | não confirmado |
| Clover | Flex, Mini | não confirmado |
| Vero | P2, L300, A11, N950, N950K | não confirmado |
| Sicoob / Sipag | P2, DX8000, X990 | não confirmado |
| Sicredi | DX8000, P2 | não confirmado |
| InterPag | N910 | não confirmado |
| Adiq | mesmos da Cappta | não confirmado |
| Pinbank | PAX A910, A920, P2 | não confirmado |
| PicPay, Dock, BRB, C6 | em homologação no ConnectTEF | não confirmado |

- "Não confirmado": o CNPJ não apareceu em fonte oficial. Peça à credenciadora ou à contabilidade e acrescente em `config/acquirers.php`; maquininhas já vinculadas passam a usar sem novo vínculo.
- O ConnectTEF não documenta o texto do campo `adquirente`. Só vimos `REDE` (documentação) e `MERCADOPAGO` (real). Para cada adquirente nova, confira o nome gravado na primeira vinculação; "Adquirente sem CNPJ cadastrado" no log indica apelido faltando.
- Só a máquina Mercado Pago foi testada de verdade. Nas demais, faça na primeira loja: venda no crédito, débito, 2x e um estorno.
- A contabilidade deve confirmar duas coisas antes de usar NFC-e com a maquininha: (a) bandeiras além de Visa, Mastercard e Amex saem como 99 (a referência de NFC-e da Focus lista só essas; a página de campos lista Elo 06, Hipercard 07 e outras); (b) a Focus pede CNPJ da credenciadora quando a venda é integrada, então adquirente sem CNPJ pode ter a nota rejeitada.

