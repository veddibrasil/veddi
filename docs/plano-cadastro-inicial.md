# Plano: cadastro inicial guiado

Objetivo: levar a empresa recém-cadastrada até **pronta para vender** sem depender de suporte, pedindo todos os campos necessários na ordem em que dependem uns dos outros. O guia em texto para o restaurante está em `/docs#primeiros-passos`.

## 0. Situação da implementação (02/12/2026)

As quatro fases estão implementadas. A seção 1 descreve o estado **anterior** e fica como registro do motivo.

| Peça | Onde |
|---|---|
| Estado dos passos | `app/Services/Company/SetupProgress.php` |
| Guia `/admin/primeiros-passos` | `app/Livewire/Admin/Setup/Wizard.php` |
| Telas reaproveitadas | `app/Livewire/Admin/Concerns/EmbeddedInSetup.php` (empresa, filial, entrega, pagamentos, categorias, produtos, impressora) |
| Cartão e aviso fixo | `SetupChecklist`, `components/admin/setup-banner.blade.php` |
| Métrica de abandono | `php artisan onboarding:setup-report [--all]` |
| Colunas novas | `companies.setup_state`, `branches.offers_delivery`, `branches.requires_delivery_config` |
| Testes | `tests/Feature/Admin/SetupGuideTest.php` |

Diferenças em relação ao plano:

- Operação, equipe, fiscal e módulos extras mostram o que falta e abrem a tela atual, em vez de embutir o formulário.
- D1: `offers_delivery` (padrão ligado) desliga a entrega. `requires_delivery_config` (ligado nas filiais novas e em quem salva a tela de Entrega) faz o chat só oferecer entrega com frete ativo. Filiais anteriores não mudam sozinhas; `onboarding:setup-report` lista as que ainda entregam com frete R$ 0,00.
- D2: sem validação na Vindi; o guia pede conferência do e-mail. D3: não bloqueia o painel. D4: `/cadastro` não mudou.
- Agendamento vem ligado por padrão, por isso não conta para concluir "Operação".
- O passo Fiscal não confere regime tributário, série, CFOP, ICMS e origem; confere o cadastro principal e o NCM.

## 1. Situação atual

O cadastro público (`/cadastro`) pede: nome da empresa, slug, plano, CPF/CNPJ do responsável, nome e telefone da filial, nome, e-mail e senha do usuário, aceite de marketing (opcional).

Depois disso, só existe o cartão `SetupChecklist` no Dashboard (logo, filial, e-mail, categoria, produto).

| # | Lacuna encontrada no código | Efeito | Correção proposta |
|---|---|---|---|
| L1 | `OnboardingService` cria a filial com `address=''`, `city=''`, sem UF e CEP | Pedido de retirada não paga com Pix/cartão; endereço vazio em comprovantes | Passo "Filial" obrigatório |
| L2 | O checklist marca "Cadastrar uma filial" como feito porque a filial já existe | Passo nunca é pedido | Exigir endereço completo, não a existência |
| L3 | Filial sem `DeliverySetting` (ou inativa) aceita entrega no chat com frete R$ 0,00 (`HasOrderFlow::resolveDeliveryFee`) | Prejuízo em cada entrega | Passo "Entrega" obrigatório, com a escolha "não faço entrega". Ver D1 |
| L4 | `payment_methods` nulo liga todas as formas (`Branch::paymentMethodsFor`) | Loja recebe forma que não aceita | Passo "Pagamentos" exige salvar |
| L5 | ~~Plano Grátis não salva logo~~ **Engano da análise**: o QA mostrou que o Grátis grava o logo; só cores e destaques são bloqueados | Nenhum | Logo opcional no guia |
| L6 | "E-mail Vindi" só testa se o campo está preenchido | E-mail errado retém repasse | Texto claro e confirmação; validar na Vindi se houver API (D2) |
| L7 | Horário já vem preenchido (todos os dias, 08:00 às 20:00) | Loja aparece aberta fora do horário real | Pedir confirmação explícita |
| L8 | Categoria e produto contam mesmo sem produto vendável | "Pronto" com cardápio vazio no chat | Exigir produto visível no chat |
| L9 | O checklist só aparece para quem tem `company.settings` | Aceitável | Manter |

## 2. Fluxo proposto

Página `/admin/primeiros-passos` (só `company_admin`), com barra de progresso, um passo por vez, "Salvar e continuar" e "Fazer depois" nos opcionais. Primeiro acesso após o cadastro (ou após a confirmação do pagamento) cai nela; depois, fica acessível pelo cartão do Dashboard.

Pedidos são o último passo: dependem de filial, cardápio e pagamentos.

### Passo 1: Empresa (obrigatório)

| Campo | Obrigatório | Regra | Onde grava |
|---|---|---|---|
| Nome | sim | até 100 | `companies.name` |
| Endereço da loja (slug) | somente leitura | definido no cadastro | `companies.slug` |
| Prefixo dos pedidos | sim (já vem preenchido) | `A-Z0-9`, até 10 | `companies.order_prefix` |
| E-mail da conta Vindi | sim se houver pagamento online | e-mail | `companies.email` |
| Logo | não | imagem até 2 MB | `companies.logo_path` |
| Slogan, rodapé | não | até 255 | `companies` |
| Cores e destaques | não (planos pagos) | hex; até 6 destaques | `companies` |

Concluído: nome, prefixo e (se houver forma online ligada) e-mail.

### Passo 2: Filial (obrigatório)

| Campo | Obrigatório | Regra |
|---|---|---|
| Nome | sim | até 100 |
| CEP | sim | `00000-000` |
| Rua | sim | até 255 |
| Número, complemento, bairro | não (recomendar número e bairro) | |
| Cidade | sim | até 100 |
| UF | sim | lista de estados |
| Telefone | recomendado | obrigatório para Pix no totem |
| Iniciais dos pedidos | não | `A-Z0-9`, até 10, única na empresa |
| Dias de funcionamento | sim | ao menos 1 |
| Abertura e fechamento por dia | sim | `HH:MM` |

Concluído: CEP, rua, cidade, UF preenchidos e horários confirmados.

### Passo 3: Entrega (obrigatório decidir)

Primeira pergunta: "Sua loja faz entrega?". Se não, ver D1.

| Campo | Obrigatório | Observação |
|---|---|---|
| Tipo de taxa | sim | fixa, bairro, distância, área |
| Valor fixo | se fixa | ≥ 0 |
| Bairros e valores | se bairro | ao menos 1 |
| Faixas de km e valores | se distância | ao menos 1; última sem "até" |
| Áreas desenhadas, nome e valor | se área | ao menos 1 |
| Local da filial no mapa | se distância ou área | latitude e longitude |
| Pedido mínimo, frete grátis acima de, raio | não | |

### Passo 4: Pagamentos (obrigatório)

- Formas por modalidade do chat (entrega, retirada) e, com módulo PDV, do PDV (entrega, retirar, balcão, mesa). Ao menos uma por modalidade.
- Quem paga a taxa de Pix e de cartão (`pix_fee_absorbed_by_company`, `card_fee_absorbed_by_company`).
- Se marcar forma online sem e-mail Vindi, voltar ao campo do passo 1.

### Passo 5: Categorias (obrigatório)

Nome (sim), estação cozinha/bar (não), ordem (não). Concluído: 1 categoria ativa.

### Passo 6: Produtos (obrigatório)

| Campo | Obrigatório |
|---|---|
| Categoria, nome, preço > 0, filiais | sim |
| Ativo e disponível no Delivery | sim para aparecer no chat |
| Foto, descrição, opcionais, preço promocional | não |
| Canais PDV, totem, iFood, 99Food, Keeta | não, conforme módulos |
| Estoque: controlar, quantidade inicial, mínima | não |

Concluído: 1 produto ativo, `available_in_delivery`, em categoria ativa e ligado a uma filial ativa.

### Passo 7: Operação (opcional)

Prazo para aceite, agendamento e antecedência mínima, mesas, taxa de serviço e couvert.

### Passo 8: Impressora (opcional)

Estação, nome, conexão (rede: IP e porta; USB: nome), papel 58/80, impressão automática, nota na impressora. Mostrar instalação do QZ Tray, certificado e botão de teste.

### Passo 9: Equipe (opcional)

Nome, e-mail, senha (mín. 8), tipo e filial. Explicar o que cada tipo vê.

### Passo 10: Fiscal (somente com módulo Fiscal)

Por filial: razão social, CNPJ, endereço, e-mail, telefone, Inscrição Estadual, CRT, certificado A1 e senha, CSC de produção e ID, série NFC-e, ambiente. Por produto: NCM, CFOP, situação ICMS, origem, unidade (CEST, PIS e COFINS quando exigidos). Lembrar do credenciamento na SEFAZ. Emissão automática fica desligada até a primeira nota autorizada.

### Passo 11: Pedido de teste e abertura

1. Mostrar link e QR code da loja.
2. Pedir um pedido de entrega e um de retirada, pagando ao receber (não gera cobrança real).
3. Conferir frete e total, aceitar, avançar até "Entregue" ou cancelar.
4. Concluído: ao menos um pedido do chat aceito. Permitir pular.

Pedido de teste entra em relatórios e conta no limite do plano Grátis; avisar e orientar o cancelamento.

### Módulos extras (aparecem só se contratados)

PDV (abrir e fechar um caixa de teste), maquininha, totem, integrações. Cada um reaproveita a tela atual.

## 3. Desenho técnico

- `App\Services\Company\SetupProgress`: única fonte do estado dos passos, calculado no servidor a partir dos dados reais, por empresa e filial. Retorna `done`, `required`, `missing[]`.
- `SetupChecklist` passa a consumir o serviço (resolve L2, L5, L8 sem esperar a página nova).
- Guardar apenas o que não dá para deduzir: `companies.setup_state` (JSON) com passos pulados, "não faço entrega", horários confirmados e `completed_at`.
- Livewire `Admin\Setup\Wizard`. Reaproveitar regras de validação das telas atuais extraindo-as para Form Objects ou classes de regras; não duplicar.
- Respeitar plano (limite de filiais, personalização), módulos e permissões. Propriedades de ids com `#[Locked]`.
- Várias filiais: passos 2, 3, 4 e 8 repetem por filial; empresa pronta exige ao menos uma filial completa.
- Empresas antigas: não redirecionar; mostrar só o cartão com o que falta.

## 4. Fases

| Fase | Entrega | Valor |
|---|---|---|
| 1 | `SetupProgress` e checklist corrigido (L2, L4, L5, L8) com avisos de endereço e entrega | Fecha os riscos sem tela nova |
| 2 | Wizard com passos 1 a 6 e 11 | Loja pronta para vender |
| 3 | Passos 7 a 10 e módulos extras | Cobertura completa |
| 4 | Aviso "sua loja não está pronta" no chat do admin e métrica de abandono por passo | Acompanhamento |

## 5. Testes

- Unit/Feature de `SetupProgress`: empresa recém-criada, completa, Grátis, várias filiais, isolamento entre empresas.
- Feature do wizard: não avança com campo obrigatório vazio; gerente e outros papéis recebem 403; retomada no passo certo.
- E2E: cadastro até o pedido de teste.

## 6. Decisões pendentes

- **D1.** "Não faço entrega" precisa de mudança no chat: hoje não há como desligar a entrega, e configuração inativa significa frete zero. Recomendação: configuração inativa ou ausente deixa de oferecer entrega. Muda comportamento de lojas existentes, então levantar antes quais dependem do frete zero.
- **D2.** Existe como validar o e-mail na Vindi? Se não, manter confirmação manual.
- **D3.** O wizard bloqueia o painel até os passos obrigatórios? Recomendação: não bloquear; manter aviso fixo.
- **D4.** Pedir endereço já em `/cadastro`? Recomendação: não, para não aumentar o abandono no cadastro; pedir no passo 2.
