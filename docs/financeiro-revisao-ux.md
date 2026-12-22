# Revisão do financeiro em 22/12/2026

## Percursos revisados

| Área | O que conferir em cada alteração |
| --- | --- |
| Painel | Abrir vencidos, 7 e 30 dias nos dois sentidos. Conferir hoje, último dia e primeiro dia de fora. O painel mostra o líquido previsto a receber. |
| Contas a pagar e a receber | Criar, editar, parcelar, repetir, baixar parcialmente, quitar, consultar histórico e estornar. Para uma baixa conciliada, desfazer primeiro a conciliação. |
| Recebíveis | Selecionar conta, período e situação. Reabrir a URL. Comparar o saldo parcial com o fluxo de caixa. |
| Contas e taxas | Conferir a filial do caixa e tentar usar conta inativa. Variar forma de pagamento e parcelas para exibir o recebimento mensal. |
| Conciliação e repasses | Importar, cancelar, trocar de arquivo ou marketplace e repetir a importação. Conferir que a confirmação, as colunas e a página pertencem à seleção atual. |
| DRE, fluxo de caixa e resultado por canal | Comparar períodos, verificar linhas sem movimento atual e exportar. Inverter as datas e conferir o alerta e o bloqueio da exportação. |
| Impostos | Conferir fevereiro em um dia 31, histórico por CNPJ, entrada de percentual e importação por CSV. |
| Contador | Mudar de mês com pendências selecionadas e conferir que a confirmação foi descartada. Verificar fechamento, reabertura, pacote e leitura pelo contador. |

No celular, abrir o menu pelo nome da seção, usar Tab e Enter e conferir a página atual. No computador, testar grupos, subabas, barra lateral e busca. Repetir com administrador, gerente restrito à filial e contador. A lista de destinos deve refletir o acesso de cada perfil.

## Antes da implantação

Aplicar a migração `2027_03_05_000001_add_csv_row_hash_to_finance_marketplace_settlements.php` antes de liberar o código de repasses. Validar o índice em uma cópia de homologação. A reversão da migração remove o índice e a nova coluna.

Quando o arquivo não traz identificador de repasse, a importação passa a registrar uma impressão digital da linha, do pedido e da comissão. A identificação preserva ocorrências repetidas no próprio arquivo. O mesmo CSV pode voltar sem o mapeamento opcional de bruto e líquido. A verificação continua separada por empresa e canal.

Os registros anteriores mantêm a referência original. Não há como reconstruir a linha completa sem o CSV original. Ao reimportar o histórico, mantenha o mapeamento original e revise duplicidades existentes antes de fazer ajustes. A migração não altera saldos nem remove registros antigos.

## Plano de melhorias

| Prioridade | Entrega | Critério de aceite |
| --- | --- | --- |
| 1 | Incluir os roteiros de navegador na rotina de integração contínua. Usar dados com várias filiais, baixas parciais e títulos conciliados. | Uma falha gera captura da tela, nome do passo e perfil. Os testes bloqueiam acesso indevido, duplicação e divergência entre painel e lista. |
| 1 | Homologar extratos e repasses com amostras anonimizadas de cada banco e canal usado no piloto. | Importar cada arquivo duas vezes sem duplicação. Trocar de conta e de canal sem reaproveitar confirmações. Conferir taxas e saldos em centavos. |
| 2 | Levar período e filial entre DRE, fluxo de caixa e canais quando os filtros forem compatíveis. | Voltar preserva o contexto anterior. O usuário vê qual data rege cada relatório. Uma filial indisponível nunca é selecionada. |
| 2 | Mostrar prévia das primeiras linhas do CSV e sugerir colunas pelo cabeçalho. | Antes de confirmar, o usuário vê pedido, valor, comissão e linhas inválidas. Uma sugestão ambígua exige escolha manual. |
| 2 | Validar navegação assistiva e uso em dispositivos reais. | Testar VoiceOver no Safari e NVDA no Firefox, zoom de 200%, teclado, foco ao fechar modais e anúncio dos erros. Incluir listas longas e nomes extensos. |
| 3 | Medir o tempo de abertura dos relatórios e das importações em MySQL com volume semelhante ao piloto. | Registrar volume, consultas e tempo no percentil 95. Comparar os totais antes e depois de cada otimização. |

## Evidência e limites

A revisão usou Chrome em dimensões simuladas e SQLite descartável. O painel também foi conferido em `localhost:8000`. A varredura automatizada com axe-core cobriu as 13 telas em 320 px no tema claro e 1366 px no escuro. A rodada final não apontou violações nas regras executadas nem rolagem horizontal da página. Essa verificação cobre os estados renderizados e não certifica conformidade integral.

Os testes locais não validam liquidação bancária real, entrega externa de e-mail, apuração fiscal ou carga de produção. Consulte também o [plano de liberação](financeiro-plano-liberacao.md) e as [dependências externas](financeiro-backlog-posterior.md).

A rodada final passou em 387 testes Pest com 2.145 asserções. No Chrome, passaram os 31 cenários de `tests/Browser/finance/e2e.mjs` e os 13 de `tests/Browser/finance/e2e-extra.mjs`. Os roteiros usaram o Chrome instalado, com cópias temporárias para ajustar o canal do navegador e o diretório de saída. O fluxo incluiu contratação e cancelamento simulados, importações, fechamento, bloqueio de lançamento, reabertura e permissões do contador.

## Execução do plano

### Regressão automatizada

Execute `npm run test:finance` com os assets compilados e o Chromium do Playwright instalado. Para usar o Chrome instalado, execute `BROWSER_CHANNEL=chrome HEADED=1 npm run test:finance`. Cada roteiro sobe seu próprio servidor com SQLite descartável. O workflow de testes executa os três roteiros na matriz PHP 8.4 e publica as evidências de falha por sete dias. Os nomes das capturas identificam o perfil e o passo.

O cenário de filiais verifica R$ 179,85 em aberto para o administrador e R$ 79,85 para o gerente. A diferença corresponde ao título da outra filial. Há uma baixa parcial no último dia do filtro e 30 títulos fora do período. O roteiro também verifica o histórico de uma baixa conciliada, o foco após Escape e a navegação com teclado. O contador pode ler contas e impostos, mas não pode criar títulos nem acessar configurações.

### Relatórios e arquivos

As abas e o menu móvel preservam a filial ativa e o período válido entre os três relatórios. O fluxo aceita até 366 dias entre as datas. Quando o intervalo é incompatível, o destino usa o próprio período padrão. A restrição de filial do perfil prevalece sobre a URL.

A prévia mostra até cinco linhas e usa os mesmos critérios de leitura da importação. O extrato pede confirmação mesmo com modelo salvo. A tela recupera o modelo da conta quando o cabeçalho corresponde ao modelo salvo nesta versão. Cabeçalhos repetidos exigem seleção manual. O teste de reimportação cobre CSV e OFX sintéticos e os canais iFood, 99Food e Keeta.

### Medição reproduzível

Em uma instância descartável, defina `TEST_MYSQL_PASSWORD` e, se necessário, `TEST_MYSQL_HOST`, `TEST_MYSQL_PORT` e `TEST_MYSQL_USER`. Execute `node tests/Operational/mysql/finance.mjs`. O roteiro cria e remove um banco aleatório e grava `test-results/mysql/finance.json`. Ajuste `FINANCE_VOLUME` para o número de pedidos e títulos e `FINANCE_BATCH` para o número de linhas de cada arquivo.

Cada cenário faz um aquecimento e 20 medições. O p95 corresponde à 19ª amostra em ordem crescente. Cada rodada compara o resultado com o aquecimento e desfaz as gravações. As medições abrangem os serviços PHP e o MySQL. Renderização, rede, upload no navegador e confirmação definitiva da transação ficam fora do tempo medido. Antes de otimizar, guarde o JSON e compare os totais com a próxima execução usando os mesmos volumes.

A execução local com MySQL 8.4.11 usou 1.000 pedidos, 1.000 títulos e arquivos com 100 linhas. O índice único foi verificado e a migração foi revertida e reaplicada nesse banco descartável.

| Serviço | p95 em ms | Consultas no p95 | Resultado |
| --- | ---: | ---: | --- |
| DRE | 16,99 | 5 | R$ 100.000,00 de resultado líquido |
| Fluxo | 272,85 | 12 | R$ 100.000,00 de saldo final |
| Canais | 148,37 | 3 | R$ 100.000,00 de faturamento bruto |
| Extrato | 17,24 | 6 | 100 lançamentos novos |
| Repasse | 684,18 | 400 | 100 correspondências sem diferença |

### Limites da validação

O Chrome com zoom de 200% apresentou 640 px úteis em janela de 1.280 px. Contas a pagar, DRE, fluxo, canais, conciliação e repasses não apresentaram rolagem horizontal da página nessa largura. A verificação de teclado cobriu Tab, Enter, Escape e o retorno do foco. O teste verificou a presença do alerta de período na árvore de acessibilidade. A leitura audível ainda precisa ser verificada.

Faltam VoiceOver no Safari, NVDA no Firefox e aparelhos físicos. Para cada combinação, abra o menu, confira a página anunciada, percorra a lista longa, abra o histórico e feche com Escape. Confirme que o foco volta ao botão de origem e que a inversão de datas anuncia o erro uma única vez.

Os dados são sintéticos. Não havia arquivos anonimizados, volumes do piloto nem cópia de homologação. A validação de cada layout bancário e de marketplace e a medição no volume do piloto continuam pendentes.
