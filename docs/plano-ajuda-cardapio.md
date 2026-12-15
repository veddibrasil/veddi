# Ajuda para montar o cardápio

## Objetivo e diagnóstico

Ensinar o dono da loja a cadastrar o cardápio nas telas existentes. O guia de configuração inicial já incorpora Categorias e Novo produto, mas suas introduções não explicavam os campos, as escolhas de preço ou os requisitos de disponibilidade.

O formulário já continha algumas explicações locais. A mudança completa essas instruções e oferece um percurso consultável durante o trabalho.

## Pesquisa e decisões

- [NN/g — Onboarding Tutorials vs. Contextual Help](https://www.nngroup.com/articles/onboarding-tutorials/?lm=cloud-storage&pt=article): apresentar ajuda relacionada à tarefa e revelar detalhes conforme a necessidade.
- [W3C — Form Instructions](https://www.w3.org/WAI/tutorials/forms/instructions/): explicar propósito, obrigatoriedade e formato dos campos, associando instruções aos controles.
- [W3C — Labeling Controls](https://www.w3.org/WAI/tutorials/forms/labels/): associar cada rótulo ao controle correspondente.

Decisão: um guia de cinco passos dentro das telas existentes, com exemplos, explicações expansíveis e atalhos para as seções do formulário. O usuário escolhe o passo, fecha a ajuda ou volta a consultá-la. A navegação do guia não grava dados.

## Plano executado

1. Investigar rotas, componentes Livewire, formulários, permissões e integração com o guia inicial.
2. Criar o componente Blade `admin.menu-guide`, compartilhado entre Categorias, Produtos e o formulário de produto.
3. Organizar o conteúdo em categorias, produto, opções, disponibilidade e revisão.
4. Explicar campos e exemplos de preço, variações, grupos compartilhados, quantidades, canais, filiais e estoque.
5. Acrescentar ajuda junto aos campos principais e associar o rótulo e a descrição ao seletor de categoria.
6. Validar com as skills UI/UX Design Review e verify-and-stop, testes de feature e navegador.

O Graphify não respondeu às consultas: a conexão exigiu `link_id`. A investigação prosseguiu pelo código local atual.

## Comportamento entregue

- Categorias e Produtos apresentam “Como montar meu cardápio” recolhido.
- Novo produto apresenta o guia aberto no passo de cadastro; edição mantém o guia recolhido.
- Os detalhes de cada campo ficam em uma segunda expansão, para consulta sob demanda.
- Os passos explicam preço base, promoção, variações e acréscimos com valores concretos.
- A orientação informa que ativar variações zera o preço base, conforme a regra existente.
- Os atalhos internos levam às informações, opções, disponibilidade e botão de salvar.
- Os links para outras telas respeitam as permissões do usuário.
- O componente também aparece nos formulários incorporados ao guia inicial.
- A seção de filiais empilha cabeçalho e ações no celular para preservar a leitura.

## Revisão de UX e acessibilidade

Aplicação da skill UI/UX Design Review, com foco no fluxo do dono da loja e nos novos elementos.

### Clareza, hierarquia e interação

O percurso segue as dependências do cadastro. Cada passo contém objetivo, exemplo e explicação dos campos. O passo selecionado tem indicação textual e visual. A consulta não precisa ser concluída para cadastrar produtos.

Os componentes seguem as cores, bordas e tipografia do painel. Os detalhes expansíveis mantêm a explicação longa disponível sem mostrá-la integralmente a cada acesso.

### Acessibilidade verificada

- WCAG 1.3.1 e 3.3.2: estrutura com lista ordenada, títulos, lista de definições e instruções dos campos.
- WCAG 2.1.1: expansões nativas e botões acessíveis por teclado; abertura por Enter testada no navegador.
- WCAG 2.4.3 e 2.4.7: foco no título ao avançar ou voltar, com indicação de foco nos novos controles.
- WCAG 4.1.2: passo atual com `aria-current="step"`, anúncio de passo com `aria-live` e rótulo de categoria associado por `for`/`id`.
- WCAG 1.4.10: todos os passos e suas explicações testados em 375, 768 e 1440 px, sem rolagem horizontal.
- Botões e expansões do guia têm altura mínima de 44 px.
- Botões do guia usam `type="button"`; consultar ajuda não submete o cadastro.

Foi corrigida a associação do rótulo Categoria e removida uma instrução redundante detectada na revisão. As capturas de celular e desktop foram inspecionadas visualmente.

Estas verificações cobrem os elementos alterados. Não representam certificação WCAG da aplicação inteira. Testes com leitores de tela e usuários reais continuam sendo validações complementares.

## Provas e reprodução

Testes focados: **76 passaram, 274 asserções**. Cobrem ajuda, atalhos, cadastro após erro, permissões, isolamento entre empresas, edição, super admin, categorias, produtos e guia inicial.

```sh
php artisan test --compact tests/Feature/Admin/MenuGuideTest.php tests/Feature/Admin/SetupGuideTest.php tests/Feature/Admin/CategoriesIndexTest.php tests/Feature/Admin/Products tests/Feature/Audit/Tenant/ProductFormOptionGroupCrossTenantTest.php
composer lint -- tests/Feature/Admin/MenuGuideTest.php tests/Browser/menu-guide/seed.php
npm run build
node tests/Browser/menu-guide/run.mjs
```

O teste de navegador cria banco SQLite, credenciais e storage descartáveis. Faz login, cria categoria e produto, abre explicações, percorre os cinco passos em três larguras, testa foco, limites dos passos e preservação do formulário após atualização Livewire. Verifica erros JavaScript e respostas HTTP 500.

Capturas: `test-results/menu-guide/guide-375.png`, `guide-768.png` e `guide-1440.png`.

## Limitações encontradas na checagem ampliada

- O comando adicional com `SetupGuideTest.php` e `MenuTitleConsistencyTest.php` teve 68 testes aprovados e uma falha: a asserção do link “Estoque” no sidebar, em `MenuTitleConsistencyTest.php:95`. A navegação de Estoque fica fora dos arquivos alterados por esta tarefa.
- O build concluiu com aviso do otimizador de CSS sobre o seletor `wire:click="openCreate"`, fora desta mudança.
- O Composer emitiu avisos de depreciação de suas dependências locais; o lint dos arquivos novos passou.

## Correção de layout após revisão

A revisão seguinte confirmou desalinhamentos que a checagem anterior de ausência de rolagem horizontal não detectava:

- Os títulos longos dos passos quebravam em quantidades diferentes de linhas, deixando botões com alturas distintas.
- Algumas instruções apareciam acima do campo e outras abaixo, desalinhando Nome e Preço, os campos de categoria e os limites de opções.
- Título e subtítulo do guia disputavam a mesma linha. Os atalhos usavam um texto genérico, sem identificar o destino.

A navegação agora usa cinco rótulos curtos em uma única linha, com alturas iguais. O cabeçalho separa título e subtítulo. Cada etapa apresenta objetivo, exemplo e referência expansível; as definições usam duas colunas a partir de 640 px. O botão Próximo passo tem destaque e os atalhos nomeiam o destino. As instruções dos campos de entrada alterados ficam abaixo dos controles.

A validação de navegador passou a medir as coordenadas dos campos de categoria e de Nome/Preço. Também compara a posição e a altura dos cinco botões em 375, 768 e 1440 px. As capturas dessas três larguras foram inspecionadas, além do cadastro de categoria em desktop. O fluxo completo voltou a passar sem erros JavaScript ou HTTP 500; os 76 testes de feature continuam aprovados, com 274 asserções.

As capturas `guide-compact-375.png`, `guide-compact-768.png` e `guide-compact-1440.png` registram o guia com a referência de campos recolhida. `categories-1440.png` mostra os controles de categoria alinhados.

## Teste completo do fluxo do cardápio

O comando `node tests/Browser/menu-guide/run.mjs` também executa `catalog-flow.mjs`. O teste usa uma loja isolada com e-mail configurado para atender às regras de abertura do chat. Todas as gravações ficam no banco e no storage descartáveis.

Fluxos aprovados no navegador:

1. Criar categoria e produto no painel e consultar o produto no cardápio público em 375 px.
2. Adicionar, aumentar, diminuir e remover o produto, conferindo os totais de R$ 20, R$ 40 e R$ 0.
3. Editar o produto, criar um grupo obrigatório com mínimo 1 e máximo 2 e cadastrar Bacon por R$ 3.
4. Impedir confirmação sem escolha e impedir uma terceira unidade do adicional. Conferir R$ 23 com um Bacon e R$ 26 com dois.
5. Alterar o preço base para R$ 22 e conferir R$ 25 com Bacon, verificando a atualização do cache público.
6. Desativar e reativar separadamente Delivery, Produto ativo e o vínculo com a Matriz. Conferir que o produto desaparece e reaparece no cardápio a cada alteração.

O navegador não registrou erros JavaScript nem respostas HTTP 500. As provas visuais ficam em `test-results/menu-guide/public-cart-375.png` e `public-menu-375.png`. O escopo termina na revisão do carrinho, antes da identificação e do pagamento do cliente.

A suíte de regressão ampliada passou com **116 testes e 316 asserções**:

```sh
php artisan test --compact tests/Feature/Admin/MenuGuideTest.php tests/Feature/Admin/CategoriesIndexTest.php tests/Feature/Admin/Products tests/Feature/Admin/ProductPauseTest.php tests/Feature/MenuCacheInvalidationTest.php tests/Feature/CartOptionPricingTest.php tests/Feature/Chat/ChatCartGuardsTest.php tests/Feature/Chat/ChatAddMoreItemsTest.php tests/Feature/Audit/Tenant/CatalogBranchScopeHypothesesTest.php tests/Feature/Audit/Tenant/ProductFormOptionGroupCrossTenantTest.php
```
