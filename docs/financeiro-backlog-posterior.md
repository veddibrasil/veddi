# Módulo financeiro: o que entra depois do primeiro deploy

> 15/12/2026. Itens que **não bloqueiam** a liberação (bloqueios e correções em `docs/financeiro-plano-liberacao.md`). Cada item diz o que falta, o que destrava e a ordem sugerida. Plano geral e fases: `docs/plano-modulo-financeiro.md`.

## Legenda

- **Destrava**: o que precisa acontecer fora do código.
- **Esforço**: P (até 1 dia), M (2 a 5 dias), G (mais de uma semana).

## 1. Dependem de fornecedor ou de dado externo

| Item | Estado | Destrava | Esforço | Notas |
|---|---|---|---|---|
| **R8: saldo e extrato reais da subconta Vindi** | Não iniciado. A conta `vindi` concilia só por OFX e pela sugestão de transferência. | Resposta da Vindi/Yapay sobre API de saldo e extrato. | M | Se existir, a conta `vindi` concilia direto, sem OFX. Plano §7, R8. |
| **API Financial do iFood** | Sem payload confirmado. O CSV de repasse cobre (`MarketplaceSettlements`). | Homologação do módulo Financial no iFood e payload real. | M | `ReconcileIfoodSettlementsJob` segue desligado; o adaptador entrega linhas normalizadas ao `MarketplaceSettlementService`. |
| **99Food e Keeta: API financeira** | Não sabemos se existe. | Pergunta ao suporte de cada parceiro (documentação é NDA). | P (a pergunta) | Enquanto isso: comissão e ciclo configuráveis em `finance_settings.marketplaces.*` e CSV. |
| **TXT do Domínio Sistemas** | O CSV `lancamentos_contabeis.csv` genérico existe. | Arquivo-modelo do escritório contábil (a doc pública não traz o registro 6000). | M | Outros leiautes contábeis são decisão de produto (ver §3). |
| **Prazos de adquirentes** | Padrões D+1 (débito) e D+30 (crédito), editáveis. | Contratos reais de clientes piloto. | P | Alerta "cadastre as taxas" já cobre a ausência. |
| **Campos de gorjeta e intermediação na NFC-e** | Não existem no payload da Focus NFe. | Confirmar com a Focus quais campos aceitam a segregação exigida em 2027 (base excluída até 15%). | P/M | Pré-requisito da F8 para o regime de bares e restaurantes. |

## 2. Dependem de regra oficial ou de contador

| Item | Estado | Destrava | Esforço |
|---|---|---|---|
| **F8: IBS/CBS por fora do DAS e Presumido/Real 2027+** | Não iniciada de propósito. Só existe o desligamento de B7 (retira CBS/IBS da estimativa). | Regra do regime específico de bares e restaurantes (redução de 40%, ordem das reduções, redução de 0,1 p.p. no IBS de teste), alíquota de referência da CBS publicada, tabelas 2029+ do Presumido/Real. | G |
| **Alíquota de referência da CBS** | A CGSN avisou que a data de cancelamento da opção pode mudar quando a alíquota for publicada. | Publicação da alíquota. | P (acompanhar) |
| **Fórmula PGDAS-D no "Simples híbrido"** | B7 (feito) usa a remoção proporcional da fatia CBS+IBS, marcada como estimativa. | Contador do piloto ou texto das Resoluções CGSN 190/191. | P |
| **Leitura de "receita anualizada"** (início de atividade 2027) | Fixada em soma ÷ meses × 12 por inferência. | Contador do piloto. | P |
| **Texto integral das Resoluções CGSN 190 e 191** | Lido só o resumo oficial da Receita. | Texto da norma (o portal `normas.receita.fazenda.gov.br` não entrega por requisição simples; baixar o PDF do DOU). | P |
| **Varejista 75% e bebida com refeição** (monofásico) | Aviso na tela, segregação desligada por padrão (recomendado). | Soluções de Consulta Cosit/Disit lidas (7.009 e 7.010/2018 citadas em blogs) ou parecer do contador. | P |
| **Taxa de serviço/gorjeta e promoção custeada por marketplace** | Gorjeta conta como receita por padrão (alinhado à CGSN 190); promoção custeada é `[A CONFIRMAR]`. | Contador. | P |
| **Regra do Lucro Presumido** (2026) | Base 8% IRPJ / 12% CSLL, PIS 0,65, Cofins 3,00 não conferidas em fonte oficial. | Contador ou texto da Lei 9.249/95 e do RIR. | P |
| **Excesso do MEI** | Barra de limite e alertas a 80/100/120%. Consequências do excesso até e acima de 20% sem texto oficial lido. | Contador ou LC 123, art. 18-A. | P |
| **Atividade de restaurante permitida ao MEI** | Não verificada. | Tabela de ocupações do Portal do Empreendedor. | P |
| **Segregação de CBS para bebidas no Simples (2027+)** | Fora do DAS padrão. Bebidas açucaradas (2202.10.00) entram no Imposto Seletivo (LC 214, Anexo XVII). | Regulamentação do Imposto Seletivo e da CBS no Simples. | M |

## 3. Decisões de produto abertas

1. ~~Segregar monofásico por padrão?~~ **Decidido em 15/12/2026:** desligado, com opção da empresa. Reabrir quando o contador do piloto confirmar o item "varejista".
2. **Preço e cobrança** do módulo: hoje R$ 49 por filial (`FINANCE_ADDON_MONTHLY_PRICE`). Plano §15.
3. **Banco padrão do Pix manual do PDV.**
4. **Taxa de serviço** como receita ou repasse (padrão por empresa).
5. **CMV por consumo** (com Estoque Geral) como padrão. Hoje é automático quando o módulo de estoque está ativo, com `finance_settings.cmv_mode = purchases` para forçar compras.
6. **Gerente de filial** vê custos corporativos?
7. **Vencimento padrão** da entrada de estoque sem duplicata.
8. **Leiautes contábeis** além do Domínio (Alterdata, Contmatic, Omie, Conta Azul).
9. **Rateio de custos corporativos** entre filiais.
10. **`FINANCE_LEGACY_WALLET_ENTRIES`**: virar `false` depois de conferir o backfill em produção (nada lê `CompanyWalletEntry`).

## 4. Manutenção anual e de calendário

| Quando | O que fazer |
|---|---|
| **Todo dezembro/janeiro** | Linha nova do DAS-MEI (5% do mínimo + R$ 1 de ICMS e/ou R$ 5 de ISS) em `tax_tables` com `valid_from` do ano; fechar a anterior. Conferir o limite anual. |
| **01/2027** | A regra nova de início de atividade (B5) já está no código e vale por competência; competências 2026 reabertas usam a regra antiga. Criar a linha do DAS-MEI 2027 quando o decreto do salário mínimo sair. |
| **03/2027** | Janela de opção pelo regime regular de CBS/IBS para o 2º semestre. Lembrar o lojista na tela Impostos. |
| **Antes de 01/2029** | Tabelas de 2029+ já semeadas (migration `2026_12_24_000001`); revalidar contra o texto vigente (LC 214, Anexo XVIII) e contra qualquer nova LC. |
| **Antes de cada deploy fiscal** | Revisão linha a linha das tabelas contra o texto oficial (risco registrado em `plano-modulo-financeiro.md` §17). |
| **Mensal (operação)** | Conferir o canal de log do Discord com o alerta do `VindiReconciliationJob` e os avisos de checklist do fechamento. |

## 5. Melhorias de produto já mapeadas

- Mapeamento de colunas do CSV de repasse que adivinha pelo cabeçalho (hoje manual).
- Aviso de pedido aguardando aceite cobrindo filtros e ações do canto superior direito até o aceite/recusa (achado da validação de 14/12).
- IBS/CBS nos documentos fiscais e crédito para adquirentes não optantes (CGSN 190: alíquota no documento, percentuais dos Anexos).
- PGDAS-D assistido pela Receita: avaliar integração quando houver API.
- Tela do super admin para editar tabelas tributárias sem migration (já prevista no risco "tabela desatualizada").
- Conciliação de marketplaces por competência (arquivo mensal com totalizadores do iFood).
- Fixtures reais de OFX por banco (Itaú, Bradesco, BB, Caixa, Santander, Nubank PJ, Inter, Sicoob): hoje o parser é tolerante, mas só testado com amostras.

## 6. Pendências de infraestrutura e processo

- Push da `feat/finance-module` (1 commit local) e merge com `main` (18 commits de diferença); depois Pest completo, com MySQL no Docker (`DB_DATABASE=testing`).
- 13 falhas do Pest que são de ambiente (registradas em 14/12); investigar uma a uma antes de ligar o CI como obrigatório para o módulo.
- Backfill em produção: `finance:backfill {company?} [--months=13] [--dry-run]`, por empresa piloto, comparando com o `BalanceService`.
- Marketplaces não têm `Payment`: o backfill não os cobre; o `OrderFinanceObserver` só age em pedidos novos.
- Teste de carga em MySQL do agregado diário de recebíveis (milhares de pedidos/dia).
- Procurar `R7:` no log depois do deploy (`company_withdrawals`, `company_balances`).
