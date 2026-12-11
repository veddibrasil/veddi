# PDV — pendências de validação em 10/12/2026

## Parecer

Há cobertura automatizada substancial das regras do PDV, mas isso não comprova cobertura integral nem homologação operacional. Esta revisão verificou código, configuração de testes, automação de CI e documentação das execuções anteriores. Não alterou código do produto, não executou cobranças reais e não aplicou migrations no banco do estabelecimento.

Graphify foi consultado primeiro, mas retornou exigência de `link_id`; a análise prosseguiu no código local da branch `dev`.

## Pendências prioritárias e critérios de aceite

| Prioridade | Pendência comprovada ou validação ausente | Critério para concluir |
| --- | --- | --- |
| Alta | O workflow `.github/workflows/tests.yml` não inclui `dev` nos gatilhos e não executa `npm run test:js`. | Push e PR da branch de trabalho executam PHP, JavaScript e build; uma falha impede aprovação. |
| Alta | Os fluxos recentes de checkout no navegador estão documentados com scripts em `/tmp`, fora da suíte versionada. Existem testes de navegador de layout e totem, mas não a regressão completa do checkout do PDV no CI. | Versionar preparação de banco isolado, simulador e cenários de venda direta, mesa e comanda; executá-los no CI com capturas e logs em caso de falha. |
| Alta | `phpunit.xml` usa SQLite em memória. Os testes de bloqueio e duplicação consultados simulam estados ou chamadas em sequência; isso não prova exclusão mútua entre processos no MySQL. | Em banco MySQL descartável, executar dois caixas ao mesmo tempo contra o mesmo saldo, produto e terminal. Deve existir uma única cobrança válida, sem saldo negativo nem recebimento duplicado; incluir fechamento concorrente e callback durante cancelamento. |
| Alta | A maquininha física e o provedor real não foram homologados nas execuções documentadas. | Conferir valor enviado, aprovação, recusa, cancelamento, estorno, queda de conexão e retorno tardio em venda direta, comanda e mesa. Comparar comprovante, pagamentos e saldo. Transação real depende de autorização específica. |
| Alta | A ativação no ambiente de destino não foi comprovada nesta revisão. Há quatro migrations novas de 10/12 e o recurso parcial depende de configuração. | Validar migrations em cópia descartável de dados existentes; conferir `PDV_TAB_PAYMENTS_ENABLED`, lista de empresas permitidas, vínculo do terminal e permissões. Não executar migrations em produção como parte desta auditoria. |
| Alta | Os testes locais usam fila síncrona. Não comprovam workers, scheduler e callbacks no ambiente de operação. | Exercitar callback pela rota HTTP e worker real em homologação; reiniciar worker e confirmar retomada. Conferir execução agendada de `FlagStaleCardTerminalPaymentsJob` e encaminhamento de cobranças sem retorno para conciliação. |
| Média | Impressão física e ciclo fiscal externo não foram comprovados por esta revisão. Há testes de payload, documento e validação fiscal. | Conferir pré-conta, recibo, reimpressão e roteamento cozinha/bar no equipamento; em homologação fiscal, conferir autorização, rejeição, indisponibilidade, nova tentativa e vínculo do documento com a venda, sem emissão duplicada. |
| Média | Não há medição de cobertura nesta execução; PHP local não tem Xdebug/PCOV carregado. CI configura Xdebug, mas seu comando de teste não solicita relatório de cobertura. | Publicar cobertura PHP e JavaScript e uma matriz de cenários críticos. Cobertura de linhas complementa testes de comportamento; não substitui homologação. |
| Média | A revisão anterior de foco e layout usou Chromium. Não há evidência equivalente de operação completa no navegador/equipamento de cada caixa ou de testes com operadores. | Conferir teclado e toque, temas, zoom e telas pequenas no equipamento alvo. Um caixa deve concluir venda, recebimentos sucessivos e recuperação de erro sem orientação do desenvolvedor. |
| Média | Não foi apresentada medição de carga ou operação prolongada. | Definir volume e tempo de resposta aceitáveis; medir catálogo, mesas, recebimentos, relatórios e filas com dados representativos e vários caixas. Conciliar o fechamento após o ensaio. |

## Extensão implementada após a auditoria

A seleção por produtos agora pode reunir várias comandas da mesma mesa em uma única cobrança. O caixa usa **Mesa inteira → Escolher produtos**, marca consumo por comanda e confirma uma vez. A integração envia uma transação, distribui os registros após aprovação e fecha apenas as comandas quitadas.

A implementação preserva taxas únicas, descontos individuais, reservas de consumo e centavos. Há testes de recusa, estorno, retomada e duplicação. Fluxo, evidências e migration adicional estão em `docs/pdv-divisao-por-consumo.md`, seção **Produtos de várias comandas em uma cobrança**. A limitação funcional anterior foi resolvida; as pendências de homologação e infraestrutura desta auditoria continuam separadas.

## Conjunto mínimo de regressão no navegador

1. Abrir caixa; lançar venda direta; conferir desconto, dinheiro recebido e troco; concluir sem duplicação por clique e F10.
2. Dividir venda entre dinheiro, Pix e cartão; confirmar cada pessoa; recarregar após uma aprovação; recusar e repetir somente a parcela restante.
3. Na comanda, selecionar produtos e quantidades, compartilhar com arredondamento, receber e manter aberta; trocar comanda; quitar e fechar na mesma tela.
4. Na mesa com várias comandas, receber valores sucessivos e produtos de várias comandas em uma única cobrança; preservar distribuição e liberar a mesa somente após a quitação.
5. Durante cobrança pendente, bloquear troca e nova cobrança; testar cancelamento, retorno tardio, valor divergente e conciliação.
6. Conferir estoque, permissões e isolamento entre empresas e filiais; transferir/unir comandas com pagamentos e produção existentes.
7. Conferir foco, rolagem, Tab, Shift+Tab, Enter, Escape e atalhos em desktop e tela estreita; navegar não pode executar recebimento.
8. Conferir sangria, suprimento, cancelamento/estorno, fechamento cego e totais do relatório contra os pagamentos do turno.

## Evidência desta execução

- `php -d memory_limit=1G vendor/bin/pest tests/Feature/Pdv tests/Feature/Payment tests/Feature/Audit tests/Feature/Fiscal tests/Feature/Settings/CardTerminalSettingsTest.php tests/Feature/Orders/OrderReportPaymentMethodTest.php tests/Unit/CardPaymentDetailsTest.php --compact`: **1.339 testes aprovados, 5.936 asserções**, em 86,61 segundos. Log local: `/tmp/veddi-pdv-completeness-php.log`.
- `npm run test:js`: **38 testes aprovados**, sem falhas ou testes ignorados. Log local: `/tmp/veddi-pdv-completeness-js.log`.
- `npm run build`: aprovado. Log local: `/tmp/veddi-pdv-completeness-build.log`.

As suítes ampliadas incluem casos além do PDV; seu total não representa a quantidade de testes exclusivos do PDV. Os resultados descrevem os arquivos locais carregados durante a execução, não uma versão já publicada.

Os testes de navegador anteriores estão descritos em `docs/pdv-validacao-2026-12-10.md` e `docs/pdv-divisao-por-consumo.md`. Não foram reexecutados nesta auditoria; não equivalem a uma regressão contínua da revisão atual.

## Definição de conclusão

Aceitar a versão quando os cenários críticos estiverem aprovados na revisão entregue, a regressão estiver versionada e automática, as integrações estiverem homologadas no ambiente alvo e as limitações funcionais estiverem aceitas. Nenhuma contagem de testes, isoladamente, permite afirmar que não existem defeitos.
