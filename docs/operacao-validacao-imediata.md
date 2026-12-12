# Validação operacional imediata

Este roteiro acompanha a implementação de 12/12/2026. Os testes usam bancos, chave da aplicação, cache e sessões descartáveis. Não leem o `.env` do estabelecimento. Recusam execução com `bootstrap/cache/config.php` presente. As requisições HTTP externas do PHP são bloqueadas; somente a API simulada da maquininha é liberada no servidor de navegador.

## Verificações automáticas

Resultados locais de 12/12/2026:

- Seleção PHP de saúde operacional, bloqueio de terminal, divisão/Pix, recebimentos e fechamento cego: **65 testes e 373 asserções aprovados**.
- JavaScript: **39 testes aprovados**. Build de produção concluído e Pint aprovado nos 18 arquivos PHP desta entrega.
- Chromium: **1 cenário integrado aprovado**, incluindo cinco telas em três larguras, atalhos, foco no modal, divisão, recarga, recusa, nova tentativa e callbacks duplicados.
- Worker real: tarefas processadas nas cinco filas antes e depois do reinício.
- MySQL 8: três disputas entre processos aprovadas; restauração de **131 tabelas e 385 registros**, com conteúdo idêntico por tabela.
- Dependências npm atualizadas dentro das faixas compatíveis; auditoria passou de 15 vulnerabilidades, incluindo duas críticas, para **zero vulnerabilidades reportadas**.
- Sintaxe dos quatro workflows YAML e `git diff --check` aprovados. Workflows remotos e suíte PHP completa não foram executados nesta entrega.

O cenário integrado de navegador cobre venda direta. Fluxos completos de mesa/comanda, estorno e retorno tardio ainda precisam ampliar essa regressão; a navegação dessas telas não equivale ao aceite financeiro de todos esses fluxos.

```sh
npm ci
npm run test:js
npm run build
npx playwright install chromium
npm run test:pdv
```

O teste do navegador prepara SQLite isolado, inicia servidor PHP e worker real, verifica as cinco filas, interrompe o worker e comprova retomada de tarefas acumuladas. O checkout envia eventos pela rota HTTP do webhook, duplica cada entrega e aguarda processamento pelo worker. A API externa da maquininha é simulada; nenhuma cobrança real é enviada.

Logs, relatório HTML e capturas/vídeo/trace em caso de falha ficam em `test-results/pdv`. O CI publica os artefatos por sete dias. Os arquivos temporários informados ao final contêm apenas dados de teste; podem ser removidos após investigação.

Para MySQL, use um servidor descartável, com permissão de criar bancos, e clientes `mysql` e `mysqldump` instalados:

```sh
TEST_MYSQL_HOST=127.0.0.1 TEST_MYSQL_PORT=3306 \
TEST_MYSQL_USER=root TEST_MYSQL_PASSWORD=senha-do-servidor-descartavel \
npm run test:operational
```

O comando gera nomes aleatórios `veddi_test_*`, aplica migrations e inicia dois processos PHP sincronizados. Confere exclusão mútua no último produto em estoque, na mesma maquininha e no saldo da mesma comanda recebido por dois operadores. Espera uma aceitação e uma rejeição por cenário, além dos totais finais no banco.

Depois gera um dump transacional e restaura em outro banco vazio. Compara quantidade e SHA-256 do conteúdo de todas as tabelas. Apaga somente os bancos gerados nesta execução. Credenciais e dump ficam na pasta temporária, com permissão restrita; os artefatos do CI contêm apenas resultados e dados fictícios.

O workflow reutilizável `.github/workflows/mysql.yml` executa essa prova no MySQL 8. O deploy de `main` depende de sua aprovação, além dos testes PHP, JavaScript e navegador. Os gatilhos de testes e lint incluem `dev`. A proteção de branch precisa exigir os checks correspondentes no GitHub.

## Scheduler, workers e alertas

`operations:heartbeat` registra o scheduler e despacha uma tarefa para cada fila: `critical`, `default`, `low`, `whatsapp` e `marketing`. O registro de cada worker ocorre apenas quando a tarefa é executada. Uma conexão disponível com Redis não equivale a um worker ativo.

Com `OPERATIONS_MONITOR_ENABLED=true`, o scheduler executa a prova a cada minuto. `/health` responde 503 quando algum registro não existe, está no futuro ou ultrapassa `OPERATIONS_MAX_AGE_SECONDS` (300 por padrão). Isso também identifica uma fila que demora mais de cinco minutos para alcançar a tarefa de prova. O monitor registra log crítico por componente, limitado a um por hora até a recuperação. Uma nova falha após recuperar gera novo alerta.

Ativação no ambiente de homologação:

1. Confirmar cache compartilhado e workers das cinco filas, na mesma conexão e prefixo de cache do servidor web.
2. Ativar `OPERATIONS_MONITOR_ENABLED=true` e atualizar o cache de configuração conforme o procedimento de deploy.
3. Executar `php artisan operations:heartbeat`; aguardar processamento dos jobs e conferir `/health` com todos os componentes em `ok`.
4. Configurar um monitor externo para consultar `/health` a cada minuto e alertar após falhas consecutivas. Scheduler parado não consegue emitir seu próprio alerta; a consulta externa é necessária.
5. Interromper um worker em homologação. Após cinco minutos, conferir 503, componente `stale` e recebimento do alerta no canal operacional configurado.
6. Reiniciar o worker, conferir retomada da fila e retorno a 200. Repetir com scheduler parado.
7. Conferir o job existente `FlagStaleCardTerminalPaymentsJob`, a conciliação de cobranças sem retorno e as regras de alerta do Nightwatch. A configuração do canal externo precisa ser validada no ambiente real.

O monitor permanece desativado por padrão para permitir configurar workers, cache compartilhado e monitor externo antes de alterar a condição de saúde do ambiente.

## Restauração de backup da hospedagem

A prova automática restaura um dump produzido com dados fictícios. Ainda é necessário comprovar o backup da hospedagem:

1. Registrar frequência, retenção e responsável pelos backups. Definir perda máxima aceitável de dados (RPO) e tempo máximo de recuperação (RTO).
2. Selecionar um backup real e restaurar em ambiente restrito, sem tráfego de clientes, integrações de pagamento, e-mail ou WhatsApp habilitados.
3. Usar a chave da aplicação e arquivos necessários para ler os dados criptografados. Não incluir credenciais, documentos de clientes ou dumps nos artefatos públicos do CI.
4. Conferir empresas/filiais, pedidos, pagamentos, caixa, estoque, documentos fiscais e arquivos anexos. Comparar totais com a origem do backup.
5. Cronometrar a recuperação e registrar a data do último dado recuperado. Validar RPO e RTO definidos.
6. Registrar evidência, responsável, data e procedimento de retorno ao serviço. Testar novamente após mudanças relevantes de infraestrutura.

## Homologação física e aceite

| Área | Prova necessária | Evidência |
| --- | --- | --- |
| Maquininha | Aprovação, recusa, cancelamento, estorno, queda de conexão e retorno tardio em venda direta, mesa e comanda | Comprovante comparado ao pagamento e saldo; transações reais exigem autorização específica |
| Impressão | Pré-conta, recibo, reimpressão e roteamento cozinha/bar no equipamento alvo | Papel legível, destino correto e ausência de duplicação |
| Fiscal | Autorização, rejeição, indisponibilidade e nova tentativa no ambiente fiscal de homologação | Documento vinculado à venda, sem emissão duplicada |
| Caixa | Turno piloto com dois operadores, sangria, suprimento e fechamento cego | Dinheiro contado e relatórios conciliados com pagamentos |
| Concorrência complementar | Fechamento concorrente com recebimento e callback durante cancelamento | Estado final consistente em MySQL, sem recebimento em caixa fechado ou cobrança perdida |
| Recuperação | Reinício de workers e scheduler no ambiente alvo, restauração do backup da hospedagem | Alertas recebidos, filas retomadas e RPO/RTO atendidos |

Equipamentos, integrações externas, backup da hospedagem e proteção da branch não foram homologados pela execução local. As provas automáticas reduzem risco, mas não substituem esse aceite.
