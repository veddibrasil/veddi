# Módulo financeiro: plano de correção dos bloqueios de produção

> 15/12/2026. Branch `feat/finance-module`. **Status: B1, B2, B4, B5 e B7 implementados e testados em 15/12/2026 (sem commit); B3 sem código em 2026; B6 depende de quem acessa produção.** Resultado da verificação dos itens `[A CONFIRMAR]` que bloqueavam o deploy (lista original em `docs/plano-modulo-financeiro.md` §18), com texto oficial lido quando possível.
> Tudo o que ficou para depois está em `docs/financeiro-backlog-posterior.md`.
> **Não é assessoria contábil.** O módulo estima para provisão e conferência; quem apura e declara é o contador.

## 1. Resumo

| # | Bloqueio | Resultado da verificação | Ação antes do deploy (estado) |
|---|---|---|---|
| B1 | Repartição Simples 2027, faixas 2 a 5 | **Confirmada no texto oficial.** O seed está certo. | **Feito.** Vigência 2027 fechada em 12/2028; tabelas 2029–2033 semeadas. |
| B2 | Lista de NCM monofásico | **Seed errado por excesso.** Prefixos inteiros 2201/2202/2203 pegam sucos, néctares e bebidas lácteas, que a lei exclui. Erro para o lado perigoso (imposto subestimado). | **Feito.** NCM de 8 dígitos, só até 12/2026, segregação desligada por padrão. |
| B3 | DAS-MEI 2026 de R$ 82,05 | **Confirmado** pela composição legal (5% do mínimo + R$ 1). Fonte oficial do PGMEI não lida. | Nada no código de 2026. Em 01/2027 criar a linha 2027 (ver backlog §4). |
| B4 | Regra do Presumido | **Não verificada.** O estimador já se desliga em 2027 com aviso. | **Feito.** Aviso destacado na tela a partir de 01/2027 e teste de que não gera título. Regra completa fica na F8. |
| B5 | Pontos para o contador | Dois têm resposta oficial (gorjeta, início de atividade); o início de atividade **muda em 2027** e o código ainda usa a regra antiga. | **Feito.** 1ª faixa no 1º e 2º mês de atividade a partir de 01/2027. |
| B6 | Dados de saque em produção | Não dá para checar daqui: o `.env` aponta para o MySQL do Docker local. A migration R7 já não destrói dado. | Rodar 3 `SELECT` em produção e conferir o log do deploy (pendente). |
| B7 | Opção "CBS/IBS por fora do DAS" (novo) | Prazo de opção foi em 09/2026 e já existe empresa nesse regime. O estimador ignora e **superestima** o DAS. | **Feito.** Opção por perfil na tela Impostos tira CBS/IBS do DAS e avisa. |

Nenhum item exige a F8. Os itens B1, B2, B3, B5 e B7 têm código pequeno; B4 e B6 são conferências.

## 2. Fontes lidas (oficiais)

- LC 214/2025, Anexo XVIII (novo Anexo I da LC 123, vigências 2027–2028, 2029, 2030, 2031, 2032 e 2033+): <https://www.planalto.gov.br/ccivil_03/leis/lcp/lcp214.htm>. Texto lido em 15/12/2026.
- LC 227/2026: só altera o Anexo III (serviços). O "CBS 15,43%" que aparece em blogs é do Anexo III, não do Anexo I.
- Lei 13.097/2015, arts. 14 a 17: <https://www.planalto.gov.br/ccivil_03/_ato2015-2018/2015/lei/l13097.htm>.
- Receita Federal, notícia "CGSN atualiza regras do Simples Nacional para adequação à Reforma Tributária do Consumo" (ago/2026), Resoluções CGSN 190 e 191/2026 (a 190 vale, em regra, desde 01/01/2027): <https://www.gov.br/receitafederal/pt-br/assuntos/noticias/2026/agosto/cgsn-atualiza-regras-do-simples-nacional-para-adequacao-a-reforma-tributaria-do-consumo>.
- Receita Federal, curso da Reforma (módulo 18, Resolução CGSN 190/26): gorjeta e início de atividade.
- Não lido: texto integral das Resoluções CGSN 190 e 191 (o portal `normas.receita.fazenda.gov.br` é uma aplicação que não entrega o texto por requisição simples). O plano de 12/12 citava "Resolução CGSN 196/2026": o número certo é 190 e 191 (e 183/2025).

## 3. Plano item a item

### B1. Vigência das tabelas do Simples (Anexo I)

**Verificado.** Anexo I, 2027–2028: faixas, alíquotas nominais (4,00; 7,30; 9,50; 10,70; 14,30; **18,90**), parcelas a deduzir (iguais às de 2026) e repartição (IRPJ 5,50, CSLL 3,50, **CBS 15,33**, CPP 41,50/42,00, ICMS 34,00/33,50, **IBS 0,17**; 6ª faixa IRPJ 13,58, CSLL 10,06, CBS 34,02, CPP 42,34, sem ICMS/IBS) batem linha a linha com `DefaultTaxTables::simples(true)`. A dúvida de "4,50%" na 1ª faixa vem do Anexo II (indústria).

**Problema real.** A lei troca a tabela em 2029 e o seed deixa a linha 2027 com `valid_to = null`. A partir de 01/2029 o sistema usaria a repartição de 2027 e a nominal de 18,90 na 6ª faixa (a lei volta para 19,00).

**Correção.**
1. `DefaultTaxTables`: linha 2027 com `valid_to = 2028-12-31`.
2. Novas linhas por ano, nominais de 2026 (6ª faixa 19,00) e repartição abaixo (% do DAS; 6ª faixa de 2029 em diante: IRPJ 13,50, CSLL 10,00, CBS 34,40, CPP 42,10, sem ICMS/IBS):

| Ano | CBS | CPP f1-2 / f3-5 | ICMS f1-2 / f3-5 | IBS f1-2 / f3-5 |
|---|---|---|---|---|
| 2029 | 15,50 | 41,50 / 42,00 | 30,60 / 30,15 | 3,40 / 3,35 |
| 2030 | 15,50 | 41,50 / 42,00 | 27,20 / 26,80 | 6,80 / 6,70 |
| 2031 | 15,50 | 41,50 / 42,00 | 23,80 / 23,45 | 10,20 / 10,05 |
| 2032 | 15,50 | 41,50 / 42,00 | 20,40 / 20,10 | 13,60 / 13,40 |
| 2033+ | 15,50 | 41,50 / 42,00 | sem ICMS | 34,00 / 33,50 |

   IRPJ 5,50 e CSLL 3,50 em todas as faixas 1 a 5. A 6ª faixa é a mesma de 2029 a 2033+ (IRPJ 13,50, CSLL 10,00, CBS 34,40, CPP 42,10), conferida no texto.
3. Nova migration de seed (`2026_12_24_000001_seed_finance_tax_tables_2029_2033`, `insertOrIgnore` por `(regime, annex, valid_from)`), sem mexer na migration `2026_12_20_000001` já aplicada em ambientes.
4. Atualizar o comentário de `DefaultTaxTables` (remove o "[A CONFIRMAR]") e as notas da linha 2027.
5. Teste unitário `SimplesEstimator`: uma competência por vigência (12/2026, 01/2027, 12/2028, 01/2029, 01/2033) com alíquota efetiva e repartição esperadas.

**Feito (15/12/2026).** `DefaultTaxTables` (linhas por ano), migration `2026_12_24_000001_fix_finance_tax_tables_2027_and_monophasic_ncm` (idempotente; só fecha a linha 2027 se ainda estiver aberta) e `tests/Feature/Finance/FinanceTaxReleaseTest.php` (uma competência por vigência, soma 100% em todas as faixas, valores de 2027/2029/2033 conferidos). A tabela de 2033 não tem data final: revalidar quando a lei mudar.

### B2. Lista de NCM monofásico

**Verificado.** Lei 13.097/2015, art. 14: 2106.90.10 Ex 02; 22.01 (exceto Ex 01 e 02 do 2201.10.00); 22.02 (exceto Ex 01 a 03 do 2202.90.00); 2202.90.00 Ex 03 e 22.03. O parágrafo único limita 22.01 e 22.02 a água, refrigerantes, chás, refrescos, cerveja sem álcool, repositores hidroeletrolíticos, bebidas energéticas e compostos líquidos prontos com inositol, glucoronolactona, taurina ou cafeína.

**Erro do seed.** Os prefixos `2201`, `2202` e `2203` pegam tudo: suco de fruta, néctar e bebida de soja ou de leite (2202.99.00), por exemplo, ficam fora do regime e hoje seriam segregados. Segregar a mais tira PIS/Cofins do DAS e **subestima** o imposto, o erro mais caro para o lojista.

**Pontos que as fontes secundárias discordam (não resolvidos):**
- se a empresa precisa ser "varejista" (75% da receita a consumidor final no ano anterior) para a alíquota zero na revenda; restaurante costuma cumprir, atacarejo não;
- se bebida servida junto com refeição segue o mesmo tratamento (a Receita já divergiu);
- Solução de Consulta Cosit/Disit citada em blogs (7.009 e 7.010/2018): não foi lida.

**Correção.**
1. Trocar os prefixos por NCM de 8 dígitos sem ambiguidade: `22011000`, `22019000`, `22021000`, `22029100`, `22030000` (cerveja de malte). Remover `2202` genérico e `2201`/`2203` por prefixo. Deixar `22029900` e `21069010` de fora da lista automática.
2. Segregação só vale para competência até 12/2026: PIS e Cofins deixam o DAS em 2027 e a CBS não tem "monofásico" equivalente no DAS. O código já não quebra em 2027 (sem as chaves `pis`/`cofins` o `array_diff_key` não remove nada), mas o comentário da classe e a tela precisam dizer isso. Adicionar teste: competência 2027 com receita monofásica dá o mesmo DAS de receita normal.
3. Aviso na tela Impostos quando houver receita segregada: "Venda de bebidas só conta como monofásica se a empresa for varejista e a bebida estiver na lista da Lei 13.097. Confirme com o contador."
4. Nova migration que troca o conteúdo de `tax_monophasic_ncm` (idempotente: apaga só linhas da origem `default`, se houver coluna de origem; senão `delete` das 3 antigas e insere as novas).
5. **Decisão tomada (recomendação seguida):** segregação desligada por padrão, com opção da empresa em `finance_settings.tax.segregate_monophasic` (caixa "Separar a receita de bebidas frias monofásicas" na tela Impostos). Quem já tinha o monofásico segregado passa a ver DAS maior até ligar a opção; o erro é para o lado seguro. Reverter para ligado por padrão é trocar o default em `TaxRevenueService::monthFromOrders` e no `Taxes`.

**Feito (15/12/2026).** Testes: 2202.99.00 nunca segrega; 2203.00.00 só com a opção; 2027 não segrega; aviso "varejista" na estimativa. A lista (4 códigos) é conservadora: 2202.99.00 e 2106.90.10 ficam de fora e só entram por decisão do contador (backlog).

### B3. DAS-MEI

**Verificado.** 5% × R$ 1.621 (mínimo de 2026) = R$ 81,05, mais R$ 1,00 de ICMS = R$ 82,05 (comércio); serviços R$ 86,05; comércio e serviços R$ 87,05. A maioria das fontes concorda; duas (Fast Company Brasil e SBT News) trazem R$ 82,35, fora da fórmula.

**Ação.** Nenhuma para 2026.
- Em 01/2027 o mínimo muda e o DAS-MEI sobe. Hoje a linha MEI tem `valid_to = null` e o valor de 2026 ficaria parado. Criar linha com `valid_from = 2027-01-01` quando o decreto do salário mínimo de 2027 estiver publicado e fechar a de 2026 em `2026-12-31`. Procedimento anual em `docs/financeiro-backlog-posterior.md`.
- Limite anual R$ 81 mil: conferido no plano; manter.
- "Atividade de restaurante permitida ao MEI": continua `[A CONFIRMAR]` (consultar a tabela de ocupações do Portal do Empreendedor); o sistema só estima, não habilita.

### B4. Lucro Presumido

**Não verificado** (a rotina do Presumido 2026: PIS 0,65, Cofins 3,00, IRPJ base 8% e CSLL base 12%). O estimador já devolve o aviso "só é estimado até 12/2026" quando não há tabela vigente.

**Feito (15/12/2026).** Duas pequenas mudanças:
1. A tela Impostos mostra o aviso em destaque (hoje só entra na lista de avisos) quando o perfil é Presumido e o mês é 2027 ou depois.
2. Não provisionar título de imposto para Presumido a partir de 2027 (o `finance:estimate-taxes` já não cria, porque o resultado é zero; incluir teste).

A regra de 2027+ (CBS no regime específico de bares e restaurantes, ordem das reduções) fica na F8.

### B5. Regras confirmadas pela Receita (CGSN 190/2026)

| Tema | Regra oficial | Situação no código |
|---|---|---|
| Gorjeta e taxa de serviço | Conta como receita bruta quando **não** é integralmente repassada aos trabalhadores. | `tax.exclude_service_fee` já existe e vale `false` por padrão: conta como receita. Coerente. Só documentar a regra na tela. |
| Início de atividade (a partir de 2027) | 1º e 2º mês: alíquota da 1ª faixa. Do 3º ao 13º: receita acumulada anualizada. A partir do 14º: RBT12 normal. Fator "r" de 0,28 nos dois primeiros meses. | `rbt12()` usa a regra antiga (receita do mês × 12 no 1º mês e média × 12 depois). Divergente a partir de 01/2027. |
| Reconhecimento da receita | Vira faturamento com a **emissão do documento fiscal**, não com a venda. | A estimativa soma por venda confirmada. Diferença só em venda sem nota; documentar no aviso. |
| Receita bruta | Entram gorjeta não repassada, juros, multas e acréscimos. CBS/IBS pagos no regime regular **não** entram. | Ver B7. |
| Sublimite R$ 3,6 mi | Passa a valer também para o IBS. | Aviso do sublimite já existe; incluir IBS no texto. |

**Feito (15/12/2026).** `TaxRevenueService::rbt12()` devolve `first_bracket` (verdadeiro no 1º e 2º mês de atividade, competência ≥ 2027-01); `SimplesEstimator` usa a alíquota nominal da 1ª faixa nesse caso; o 3º ao 13º mês seguem pela média anualizada (idêntica à regra antiga); competências até 12/2026 não mudam. A leitura de "anualizada" continua a confirmar com o contador. Plano executado:
1. `TaxRevenueService::rbt12()`: se a competência é ≥ 2027-01-01 e `opening_month` define atividade com menos de 14 meses, aplicar a regra nova: meses 0 e 1 devolvem um sinal "1ª faixa" (a 1ª faixa vira o piso da alíquota nominal, sem dedução); meses 2 a 12 anualizam a receita acumulada; mês 13 em diante usa o RBT12 normal.
2. `SimplesEstimator::estimate()` aceita esse sinal e usa a alíquota nominal da 1ª faixa.
3. Testes: um por faixa de meses, nas duas vigências (12/2026 usa a regra antiga, 01/2027 a nova).
4. Confirmar com o contador a leitura de "anualizada" (soma ÷ meses × 12) antes de fixar a fórmula: o curso da Receita só traz o resumo.

### B6. Dados de saque em produção

O `.env` desta máquina aponta para `DB_HOST=mysql` (Docker local), então **a verificação em produção precisa de quem tem acesso**. Só leitura:

```sql
SELECT COUNT(*) FROM company_withdrawals;
SELECT COUNT(*) FROM company_balances;
SELECT COUNT(*) FROM company_transactions WHERE withdrawal_id IS NOT NULL;
```

A migration `2026_12_23_000001` só derruba tabela vazia, e se houver dado mantém a tabela e grava `Log::warning` ("R7: ... mantida"). Não perde histórico, então **deixa de ser bloqueio**: vira conferência pós-deploy (procurar `R7:` no log). Se vier linha, a tabela fica sem model e sem leitura; decidir depois se exporta e remove.

### B7. CBS/IBS fora do DAS (novo, sem estar na lista original)

A CGSN criou a opção de recolher CBS e IBS pelo regime regular (o "Simples híbrido"): opção entre 01 e 30/09/2026 para o 1º semestre de 2027, cancelável até 30/11 (prorrogada para 20/12/2026 por notícia de 07/12), nova janela em março para o 2º semestre. Nesse caso as parcelas de CBS e IBS saem do DAS.

**Hoje.** `tax_profiles.ibs_cbs_mode` (JSON) existe e nada lê. Um lojista que optou por fora veria um DAS maior que o real.

**Feito (15/12/2026).** Caixa "Recolho CBS e IBS fora do DAS" por perfil do Simples (grava `ibs_cbs_mode = {regular: true, from: 2027-01}`); `SimplesEstimator` remove as fatias `cbs` e `ibs` e avisa; competências até 12/2026 não mudam. Plano executado:
1. `SimplesEstimator`: quando `ibs_cbs_mode.regular = true` e a competência ≥ 2027-01, remover `cbs` e `ibs` das parcelas e **somar à alíquota efetiva só o que permanece** (mesma lógica da segregação), com aviso fixo "CBS e IBS recolhidos por fora do DAS: apuração fora deste módulo".
2. Campo na tela Impostos (`company_admin`): "Recolho CBS e IBS fora do DAS (opção feita em setembro)". Grava `ibs_cbs_mode = {"regular": true, "from": "2027-01"}`.
3. Teste: mesmo faturamento, perfil com e sem a opção; DAS cai pela soma das fatias CBS+IBS.
4. A fórmula exata da PGDAS-D para esse caso fica `[A CONFIRMAR com contador]` (a tela marca como estimativa).

O cálculo próprio do IBS/CBS por fora entra na F8.

## 4. Ordem de execução

1. ~~B1 e B2 (tabelas e seed, testes), B3 sem código.~~ Feito.
2. ~~B5 (início de atividade 2027) e B7 (opção por fora), com testes por vigência.~~ Feito.
3. ~~B4 (aviso) e atualizar `docs/plano-modulo-financeiro.md` §10 e §18.~~ Feito.
4. **Antes do deploy.** B6: alguém com acesso roda os 3 `SELECT`. Push da branch, merge com `main` (18 commits de diferença), Pest completo.
5. **Deploy.** Migrations `2026_12_18_000001` a `2026_12_24_000001`; `FINANCE_ENABLED=true` com `FINANCE_COMPANY_IDS` só nas empresas piloto; `finance:backfill --dry-run`; procurar `R7:` no log.
6. **Pós-deploy imediato.** Conferir, com o contador do piloto, o item "varejista" de B2 e a leitura de "anualizada" de B5.

## 5. O que não bloqueia

Ver `docs/financeiro-backlog-posterior.md`.
