# Plano de atualização da landing e das políticas do VEDDI

Revisão de 23/12/2026. O site já vende o plano único e explica parte das dependências entre módulos. A prioridade é fazer o visitante chegar à contratação sabendo o que recebe, quanto paga na primeira fatura e o que depende de liberação. A mudança mais urgente está nos documentos que ele lê e aceita em cada etapa.

Escopo da análise estática — `veddibrasil/veddi-landing` em `d69351d` e `veddibrasil/veddi` em `2eca85a`. O índice Graphify do sistema estava em `6a9d54f`. A comparação usa o código local, incluindo as ondas 2 a 4. Este plano não pressupõe que as versões ou configurações estejam em produção. Nenhuma página foi publicada, nenhum fluxo foi executado em navegador e os pontos jurídicos exigem validação antes da vigência.

## 1. Corrigir primeiro as decisões que afetam o contrato

| Prioridade | Evidência | Ação e responsável | Como conferir |
|---|---|---|---|
| P0 | A landing vende só VEDDI. O app ainda fala em vários planos nas cláusulas de cadastro e assinatura. | Produto e Jurídico devem manter uma versão integral por documento, com resumo contextual e links permanentes no app. | Comparar a versão aceita em cadastro, contratação, renovação e consulta posterior. |
| P0 | Privacidade §7 prevê 15 dias úteis para qualquer direito. Termos §15 conta 90 dias do encerramento, privacidade conta do cancelamento e cancelamento §1 diz que os dados ficam salvos. | Privacidade e Engenharia devem distinguir cancelamento, suspensão e encerramento e documentar ações e prazos reais por categoria. | Simular uma solicitação de acesso e uma conta encerrada, incluindo arquivos, backups e obrigações de guarda. |
| P0 | Cancelamento §§3–4 condiciona a devolução da ativação e o arrependimento à execução do serviço. | Jurídico e Suporte devem separar garantia comercial, cancelamento comum e direitos legais, com caminho no app e protocolo. | Testar pedido dentro e fora do prazo aplicável, antes e depois da ativação. |
| P0 | A tabela de preços destaca os 7 dias de conta. O app também prevê testes de módulos e tem recursos restritos. | Produto deve confirmar oferta efetiva, cobrança e elegibilidade por filial antes de divulgar. | Reproduzir cada promessa no painel com empresa nova, assinante, empresa sem acesso e conta legada. |
| P1 | A home abre com “Venda pelo seu link, sem comissão.” O catálogo atual tem 20 detalhes, com pouca orientação sobre qual combinação contratar. | Conteúdo e Design devem oferecer percursos por tarefa e custo total, preservando URLs existentes. | Um lojista deve conseguir escolher a operação, identificar pré-requisitos e prever as duas primeiras faturas. |

### Fonte de verdade comercial

Confrontar `app/Enums/Plan.php`, `config/plans.php`, `app/Services/Company/{AddonModulePricing,ModuleTrialService}.php`, `config/connecttef.php` e o painel de Assinatura com `scripts/segments_data.py`. Registrar por recurso o responsável, data, disponibilidade, canais, pré-requisitos, unidade de cobrança, valor, regra de saída, evidência do painel e URLs afetadas. Usar os valores a seguir como casos de teste da configuração padrão.

- **Conta** — VEDDI por R$ 99/mês com uma filial, R$ 79 por filial ativa adicional e R$ 99 de ativação uma vez. Pedidos ilimitados e comissão VEDDI de 0% no plano. Exibir junto as ressalvas sobre processamento, frete, dispositivos e marketplaces. Manter Essencial e Pro só na orientação para contratos anteriores.
- **Filial** — PDV R$ 99, Garçom R$ 99 com PDV na mesma filial, Fiscal R$ 149, Estoque Geral R$ 49 ou incluído com PDV e Fiscal na mesma filial, Financeiro R$ 49, Totem R$ 199 por mês. Maquininha R$ 60 por equipamento ao mês. Separar software, aquisição de hardware e taxas da adquirente. Entregas próprias tem padrão de R$ 49, mas fica fora da oferta geral enquanto restrito.
- **Testes** — distinguir os 7 dias iniciais sem cartão dos 14 dias opcionais de módulo elegível iniciados em Assinatura. O segundo vale uma vez por empresa e módulo, em filial ativa, com dependências atendidas. Confirmar aviso três dias antes, data final, acesso aos dados, contratação antecipada e expiração sem cobrança na configuração padrão. Se a conversão automática for habilitada, revisar oferta e aceite antes de mudar o comportamento.
- **Aceite do simulador** — sem adicionais, R$ 198 na primeira assinatura e R$ 99 recorrentes. Com duas filiais e PDV + Fiscal + Estoque Geral na primeira, R$ 525 e R$ 426. Se o Fiscal ficar na segunda e o Estoque continuar na primeira, R$ 574 e R$ 475. Valores para ciclos completos, sem promoções ou custos variáveis. Bloquear Garçom avulso, explicar o motivo e recalcular ao retirar PDV. Testar troca de filial, fim de cortesia, cancelamento e arredondamento contra a prévia da cobrança.

## 2. Revisar as 36 páginas atuais

### Páginas de entrada e navegação

1. **Início** — testar o título “Receba pedidos pelo seu link e organize o salão, a cozinha e as entregas”. Subtítulo sugerido após confirmação da oferta — “A partir de R$ 99 por mês com uma filial. Sem comissão do VEDDI por pedido. Ativação única de R$ 99 ao assinar. Pagamentos online têm tarifas próprias.” Manter “Testar 7 dias grátis” com destino em `https://app.veddi.com.br/cadastro`, explicar que dispensa cartão e oferecer “Calcular meu custo” como segunda ação.
2. **Sequência da home** — mostrar um pedido real com dados fictícios, do cardápio à produção. Em seguida, oferecer atalhos para venda direta, salão, delivery, gestão e redes. Em cada bloco indicar o que está incluído e o que é opcional. Reunir calculadora de economia, simulador, dúvidas e contato ao fim. Mostrar premissas editáveis e evitar prometer economia líquida sem considerar tarifas e custos fixos.
3. **Preços** — uma linha por item com periodicidade, unidade e dependências. Permitir montar por filial, discriminar ativação, total mensal, primeira fatura, testes e valores externos. Em celular, deixar o resumo acessível sem cobrir controles. Repetir a composição no cadastro somente se o app realmente receber a seleção. Caso contrário, informar que a contratação ocorre no painel.
4. **Sobre e contato** — validar razão social, CNPJ, endereço, horários e canais com o responsável. Separar vendas, suporte ao assinante, privacidade e ajuda com pedido. Orientar o comprador a localizar a loja pelo acompanhamento. Evitar coleta de documentos bancários em contatos comerciais.
5. **Índice de módulos, menu e rodapé** — agrupar por tarefa, adicionar filtros por incluído, opcional e dependência, oferecer exemplo de combinação e manter os quatro documentos acessíveis em todas as páginas. Incluir ajuste de cookies, acesso ao painel e atalho para suporte. Reservar a central de novidades do painel para anúncios direcionados.

### Páginas de produto

Aplicar a cada detalhe uma tarefa concreta, captura atual anonimizada, três passos, disponibilidade por canal, dependências, custo, exceções, dúvida frequente e próxima ação. Preservar os caminhos abaixo em `modulos/`. Só criar novas páginas quando houver fluxo liberado, demonstração e preço confirmados.

| Páginas atuais | Conteúdo a revisar e demonstração |
|---|---|
| cardapio-digital, link-de-pedidos, agendamento-pausas | Diferenciar vitrine indexável opcional em `/loja/{company}` e pedido em `/{company}`. Mostrar filial, horário, preço por canal, promoções de horário, sugestão no carrinho e importação com revisão humana. |
| delivery-retirada, aceite-de-pedidos, filas-cozinha-bar-entrega | Mostrar frete e retirada, aceite, produção e acompanhamento. Separar recebimento de delivery, despacho próprio, cotação externa e tela de cozinha em TV. Explicar indisponibilidade de prestador e quem atende atrasos. |
| pdv, garcom, totem, maquininha | Demonstrar comanda por QR da mesa em `/m/{token}`, aprovação configurável, mapa, conta dividida e rateio. Separar fechamento no caixa, autoatendimento, painel de senhas e pagamento por equipamento compatível. Validar Pix por aproximação por adquirente. |
| marketplaces, whatsapp | Publicar matriz por provedor, com homologação, autorização, escopo de catálogo, recebimento, cancelamento e repasse. Distinguir avisos autorizados de atendimento por integração externa/API. Não aplicar preços de canais próprios aos marketplaces. |
| dashboard-relatorios, itens-vendidos, estoque-geral | Mostrar margem e popularidade, consumo, perdas, previsão, vencimento por lote e cotação do fornecedor. Diferenciar controle básico e insumos pagos. Explicar dados mínimos e limites das previsões. |
| financeiro, pagamentos, carteira, nota-fiscal | Separar pagamento do consumidor, saldo, saque, conciliação e assinatura. Verificar disponibilidade de Open Finance, documentos fiscais, estados, certificado e permissões do contador. Submeter sugestões tributárias à revisão profissional. |
| equipe-permissoes | Demonstrar escopo por empresa e filial, perfis, convite, escalas, check-in e visibilidade de gorjetas. Incluir exemplo de retirada de acesso. |

### Novas jornadas e critérios de publicação

- **CRM** — propor página com exemplo de campanha a clientes dos canais próprios que autorizaram e-mail. Demonstrar segmentação por recência e frequência, descadastro e critério de atribuição. Excluir bases de marketplaces. Não oferecer cashback ou fidelidade nessa etapa.
- **Reservas e fila de espera** — ligar página de restaurante ao exemplo de `/{company}/reservas`. Mostrar disponibilidade, dados pedidos, confirmação e como falar com a loja. Diferenciar reserva, espera e pedido agendado.
- **QR de mesa, cotação e loja pública** — começar com seções em PDV, Estoque e Link. Usar exemplos fictícios, sem tokens funcionais em HTML, capturas ou arquivos para busca. Confirmar que páginas privadas ficam fora dos mapas públicos.
- **Liberação controlada** — as [ondas 2](onda-2-piloto.md) e [4](onda-4-piloto.md) descrevem recursos habilitados por padrão, sujeitos a configuração, plano e provedor. A [onda 3](onda-3-piloto.md) traz KDS em TV, entregadores próprios, avaliações, app do gestor com notificações, resumo por IA e sugestões fiscais desligados por padrão. Confirmar cada um com conta externa autorizada antes de anunciar. Separar a IA de importação do resumo gerencial. Manter análises internas de risco de cancelamento fora da vitrine e no inventário de privacidade.

### Sete páginas de segmentos

| Página em segmentos/ | Exemplo de jornada a fotografar e testar |
|---|---|
| acai-lanchonete | Montar tamanho e adicionais, passar pelo totem e retirar por senha. |
| comida-caseira | Atualizar disponibilidade do prato do dia e organizar retirada agendada. |
| hamburgueria | Sugerir acompanhamento, comparar preço por canal e enviar à cozinha. |
| japones | Mostrar combinações, opções obrigatórias e separação por produção. |
| pizzaria | Validar sabores, borda e cálculo final com um produto configurado na demonstração. |
| restaurante | Reservar, abrir mesa, pedir pelo QR, fechar e dividir a conta. |
| rede-de-restaurantes | Selecionar filial e demonstrar permissões, preços e custos distintos por unidade. |

Cada exemplo deve levar à combinação de módulos correspondente e a uma estimativa reproduzível em Preços. Quando uma etapa depender de piloto, substituir por uma operação disponível ao público geral.

## 3. Atualizar juntos os quatro documentos e o aceite no sistema

### Termos de uso

- Em `termos-de-uso.html`, revisar §§2–3, 7–11 e 13–17. Detalhar contratante, permissões por filial, contratação de adicionais, testes, renovação, ativação, atraso, suspensão e encerramento. Explicar o impacto de desligar PDV sobre Garçom e de desfazer o conjunto com Fiscal sobre Estoque. Exibir o valor futuro antes da confirmação.
- Definir responsabilidades por cardápio, preço, disponibilidade, atendimento, venda, tributos, frete, autorização de campanhas e credenciais de integrações. Descrever limites de automações, importações e sugestões com revisão humana. Identificar quem recebe, processa e restitui cada pagamento. Verificar cláusulas de foro e responsabilidade com Jurídico.
- Conciliar o aviso de 15 dias por e-mail prometido no app com o texto que também admite aviso no painel. Definir vigência, canal, histórico e casos que exigem novo aceite. Manter versão anterior consultável.

### Privacidade e cookies

Em `politica-privacidade.html`, montar uma tabela por finalidade com titular, dados mínimos, origem, papel da VEDDI e do lojista, base legal validada, destinatários, país, retenção, exclusão e canal de exercício. Evitar a noção de propriedade sobre dados pessoais. Distinguir decisões da própria VEDDI das operações feitas sob instrução do restaurante.

| Fluxo | Conferir no produto e explicar no aviso |
|---|---|
| Cadastro, equipe e parceiros | Contatos, documentos, permissões, registros de acesso, escalas, gorjetas, dados do contador, fornecedor e entregador. Delimitar visibilidade e eventual localização. |
| Pedido, reserva, QR, totem e avaliação | Identificação, verificação de contato, endereço, preferências, comentários, histórico e prazo dos links. Rever o que fica visível em dispositivos compartilhados e painel público. |
| CRM e comunicações | Separar campanhas da plataforma a gestores de campanhas do lojista a compradores. Indicar segmentação, atribuição, rastreamento realmente ativo por canal, registro de autorização, lista de supressão e revogação. Testar `/email/u/{recipient}` e `/email/cu/{recipient}` com dados fictícios. |
| Pagamentos, fiscal e conciliação | Confirmar campos enviados a gateways, adquirentes, serviços fiscais, instituição e provedor bancário. Explicar autorização, escopo, revogação e efeitos sobre sincronização e histórico. Conferir logs antes de reiterar promessas sobre cartões. |
| IA, análises e integrações | Mapear arquivos, URLs, métricas, dados enviados ao provedor, retenção, treinamento e transferência internacional conforme contrato. Avaliar perfilamento, alertas e revisão de decisões automatizadas quando aplicável. |

Corrigir o prazo genérico de 15 dias úteis. O art. 19 da [LGPD](https://www.planalto.gov.br/ccivil_03/_ato2015-2018/2018/lei/l13709.htm) prevê para confirmação ou acesso a opção simplificada imediata ou declaração completa em até 15 dias. Tratar separadamente os demais direitos. Conferir também arts. 6º–9º, 15–20, 33–36 e 46–48. Validar contato do responsável, autenticação do solicitante, encaminhamento ao controlador, exceções de guarda e procedimento de incidentes. Publicar prazos que correspondam às rotinas verificadas.

Auditar `assets/js/main.js` e as páginas de pedido em sessões novas. Registrar cookies, armazenamento local, finalidades, fornecedores e duração. Verificar tráfego antes da escolha, após aceitar, recusar e revogar, inclusive em páginas internas. Dar destaque equivalente às opções e manter preferências acessíveis. Distinguir GA4 institucional de pixels instalados pelo lojista, notificações do navegador e rastreadores de e-mail. Não incluir contato, token ou URL privada em eventos.

### Cancelamento e reembolso

Em `politica-cancelamento.html`, apresentar caminhos separados para assinatura, adicional, terminal, filial e compra de comida. Para cada caso, informar quem solicita, onde, comprovante, data efetiva, cobrança restante, possibilidade de desfazer, exportação de dados, estorno e canal de contestação. Diferenciar prazo interno de resposta, envio ao processador e crédito visível na conta. Confirmar se Suporte consegue cumprir os atuais dois e cinco dias úteis.

Validar em quais relações há incidência do CDC. Quando cabível, preservar o direito de arrependimento em sete dias nos termos do [CDC, art. 49](https://www.planalto.gov.br/ccivil_03/leis/l8078compilado.htm), inclusive devolução dos valores pagos. Remover condicionamentos incompatíveis relativos à ativação e à execução integral. Distinguir esse prazo do teste comercial. Prever a mesma ferramenta da contratação, confirmação imediata e comunicação ao agente financeiro conforme o [Decreto 7.962/2013, arts. 2º a 5º](https://www.planalto.gov.br/ccivil_03/_ato2011-2014/2013/decreto/d7962.htm). Revisar também os casos de cobrança duplicada, indisponibilidade e falha da prestação.

### Entrega e ativação

Em `politica-entrega.html`, usar o título “Ativação do sistema e entregas de pedidos”. Distinguir acesso ao painel, primeira venda, habilitação de pagamentos, análise documental, configuração fiscal, integrações e equipamentos. Identificar o responsável por cada etapa, prazo contado do evento correto e ação em caso de pendência. Explicar quais recursos financeiros e de estoque são opcionais. Rever a promessa de acesso exclusivo por login diante dos canais públicos.

Separar entrega executada pelo lojista, entregador próprio, prestador externo e marketplace. Explicar cotação, aceite, rastreamento disponível e destino da reclamação. Conciliar a meta publicada de 99% com Termos, aviso de manutenção e critério de crédito após 24 horas de indisponibilidade. Confirmar janela de medição, exclusões e evidência de monitoramento antes de renovar a promessa.

### Onde manter os textos sincronizados

Manter uma fonte versionada por documento, com identificador, data de publicação, vigência e cópia imutável. Gerar os textos completos ou apontar para a mesma versão nos dois domínios. Preservar rotas existentes. Em particular, `/politica-de-privacidade` no app e `/politica-privacidade.html` no site têm grafias diferentes.

1. Conferir `routes/web.php`, `resources/views/legal/{terms,privacy}.blade.php` e links em `resources/views/register/create.blade.php`.
2. Revisar os modais em `resources/views/livewire/onboarding/register-form.blade.php` e `resources/views/livewire/admin/settings/billing-settings.blade.php`. Exibir resumo e versão integral antes da confirmação. Separar ciência da política, aceite contratual e permissões opcionais.
3. Conferir registro de versão, data, empresa, usuário e operação aceitos. Não atribuir uma versão retroativamente a aceites antigos. Validar os avisos nas superfícies de pedido, reserva, avaliação, cotação, campanha e conexão bancária.

## 4. Implementação e verificação

1. **Produto, Engenharia e Jurídico** — fechar os P0, guardar evidências das condições vigentes e aprovar o texto e a data de vigência. Se uma funcionalidade ainda não estiver disponível, retirar sua oferta da versão pública. Preservar avisos aplicáveis aos participantes do piloto.
2. **Conteúdo e interface** — editar os HTML manuais da raiz e as fontes `scripts/modules_data.py`, `scripts/segments_data.py`, `scripts/images.json` e `scripts/icons.json` no repositório da landing. Manter rodapé padrão em `index.html`. Revisar blocos manuais de preços, simuladores, FAQ, navegação, imagens e metadados. Conservar links de entrada ou cadastrar redirecionamentos.
3. **Geração** — executar `python3 scripts/build_modulos.py` na landing, que também chama `build_ai.py`, e depois `python3 scripts/check_seo.py`. Inspecionar o diff de HTML, Markdown, sitemap, robots, canonical, JSON-LD, Open Graph, `llms*.txt`, `mcp/data.json` e `.well-known/mcp/server-card.json`. Comparar planos, prazos e links inclusive nas versões legíveis por agentes. Repetir a geração para detectar divergências.
4. **Qualidade** — testar a navegação em 320, 390, 768 e 1440 px, zoom de 200%, teclado, leitor de tela, foco após fechar diálogos e redução de movimento. Usar contraste de 4,5:1 para texto normal, 3:1 para texto grande e alvos de toque de 44 px como metas. Verificar cabeçalhos de tabela, rótulos, anúncio do novo total, erros, ausência de rolagem lateral da página e leitura dos documentos sem scripts. Reservar dimensões das imagens e carregar sob demanda as fora da primeira tela.
5. **Homologação** — percorrer segmento → módulo → preço → cadastro → termos → assinatura → cancelamento. Repetir com e sem consentimento. Testar links, eventos e valores das duas faturas. Confirmar que uma filial não revela dados de outra e que módulos restritos permanecem ocultos. Registrar URL, perfil, resultado, captura e responsável por correção.
6. **Publicação coordenada** — preparar versões anteriores do site e do app, preservar histórico jurídico e comunicar mudanças conforme obrigação vigente. Após publicação autorizada, executar `scripts/check_live.sh`, verificar cache, links de aceite e preços nas duas origens. Se houver divergência comercial ou jurídica, suspender a oferta afetada, restaurar a versão compatível e preservar aceites já registrados.
7. **Acompanhamento** — comparar por duas semanas, com a linha de base anterior e consentimento quando aplicável, acesso a Preços, uso do simulador, início e conclusão do cadastro, ativação e dúvidas sobre cobrança. Segmentar por dispositivo e página de origem. Não atribuir a queda à interface sem avaliar tráfego, erros e mudanças de oferta.

Considerar a atualização concluída quando todas as URLs do inventário tiverem revisão registrada, os cenários de cobrança coincidirem com o app, os quatro documentos estiverem aprovados e versionados e nenhum recurso restrito aparecer como disponível para todos.
