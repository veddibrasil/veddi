# Validação do PDV — 10/12/2026

## Resultado e escopo

Padronização do checkout de Venda Direta e Mesas/Comandas, com validação pelo navegador usando as skills Playwright e UI/UX Design Review. Os recebimentos integrados foram testados com um simulador local de ConnectTEF e eventos processados pelo job real da aplicação.

O teste no navegador usou banco SQLite separado, caixa aberto e terminal de teste. Não enviou cobranças ao equipamento do estabelecimento. No servidor `localhost:8000`, a configuração de pagamentos parciais foi confirmada como habilitada, sem cache de configuração.

## Layout e operação

- Cabeçalho compartilhado, com título, atalhos e total ou saldo.
- Formulário à esquerda e resumo com ação principal à direita no desktop. No celular, os blocos ficam empilhados, com confirmação acessível no rodapé.
- Receber a pessoa atual ocupa a mesma posição de confirmação dos demais checkouts.
- Dinheiro, Pix, crédito e débito disponíveis conforme a configuração da filial.
- Escolha explícita entre maquininha integrada e registro manual. Registro manual não envia cobrança ao terminal.
- Correção da rolagem horizontal interna dos seletores e do campo de desconto em telas estreitas.
- Receber parte também ganhou foco preso no modal, ajuda e atalhos de pagamento.

As diferenças de contexto permanecem: Venda Direta possui entrega e retirada; Mesas/Comandas possui pré-conta, produção, transferência e união. A padronização cobre os controles comuns de venda e recebimento.

## Como receber pessoas em sequência

### Mesa com várias comandas

1. Abra o pagamento da mesa.
2. Informe apenas o valor e a forma de quem está pagando agora.
3. Selecione Maquininha integrada e confirme com F10.
4. Aguarde a aprovação. Enquanto a cobrança estiver pendente, outra confirmação não gera cobrança duplicada.
5. O saldo permanece aberto. Escolha a forma da próxima pessoa quando ela for pagar.
6. A mesa fecha quando os recebimentos quitarem suas comandas.

Cenário executado: três comandas de R$ 8,00; primeira pessoa paga R$ 10,00 em Pix integrado; segunda paga R$ 14,00 em débito integrado. A mesa termina livre, sem duplicação dos recebimentos distribuídos entre comandas.

### Comanda individual

1. Abra Fechar comanda e ative Dividir pagamento.
2. Informe valor, forma e canal da pessoa atual.
3. Confirme e aguarde o retorno da maquininha, quando integrado.
4. Repita para o saldo restante, escolhendo a próxima forma somente nesse momento.
5. Com saldo zero, acione Concluir comanda.

Cenário executado: comanda de R$ 16,00; recebimento parcial de R$ 4,00 em dinheiro; R$ 4,00 em Pix integrado; tentativa de R$ 8,00 em cartão recusada; troca para dinheiro e conclusão. A recusa mantém o saldo e os pagamentos anteriores.

### Venda Direta dividida

A opção Confirmar cada pessoa antes da próxima cobrança vem marcada. Após uma aprovação, o checkout aguarda nova confirmação para as partes restantes, inclusive dinheiro. Uma aprovação de cartão não registra automaticamente o dinheiro de outra pessoa.

As partes manuais da Venda Direta são registradas na conclusão. A interface informa esse comportamento. Desmarcar a confirmação por pessoa mantém o modo de cobrança automática das partes integradas já definidas.

Cenários executados: crédito de R$ 3,00 seguido de Pix de R$ 5,00, com recusa e nova tentativa; crédito de R$ 3,00 seguido de dinheiro de R$ 5,00, exigindo nova confirmação. Recarregar a página preservou a primeira aprovação.

## Teclado

| Tecla | Ação |
| --- | --- |
| F1 | Abrir ou fechar ajuda contextual |
| F2 | Abrir pagamento; na escolha de comandas, pagar a mesa |
| F7 / F8 | Dinheiro / Pix |
| F9 / F4 | Crédito / débito |
| F10 | Confirmar ou receber; no catálogo da comanda, enviar itens novos à produção |
| Alt+M | Alternar maquininha integrada e registro manual |
| Alt+V | Dividir pagamento |
| Alt+E | Receber parte da comanda |
| Alt+B | Solicitar pré-conta |
| Tab / Shift+Tab | Avançar ou voltar entre controles |
| Enter / Espaço / Setas | Acionar botões e selecionar opções conforme o controle |
| Esc | Sair do campo; outro Esc volta ou fecha a janela |

Os demais botões permanecem acessíveis por Tab e Enter. O teste verificou a retenção do foco nos modais de checkout e de recebimento parcial.

## Pré-conta e recibo

A pré-conta marca a comanda como Conta pedida e solicita a impressão do documento de conferência, sem valor fiscal. Não recebe dinheiro nem fecha a comanda. Alt+B foi executado no navegador, com confirmação visual da marcação.

O recibo geral retornou HTTP 200 no ambiente autenticado de teste. A URL `/admin/orders/246/receipt/geral` no servidor `localhost:8000` respondeu com redirecionamento para login na consulta sem autenticação.

## Verificação realizada

- 445 testes de PDV: 2.276 asserções.
- 164 testes complementares de pagamento, cancelamento, estorno, compatibilidade, recibo, isolamento entre empresas e emissão fiscal: 771 asserções.
- Total PHP: **609 testes aprovados, 3.047 asserções**.
- JavaScript: **30 testes aprovados**.
- Build de produção aprovado; formatação PHP dos arquivos revisados aprovada.
- Cinco telas abertas em 1440, 1024 e 390 pixels: seletor, Venda Direta, Mesas/Comandas, relatório e conciliação.
- Fluxos de pagamento executados no navegador, com capturas de tela e verificação de ausência de rolagem horizontal interna nos checkouts avaliados.
- Na tela: valor acima do saldo, dinheiro insuficiente, recusa, troca de forma, nova tentativa, recarga da página e confirmação repetida.
- Nos testes automatizados: divergência de valor, retorno tardio, conciliação, estorno, taxas da mesa, nova ocupação e proteção entre filiais e empresas.

Os scripts Playwright, logs e capturas desta execução ficam em `/tmp/pdv-reteste-1012` e `/tmp/playwright-test-pdv-standard*.js`.

## Limites da validação

A aprovação real depende do terminal físico, vínculo ConnectTEF, conectividade e retorno do provedor. Esses elementos não foram homologados com uma transação real nesta execução. A impressão física também exige conferência no equipamento; aqui foram validados o pedido de impressão, o documento e o fluxo da aplicação.

As rotas de relatório e conciliação foram abertas e verificadas visualmente. Os casos de conciliação e estorno foram exercitados pelos testes PHP, sem uma operação real no provedor.

Em outro ambiente, habilite `PDV_TAB_PAYMENTS_ENABLED=true` para oferecer recebimentos parciais. O valor padrão do exemplo de ambiente continua desabilitado para preservar a ativação controlada.
